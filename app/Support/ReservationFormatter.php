<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationItem;
use Carbon\Carbon;

class ReservationFormatter
{
    public static function format(Reservation $reservation): array
    {
        $reservation->loadMissing([
            'customer.user',
            'diningArea',
            'diningTable',
            'items.menuItem',
            'payments',
        ]);

        $customer = $reservation->customer;
        $accountName = $customer ? trim($customer->first_name . ' ' . $customer->last_name) : null;

        return [
            'id'                   => $reservation->id,
            'reservation_code'     => $reservation->reservation_code,
            'attendee_name'        => $reservation->attendee_name ?: $accountName,
            'reservation_date'     => $reservation->reservation_date,
            'time_slot'            => $reservation->time_slot,
            'guest_count'          => $reservation->guest_count,
            'duration_minutes'     => $reservation->duration_minutes,
            'dining_area_id'       => $reservation->dining_area_id,
            'dining_area'          => $reservation->diningArea?->name,
            'dining_table_id'      => $reservation->dining_table_id,
            'assigned_table'       => $reservation->diningTable?->table_number ?? 'Unassigned',
            'status'               => $reservation->status,
            'seating_phase'        => self::computeSeatingPhase($reservation),
            'decision_note'        => $reservation->decision_note,
            'cancellation_reason'  => $reservation->cancellation_reason,
            'cancelled_at'         => $reservation->cancelled_at?->toIso8601String(),
            'table_deposit_amount' => $reservation->table_deposit_amount,
            'meal_deposit_amount'  => $reservation->meal_deposit_amount,
            'total_amount'         => $reservation->total_amount,
            'special_requests'     => $reservation->special_requests,
            'customer'             => $customer ? [
                'id'    => $customer->id,
                'name'  => $accountName,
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
                'payment_reference_no' => $payment->payment_reference_no,
                'payment_type'         => $payment->payment_type,
                'payment_method'       => $payment->payment_method,
                'amount'               => $payment->amount,
                'status'               => $payment->status,
                'verified_at'          => $payment->verified_at?->toIso8601String(),
                'admin_notes'          => $payment->admin_notes,
            ])->values(),
            'created_at' => $reservation->created_at?->toIso8601String(),
        ];
    }

    public static function computeSeatingPhase(Reservation $reservation): string
    {
        return self::computeSeatingPhaseFromValues(
            (string) $reservation->status,
            (string) $reservation->reservation_date,
            (string) $reservation->time_slot,
            (int) ($reservation->duration_minutes ?: 120)
        );
    }

    public static function computeSeatingPhaseFromValues(
        string $status,
        string $reservationDate,
        string $timeSlot,
        int $durationMinutes = 120,
        ?Carbon $now = null
    ): string {
        if ($status === 'cancelled') {
            return 'voided';
        }

        $now ??= now('Asia/Manila');
        $start = Carbon::parse($reservationDate . ' ' . $timeSlot, 'Asia/Manila');
        $end = $start->copy()->addMinutes(max(1, $durationMinutes));

        if ($end->lte($now)) {
            return 'completed';
        }
        if ($start->lte($now)) {
            return 'in_progress';
        }

        return 'upcoming';
    }
}
