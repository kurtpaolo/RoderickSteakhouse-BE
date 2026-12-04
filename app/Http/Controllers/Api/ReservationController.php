<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReservationController extends Controller
{
    public const AREAS_CACHE_KEY = 'dining_areas_v3';
    public const TABLES_CACHE_KEY = 'dining_tables_v2';
    public const AVAILABILITY_VER_KEY = 'availability_ver';

    private const STANDARD_SLOTS = [
        ['time_slot' => '11:30:00', 'display_time' => '11:30 AM'],
        ['time_slot' => '13:00:00', 'display_time' => '1:00 PM'],
        ['time_slot' => '17:30:00', 'display_time' => '5:30 PM'],
        ['time_slot' => '19:00:00', 'display_time' => '7:00 PM'],
        ['time_slot' => '20:30:00', 'display_time' => '8:30 PM'],
    ];

    // Single-call bootstrap returning both public menu and dining areas from cache
    public function bootstrap(): JsonResponse
    {
        $menuPayload = app(MenuController::class)->index()->getData(true)['data'];
        $areasPayload = $this->getCachedAreas();

        return response()->json([
            'success' => true,
            'data'    => [
                'categories'   => $menuPayload['categories'] ?? [],
                'items'        => $menuPayload['items'] ?? [],
                'dining_areas' => $areasPayload,
            ],
        ]);
    }

    // Return cached dining areas with capacity metadata for active (non-maintenance) tables
    public function diningAreas(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => $this->getCachedAreas(),
        ]);
    }

    private function getCachedAreas(): array
    {
        return Cache::remember(self::AREAS_CACHE_KEY, 600, function () {
            $tablesByArea = DiningTable::where('status', '!=', 'maintenance')
                ->get(['dining_area_id', 'min_capacity', 'max_capacity'])
                ->groupBy('dining_area_id');

            return DB::table('dining_areas')
                ->orderBy('id')
                ->get(['id', 'name'])
                ->map(function ($area) use ($tablesByArea) {
                    $tables = $tablesByArea->get($area->id, collect());
                    $ranges = $tables
                        ->map(fn ($t) => [
                            'min' => (int) $t->min_capacity,
                            'max' => (int) $t->max_capacity,
                        ])
                        ->unique(fn ($r) => "{$r['min']}-{$r['max']}")
                        ->values()
                        ->all();

                    return [
                        'id'                     => (int) $area->id,
                        'name'                   => $area->name,
                        'active_tables_count'    => $tables->count(),
                        'min_capacity'           => $tables->isNotEmpty() ? (int) $tables->min('min_capacity') : null,
                        'max_capacity'           => $tables->isNotEmpty() ? (int) $tables->max('max_capacity') : null,
                        'capacity_ranges'        => $ranges,
                        'required_table_deposit' => 1000.00,
                    ];
                })
                ->values()
                ->all();
        });
    }

    // Check remaining table capacity using cached areas, tables, and versioned slot cache
    public function checkAvailability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date'           => ['required', 'date', 'after_or_equal:today', 'before_or_equal:' . now()->addDays(60)->toDateString()],
            'dining_area_id' => ['required', 'integer', 'min:1'],
            'guest_count'    => ['required', 'integer', 'min:1', 'max:20'],
        ]);

        $areaId = (int) $validated['dining_area_id'];
        $guestCount = (int) $validated['guest_count'];

        $areas = collect($this->getCachedAreas());
        $area = $areas->firstWhere('id', $areaId);
        if (!$area) {
            return response()->json([
                'success' => false,
                'message' => 'Selected dining area does not exist.',
            ], 422);
        }

        $tables = collect(Cache::remember(self::TABLES_CACHE_KEY, 600, function () {
            return DiningTable::where('status', '!=', 'maintenance')
                ->get(['id', 'dining_area_id', 'min_capacity', 'max_capacity'])
                ->toArray();
        }));

        $fittingTablesCount = $tables->filter(fn ($t) =>
            (int) $t['dining_area_id'] === $areaId &&
            (int) $t['min_capacity'] <= $guestCount &&
            (int) $t['max_capacity'] >= $guestCount
        )->count();

        $ver = Cache::get(self::AVAILABILITY_VER_KEY, 1);
        $slotCacheKey = "avail_v{$ver}_{$areaId}_{$validated['date']}";

        // Uses covering composite index reservations_area_date_idx and caches per date+zone
        $bookedCounts = Cache::remember($slotCacheKey, 60, function () use ($areaId, $validated) {
            return DB::table('reservations')
                ->where('dining_area_id', $areaId)
                ->where('reservation_date', $validated['date'])
                ->where('status', '!=', 'cancelled')
                ->groupBy('time_slot')
                ->selectRaw('time_slot, COUNT(*) as total')
                ->pluck('total', 'time_slot')
                ->toArray();
        });

        $slots = collect(self::STANDARD_SLOTS)->map(function (array $slot) use ($fittingTablesCount, $bookedCounts) {
            $taken = (int) ($bookedCounts[$slot['time_slot']] ?? 0);
            $remaining = max(0, $fittingTablesCount - $taken);

            return [
                'time_slot'        => $slot['time_slot'],
                'display_time'     => $slot['display_time'],
                'is_available'     => $remaining > 0,
                'remaining_tables' => $remaining,
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => [
                'date'        => $validated['date'],
                'guest_count' => $guestCount,
                'dining_area' => [
                    'id'                     => $areaId,
                    'name'                   => $area['name'] ?? 'Dining Area',
                    'required_table_deposit' => 1000.00,
                ],
                'slots' => $slots,
            ],
        ]);
    }

    // Single PostgreSQL query + versioned cache for logged-in customer reservations
    public function index(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;

        if (!$customer) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $ver = Cache::get(self::AVAILABILITY_VER_KEY, 1);
        $cacheKey = "cust_res_v{$ver}_{$customer->id}";

        $reservations = Cache::remember($cacheKey, 120, function () use ($customer) {
            $row = DB::selectOne("
                SELECT COALESCE((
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
                        WHERE r.customer_id = ?
                        ORDER BY r.created_at DESC
                    ) res_rows
                ), '[]'::json) AS payload
            ", [$customer->id]);

            $list = json_decode($row->payload ?? '[]', true) ?: [];

            return array_map(function (array $r) {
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
            }, $list);
        });

        return response()->json([
            'success' => true,
            'data'    => $reservations,
        ]);
    }

    // Save a new reservation, optional pre-ordered steaks, and payment screenshot to Cloudflare R2
    public function store(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;
        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'A customer profile is required to place a reservation.',
            ], 422);
        }

        if (is_string($request->input('preordered_items'))) {
            $decoded = json_decode($request->input('preordered_items'), true);
            $request->merge(['preordered_items' => is_array($decoded) ? $decoded : []]);
        }

        $validated = $request->validate([
            'dining_area_id'                          => ['required', 'integer', 'exists:dining_areas,id'],
            'reservation_date'                        => ['required', 'date', 'after_or_equal:today', 'before_or_equal:' . now()->addDays(60)->toDateString()],
            'time_slot'                               => ['required', 'in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00'],
            'guest_count'                             => ['required', 'integer', 'min:1', 'max:20'],
            'special_requests'                        => ['nullable', 'string', 'max:140'],
            'preordered_items'                        => ['nullable', 'array'],
            'preordered_items.*.menu_item_id'         => ['required', 'integer', 'exists:menu_items,id'],
            'preordered_items.*.quantity'             => ['required', 'integer', 'min:1', 'max:10'],
            'preordered_items.*.cooking_preference'   => ['nullable', 'string', 'in:Rare,Medium-Rare,Medium,Medium-Well,Well-Done'],
            'preordered_items.*.special_instructions' => ['nullable', 'string', 'max:255'],
            'payment_method'                          => ['required', 'in:gcash,maya,bank_transfer,card'],
            'payment_reference_no'                    => ['nullable', 'string', 'max:80'],
            'amount'                                  => ['required', 'numeric', 'min:1000'],
            'proof_file'                              => ['required', 'file', 'mimes:jpeg,jpg,png,webp,avif,pdf', 'max:4096'],
        ]);

        $proofPath = Storage::disk('r2_private')->putFile('proofs', $request->file('proof_file'));

        try {
            [$reservation, $touchedInventory] = DB::transaction(function () use ($validated, $customer, $proofPath) {
                // PostgreSQL forbids FOR UPDATE with COUNT(*), so lock the matching rows first
                $fittingCount = DiningTable::where('dining_area_id', $validated['dining_area_id'])
                    ->where('status', '!=', 'maintenance')
                    ->where('min_capacity', '<=', $validated['guest_count'])
                    ->where('max_capacity', '>=', $validated['guest_count'])
                    ->lockForUpdate()
                    ->get(['id'])
                    ->count();

                $existingCount = Reservation::where('dining_area_id', $validated['dining_area_id'])
                    ->where('reservation_date', $validated['reservation_date'])
                    ->where('time_slot', $validated['time_slot'])
                    ->where('status', '!=', 'cancelled')
                    ->count();

                if ($existingCount >= $fittingCount) {
                    abort(409, 'No tables are available for that party size and time slot.');
                }

                // Batch-fetch all preordered menu items and lock their linked inventory rows in ID order (deadlock-safe)
                $preordered = $validated['preordered_items'] ?? [];
                $menuIds = collect($preordered)->pluck('menu_item_id')->unique()->sort()->values();
                $menuLookup = $menuIds->isNotEmpty()
                    ? MenuItem::whereIn('id', $menuIds)->where('is_available', true)->get()->keyBy('id')
                    : collect();
                $inventoryLookup = $menuIds->isNotEmpty()
                    ? InventoryItem::whereIn('menu_item_id', $menuIds)->orderBy('id')->lockForUpdate()->get()->keyBy('menu_item_id')
                    : collect();

                $mealTotal = 0.0;
                $itemsToInsert = [];
                $requestedByMenuId = [];

                foreach ($preordered as $itemInput) {
                    $menuItem = $menuLookup->get($itemInput['menu_item_id']);
                    if (!$menuItem) {
                        abort(422, 'One of the selected menu items is no longer available.');
                    }

                    $qty = (int) $itemInput['quantity'];
                    $subtotal = $menuItem->price * $qty;
                    $mealTotal += $subtotal;
                    $requestedByMenuId[$menuItem->id] = ($requestedByMenuId[$menuItem->id] ?? 0) + $qty;

                    $itemsToInsert[] = [
                        'menu_item_id'         => $menuItem->id,
                        'quantity'             => $qty,
                        'unit_price'           => $menuItem->price,
                        'subtotal'             => $subtotal,
                        'cooking_preference'   => $itemInput['cooking_preference'] ?? null,
                        'special_instructions' => $itemInput['special_instructions'] ?? null,
                    ];
                }

                $tableDeposit = 1000.00;
                $totalAmount = $tableDeposit + $mealTotal;

                if ((float) $validated['amount'] + 0.01 < $totalAmount) {
                    abort(422, 'Payment amount must cover the full reservation and pre-order deposit (₱' . number_format($totalAmount, 2) . ').');
                }

                // First-come-first-served inventory hold: verify & deduct locked stock immediately
                $heldHolds = [];
                foreach ($requestedByMenuId as $menuId => $totalQty) {
                    $inventory = $inventoryLookup->get($menuId);
                    if (!$inventory) {
                        continue;
                    }

                    $available = max(0, (int) floor((float) $inventory->current_stock));
                    $menuName = $menuLookup->get($menuId)->name;

                    if ($available <= 0) {
                        abort(422, "\"{$menuName}\" is currently sold out.");
                    }
                    if ($totalQty > $available) {
                        abort(422, "Only {$available} remaining for \"{$menuName}\". Please lower your pre-order quantity.");
                    }

                    $inventory->current_stock = max(0.0, (float) $inventory->current_stock - $totalQty);
                    $inventory->save();
                    $heldHolds[] = [
                        'item' => $inventory,
                        'qty'  => $totalQty,
                    ];
                }

                $reservation = Reservation::create([
                    'reservation_code'     => 'RSH-' . now()->format('Ym') . '-' . strtoupper(Str::random(4)),
                    'customer_id'          => $customer->id,
                    'dining_area_id'       => $validated['dining_area_id'],
                    'reservation_date'     => $validated['reservation_date'],
                    'time_slot'            => $validated['time_slot'],
                    'guest_count'          => $validated['guest_count'],
                    'table_deposit_amount' => $tableDeposit,
                    'meal_deposit_amount'  => $mealTotal,
                    'total_amount'         => $totalAmount,
                    'special_requests'     => $validated['special_requests'] ?? null,
                    'status'               => 'pending_verification',
                ]);

                if (!empty($itemsToInsert)) {
                    $now = now();
                    foreach ($itemsToInsert as &$row) {
                        $row['reservation_id'] = $reservation->id;
                        $row['created_at'] = $now;
                        $row['updated_at'] = $now;
                    }
                    ReservationItem::insert($itemsToInsert);
                }

                if (!empty($heldHolds)) {
                    $now = now();
                    $holdTxRows = array_map(fn ($hold) => [
                        'inventory_item_id'  => $hold['item']->id,
                        'reservation_id'     => $reservation->id,
                        'transaction_type'   => 'reservation_hold',
                        'quantity'           => $hold['qty'],
                        'reference_note'     => 'Pre-order hold for ' . $reservation->reservation_code,
                        'logged_by_staff_id' => null,
                        'created_at'         => $now,
                        'updated_at'         => $now,
                    ], $heldHolds);
                    InventoryTransaction::insert($holdTxRows);
                }

                Payment::create([
                    'reservation_id'       => $reservation->id,
                    'payment_type'         => $mealTotal > 0 ? 'meal_preorder' : 'table_deposit',
                    'payment_method'       => $validated['payment_method'],
                    'proof_image_path'     => $proofPath,
                    'payment_reference_no' => $validated['payment_reference_no'] ?? null,
                    'amount'               => $totalAmount,
                    'status'               => 'pending_verification',
                ]);

                return [$reservation, array_column($heldHolds, 'item')];
            });
        } catch (\Throwable $e) {
            Storage::disk('r2_private')->delete($proofPath);
            throw $e;
        }

        $formatted = ReservationFormatter::format($reservation);

        Cache::put(self::AVAILABILITY_VER_KEY, time(), 3600);
        $overviewCache = Cache::get(AdminReservationController::OVERVIEW_CACHE_KEY);
        if (is_array($overviewCache) && isset($overviewCache['reservations'])) {
            array_unshift($overviewCache['reservations'], $formatted);
            MenuInventoryCache::recomputeOverviewStats($overviewCache);
            Cache::put(AdminReservationController::OVERVIEW_CACHE_KEY, $overviewCache, 300);
        }

        if (!empty($touchedInventory)) {
            MenuInventoryCache::syncInventoryItems($touchedInventory);
        }

        return response()->json([
            'success' => true,
            'message' => 'Reservation submitted for verification.',
            'data'    => $formatted,
        ], 201);
    }

    public function show(Request $request, string $reservationCode): JsonResponse
    {
        $reservation = Reservation::where('reservation_code', $reservationCode)->firstOrFail();
        $user = $request->user()->loadMissing(['role', 'customer']);

        $isStaff = in_array($user->roleName(), ['admin', 'staff'], true);
        $isOwner = $user->customer && $user->customer->id === $reservation->customer_id;

        if (!$isStaff && !$isOwner) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot view another guest\'s reservation.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data'    => ReservationFormatter::format($reservation),
        ]);
    }
}
