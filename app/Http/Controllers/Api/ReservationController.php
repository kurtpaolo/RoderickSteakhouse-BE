<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Notifications\ReservationNotice;
use App\Support\DatabaseExceptionMapper;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use App\Support\SeatingAvailability;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    // Single-call bootstrap returning both public menu and dining areas from cache.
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

    public function diningAreas(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => $this->getCachedAreas(),
        ]);
    }

    // Read dining zone summaries directly from the PostgreSQL vw_dining_area_summary view.
    private function getCachedAreas(): array
    {
        return Cache::remember(self::AREAS_CACHE_KEY, 600, function () {
            return DB::table('vw_dining_area_summary')
                ->get()
                ->map(fn ($area) => [
                    'id'                     => (int) $area->id,
                    'name'                   => $area->name,
                    'active_tables_count'    => (int) $area->active_tables_count,
                    'min_capacity'           => $area->min_capacity !== null ? (int) $area->min_capacity : null,
                    'max_capacity'           => $area->max_capacity !== null ? (int) $area->max_capacity : null,
                    'capacity_ranges'        => is_string($area->capacity_ranges)
                        ? (json_decode($area->capacity_ranges, true) ?: [])
                        : ($area->capacity_ranges ?? []),
                    'required_table_deposit' => (float) $area->required_table_deposit,
                ])
                ->values()
                ->all();
        });
    }

    // Check remaining table capacity using the PostgreSQL fn_available_tables() function.
    public function checkAvailability(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'date'           => \App\Support\BookingDates::rules(),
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
            $remaining = SeatingAvailability::tables($areaId, $validated['date'], $slot['time_slot'], $guestCount)->count();
            return [...$slot, 'is_available' => $remaining > 0, 'remaining_tables' => $remaining];
        });

        return response()->json([
            'success' => true,
            'data'    => [
                'date'        => $validated['date'],
                'guest_count' => $guestCount,
                'dining_area' => [
                    'id'                     => $areaId,
                    'name'                   => $area['name'] ?? 'Dining Area',
                    'required_table_deposit' => (float) ($area['required_table_deposit'] ?? 1500.00),
                ],
                'slots' => $slots,
            ],
        ]);
    }

    // Paginated customer reservations read from the PostgreSQL vw_reservation_details view.
    public function index(Request $request): JsonResponse
    {
        $customer = $request->user()->customer;

        if (!$customer) {
            return response()->json([
                'success' => true,
                'data'    => [],
                'meta'    => ['last_page' => 1],
            ]);
        }

        $filter = $request->validate([
            'page'   => ['nullable', 'integer', 'min:1', 'max:100000'],
            'status' => ['nullable', 'in:all,confirmed,cancelled'],
        ]);

        $page = (int) ($filter['page'] ?? 1);
        $status = $filter['status'] ?? 'all';
        $visibleHistory = "(COALESCE(r.cancellation_reason, '') NOT IN ('checkout_abandoned', 'expired')
            OR EXISTS (SELECT 1 FROM payments p WHERE p.reservation_id = r.id))";

        $row = DB::selectOne("
            SELECT COALESCE((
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
                    WHERE r.customer_id = ?
                      AND {$visibleHistory}
                      AND (? = 'all' OR r.status = ?)
                    ORDER BY r.created_at DESC, r.id DESC
                    LIMIT 5 OFFSET ?
                ) res_rows
            ), '[]'::json) AS payload
        ", [$customer->id, $status, $status, ($page - 1) * 5]);

        $list = json_decode($row->payload ?? '[]', true) ?: [];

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
                'duration_minutes'     => (int) $r['duration_minutes'],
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
        }, $list);

        $totalVisible = DB::table('vw_reservation_details as r')
            ->where('r.customer_id', $customer->id)
            ->whereRaw($visibleHistory)
            ->when($status !== 'all', fn ($q) => $q->where('r.status', $status))
            ->count();

        return response()->json([
            'success' => true,
            'data'    => $reservations,
            'meta'    => ['last_page' => max(1, (int) ceil($totalVisible / 5))],
        ]);
    }

    // Thin controller delegating atomic booking, stock hold, and receipt creation to CALL sp_create_reservation().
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

        $validated = $request->validate([
            'expected_total'                          => ['sometimes', 'numeric', 'min:0'],
            'attendee_name'                           => ['required', 'string', 'min:2', 'max:120', 'regex:/^(?=(?:.*\p{L}){2})[\p{L}\s.\'-]+$/u'],
            'dining_area_id'                          => ['required', 'integer', 'exists:dining_areas,id'],
            'reservation_date'                        => \App\Support\BookingDates::rules(),
            'time_slot'                               => ['required', 'in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00'],
            'guest_count'                             => ['required', 'integer', 'min:1', 'max:20'],
            'special_requests'                        => ['nullable', 'string', 'max:140'],
            'preordered_items'                        => ['nullable', 'array', 'max:100'],
            'preordered_items.*.menu_item_id'         => ['required', 'integer', 'exists:menu_items,id'],
            'preordered_items.*.quantity'             => ['required', 'integer', 'min:1', 'max:10'],
            'preordered_items.*.cooking_preference'   => ['nullable', 'string', 'in:Rare,Medium-Rare,Medium,Medium-Well,Well-Done'],
            'preordered_items.*.special_instructions' => ['nullable', 'string', 'max:255'],
            'demo_card_number'                        => ['required', 'string', 'regex:/^\d{9}$/'],
            'demo_cvv'                                => ['required', 'string', 'regex:/^\d{4}$/'],
            'demo_outcome'                            => ['required', 'in:approved,declined'],
        ], [
            'attendee_name.required'  => 'Please enter the name of the guest attending the table.',
            'attendee_name.regex'     => 'Guest name may only contain letters, spaces, periods, hyphens, and apostrophes.',
            'demo_card_number.regex'  => 'Enter a 9-digit demonstration card number (digits only).',
            'demo_cvv.regex'          => 'Enter a 4-digit demonstration CVV (digits only).',
        ]);

        if (in_array($validated['reservation_date'], config('reservations.closed_dates', []), true)) {
            return response()->json([
                'success' => false,
                'message' => 'The restaurant is closed for this seating.',
            ], 422);
        }

        // Demo gateway decline path: reject cleanly without reserving a table or deducting inventory.
        if ($validated['demo_outcome'] === 'declined') {
            return response()->json([
                'success' => false,
                'code'    => 'PAYMENT_DECLINED',
                'message' => 'Your card is declined',
            ], 402);
        }

        $lock = Cache::lock("reserve_submit_{$customer->id}", 10);
        if (!$lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Your reservation is already being processed. Please wait a moment.',
            ], 429);
        }

        $preordered = $validated['preordered_items'] ?? [];
        $now = now('Asia/Manila');
        $reservationCode = 'RSH-' . $now->format('Ym') . '-' . strtoupper(Str::random(10));
        $receiptNumber = 'REC-' . $now->format('Y') . '-' . strtoupper(Str::random(6));
        $paymentRef = 'CARD-' . strtoupper(Str::random(8));

        try {
            $reservationId = DB::transaction(function () use (
                $validated,
                $customer,
                $preordered,
                $reservationCode,
                $receiptNumber,
                $paymentRef
            ) {
                $result = DB::selectOne(
                    'CALL public.sp_create_reservation(?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, ?, ?, ?, NULL, NULL, NULL)',
                    [
                        (int) $customer->id,
                        (int) $customer->user_id,
                        trim($validated['attendee_name']),
                        (int) $validated['dining_area_id'],
                        $validated['reservation_date'],
                        $validated['time_slot'],
                        (int) $validated['guest_count'],
                        $validated['special_requests'] ?? null,
                        json_encode($preordered),
                        isset($validated['expected_total']) ? round((float) $validated['expected_total'], 2) : null,
                        $reservationCode,
                        $receiptNumber,
                        $paymentRef,
                    ]
                );

                return (int) $result->out_reservation_id;
            }, 3);
        } catch (QueryException $e) {
            if ($mapped = DatabaseExceptionMapper::toResponse($e)) {
                return $mapped;
            }
            throw $e;
        } finally {
            $lock->release();
        }

        $reservation = Reservation::findOrFail($reservationId);
        $this->dispatchBookingNotice($reservation);
        $formatted = ReservationFormatter::format($reservation);

        Cache::put(self::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
        AdminReservationController::forgetOverviewCache();

        if (!empty($preordered)) {
            MenuInventoryCache::syncInventoryItems([]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Reservation confirmed and digital receipt issued.',
            'data'    => $formatted,
        ], 201);
    }

    public function show(Request $request, string $reservationCode): JsonResponse
    {
        $reservation = Reservation::where('reservation_code', $reservationCode)->firstOrFail();
        $user = $request->user()->loadMissing(['role', 'customer']);

        $isAdmin = $user->roleName() === 'admin';
        $isOwner = $user->customer && $user->customer->id === $reservation->customer_id;

        if (!$isAdmin && !$isOwner) {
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

    // Send booking email notification outside the DB procedure so mail errors never roll back a reservation.
    private function dispatchBookingNotice(Reservation $reservation): void
    {
        try {
            $reservation->customer?->user?->notify(
                new ReservationNotice($reservation->reservation_code, $reservation->status)
            );
        } catch (\Throwable $error) {
            report($error);
        }
    }
}
