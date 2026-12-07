<?php

namespace App\Support;

use App\Models\Reservation;
use Carbon\Carbon;

final class ReservationDeadline
{
    public static function start(Reservation $reservation): Carbon
    {
        return Carbon::parse($reservation->reservation_date.' '.$reservation->time_slot, 'Asia/Manila');
    }

    /** The caller must hold the reservation row lock. */
    public static function expireLocked(Reservation $reservation): bool
    {
        if ($reservation->status !== 'pending_verification' || self::start($reservation)->isFuture()) return false;

        $reservation->update(['status'=>'cancelled', 'dining_table_id'=>null, 'cancelled_at'=>now(),
            'cancellation_reason'=>'admin_missed']);
        InventoryHold::release($reservation, null, 'Admin review missed the booked start');
        return true;
    }
}
