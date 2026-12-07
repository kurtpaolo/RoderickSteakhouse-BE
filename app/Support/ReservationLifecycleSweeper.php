<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\ReservationController;
use App\Models\Reservation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReservationLifecycleSweeper
{
    public const COOLDOWN_CACHE_KEY = 'reservations_lifecycle_sweep_cooldown_v1';
    public const COOLDOWN_SECONDS = 300; // 5 minutes

    /**
     * Cancel expired unconfirmed holds and release their recorded stock exactly once.
     * Submitted bookings remain held until the booked start. Payment records remain available for reconciliation.
     *
     * @return array{expired_cancelled: int}
     */
    public static function sweep(): array
    {
        $now = now('Asia/Manila');
        $expiredCancelled = 0;

        // 1. Auto-cancel expired unverified reservations and release any pre-order inventory holds
        while (true) {
            $batchCount = DB::transaction(function () use ($now) {
                $query = Reservation::where('status', 'pending_verification')
                    ->whereRaw("(reservation_date + time_slot) AT TIME ZONE 'Asia/Manila' <= ?", [$now])
                    ->orderBy('id')
                    ->limit(50)
                    ->lockForUpdate();

                $expired = $query->get();
                if ($expired->isEmpty()) {
                    return 0;
                }

                foreach ($expired as $reservation) {
                    ReservationDeadline::expireLocked($reservation);
                }

                return $expired->count();
            });

            if ($batchCount === 0) {
                break;
            }

            $expiredCancelled += $batchCount;
        }

        if ($expiredCancelled > 0) {
            Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
            Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
            MenuInventoryCache::syncInventoryItems([]);
        }

        return [
            'expired_cancelled' => $expiredCancelled,
        ];
    }

    /**
     * Run lifecycle sweep at most once per cooldown interval (atomic cache gate).
     */
    public static function sweepIfDue(): array
    {
        if (!Cache::add(self::COOLDOWN_CACHE_KEY, true, self::COOLDOWN_SECONDS)) {
            return ['expired_cancelled' => 0];
        }

        return self::sweep();
    }
}
