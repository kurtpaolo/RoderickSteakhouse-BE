<?php

namespace App\Console\Commands;

use App\Support\ReservationLifecycleSweeper;
use Illuminate\Console\Command;

class SweepExpiredReservations extends Command
{
    protected $signature = 'reservations:sweep-expired';

    protected $description = 'Auto-cancel past unverified reservations (releasing stock holds) and complete past confirmed bookings';

    public function handle(): int
    {
        $result = ReservationLifecycleSweeper::sweep();

        $this->info(
            "Auto-cancelled {$result['expired_cancelled']} expired pending reservation(s) and completed {$result['past_completed']} past confirmed reservation(s)."
        );

        return self::SUCCESS;
    }
}
