<?php

namespace App\Console\Commands;

use App\Support\CancelledReservationPruner;
use Illuminate\Console\Command;

class PruneCancelledReservations extends Command
{
    protected $signature = 'reservations:prune-cancelled {--days= : Override retention days past the reserved date}';

    protected $description = 'Hard-delete cancelled reservations that are well past their reserved date';

    public function handle(): int
    {
        $rawDays = $this->option('days');
        $days = $rawDays !== null && $rawDays !== '' ? max(1, (int) $rawDays) : null;

        $deleted = CancelledReservationPruner::prune($days);

        $this->info("Pruned {$deleted} expired cancelled reservation(s).");

        return self::SUCCESS;
    }
}
