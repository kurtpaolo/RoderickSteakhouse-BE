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
use App\Models\ReservationRequest;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use App\Support\ReservationLifecycleSweeper;
use Carbon\Carbon;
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
            'date'           => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:' . now()->addDays(60)->toDateString()],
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

        $slots = collect(self::STANDARD_SLOTS)->map(function (array $slot) use ($areaId, $validated, $guestCount) {
            $remaining = \App\Support\SeatingAvailability::tables($areaId,$validated['date'],$slot['time_slot'],$guestCount)->count();
            return [...$slot,'is_available'=>$remaining>0,'remaining_tables'=>$remaining];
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
        ReservationLifecycleSweeper::sweepIfDue();

        $customer = $request->user()->customer;

        if (!$customer) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $filter=$request->validate(['page'=>['nullable','integer','min:1','max:100000'],'status'=>['nullable','in:all,pending_payment,pending_verification,confirmed,seated,completed,cancelled']]);
        $page=(int)($filter['page'] ?? 1); $status=$filter['status'] ?? 'all';
        $ver = Cache::get(self::AVAILABILITY_VER_KEY, 1);
        $cacheKey = "cust_res_v{$ver}_{$customer->id}_{$page}_{$status}";

        $reservations = (function () use ($customer, $page, $status) {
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
                            ), '[]'::json) AS raw_payments,
                            COALESCE((
                                SELECT json_agg(rr ORDER BY rr.id DESC)
                                FROM reservation_requests rr
                                WHERE rr.reservation_id = r.id
                            ), '[]'::json) AS raw_requests
                        FROM reservations r
                        JOIN customers c ON c.id = r.customer_id
                        JOIN users u ON u.id = c.user_id
                        JOIN dining_areas da ON da.id = r.dining_area_id
                        LEFT JOIN dining_tables dt ON dt.id = r.dining_table_id
                        WHERE r.customer_id = ? AND (? = 'all' OR r.status = ?)
                        ORDER BY r.created_at DESC LIMIT 5 OFFSET ?
                    ) res_rows
                ), '[]'::json) AS payload
            ", [$customer->id, $status, $status, ($page-1)*5]);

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

                $requests = array_map(function (array $req) {
                    $model = new ReservationRequest(['proof_image_path' => $req['proof_image_path'] ?? null]);

                    return [
                        'id'                    => (int) $req['id'],
                        'request_type'          => $req['request_type'],
                        'status'                => $req['status'],
                        'reason'                => $req['reason'],
                        'proof_url'             => $model->proofUrl(),
                        'payment_reference_no'  => $req['payment_reference_no'] ?? null,
                        'requested_date'        => $req['requested_date'] ?? null,
                        'requested_time_slot'   => $req['requested_time_slot'] ?? null,
                        'refund_channel'        => $req['refund_channel'] ?? null,
                        'refund_account_name'   => $req['refund_account_name'] ?? null,
                        'refund_account_number' => $req['refund_account_number'] ?? null,
                        'admin_response'        => $req['admin_response'] ?? null,
                        'resolved_at'           => $req['resolved_at'] ?? null,
                        'created_at'            => $req['created_at'] ?? null,
                    ];
                }, $r['raw_requests'] ?? []);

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
                    'cancellation_reason' => $r['cancellation_reason'] ?? null,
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
                    'requests'             => $requests,
                    'created_at'           => $r['created_at'] ?? null,
                ];
            }, $list);
        } )();

        return response()->json([
            'success' => true,
            'data'    => $reservations,
            'meta' => ['last_page'=>max(1,(int)ceil(Reservation::where('customer_id',$customer->id)->when($status !== 'all',fn($q)=>$q->where('status',$status))->count()/5))],
        ]);
    }

    // Save a new reservation, optional pre-ordered steaks, and payment screenshot to Cloudflare R2
    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->roleName() === 'customer', 403, 'Sign in with a customer account to reserve a table.');
        $customer = $request->user()->customer;
        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'A customer profile is required to place a reservation.',
            ], 422);
        }

        if (is_string($request->input('preordered_items'))) {
            $decoded = json_decode($request->input('preordered_items'), true);
            if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                throw \Illuminate\Validation\ValidationException::withMessages(['preordered_items' => 'Invalid pre-order data.']);
            }
            $request->merge(['preordered_items' => $decoded]);
        }

        if (is_string($request->input('payment_reference_no'))) $request->merge(['payment_reference_no'=>strtoupper(preg_replace('/[\s-]+/','',$request->input('payment_reference_no')))]);
        $holding = $request->boolean('hold_only');
        $validated = $request->validate([
            'hold_only' => ['sometimes','boolean'],
            'dining_area_id'                          => ['required', 'integer', 'exists:dining_areas,id'],
            'reservation_date'                        => ['required', 'date_format:Y-m-d', 'after_or_equal:today', 'before_or_equal:' . now()->addDays(60)->toDateString()],
            'time_slot'                               => ['required', 'in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00'],
            'guest_count'                             => ['required', 'integer', 'min:1', 'max:20'],
            'special_requests'                        => ['nullable', 'string', 'max:140'],
            'preordered_items'                        => ['nullable', 'array', 'max:100'],
            'preordered_items.*.menu_item_id'         => ['required', 'integer', 'exists:menu_items,id'],
            'preordered_items.*.quantity'             => ['required', 'integer', 'min:1', 'max:10'],
            'preordered_items.*.cooking_preference'   => ['nullable', 'string', 'in:Rare,Medium-Rare,Medium,Medium-Well,Well-Done'],
            'preordered_items.*.special_instructions' => ['nullable', 'string', 'max:255'],
            'payment_method'                          => ['required', 'in:gcash'],
            'payment_reference_no'                    => [$holding ? 'nullable' : 'required', 'string', 'max:80', 'unique:payments,payment_reference_no'],
            'amount'                                  => ['required', 'numeric', 'min:1000', 'max:99999999.99', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'proof_file'                              => [$holding ? 'nullable' : 'required', 'file', 'mimes:jpeg,jpg,png,webp,avif,pdf', 'max:4096'],
        ]);

        $slotMoment = Carbon::parse("{$validated['reservation_date']} {$validated['time_slot']}");
        if ($slotMoment->lte(now())) {
            return response()->json([
                'success' => false,
                'message' => 'That seating time has already passed. Please select an upcoming time slot.',
            ], 422);
        }

        abort_unless(\App\Support\SeatingAvailability::open($validated['reservation_date'],$validated['time_slot']),422,'The restaurant is closed for this seating.');
        abort_if(Reservation::where('customer_id',$customer->id)->whereIn('status',['pending_verification','pending_payment'])->count() >= 3,429,'Please wait for review of your pending bookings.');
        $proofHash = $holding ? null : hash_file('sha256', $request->file('proof_file')->getRealPath());
        abort_if($proofHash && Payment::where('proof_sha256',$proofHash)->exists(),409,'This proof was already submitted.');
        $proofPath = $holding ? null : Storage::disk('r2_private')->putFile('proofs', $request->file('proof_file'));

        try {
            [$reservation, $touchedInventory] = DB::transaction(function () use ($validated, $customer, $proofPath, $proofHash, $holding) {
                $table = \App\Support\SeatingAvailability::tables((int)$validated['dining_area_id'],$validated['reservation_date'],$validated['time_slot'],(int)$validated['guest_count'],null,true)->first();
                if (!$table) abort(409, 'No suitable table is available for this dining period.');

                // Batch-fetch all preordered menu items and lock their linked inventory rows in ID order (deadlock-safe)
                $preordered = $validated['preordered_items'] ?? [];
                $menuIds = collect($preordered)->pluck('menu_item_id')->unique()->sort()->values();
                $menuLookup = $menuIds->isNotEmpty()
                    ? MenuItem::whereIn('id', $menuIds)->where('is_available', true)->whereNull('archived_at')->get()->keyBy('id')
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
                    $subtotal = round($menuItem->price * $qty, 2);
                    $mealTotal = round($mealTotal + $subtotal, 2);
                    $requestedByMenuId[$menuItem->id] = ($requestedByMenuId[$menuItem->id] ?? 0) + $qty;

                    $itemsToInsert[] = [
                        'menu_item_id'         => $menuItem->id,
                        'item_name'            => $menuItem->name,
                        'quantity'             => $qty,
                        'unit_price'           => $menuItem->price,
                        'subtotal'             => $subtotal,
                        'cooking_preference'   => $itemInput['cooking_preference'] ?? null,
                        'special_instructions' => $itemInput['special_instructions'] ?? null,
                    ];
                }

                $tableDeposit = 1000.00;
                $quote = \App\Support\ReservationPricing::quote($tableDeposit,$mealTotal);
                $mealAdditional = $quote['additional_preorder'];
                $totalAmount = $quote['required_payment'];
                abort_if($totalAmount > 99999999.99,422,'Pre-order exceeds the supported booking amount.');

                if (round((float)$validated['amount'],2) < $totalAmount) {
                    abort(422, 'Payment amount must cover the full reservation and pre-order deposit (₱' . number_format($totalAmount, 2) . ').');
                }

                // First-come-first-served inventory hold: verify & deduct locked stock immediately
                $heldHolds = [];
                foreach ($requestedByMenuId as $menuId => $totalQty) {
                    $inventory = $inventoryLookup->get($menuId);
                    if (!$inventory) abort(422,'This dish needs an inventory record before it can be preordered.');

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
                    'reservation_code'     => 'RSH-' . now()->format('Ym') . '-' . strtoupper(Str::random(10)),
                    'customer_id'          => $customer->id,
                    'dining_area_id'       => $validated['dining_area_id'],
                    'dining_table_id'      => $table->id,
                    'reservation_date'     => $validated['reservation_date'],
                    'time_slot'            => $validated['time_slot'],
                    'guest_count'          => $validated['guest_count'],
                    'table_deposit_amount' => $tableDeposit,
                    'meal_deposit_amount'  => $mealAdditional,
                    'total_amount'         => $totalAmount,
                    'special_requests'     => $validated['special_requests'] ?? null,
                    'status'               => $holding ? 'pending_payment' : 'pending_verification',
                    'hold_expires_at'      => now()->addMinutes((int)config('reservations.verification_minutes',30)),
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

                if (!$holding) {
                Payment::create([
                    'reservation_id'       => $reservation->id,
                    'payment_type'         => $mealAdditional > 0 ? 'meal_preorder' : 'table_deposit',
                    'payment_method'       => $validated['payment_method'],
                    'proof_image_path'     => $proofPath,
                    'proof_sha256'         => $proofHash, 'table_component' => $tableDeposit, 'meal_component' => $mealAdditional,
                    'payment_reference_no' => $validated['payment_reference_no'] ?? null,
                    'amount'               => $validated['amount'],
                    'status'               => 'pending_verification',
                ]);

                }

                return [$reservation, array_column($heldHolds, 'item')];
            });
        } catch (\Throwable $e) {
            if ($proofPath) Storage::disk('r2_private')->delete($proofPath);
            if ($e instanceof \Illuminate\Database\QueryException && ($e->errorInfo[0] ?? null) === '23505') abort(409,'This reservation or payment proof was already submitted.');
            throw $e;
        }

        $formatted = ReservationFormatter::format($reservation);

        Cache::put(self::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);

        if (!empty($touchedInventory)) {
            MenuInventoryCache::syncInventoryItems($touchedInventory);
        } else {
            MenuInventoryCache::bumpAdminSyncVersion();
        }

        return response()->json([
            'success' => true,
            'message' => $holding ? 'Table and preorder quantities held. Complete your GCash payment before the hold expires.' : 'Reservation submitted for verification.',
            'data'    => $formatted,
        ], 201);
    }

    public function releaseHold(Request $request, string $reservationCode): JsonResponse
    {
        $customer=$request->user()->customer;
        $r=DB::transaction(function () use ($customer,$reservationCode) {
            $r=Reservation::where('reservation_code',$reservationCode)->lockForUpdate()->firstOrFail();
            abort_unless($customer && (int)$r->customer_id===(int)$customer->id,403);
            abort_unless($r->status==='pending_payment' && !$r->payments()->exists(),422,'Only an unpaid checkout hold can be released.');
            $r->update(['status'=>'cancelled','cancellation_reason'=>'checkout_abandoned','cancelled_at'=>now(),'dining_table_id'=>null]);
            \App\Support\InventoryHold::release($r,null,'Checkout restarted');
            return $r;
        });
        MenuInventoryCache::syncInventoryItems([]);
        Cache::put(self::AVAILABILITY_VER_KEY,bin2hex(random_bytes(12)),3600);
        return response()->json(['success'=>true]);
    }

    public function show(Request $request, string $reservationCode): JsonResponse
    {
        $reservation = Reservation::where('reservation_code', $reservationCode)->firstOrFail();
        $user = $request->user()->loadMissing(['role', 'customer']);

        $isStaff = in_array($user->roleName(), ['admin'], true);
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

    // Submit a patron appeal, reschedule request, or refund request for a cancelled booking
    public function submitRequest(Request $request, string $reservationCode): JsonResponse
    {
        $user = $request->user()->loadMissing('customer');
        $customer = $user->customer;

        if (!$customer) {
            return response()->json([
                'success' => false,
                'message' => 'A customer profile is required to submit a request.',
            ], 422);
        }

        $reservation = Reservation::with(['payments', 'requests'])
            ->where('reservation_code', $reservationCode)
            ->firstOrFail();

        if ((int) $reservation->customer_id !== (int) $customer->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot submit a request for another guest\'s reservation.',
            ], 403);
        }

        $validated = $request->validate([
            'request_type'          => ['required', 'in:appeal,reschedule,refund,cancel'],
            'reason'                => ['required', 'string', 'min:5', 'max:600'],
            'payment_reference_no'  => ['nullable', 'string', 'max:80'],
            'proof_file'            => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp,avif,pdf', 'max:4096'],
            'requested_date'        => ['required_if:request_type,reschedule', 'nullable', 'date_format:Y-m-d', 'after:today', 'before_or_equal:' . now()->addDays(60)->toDateString()],
            'requested_time_slot'   => ['required_if:request_type,reschedule', 'nullable', 'in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00'],
            'refund_channel'        => ['required_if:request_type,refund', 'nullable', 'in:gcash'],
            'refund_account_name'   => ['required_if:request_type,refund', 'nullable', 'string', 'max:120'],
            'refund_account_number' => ['required_if:request_type,refund', 'nullable', 'string', 'max:80'],
        ]);

        $type = $validated['request_type'];
        if ($reservation->status !== 'cancelled') {
            abort_unless(in_array($reservation->status,['pending_verification','confirmed'],true) && in_array($type,['cancel','reschedule'],true),422,'This request is not available for the current booking state.');
            abort_if(Carbon::parse($reservation->reservation_date.' '.$reservation->time_slot)->lt(now()->addHours((int)config('reservations.change_notice_hours',24))),422,'Online changes require 24 hours notice. Contact the restaurant for an exception.');
        } else {
            abort_if($type === 'cancel',422,'The reservation is already cancelled.');
            if ($type !== 'refund') {
                abort_if($reservation->cancellation_reason === 'expired',422,'The temporary hold expired. Make a new booking or request a refund for verified funds.');
                abort_if($reservation->updated_at->lt(now()->subDays(7)),422,'The seven-day appeal window has expired.');
            }
            if ($type === 'refund') abort_if(\App\Support\PaymentLedger::credit($reservation->id) <= 0,422,'There are no verified funds awaiting refund.');
        }


        if ($type === 'appeal' && $reservation->reservation_date && $reservation->time_slot) {
            $slotMoment = Carbon::parse("{$reservation->reservation_date} {$reservation->time_slot}");
            if ($slotMoment->lte(now())) {
                return response()->json([
                    'success' => false,
                    'message' => 'The original seating date and time has already passed. Please submit an Appeal & Reschedule or Refund request instead.',
                ], 422);
            }
        }

        $proofPath = null;
        if ($request->hasFile('proof_file')) {
            $proofPath = Storage::disk('r2_private')->putFile('appeals', $request->file('proof_file'));
        }

        try {
            $updatedReservation = DB::transaction(function () use ($reservation, $customer, $validated, $type, $proofPath) {
                $locked = Reservation::with('payments')->lockForUpdate()->findOrFail($reservation->id);

                if ($locked->status !== $reservation->status) {
                    abort(409, 'The booking changed. Refresh before submitting.');
                }

                $hasPending = ReservationRequest::where('reservation_id', $locked->id)
                    ->where('status', 'pending')
                    ->exists();

                if ($hasPending) {
                    abort(409, 'A pending request is already under review for this reservation.');
                }

                if ($type === 'reschedule' && \App\Support\SeatingAvailability::tables((int)$locked->dining_area_id,$validated['requested_date'],$validated['requested_time_slot'],(int)$locked->guest_count,$locked->id)->isEmpty()) {
                    abort(409, 'No suitable table is open for this dining period.');
                }

                ReservationRequest::create([
                    'reservation_id'        => $locked->id,
                    'customer_id'           => $customer->id,
                    'request_type'          => $type,
                    'status'                => 'pending',
                    'reason'                => trim($validated['reason']),
                    'proof_image_path'      => $proofPath,
                    'payment_reference_no'  => isset($validated['payment_reference_no']) ? trim((string) $validated['payment_reference_no']) ?: null : null,
                    'requested_date'        => $type === 'reschedule' ? $validated['requested_date'] : null,
                    'requested_time_slot'   => $type === 'reschedule' ? $validated['requested_time_slot'] : null,
                    'refund_channel'        => $type === 'refund' ? $validated['refund_channel'] : null,
                    'refund_account_name'   => $type === 'refund' ? trim((string) $validated['refund_account_name']) : null,
                    'refund_account_number' => $type === 'refund' ? trim((string) $validated['refund_account_number']) : null,
                ]);

                return $locked->fresh();
            });
        } catch (\Throwable $e) {
            if ($proofPath) {
                Storage::disk('r2_private')->delete($proofPath);
            }
            throw $e;
        }

        $formatted = ReservationFormatter::format($updatedReservation);
        Cache::put(self::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);

        MenuInventoryCache::bumpAdminSyncVersion();

        $messages = [
            'cancel'     => 'Your cancellation request has been submitted for management review.',
            'appeal'     => 'Your payment appeal has been submitted for management review.',
            'reschedule' => 'Your reschedule request has been submitted for management review.',
            'refund'     => 'Your refund request has been submitted for management review.',
        ];

        return response()->json([
            'success' => true,
            'message' => $messages[$type] ?? 'Request submitted.',
            'data'    => $formatted,
        ], 201);
    }
}
