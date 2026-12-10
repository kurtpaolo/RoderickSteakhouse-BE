<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\MenuItem;
use App\Models\Reservation;
use App\Notifications\ReservationNotice;
use App\Support\DatabaseExceptionMapper;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use App\Support\SeatingAvailability;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminReservationController extends Controller
{
    public const OVERVIEW_CACHE_KEY = 'admin_overview_demo_v4';

    // Single-roundtrip PostgreSQL overview built directly on vw_admin_dashboard_stats, vw_reservation_details, and vw_inventory_status.
    public function overview(Request $request): JsonResponse
    {
        $date = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        $currentVersion = MenuInventoryCache::getAdminSyncVersion();
        $cacheKey = self::OVERVIEW_CACHE_KEY . ':' . ($date ?? 'all');
        if (Cache::get($cacheKey . ':version') !== $currentVersion) {
            Cache::forget($cacheKey);
        }
        if ($request->boolean('fresh')) {
            Cache::forget($cacheKey);
        }
        $since = $request->query('since');

        if (
            !$request->boolean('fresh') &&
            is_string($since) &&
            $since !== '' &&
            $since === $currentVersion &&
            Cache::has($cacheKey)
        ) {
            return response()->json([
                'success'   => true,
                'unchanged' => true,
                'version'   => $currentVersion,
            ]);
        }

        $data = Cache::remember($cacheKey, 300, function () use ($date) {
            $row = DB::selectOne("
                SELECT json_build_object(
                    'stats', (SELECT row_to_json(s) FROM public.vw_admin_dashboard_stats s),
                    'reservations', COALESCE((
                        SELECT json_agg(row_to_json(res_rows)) FROM (
                            SELECT
                                r.*,
                                COALESCE((
                                    SELECT json_agg(json_build_object(
                                        'id', ri.id,
                                        'menu_item_id', ri.menu_item_id,
                                        'item_name', COALESCE(ri.item_name, mi.name),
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
                            FROM public.vw_reservation_details r
                            WHERE (CAST(? AS date) IS NULL OR r.reservation_date = ?)
                            ORDER BY r.created_at DESC, r.id DESC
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
                            'is_archived', (mi.archived_at IS NOT NULL),
                            'stock_remaining', ii.current_stock,
                            'inventory_unit', 'quantity'
                        ) ORDER BY mi.category_id, mi.id)
                        FROM menu_items mi
                        JOIN categories c ON c.id = mi.category_id
                        LEFT JOIN inventory_items ii ON ii.menu_item_id = mi.id
                    ), '[]'::json),
                    'inventory', COALESCE((
                        SELECT json_agg(json_build_object(
                            'id', inv.id,
                            'menu_item_id', inv.menu_item_id,
                            'item_name', inv.item_name,
                            'category', inv.category,
                            'unit', inv.unit,
                            'current_stock', inv.current_stock,
                            'is_low_stock', inv.is_low_stock
                        ))
                        FROM public.vw_inventory_status inv
                    ), '[]'::json)
                ) AS payload
            ", [$date, $date]);

            $payload = json_decode($row->payload, true) ?: [];

            $reservations = array_map(function (array $r) {
                $accountName = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));
                $payments = array_map(fn (array $p) => [
                    'id'                   => (int) $p['id'],
                    'receipt_number'       => $p['receipt_number'] ?? null,
                    'payment_reference_no' => $p['payment_reference_no'] ?? null,
                    'payment_type'         => $p['payment_type'],
                    'payment_method'       => $p['payment_method'],
                    'amount'               => (float) $p['amount'],
                    'status'               => $p['status'],
                    'verified_at'          => $p['verified_at'] ?? null,
                    'admin_notes'          => $p['admin_notes'] ?? null,
                ], $r['raw_payments'] ?? []);

                return [
                    'id'                   => (int) $r['id'],
                    'reservation_code'     => $r['reservation_code'],
                    'attendee_name'        => ($r['attendee_name'] ?? null) ?: $accountName,
                    'reservation_date'     => $r['reservation_date'],
                    'time_slot'            => $r['time_slot'],
                    'guest_count'          => (int) $r['guest_count'],
                    'duration_minutes'     => (int) ($r['duration_minutes'] ?? 120),
                    'dining_area_id'       => (int) $r['dining_area_id'],
                    'dining_area'          => $r['dining_area_name'],
                    'dining_table_id'      => $r['dining_table_id'] ? (int) $r['dining_table_id'] : null,
                    'assigned_table'       => $r['table_number'] ?? 'Unassigned',
                    'status'               => $r['status'],
                    'seating_phase'        => $r['seating_phase'] ?? ($r['status'] === 'cancelled' ? 'voided' : 'upcoming'),
                    'decision_note'        => $r['decision_note'] ?? null,
                    'cancellation_reason'  => $r['cancellation_reason'] ?? null,
                    'cancelled_at'         => $r['cancelled_at'] ?? null,
                    'table_deposit_amount' => (float) $r['table_deposit_amount'],
                    'meal_deposit_amount'  => (float) $r['meal_deposit_amount'],
                    'total_amount'         => (float) $r['total_amount'],
                    'special_requests'     => $r['special_requests'] ?? null,
                    'customer'             => [
                        'id'    => (int) $r['customer_id'],
                        'name'  => $accountName,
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
                    'is_archived'     => (bool) ($m['is_archived'] ?? false),
                    'stock_remaining' => $stockRemaining,
                    'in_stock'        => $stockRemaining !== null && $stockRemaining > 0,
                    'inventory_unit'  => 'quantity',
                    'is_low_stock'    => $stockRemaining !== null
                        ? ((float) $rawStock <= InventoryItem::LOW_STOCK_THRESHOLD)
                        : false,
                ];
            }, $payload['menu_items'] ?? []);

            return [
                'stats' => [
                    'total_reservations' => (int) ($payload['stats']['total_reservations'] ?? 0),
                    'confirmed_count'    => (int) ($payload['stats']['confirmed_count'] ?? 0),
                    'cancelled_count'    => (int) ($payload['stats']['cancelled_count'] ?? 0),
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

        Cache::put($cacheKey . ':version', $currentVersion, 300);

        // Recompute seating_phase against live Philippine time even when serving from cache.
        if (!empty($data['reservations'])) {
            $nowPh = now('Asia/Manila');
            foreach ($data['reservations'] as &$reservationRow) {
                $reservationRow['seating_phase'] = ReservationFormatter::computeSeatingPhaseFromValues(
                    (string) ($reservationRow['status'] ?? 'confirmed'),
                    (string) ($reservationRow['reservation_date'] ?? ''),
                    (string) ($reservationRow['time_slot'] ?? ''),
                    (int) ($reservationRow['duration_minutes'] ?? 120),
                    $nowPh
                );
            }
            unset($reservationRow);
        }

        return response()->json([
            'success'   => true,
            'unchanged' => false,
            'version'   => $currentVersion,
            'data'      => $data,
        ]);
    }

    public function freeTables(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reservation_id' => ['required', 'integer', 'exists:reservations,id'],
            'date'           => ['required', 'date_format:Y-m-d'],
            'slot'           => ['required', 'in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00'],
        ]);
        $r = Reservation::findOrFail($data['reservation_id']);

        return response()->json([
            'success' => true,
            'data'    => SeatingAvailability::tables(
                (int) $r->dining_area_id,
                $data['date'],
                $data['slot'],
                (int) $r->guest_count,
                $r->id,
                false,
                (int) $r->duration_minutes
            ),
        ]);
    }

    // Operational staff view (Menu & Inventory only — no customer or revenue data).
    public function operations(): JsonResponse
    {
        $menu = app(AdminMenuController::class)->index()->getData(true)['data'];
        $inventory = app(AdminInventoryController::class)->index()->getData(true)['data'];

        return response()->json([
            'success' => true,
            'version' => MenuInventoryCache::getAdminSyncVersion(),
            'data'    => [
                'categories'   => $menu['categories'],
                'menu_items'   => $menu['items'],
                'inventory'    => $inventory['items'],
                'reservations' => [],
                'tables'       => [],
            ],
        ]);
    }

    public function index(): JsonResponse
    {
        return $this->overview(request());
    }

    // Admin void delegated atomically to CALL public.sp_void_reservation().
    public function void(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $staff = $user->ensureStaffProfile();

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ], [
            'reason.required' => 'Please enter a reason before voiding this reservation.',
            'reason.min'      => 'Please enter a brief reason (at least 3 characters).',
        ]);

        try {
            $releasedCount = DB::transaction(function () use ($id, $staff, $user, $validated) {
                $result = DB::selectOne(
                    'CALL public.sp_void_reservation(?, ?, ?, ?, NULL)',
                    [$id, (int) $staff->id, (int) $user->id, trim($validated['reason'])]
                );

                return (int) ($result->out_released_count ?? 0);
            }, 3);
        } catch (QueryException $e) {
            if ($mapped = DatabaseExceptionMapper::toResponse($e)) {
                return $mapped;
            }
            throw $e;
        }

        $reservation = Reservation::findOrFail($id);
        try {
            $reservation->customer?->user?->notify(
                new ReservationNotice($reservation->reservation_code, $reservation->status)
            );
        } catch (\Throwable $error) {
            report($error);
        }

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation();
        if ($releasedCount > 0) {
            MenuInventoryCache::syncInventoryItems([]);
        }
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Reservation voided and payment marked refunded.',
            'data'    => $formatted,
        ]);
    }

    public static function forgetOverviewCache(): void
    {
        Cache::forget(self::OVERVIEW_CACHE_KEY . ':all');
        Cache::forget(self::OVERVIEW_CACHE_KEY . ':all:version');
        MenuInventoryCache::bumpAdminSyncVersion();
    }

    private function syncOverviewReservation(): void
    {
        self::forgetOverviewCache();
    }
}
