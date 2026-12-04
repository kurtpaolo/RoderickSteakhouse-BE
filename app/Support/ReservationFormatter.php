<?php

namespace App\Support;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationItem;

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
        ]);

        $customer = $reservation->customer;

        return [
            'id'                   => $reservation->id,
            'reservation_code'     => $reservation->reservation_code,
            'reservation_date'     => $reservation->reservation_date,
            'time_slot'            => $reservation->time_slot,
            'guest_count'          => $reservation->guest_count,
            'dining_area_id'       => $reservation->dining_area_id,
            'dining_area'          => $reservation->diningArea?->name,
            'dining_table_id'      => $reservation->dining_table_id,
            'assigned_table'       => $reservation->diningTable?->table_number ?? 'Pending Assignment',
            'status'               => $reservation->status,
            'table_deposit_amount' => $reservation->table_deposit_amount,
            'meal_deposit_amount'  => $reservation->meal_deposit_amount,
            'total_amount'         => $reservation->total_amount,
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
                'item_name'            => $item->menuItem?->name,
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
                'payment_reference_no' => $payment->payment_reference_no,
                'proof_url'            => $payment->proofUrl(),
                'amount'               => $payment->amount,
                'status'               => $payment->status,
                'verified_at'          => $payment->verified_at?->toIso8601String(),
                'admin_notes'          => $payment->admin_notes,
            ])->values(),
            'created_at' => $reservation->created_at?->toIso8601String(),
        ];
    }
}
