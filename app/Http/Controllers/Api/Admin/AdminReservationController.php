<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Reservation;
use App\Support\CancelledReservationPruner;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminReservationController extends Controller
{
    public const OVERVIEW_CACHE_KEY = 'admin_overview_v1';

    // Cached single-roundtrip PostgreSQL overview payload (1 SQL query cold, <3ms warm)
    public function overview(Request $request): JsonResponse
    {
        if ($request->boolean('fresh')) {
            Cache::forget(self::OVERVIEW_CACHE_KEY);
        }

        if (!Cache::has(self::OVERVIEW_CACHE_KEY)) {
            CancelledReservationPruner::pruneIfDue();
        } else {
            app()->terminating(static function () {
                CancelledReservationPruner::pruneIfDue();
            });
        }

        $data = Cache::remember(self::OVERVIEW_CACHE_KEY, 300, function () {
            $row = DB::selectOne("
                SELECT json_build_object(
                    'stats', json_build_object(
                        'total_reservations', (SELECT COUNT(*) FROM reservations),
                        'pending_count', (SELECT COUNT(*) FROM reservations WHERE status = 'pending_verification'),
                        'verified_revenue', (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'verified'),
                        'low_stock_count', (SELECT COUNT(*) FROM inventory_items WHERE current_stock <= minimum_threshold)
                    ),
                    'reservations', COALESCE((
                        SELECT json_agg(row_to_json(res_rows)) FROM (
                            SELECT
                                r.*,
                                c.first_name,
                                c.last_name,
                                c.phone,
                                u.email,
                                da.name AS dining_area_name,
                                dt.table_number,
                                COALESCE((
                                    SELECT json_agg(json_build_object(
                                        'id', ri.id,
                                        'menu_item_id', ri.menu_item_id,
                                        'item_name', mi.name,
                                        'quantity', ri.quantity,
                                        'unit_price', ri.unit_price,
                                        'subtotal', ri.subtotal,
                                        'cooking_preference', ri.cooking_preference,
                                        'special_instructions', ri.special_instructions
                                    ) ORDER BY ri.id)
                                    FROM reservation_items ri
                                    JOIN menu_items mi ON mi.id = ri.menu_item_id
                                    WHERE ri.reservation_id = r.id
                                ), '[]'::json) AS preordered_items,
                                COALESCE((
                                    SELECT json_agg(p ORDER BY p.id)
                                    FROM payments p
                                    WHERE p.reservation_id = r.id
                                ), '[]'::json) AS raw_payments
                            FROM reservations r
                            JOIN customers c ON c.id = r.customer_id
                            JOIN users u ON u.id = c.user_id
                            JOIN dining_areas da ON da.id = r.dining_area_id
                            LEFT JOIN dining_tables dt ON dt.id = r.dining_table_id
                            ORDER BY r.created_at DESC
                        ) res_rows
                    ), '[]'::json),
                    'tables', COALESCE((
                        SELECT json_agg(json_build_object(
                            'id', dt.id,
                            'dining_area_id', dt.dining_area_id,
                            'dining_area', da.name,
                            'table_number', dt.table_number,
                            'min_capacity', dt.min_capacity,
                            'max_capacity', dt.max_capacity,
                            'status', dt.status
                        ) ORDER BY dt.dining_area_id, dt.table_number)
                        FROM dining_tables dt
                        JOIN dining_areas da ON da.id = dt.dining_area_id
                    ), '[]'::json),
                    'categories', COALESCE((
                        SELECT json_agg(json_build_object('id', id, 'name', name) ORDER BY id)
                        FROM categories
                    ), '[]'::json),
                    'menu_items', COALESCE((
                        SELECT json_agg(json_build_object(
                            'id', mi.id,
                            'category_id', mi.category_id,
                            'category', c.name,
                            'name', mi.name,
                            'description', mi.description,
                            'price', mi.price,
                            'image_path', mi.image_path,
                            'is_available', mi.is_available,
                            'stock_remaining', ii.current_stock,
                            'inventory_unit', ii.unit,
                            'minimum_threshold', ii.minimum_threshold
                        ) ORDER BY mi.category_id, mi.id)
                        FROM menu_items mi
                        JOIN categories c ON c.id = mi.category_id
                        LEFT JOIN inventory_items ii ON ii.menu_item_id = mi.id
                    ), '[]'::json),
                    'inventory', COALESCE((
                        SELECT json_agg(json_build_object(
                            'id', id,
                            'menu_item_id', menu_item_id,
                            'item_name', item_name,
                            'category', category,
                            'unit', unit,
                            'current_stock', current_stock,
                            'minimum_threshold', minimum_threshold,
                            'is_low_stock', (current_stock <= minimum_threshold)
                        ) ORDER BY category, item_name)
                        FROM inventory_items
                    ), '[]'::json)
                ) AS payload
            ");

            $payload = json_decode($row->payload, true) ?: [];

            $reservations = array_map(function (array $r) {
                $payments = array_map(function (array $p) {
                    $model = new Payment(['proof_image_path' => $p['proof_image_path'] ?? null]);

                    return [
                        'id'                   => (int) $p['id'],
                        'receipt_number'       => $p['receipt_number'] ?? null,
                        'payment_type'         => $p['payment_type'],
                        'payment_method'       => $p['payment_method'],
                        'payment_reference_no' => $p['payment_reference_no'] ?? null,
                        'proof_url'            => $model->proofUrl(),
                        'amount'               => (float) $p['amount'],
                        'status'               => $p['status'],
                        'verified_at'          => $p['verified_at'] ?? null,
                        'admin_notes'          => $p['admin_notes'] ?? null,
                    ];
                }, $r['raw_payments'] ?? []);

                return [
                    'id'                   => (int) $r['id'],
                    'reservation_code'     => $r['reservation_code'],
                    'reservation_date'     => $r['reservation_date'],
                    'time_slot'            => $r['time_slot'],
                    'guest_count'          => (int) $r['guest_count'],
                    'dining_area_id'       => (int) $r['dining_area_id'],
                    'dining_area'          => $r['dining_area_name'],
                    'dining_table_id'      => $r['dining_table_id'] ? (int) $r['dining_table_id'] : null,
                    'assigned_table'       => $r['table_number'] ?? 'Pending Assignment',
                    'status'               => $r['status'],
                    'table_deposit_amount' => (float) $r['table_deposit_amount'],
                    'meal_deposit_amount'  => (float) $r['meal_deposit_amount'],
                    'total_amount'         => (float) $r['total_amount'],
                    'special_requests'     => $r['special_requests'] ?? null,
                    'customer'             => [
                        'id'    => (int) $r['customer_id'],
                        'name'  => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')),
                        'phone' => $r['phone'] ?? null,
                        'email' => $r['email'] ?? null,
                    ],
                    'preordered_items'     => $r['preordered_items'] ?? [],
                    'payments'             => $payments,
                    'created_at'           => $r['created_at'] ?? null,
                ];
            }, $payload['reservations'] ?? []);

            $menuItems = array_map(function (array $m) {
                $model = new MenuItem(['image_path' => $m['image_path'] ?? null]);
                $rawStock = $m['stock_remaining'] ?? null;
                $stockRemaining = $rawStock !== null ? max(0, (int) floor((float) $rawStock)) : null;
                $threshold = isset($m['minimum_threshold']) ? (float) $m['minimum_threshold'] : null;

                return [
                    'id'              => (int) $m['id'],
                    'category_id'     => (int) $m['category_id'],
                    'category'        => $m['category'],
                    'name'            => $m['name'],
                    'description'     => $m['description'],
                    'price'           => (float) $m['price'],
                    'image_path'      => $m['image_path'] ?? null,
                    'image_url'       => $model->imageUrl(),
                    'is_available'    => (bool) $m['is_available'],
                    'stock_remaining' => $stockRemaining,
                    'in_stock'        => $stockRemaining === null ? true : $stockRemaining > 0,
                    'inventory_unit'    => $m['inventory_unit'] ?? null,
                    'minimum_threshold' => $threshold,
                    'is_low_stock'      => $stockRemaining !== null && $threshold !== null
                        ? ((float) $rawStock <= $threshold)
                        : false,
                ];
            }, $payload['menu_items'] ?? []);

            return [
                'stats' => [
                    'total_reservations' => (int) ($payload['stats']['total_reservations'] ?? 0),
                    'pending_count'      => (int) ($payload['stats']['pending_count'] ?? 0),
                    'verified_revenue'   => (float) ($payload['stats']['verified_revenue'] ?? 0),
                    'low_stock_count'    => (int) ($payload['stats']['low_stock_count'] ?? 0),
                ],
                'reservations' => $reservations,
                'tables'       => $payload['tables'] ?? [],
                'categories'   => $payload['categories'] ?? [],
                'menu_items'   => $menuItems,
                'inventory'    => $payload['inventory'] ?? [],
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }

    public function index(): JsonResponse
    {
        $metricsRow = DB::selectOne("
            SELECT
                (SELECT COUNT(*) FROM reservations) AS total_reservations,
                (SELECT COUNT(*) FROM reservations WHERE status = 'pending_verification') AS pending_count,
                (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'verified') AS verified_revenue,
                (SELECT COUNT(*) FROM inventory_items WHERE current_stock <= minimum_threshold) AS low_stock_count
        ");

        $tables = DB::table('dining_tables as dt')
            ->join('dining_areas as da', 'da.id', '=', 'dt.dining_area_id')
            ->orderBy('dt.dining_area_id')
            ->orderBy('dt.table_number')
            ->select([
                'dt.id',
                'dt.dining_area_id',
                'da.name as dining_area',
                'dt.table_number',
                'dt.min_capacity',
                'dt.max_capacity',
                'dt.status',
            ])
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'stats' => [
                    'total_reservations' => (int) ($metricsRow->total_reservations ?? 0),
                    'pending_count'      => (int) ($metricsRow->pending_count ?? 0),
                    'verified_revenue'   => (float) ($metricsRow->verified_revenue ?? 0),
                    'low_stock_count'    => (int) ($metricsRow->low_stock_count ?? 0),
                ],
                'reservations' => $this->loadReservationsFast(),
                'tables'       => $tables,
            ],
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'dining_table_id' => ['required', 'integer', 'exists:dining_tables,id'],
            'admin_notes'     => ['nullable', 'string', 'max:500'],
        ]);

        $reservation = DB::transaction(function () use ($id, $validated, $staff) {
            $reservation = Reservation::with('payments')->lockForUpdate()->findOrFail($id);

            if ($reservation->status === 'cancelled') {
                abort(422, 'Cancelled reservations cannot be approved.');
            }

            $table = DiningTable::lockForUpdate()->findOrFail($validated['dining_table_id']);

            if ($table->dining_area_id !== $reservation->dining_area_id) {
                abort(422, 'Selected table is not in the reservation\'s dining area.');
            }

            if ($table->status === 'maintenance') {
                abort(422, 'Selected table is currently under maintenance.');
            }

            if ($reservation->guest_count < $table->min_capacity || $reservation->guest_count > $table->max_capacity) {
                abort(422, "Table {$table->table_number} seats {$table->min_capacity}-{$table->max_capacity} guests.");
            }

            $slotConflict = Reservation::where('dining_table_id', $table->id)
                ->where('reservation_date', $reservation->reservation_date)
                ->where('time_slot', $reservation->time_slot)
                ->where('id', '!=', $reservation->id)
                ->whereNotIn('status', ['cancelled', 'completed'])
                ->exists();

            if ($slotConflict) {
                abort(409, "Table {$table->table_number} is already assigned at that time.");
            }

            $reservation->update([
                'dining_table_id' => $table->id,
                'status'          => 'confirmed',
            ]);

            $table->update(['status' => 'reserved']);

            foreach ($reservation->payments as $payment) {
                if ($payment->status === 'pending_verification') {
                    $payment->update([
                        'status'               => 'verified',
                        'receipt_number'       => $payment->receipt_number ?: 'REC-' . now()->format('Y') . '-' . strtoupper(Str::random(5)),
                        'verified_by_staff_id' => $staff->id,
                        'verified_at'          => now(),
                        'admin_notes'          => $validated['admin_notes'] ?? $payment->admin_notes,
                    ]);
                }
            }

            return $reservation->fresh();
        });

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation($formatted, $formatted['dining_table_id'] ?? null, 'reserved');
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, time(), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Reservation confirmed and digital receipt issued.',
            'data'    => $formatted,
        ]);
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        [$reservation, $releasedInventory] = DB::transaction(function () use ($id, $validated, $staff) {
            $reservation = Reservation::with(['payments', 'items'])->lockForUpdate()->findOrFail($id);

            if ($reservation->status === 'cancelled') {
                abort(422, 'Reservation is already cancelled.');
            }

            $reservation->update([
                'status'          => 'cancelled',
                'dining_table_id' => null,
            ]);

            foreach ($reservation->payments as $payment) {
                if ($payment->status === 'pending_verification') {
                    $payment->update([
                        'status'               => 'rejected',
                        'verified_by_staff_id' => $staff->id,
                        'verified_at'          => now(),
                        'admin_notes'          => $validated['reason'],
                    ]);
                }
            }

            $releasedInventory = $this->releasePreorderInventoryHolds(
                $reservation,
                $staff->id,
                'Released hold after reservation rejection'
            );

            return [$reservation->fresh(), $releasedInventory];
        });

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation($formatted);
        if (!empty($releasedInventory)) {
            MenuInventoryCache::syncInventoryItems($releasedInventory);
        }
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, time(), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Reservation rejected.',
            'data'    => $formatted,
        ]);
    }

    public function void(Request $request, int $id): JsonResponse
    {
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $reason = trim((string) ($validated['reason'] ?? '')) ?: 'Voided by management.';

        [$reservation, $releasedTableId, $releasedTableAvailable, $releasedInventory] = DB::transaction(function () use ($id, $reason, $staff) {
            $reservation = Reservation::with(['payments', 'items'])->lockForUpdate()->findOrFail($id);

            if ($reservation->status === 'cancelled') {
                abort(422, 'Reservation is already voided.');
            }

            $releasedTableId = $reservation->dining_table_id;
            $releasedTableAvailable = false;

            $reservation->update([
                'status'          => 'cancelled',
                'dining_table_id' => null,
            ]);

            if ($releasedTableId) {
                $stillBookedElsewhere = Reservation::where('dining_table_id', $releasedTableId)
                    ->where('id', '!=', $reservation->id)
                    ->whereIn('status', ['confirmed', 'seated'])
                    ->exists();

                if (!$stillBookedElsewhere) {
                    $updatedCount = DiningTable::where('id', $releasedTableId)
                        ->where('status', '!=', 'maintenance')
                        ->update(['status' => 'available']);
                    $releasedTableAvailable = $updatedCount > 0;
                }
            }

            foreach ($reservation->payments as $payment) {
                if ($payment->status === 'verified') {
                    $payment->update([
                        'status'               => 'refunded',
                        'verified_by_staff_id' => $payment->verified_by_staff_id ?: $staff->id,
                        'verified_at'          => $payment->verified_at ?: now(),
                        'admin_notes'          => 'VOIDED: ' . $reason,
                    ]);
                } elseif ($payment->status === 'pending_verification') {
                    $payment->update([
                        'status'               => 'rejected',
                        'verified_by_staff_id' => $staff->id,
                        'verified_at'          => now(),
                        'admin_notes'          => 'VOIDED: ' . $reason,
                    ]);
                }
            }

            $releasedInventory = $this->releasePreorderInventoryHolds(
                $reservation,
                $staff->id,
                'Released hold after reservation void'
            );

            return [$reservation->fresh(), $releasedTableId, $releasedTableAvailable, $releasedInventory];
        });

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation(
            $formatted,
            $releasedTableAvailable ? $releasedTableId : null,
            $releasedTableAvailable ? 'available' : null
        );
        if (!empty($releasedInventory)) {
            MenuInventoryCache::syncInventoryItems($releasedInventory);
        }
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, time(), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Reservation voided.',
            'data'    => $formatted,
        ]);
    }

    // Restore pre-ordered inventory holds back into available stock when a booking is cancelled
    private function releasePreorderInventoryHolds(Reservation $reservation, int $staffId, string $notePrefix): array
    {
        $qtyByMenuId = [];
        foreach ($reservation->items as $item) {
            $menuId = (int) $item->menu_item_id;
            $qtyByMenuId[$menuId] = ($qtyByMenuId[$menuId] ?? 0) + (int) $item->quantity;
        }

        if (empty($qtyByMenuId)) {
            return [];
        }

        $menuIds = array_keys($qtyByMenuId);
        sort($menuIds);

        $inventoryLookup = InventoryItem::whereIn('menu_item_id', $menuIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('menu_item_id');

        $releasedItems = [];
        $txRows = [];
        $now = now();

        foreach ($qtyByMenuId as $menuId => $qty) {
            $inventory = $inventoryLookup->get($menuId);
            if (!$inventory || $qty <= 0) {
                continue;
            }

            $inventory->current_stock = (float) $inventory->current_stock + $qty;
            $inventory->save();
            $releasedItems[] = $inventory;

            $txRows[] = [
                'inventory_item_id'  => $inventory->id,
                'reservation_id'     => $reservation->id,
                'transaction_type'   => 'stock_in',
                'quantity'           => $qty,
                'reference_note'     => "{$notePrefix} ({$reservation->reservation_code})",
                'logged_by_staff_id' => $staffId,
                'created_at'         => $now,
                'updated_at'         => $now,
            ];
        }

        if (!empty($txRows)) {
            InventoryTransaction::insert($txRows);
        }

        return $releasedItems;
    }

    // Update cached admin overview in-place when a booking changes so admins never pay cold DB rebuilds
    private function syncOverviewReservation(array $formatted, ?int $tableId = null, ?string $tableStatus = null): void
    {
        $overviewCache = Cache::get(self::OVERVIEW_CACHE_KEY);
        if (!is_array($overviewCache) || !isset($overviewCache['reservations'])) {
            return;
        }

        $targetId = (int) ($formatted['id'] ?? 0);
        $overviewCache['reservations'] = collect($overviewCache['reservations'])
            ->map(fn ($r) => (int) ($r['id'] ?? 0) === $targetId ? $formatted : $r)
            ->values()
            ->all();

        if ($tableId !== null && $tableStatus !== null && isset($overviewCache['tables'])) {
            $overviewCache['tables'] = collect($overviewCache['tables'])
                ->map(function ($t) use ($tableId, $tableStatus) {
                    if ((int) ($t['id'] ?? 0) === $tableId) {
                        $t['status'] = $tableStatus;
                    }
                    return $t;
                })
                ->values()
                ->all();
        }

        MenuInventoryCache::recomputeOverviewStats($overviewCache);
        Cache::put(self::OVERVIEW_CACHE_KEY, $overviewCache, 300);
    }

    // Fetch all reservations, preordered items, and payments in 3 flat JOIN queries instead of 8 Eloquent fanouts
    private function loadReservationsFast(): array
    {
        $rows = DB::table('reservations as r')
            ->join('customers as c', 'c.id', '=', 'r.customer_id')
            ->join('users as u', 'u.id', '=', 'c.user_id')
            ->join('dining_areas as da', 'da.id', '=', 'r.dining_area_id')
            ->leftJoin('dining_tables as dt', 'dt.id', '=', 'r.dining_table_id')
            ->orderByDesc('r.created_at')
            ->select([
                'r.*',
                'c.first_name',
                'c.last_name',
                'c.phone',
                'u.email',
                'da.name as dining_area_name',
                'dt.table_number',
            ])
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        $resIds = $rows->pluck('id')->all();

        $itemsByRes = DB::table('reservation_items as ri')
            ->join('menu_items as mi', 'mi.id', '=', 'ri.menu_item_id')
            ->whereIn('ri.reservation_id', $resIds)
            ->select([
                'ri.id',
                'ri.reservation_id',
                'ri.menu_item_id',
                'mi.name as item_name',
                'ri.quantity',
                'ri.unit_price',
                'ri.subtotal',
                'ri.cooking_preference',
                'ri.special_instructions',
            ])
            ->get()
            ->groupBy('reservation_id');

        $paymentsByRes = DB::table('payments')
            ->whereIn('reservation_id', $resIds)
            ->orderBy('id')
            ->get()
            ->groupBy('reservation_id');

        return $rows->map(function ($r) use ($itemsByRes, $paymentsByRes) {
            $items = ($itemsByRes->get($r->id) ?? collect())->map(fn ($i) => [
                'id'                   => (int) $i->id,
                'menu_item_id'         => (int) $i->menu_item_id,
                'item_name'            => $i->item_name,
                'quantity'             => (int) $i->quantity,
                'unit_price'           => (float) $i->unit_price,
                'subtotal'             => (float) $i->subtotal,
                'cooking_preference'   => $i->cooking_preference,
                'special_instructions' => $i->special_instructions,
            ])->values();

            $payments = ($paymentsByRes->get($r->id) ?? collect())->map(function ($p) {
                $model = new Payment(['proof_image_path' => $p->proof_image_path]);

                return [
                    'id'                   => (int) $p->id,
                    'receipt_number'       => $p->receipt_number,
                    'payment_type'         => $p->payment_type,
                    'payment_method'       => $p->payment_method,
                    'payment_reference_no' => $p->payment_reference_no,
                    'proof_url'            => $model->proofUrl(),
                    'amount'               => (float) $p->amount,
                    'status'               => $p->status,
                    'verified_at'          => $p->verified_at,
                    'admin_notes'          => $p->admin_notes,
                ];
            })->values();

            return [
                'id'                   => (int) $r->id,
                'reservation_code'     => $r->reservation_code,
                'reservation_date'     => $r->reservation_date,
                'time_slot'            => $r->time_slot,
                'guest_count'          => (int) $r->guest_count,
                'dining_area_id'       => (int) $r->dining_area_id,
                'dining_area'          => $r->dining_area_name,
                'dining_table_id'      => $r->dining_table_id ? (int) $r->dining_table_id : null,
                'assigned_table'       => $r->table_number ?? 'Pending Assignment',
                'status'               => $r->status,
                'table_deposit_amount' => (float) $r->table_deposit_amount,
                'meal_deposit_amount'  => (float) $r->meal_deposit_amount,
                'total_amount'         => (float) $r->total_amount,
                'special_requests'     => $r->special_requests,
                'customer'             => [
                    'id'    => (int) $r->customer_id,
                    'name'  => trim($r->first_name . ' ' . $r->last_name),
                    'phone' => $r->phone,
                    'email' => $r->email,
                ],
                'preordered_items'     => $items,
                'payments'             => $payments,
                'created_at'           => $r->created_at,
            ];
        })->values()->all();
    }
}
