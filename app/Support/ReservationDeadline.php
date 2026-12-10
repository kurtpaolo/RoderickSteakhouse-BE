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
}
