<?php

namespace App\Support;

use App\Models\Reservation;

final class ReservationRecovery
{
    public static function eligible(Reservation $reservation): bool
    {
        return !$reservation->was_confirmed
            && $reservation->status === 'cancelled'
            && $reservation->cancellation_reason === 'admin_missed'
            && (PaymentLedger::credit($reservation->id) > 0
                || $reservation->payments()->where('status','pending_verification')->whereNotNull('proof_image_path')->exists());
    }

    public static function assertEligible(Reservation $reservation): void
    {
        abort_unless(self::eligible($reservation), 422,
            'Only paid reservations missed by the admin are eligible for a refund or reschedule. Accepted bookings are non-refundable and cannot be rescheduled.');
    }
}
