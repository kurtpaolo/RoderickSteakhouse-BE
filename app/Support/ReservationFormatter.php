<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\ReservationRequest;

class ReservationFormatter
{
    // Format a reservation with its customer, table, pre-ordered meals, and R2 payment proof links
    public static function format(Reservation $reservation): array
    {
        $reservation->loadMissing([
            'customer.user',
            'diningArea',
            'diningTable',
            'items.menuItem',
            'payments',
            'requests',
        ]);

        $customer = $reservation->customer;

        return [
            'id'                   => $reservation->id,
            'reservation_code'     => $reservation->reservation_code,
            'reservation_date'     => $reservation->reservation_date,
            'time_slot'            => $reservation->time_slot,
            'guest_count'          => $reservation->guest_count,
            'duration_minutes' => $reservation->duration_minutes,
            'dining_area_id'       => $reservation->dining_area_id,
            'dining_area'          => $reservation->diningArea?->name,
            'dining_table_id'      => $reservation->dining_table_id,
            'assigned_table'       => $reservation->diningTable?->table_number ?? 'Pending Assignment',
            'status'               => $reservation->status,
            'decision_note' => $reservation->decision_note,
            'review_status' => \Illuminate\Support\Facades\DB::table('reservations as r')->where('r.id',$reservation->id)
                ->selectRaw(BookingReview::STATUS_SQL.' AS review_status')->first()->review_status,
            'cancellation_reason' => $reservation->cancellation_reason,
            'recovery_eligible' => ReservationRecovery::eligible($reservation),
            'hold_expires_at' => $reservation->hold_expires_at,
            'table_deposit_amount' => $reservation->table_deposit_amount,
            'meal_deposit_amount'  => $reservation->meal_deposit_amount,
            'total_amount'         => $reservation->total_amount,
            'payment_summary'      => PaymentLedger::summary($reservation->id, (float)$reservation->total_amount),
            'special_requests'     => $reservation->special_requests,
            'customer'             => $customer ? [
                'id'    => $customer->id,
                'name'  => trim($customer->first_name . ' ' . $customer->last_name),
                'phone' => $customer->phone,
                'email' => $customer->user?->email,
            ] : null,
            'preordered_items' => $reservation->items->map(fn (ReservationItem $item) => [
                'id'                   => $item->id,
                'menu_item_id'         => $item->menu_item_id,
                'item_name'            => $item->item_name ?: $item->menuItem?->name,
                'quantity'             => $item->quantity,
                'unit_price'           => $item->unit_price,
                'subtotal'             => $item->subtotal,
                'cooking_preference'   => $item->cooking_preference,
                'special_instructions' => $item->special_instructions,
            ])->values(),
            'payments' => $reservation->payments->map(fn (Payment $payment) => [
                'id'                   => $payment->id,
                'receipt_number'       => $payment->receipt_number,
                'payment_type'         => $payment->payment_type,
                'payment_method'       => $payment->payment_method,
                'proof_url'            => $payment->proofUrl(),
                'amount'               => $payment->amount,
                'status'               => $payment->status,
                'verified_at'          => $payment->verified_at?->toIso8601String(),
                'admin_notes'          => $payment->admin_notes,
            ])->values(),
            'requests' => $reservation->requests
                ->sortByDesc('id')
                ->map(fn (ReservationRequest $req) => [
                    'id'                    => (int) $req->id,
                    'request_type'          => $req->request_type,
                    'status'                => $req->status,
                    'reason'                => $req->reason,
                    'proof_url'             => $req->proofUrl(),
                    'requested_date'        => $req->requested_date,
                    'requested_time_slot'   => $req->requested_time_slot,
                    'refund_channel'        => $req->refund_channel,
                    'refund_account_name'   => $req->refund_account_name,
                    'refund_account_number' => $req->refund_account_number,
                    'admin_response'        => $req->admin_response,
                    'resolved_at'           => $req->resolved_at?->toIso8601String(),
                    'created_at'            => $req->created_at?->toIso8601String(),
                ])
                ->values(),
            'created_at' => $reservation->created_at?->toIso8601String(),
        ];
    }
}
