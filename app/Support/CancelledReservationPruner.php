<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\ReservationController;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\ReservationRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CancelledReservationPruner
{
    public const COOLDOWN_CACHE_KEY = 'reservations_cancelled_prune_cooldown_v1';
    public const COOLDOWN_SECONDS = 21600; // 6 hours

    /**
     * Permanently delete cancelled reservations that are well past their reserved date,
     * along with their private R2 payment proof files, and keep caches in sync.
     */
    public static function prune(?int $days = null): int
    {
        // Financial history must be retained until an explicit archival policy is deployed.
        if (!config('reservations.allow_permanent_deletion', false)) {
            return 0;
        }
        $retentionDays = max(1, $days ?? (int) config('reservations.prune_cancelled_after_days', 30));
        $cutoffDate = now()->subDays($retentionDays)->toDateString();

        $deletedIds = [];

        while (true) {
            [$batchIds, $proofKeys] = DB::transaction(function () use ($cutoffDate) {
                $ids = Reservation::where('status', 'cancelled')
                    ->whereDate('reservation_date', '<=', $cutoffDate)
                    ->whereDoesntHave('requests', fn ($q) => $q->where('status', 'pending'))
                    ->orderBy('id')
                    ->limit(100)
                    ->lockForUpdate()
                    ->pluck('id')
                    ->all();

                if (empty($ids)) {
                    return [[], []];
                }

                $paymentKeys = Payment::whereIn('reservation_id', $ids)
                    ->whereNotNull('proof_image_path')
                    ->pluck('proof_image_path');

                $requestKeys = ReservationRequest::whereIn('reservation_id', $ids)
                    ->whereNotNull('proof_image_path')
                    ->pluck('proof_image_path');

                $keys = $paymentKeys
                    ->merge($requestKeys)
                    ->filter(fn (?string $path) => self::isR2Key($path))
                    ->unique()
                    ->values()
                    ->all();

                // Cascades to reservation_items & payments; inventory_transactions.reservation_id becomes NULL
                Reservation::whereIn('id', $ids)->delete();

                return [$ids, $keys];
            });

            if (empty($batchIds)) {
                break;
            }

            foreach ($proofKeys as $key) {
                try {
                    Storage::disk('r2_private')->delete($key);
                } catch (\Throwable) {
                    // Continue cleanup even if an old object was already removed from R2
                }
            }

            array_push($deletedIds, ...$batchIds);
        }

        if (!empty($deletedIds)) {
            $idLookup = array_flip(array_map('intval', $deletedIds));

            $overviewCache = Cache::get(AdminReservationController::OVERVIEW_CACHE_KEY);
            if (is_array($overviewCache) && isset($overviewCache['reservations'])) {
                $overviewCache['reservations'] = collect($overviewCache['reservations'])
                    ->reject(fn ($r) => isset($idLookup[(int) ($r['id'] ?? 0)]))
                    ->values()
                    ->all();

                MenuInventoryCache::recomputeOverviewStats($overviewCache);
                Cache::put(AdminReservationController::OVERVIEW_CACHE_KEY, $overviewCache, 300);
            }

            Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
            MenuInventoryCache::bumpAdminSyncVersion();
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

    private static function isR2Key(?string $path): bool
    {
        return $path
            && !str_starts_with($path, 'http://')
            && !str_starts_with($path, 'https://')
            && !str_starts_with($path, '/');
    }
}
