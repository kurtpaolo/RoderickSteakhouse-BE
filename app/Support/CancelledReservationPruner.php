<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\ReservationController;
use App\Models\Reservation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CancelledReservationPruner
{
    public const COOLDOWN_CACHE_KEY = 'reservations_cancelled_prune_cooldown_v1';
    public const COOLDOWN_SECONDS = 21600; // 6 hours

    /**
     * Permanently delete cancelled reservations that are well past their reserved date
     * when explicit archival deletion is enabled, and keep caches in sync.
     */
    public static function prune(?int $days = null): int
    {
        if (!config('reservations.allow_permanent_deletion', false)) {
            return 0;
        }
        $retentionDays = max(1, $days ?? (int) config('reservations.prune_cancelled_after_days', 30));
        $cutoffDate = now()->subDays($retentionDays)->toDateString();

        $deletedIds = [];

        while (true) {
            $batchIds = DB::transaction(function () use ($cutoffDate) {
                $ids = Reservation::where('status', 'cancelled')
                    ->whereDate('reservation_date', '<=', $cutoffDate)
                    ->orderBy('id')
                    ->limit(100)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if (empty($ids)) {
                    return [];
                }

                Reservation::whereIn('id', $ids)->delete();

                return $ids;
            });

            if (empty($batchIds)) {
                break;
            }

            array_push($deletedIds, ...$batchIds);
        }

        if (!empty($deletedIds)) {
            Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
            AdminReservationController::forgetOverviewCache();
        }

        return count($deletedIds);
    }

    /**
     * Run pruning at most once per cooldown interval (atomic cache gate).
     */
    public static function pruneIfDue(?int $days = null): int
    {
        if (!Cache::add(self::COOLDOWN_CACHE_KEY, true, self::COOLDOWN_SECONDS)) {
            return 0;
        }

        return self::prune($days);
    }
}
