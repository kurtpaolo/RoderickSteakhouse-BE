<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\ReservationController;
use App\Models\DiningTable;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Reservation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class ReservationLifecycleSweeper
{
    public const COOLDOWN_CACHE_KEY = 'reservations_lifecycle_sweep_cooldown_v1';
    public const COOLDOWN_SECONDS = 300; // 5 minutes
    public const PENDING_GRACE_HOURS = 2;

    /**
     * Cancel expired unconfirmed holds and release their recorded stock exactly once.
     * Payment proofs remain pending for administrator reconciliation. Service completion
     * requires an explicit administrator action and is never inferred from the clock.
     *
     * @return array{expired_cancelled: int, past_completed: int}
     */
    public static function sweep(): array
    {
        $now = now();
        $today = $now->toDateString();
        $cutoffTimeToday = $now->copy()->subHours(self::PENDING_GRACE_HOURS);
        $canExpireTodaySlots = $cutoffTimeToday->toDateString() === $today;
        $todayTimeThreshold = $cutoffTimeToday->format('H:i:s');

        $expiredCancelled = 0;
        $pastCompleted = 0;
        $releasedInventory = [];

        // 1. Auto-cancel expired unverified reservations and release any pre-order inventory holds
        while (true) {
            [$batchCount, $batchReleased] = DB::transaction(function () use ($today, $canExpireTodaySlots, $todayTimeThreshold, $now) {
                $query = Reservation::with(['payments', 'items'])
                    ->whereIn('status', ['pending_verification', 'pending_payment'])
                    ->where(function ($q) use ($today, $canExpireTodaySlots, $todayTimeThreshold, $now) {
                        $q->where('hold_expires_at','<=',$now)->orWhereDate('reservation_date', '<', $today);
                        if ($canExpireTodaySlots) {
                            $q->orWhere(function ($sameDay) use ($today, $todayTimeThreshold) {
                                $sameDay->whereDate('reservation_date', '=', $today)
                                    ->where('time_slot', '<=', $todayTimeThreshold);
                            });
                        }
                    })
                    ->orderBy('id')
                    ->limit(50)
                    ->lockForUpdate();

                $expired = $query->get();
                if ($expired->isEmpty()) {
                    return [0, []];
                }

                $released = [];

                foreach ($expired as $reservation) {
                    $reservation->update([
                        'status'          => 'cancelled',
                        'cancellation_reason' => 'expired', 'cancelled_at' => $now,
                        'dining_table_id' => null,
                    ]);

                    foreach (InventoryHold::release($reservation, null, 'Expired verification hold') as $item) {
                        $released[$item->id] = $item;
                    }
                }

                return [$expired->count(), array_values($released)];
            });

            if ($batchCount === 0) {
                break;
            }

            $expiredCancelled += $batchCount;
            foreach ($batchReleased as $inv) {
                $releasedInventory[$inv->id] = $inv;
            }
        }

        if ($expiredCancelled > 0 || $pastCompleted > 0) {
            Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
            Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
            MenuInventoryCache::bumpAdminSyncVersion();

            if (!empty($releasedInventory)) {
                MenuInventoryCache::syncInventoryItems(array_values($releasedInventory));
            }
        }

        return [
            'expired_cancelled' => $expiredCancelled,
            'past_completed'    => $pastCompleted,
        ];
    }

    /**
     * Run lifecycle sweep at most once per cooldown interval (atomic cache gate).
     */
    public static function sweepIfDue(): array
    {
        if (!Cache::add(self::COOLDOWN_CACHE_KEY, true, self::COOLDOWN_SECONDS)) {
            return ['expired_cancelled' => 0, 'past_completed' => 0];
        }

        return self::sweep();
    }
}
