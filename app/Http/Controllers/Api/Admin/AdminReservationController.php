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
use App\Models\ReservationRequest;
use App\Support\CancelledReservationPruner;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use App\Support\ReservationLifecycleSweeper;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminReservationController extends Controller
{
    public const OVERVIEW_CACHE_KEY = 'admin_overview_review_v2';

    // Cached single-roundtrip PostgreSQL overview payload (1 SQL query cold, <3ms warm)
    public function overview(Request $request): JsonResponse
    {
        $date = $request->validate(['date'=>['nullable','date_format:Y-m-d']])['date'] ?? null;
        if ($request->boolean('fresh')) {
            Cache::forget(self::OVERVIEW_CACHE_KEY);
            ReservationLifecycleSweeper::sweep();
        } else {
            ReservationLifecycleSweeper::sweepIfDue();
        }

        $currentVersion = MenuInventoryCache::getAdminSyncVersion();
        $cacheKey = self::OVERVIEW_CACHE_KEY.':'.($date ?? 'all');
        if (Cache::get($cacheKey.':version') !== $currentVersion) Cache::forget($cacheKey);
        if ($request->boolean('fresh')) Cache::forget($cacheKey);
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
            $lowStockThreshold = InventoryItem::LOW_STOCK_THRESHOLD;
            $reviewStatus = \App\Support\BookingReview::STATUS_SQL;
            $row = DB::selectOne("
                SELECT json_build_object(
                    'stats', json_build_object(
                        'total_reservations', (SELECT COUNT(*) FROM reservations),
                        'pending_count', (SELECT COUNT(*) FROM reservations r WHERE ({$reviewStatus}) = 'pending_verification'),
                        'verified_revenue', ((SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status IN ('verified','refunded')) - (SELECT COALESCE(SUM(amount),0) FROM payment_events WHERE action='refund')),
                        'low_stock_count', (SELECT COUNT(*) FROM inventory_items WHERE current_stock <= {$lowStockThreshold})
                    ),
                    'reservations', COALESCE((
                        SELECT json_agg(row_to_json(res_rows)) FROM (
                            SELECT
                                r.*, {$reviewStatus} AS review_status,
                                c.first_name,
                                c.last_name,
                                c.phone,
                                u.email,
                                da.name AS dining_area_name,
                                dt.table_number,
                                EXISTS (
                                    SELECT 1 FROM payment_events e
                                    JOIN payments p ON p.id = e.payment_id
                                    WHERE p.reservation_id = r.id AND e.action = 'refund'
                                ) AS has_recorded_refund,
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
                            'id', id,
                            'menu_item_id', menu_item_id,
                            'item_name', item_name,
                            'category', category,
                            'unit', 'quantity',
                            'current_stock', current_stock,
                            'is_low_stock', (current_stock <= {$lowStockThreshold})
                        ) ORDER BY category, item_name)
                        FROM inventory_items
                    ), '[]'::json)
                ) AS payload
            ", [$date, $date]);

            $payload = json_decode($row->payload, true) ?: [];

            $reservations = array_map(function (array $r) {
                $payments = array_map(function (array $p) {
                    $model = new Payment(['proof_image_path' => $p['proof_image_path'] ?? null]);

                    return [
                        'id'                   => (int) $p['id'],
                        'receipt_number'       => $p['receipt_number'] ?? null,
                        'payment_type'         => $p['payment_type'],
                        'payment_method'       => $p['payment_method'],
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
                    'review_status' => $r['review_status'],
                    'decision_note' => $r['decision_note'] ?? null,
                    'cancellation_reason'  => $r['cancellation_reason'] ?? null,
                    'table_deposit_amount' => (float) $r['table_deposit_amount'],
                    'meal_deposit_amount'  => (float) $r['meal_deposit_amount'],
                    'total_amount'         => (float) $r['total_amount'],
                    'has_recorded_refund'  => (bool) $r['has_recorded_refund'],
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
                    'is_archived' => (bool)($m['is_archived'] ?? false),
                    'stock_remaining' => $stockRemaining,
                    'in_stock'        => $stockRemaining !== null && $stockRemaining > 0,
                    'inventory_unit'    => 'quantity',
                    'is_low_stock'      => $stockRemaining !== null
                        ? ((float) $rawStock <= InventoryItem::LOW_STOCK_THRESHOLD)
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

        Cache::put($cacheKey.':version', $currentVersion, 300);
        return response()->json([
            'success'   => true,
            'unchanged' => false,
            'version'   => $currentVersion,
            'data'      => $data,
        ]);
    }

    // No customer, proof, refund or revenue data is returned to operational staff.
    public function freeTables(Request $request): JsonResponse
    {
        $data=$request->validate(['reservation_id'=>['required','integer','exists:reservations,id'],'date'=>['required','date_format:Y-m-d'],'slot'=>['required','in:11:30:00,13:00:00,17:30:00,19:00:00,20:30:00']]);
        $r=Reservation::findOrFail($data['reservation_id']);
        return response()->json(['success'=>true,'data'=>\App\Support\SeatingAvailability::tables((int)$r->dining_area_id,$data['date'],$data['slot'],(int)$r->guest_count,$r->id,false,(int)$r->duration_minutes)]);
    }

    public function operations(): JsonResponse
    {
        $menu = app(AdminMenuController::class)->index()->getData(true)['data'];
        $inventory = app(AdminInventoryController::class)->index()->getData(true)['data'];
        return response()->json(['success' => true, 'version' => MenuInventoryCache::getAdminSyncVersion(), 'data' => [
            'categories' => $menu['categories'], 'menu_items' => $menu['items'],
            'inventory' => $inventory['items'], 'reservations' => [], 'tables' => [],
        ]]);
    }

    public function index(): JsonResponse
    {
        return $this->overview(request());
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
            abort_if($reservation->requests()->where('request_type', 'cancel')->where('status', 'pending')->exists(),
                409, 'Resolve the cancellation request before changing this booking.');

            abort_unless($reservation->status === 'pending_verification', 409, 'This booking is no longer awaiting verification.');

            if (Carbon::parse($reservation->reservation_date.' '.$reservation->time_slot)->lte(now())) {
                abort(422, 'This reservation date has already passed and cannot be approved.');
            }

            $this->verifyBookingPayments($reservation, $staff->id);

            $table = DiningTable::findOrFail($validated['dining_table_id']);

            if ($table->dining_area_id !== $reservation->dining_area_id) {
                abort(422, 'Selected table is not in the reservation\'s dining area.');
            }

            if ($table->status === 'maintenance') {
                abort(422, 'Selected table is currently under maintenance.');
            }

            if ($reservation->guest_count < $table->min_capacity || $reservation->guest_count > $table->max_capacity) {
                abort(422, "Table {$table->table_number} seats {$table->min_capacity}-{$table->max_capacity} guests.");
            }

            $free = \App\Support\SeatingAvailability::tables((int)$reservation->dining_area_id,$reservation->reservation_date,$reservation->time_slot,(int)$reservation->guest_count,$reservation->id,true,(int)$reservation->duration_minutes);
            abort_unless($free->contains('id',$table->id),409,'Table is held for an overlapping dining period.');

            $reservation->update([
                'dining_table_id' => $table->id,
                'status'          => 'confirmed',
            ]);


            return $reservation->fresh();
        });

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation($formatted);
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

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
            abort_if($reservation->requests()->where('request_type', 'cancel')->where('status', 'pending')->exists(),
                409, 'Resolve the cancellation request before changing this booking.');

            if ($reservation->status === 'cancelled') {
                abort(422, 'Reservation is already cancelled.');
            }

            abort_unless($reservation->status === 'pending_verification', 422, 'Only pending reservations may be rejected.');

            $reservation->update([
                'status'          => 'cancelled',
                'cancelled_at' => now(), 'cancellation_reason' => 'rejected',
                'decision_note' => $validated['reason'],
                'dining_table_id' => null,
            ]);

            foreach ($reservation->payments as $payment) {
                if ($payment->status !== 'pending_verification') continue;
                $payment->update(['status'=>'rejected', 'verified_at'=>now(), 'verified_by_staff_id'=>$staff->id, 'admin_notes'=>$validated['reason']]);
                DB::table('payment_events')->insert(['payment_id'=>$payment->id, 'staff_id'=>$staff->id,
                    'action'=>'reject', 'amount'=>$payment->amount, 'reason'=>$validated['reason']]);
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
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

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

        [$reservation, $releasedInventory] = DB::transaction(function () use ($id, $reason, $staff) {
            $reservation = Reservation::with(['payments', 'items'])->lockForUpdate()->findOrFail($id);
            abort_if($reservation->requests()->where('request_type', 'cancel')->where('status', 'pending')->exists(),
                409, 'Resolve the cancellation request before changing this booking.');

            if ($reservation->status === 'cancelled') {
                abort(422, 'Reservation is already voided.');
            }

            abort_if($reservation->status === 'confirmed' && \App\Support\ReservationDeadline::start($reservation)
                ->addMinutes((int)$reservation->duration_minutes)->isPast(), 422, 'This confirmed seating has already ended.');
            $reservation->update([
                'status'          => 'cancelled',
                'cancelled_at' => now(), 'cancellation_reason' => 'voided', 'decision_note' => $reason,
                'dining_table_id' => null,
            ]);

            $releasedInventory = $this->releasePreorderInventoryHolds(
                $reservation,
                $staff->id,
                'Released hold after reservation void'
            );

            return [$reservation->fresh(), $releasedInventory];
        });

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation($formatted);
        if (!empty($releasedInventory)) {
            MenuInventoryCache::syncInventoryItems($releasedInventory);
        }
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Reservation voided.',
            'data'    => $formatted,
        ]);
    }

    // Resolve a patron's appeal, reschedule request, or refund request
    public function resolveRequest(Request $request, int $requestId): JsonResponse
    {
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'decision'        => ['required', 'in:approve,decline'],
            'admin_response'  => ['nullable', 'string', 'max:500'],
            'payout_reference' => ['nullable','string','max:80','unique:payment_events,reference'],
            'payout_amount' => ['nullable','numeric','min:0.01'],
            'dining_table_id' => ['nullable', 'integer', 'exists:dining_tables,id'],
        ]);

        $decision = $validated['decision'];
        $adminResponse = trim((string) ($validated['admin_response'] ?? ''));

        if ($decision === 'decline' && $adminResponse === '') {
            return response()->json([
                'success' => false,
                'message' => 'Please enter a brief response explaining why the request was declined.',
            ], 422);
        }

        [$reservation, $assignedTableId, $touchedInventory, $resultMessage] = DB::transaction(
            function () use ($requestId, $decision, $adminResponse, $validated, $staff) {
                $resReq = ReservationRequest::lockForUpdate()->findOrFail($requestId);

                $reservation = Reservation::with(['payments', 'items.menuItem'])
                    ->lockForUpdate()
                    ->findOrFail($resReq->reservation_id);

                $legacyPayout = $decision === 'approve' && $resReq->request_type === 'refund' && $resReq->status === 'approved'
                    && $reservation->requests()->max('id') == $resReq->id
                    && DB::table('reservations as r')->where('r.id',$reservation->id)
                        ->whereRaw(\App\Support\BookingReview::UNPAID_APPROVED_REFUND_SQL)->exists();
                abort_unless($resReq->status === 'pending' || $legacyPayout,409,'This request has already been resolved.');

                $now = now();

                if ($decision === 'decline') {
                    $resReq->update([
                        'status'               => 'declined',
                        'resolved_by_staff_id' => $staff->id,
                        'resolved_at'          => $now,
                        'admin_response'       => $adminResponse,
                    ]);

                    return [$reservation->fresh(), null, [], 'Request declined.'];
                }

                abort_unless(in_array($resReq->request_type, ['refund', 'reschedule'], true), 422,
                    'Only refund and reschedule requests on missed bookings can be confirmed.');
                \App\Support\ReservationRecovery::assertEligible($reservation);

                // Approve Refund
                if ($resReq->request_type === 'refund') {
                    $reference = trim($validated['payout_reference'] ?? '');
                    abort_if($reference === '',422,'Enter the reference of the completed refund transfer.');
                    $this->verifyBookingPayments($reservation, $staff->id, false);
                    $note = $adminResponse ?: 'Refund sent. Transfer reference '.$reference;
                    $remaining = \App\Support\PaymentLedger::credit($reservation->id);
                    abort_if($remaining <= 0,422,'There are no remaining funds to refund.');
                    abort_unless(isset($validated['payout_amount']) && round((float)$validated['payout_amount'],2) === $remaining,
                        409,'The refundable amount changed. Check the transfer amount before recording it.');
                    // One payout may return funds from multiple receipts. Store its unique reference once.
                    $first = true;
                    foreach ($reservation->payments()->where('status','verified')->orderBy('id')->lockForUpdate()->get() as $payment) {
                        $returned = DB::table('payment_events')->where('payment_id',$payment->id)->where('action','refund')->sum('amount');
                        $amount = round($payment->amount - $returned, 2);
                        if ($amount <= 0) continue;
                        $inserted = DB::table('payment_events')->insertOrIgnore(['payment_id'=>$payment->id,'staff_id'=>$staff->id,'action'=>'refund',
                            'amount'=>$amount,'reference'=>$first ? $reference : null,'reason'=>'Refund transfer '.$reference]);
                        abort_unless($inserted,409,'This payout reference has already been recorded.');
                        $first = false;
                        $payment->update(['status'=>'refunded']);
                    }

                    $resReq->update([
                        'status'               => 'approved',
                        'resolved_by_staff_id' => $staff->id,
                        'resolved_at'          => $now,
                        'admin_response'       => $note,
                    ]);

                    return [$reservation->fresh(), null, [], 'Refund confirmed.'];
                }

                // Approve Appeal or Reschedule -> validate slot, assign table, re-hold pre-order stock, confirm booking
                if (empty($validated['dining_table_id'])) {
                    abort(422, 'Please assign an available table to restore this reservation.');
                }

                $targetDate = $resReq->request_type === 'reschedule'
                    ? $resReq->requested_date
                    : $reservation->reservation_date;
                $targetSlot = $resReq->request_type === 'reschedule'
                    ? $resReq->requested_time_slot
                    : $reservation->time_slot;

                if (!$targetDate || !$targetSlot || Carbon::parse("{$targetDate} {$targetSlot}")->lte($now)) {
                    abort(422, 'The target seating date and time has already passed. Decline with a note so the patron can submit a Reschedule or Refund instead.');
                }

                abort_if($resReq->request_type === 'reschedule' && !\App\Support\BookingDates::allowed($targetDate),
                    422, 'Rescheduling is available from tomorrow through 90 days ahead in Philippine time.');

                $table = DiningTable::findOrFail((int) $validated['dining_table_id']);

                if ($table->dining_area_id !== $reservation->dining_area_id) {
                    abort(422, 'Selected table is not in the reservation\'s dining area.');
                }

                if ($table->status === 'maintenance') {
                    abort(422, 'Selected table is currently under maintenance.');
                }

                if ($reservation->guest_count < $table->min_capacity || $reservation->guest_count > $table->max_capacity) {
                    abort(422, "Table {$table->table_number} seats {$table->min_capacity}-{$table->max_capacity} guests.");
                }

                $free = \App\Support\SeatingAvailability::tables((int)$reservation->dining_area_id,$targetDate,$targetSlot,(int)$reservation->guest_count,$reservation->id,true,(int)$reservation->duration_minutes);
                abort_unless($free->contains('id',$table->id),409,'Table is held for an overlapping dining period.');

                $this->verifyBookingPayments($reservation, $staff->id, true, $resReq->request_type === 'appeal');

                // Re-hold pre-ordered inventory items (since they were released when the booking was cancelled)
                $reheldInventory = $reservation->status === 'cancelled' ? $this->reholdPreorderInventory(
                    $reservation,
                    $staff->id,
                    $resReq->request_type === 'reschedule'
                        ? 'Re-held stock after reschedule approval'
                        : 'Re-held stock after appeal approval'
                ) : [];

                $reservation->update([
                    'reservation_date' => $targetDate,
                    'duration_minutes' => (int)$reservation->duration_minutes,
                    'time_slot'        => $targetSlot,
                    'dining_table_id'  => $table->id,
                    'status'           => 'confirmed',
                    'decision_note' => null, 'cancellation_reason' => null, 'cancelled_at' => null, 'hold_expires_at' => null,
                ]);


                $defaultNote = $resReq->request_type === 'reschedule'
                    ? "Reschedule approved for {$targetDate} at {$targetSlot}."
                    : 'Payment appeal approved and booking restored.';
                $finalNote = $adminResponse ?: $defaultNote;

                $resReq->update([
                    'status'               => 'approved',
                    'resolved_by_staff_id' => $staff->id,
                    'resolved_at'          => $now,
                    'admin_response'       => $finalNote,
                ]);

                $msg = $resReq->request_type === 'reschedule'
                    ? 'Reschedule approved and booking confirmed.'
                    : 'Appeal approved and booking restored.';

                return [$reservation->fresh(), $table->id, $reheldInventory, $msg];
            }
        );

        $formatted = ReservationFormatter::format($reservation);
        $this->syncOverviewReservation($formatted);
        if (!empty($touchedInventory)) {
            MenuInventoryCache::syncInventoryItems($touchedInventory);
        }
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

        return response()->json([
            'success' => true,
            'message' => $resultMessage,
            'data'    => $formatted,
        ]);
    }

    // Re-deduct inventory holds when a cancelled booking with pre-orders is restored via appeal/reschedule
    private function reholdPreorderInventory(Reservation $reservation, int $staffId, string $notePrefix): array
    {
        $qtyByMenuId = [];
        $nameByMenuId = [];
        foreach ($reservation->items as $item) {
            $menuId = (int) $item->menu_item_id;
            $qtyByMenuId[$menuId] = ($qtyByMenuId[$menuId] ?? 0) + (int) $item->quantity;
            $nameByMenuId[$menuId] = $item->menuItem?->name ?? "Menu item #{$menuId}";
        }

        if (empty($qtyByMenuId)) {
            return [];
        }

        $menuIds = array_keys($qtyByMenuId);
        abort_unless(MenuItem::whereIn('id', $menuIds)->where('is_available', true)->whereNull('archived_at')->count() === count($menuIds),
            422, 'A preordered dish is unavailable or archived. Restore its availability before rescheduling.');
        sort($menuIds);

        $inventoryLookup = InventoryItem::whereIn('menu_item_id', $menuIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('menu_item_id');

        foreach ($qtyByMenuId as $menuId => $qty) {
            $inventory = $inventoryLookup->get($menuId);
            if (!$inventory) abort(422,'Restore the inventory link before restoring this preorder.');
            if ($qty <= 0) continue;
            $available = max(0, (int) floor((float) $inventory->current_stock));
            if ($qty > $available) {
                $dishName = $nameByMenuId[$menuId];
                abort(422, "Cannot restore pre-order: \"{$dishName}\" needs {$qty} items, but only {$available} available. Restock inventory first.");
            }
        }

        $reheldItems = [];
        $txRows = [];
        $now = now();

        foreach ($qtyByMenuId as $menuId => $qty) {
            $inventory = $inventoryLookup->get($menuId);
            if (!$inventory) abort(422,'Restore the inventory link before restoring this preorder.');
            if ($qty <= 0) continue;

            $inventory->current_stock = max(0.0, (float) $inventory->current_stock - $qty);
            $inventory->save();
            $reheldItems[] = $inventory;

            $txRows[] = [
                'inventory_item_id'  => $inventory->id,
                'reservation_id'     => $reservation->id,
                'transaction_type'   => 'reservation_hold',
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

        return $reheldItems;
    }

    // Restore pre-ordered inventory holds back into available stock when a booking is cancelled
    private function releasePreorderInventoryHolds(Reservation $reservation, int $staffId, string $notePrefix): array
    {
        return \App\Support\InventoryHold::release($reservation, $staffId, $notePrefix);
    }

    /** Called inside the reservation decision transaction, with its row locked. */
    private function verifyBookingPayments(Reservation $reservation, int $staffId, bool $requireFull = true, bool $appeal = false): void
    {
        $statuses = $appeal ? ['pending_verification','rejected'] : ['pending_verification'];
        foreach ($reservation->payments()->whereIn('status',$statuses)->lockForUpdate()->get() as $payment) {
            abort_unless($payment->proof_image_path,422,'Payment proof is missing. Review the booking before confirming.');
            $payment->update(['status'=>'verified', 'verified_at'=>now(), 'verified_by_staff_id'=>$staffId,
                'receipt_number'=>$payment->receipt_number ?: 'REC-'.Str::uuid(), 'admin_notes'=>null]);
            DB::table('payment_events')->insert(['payment_id'=>$payment->id,'staff_id'=>$staffId,'action'=>'verify',
                'amount'=>$payment->amount,'reason'=>'Verified during booking review.']);
        }
        if ($requireFull) {
            abort_if(\App\Support\PaymentLedger::credit($reservation->id) < (float)$reservation->total_amount,
                422,'The payment does not cover this booking. Reject it with the reason.');
        }
    }

    private function syncOverviewReservation(array $formatted): void
    {
        Cache::forget(self::OVERVIEW_CACHE_KEY);
        MenuInventoryCache::bumpAdminSyncVersion();
    }

}
