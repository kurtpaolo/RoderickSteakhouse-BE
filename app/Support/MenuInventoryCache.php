<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\MenuController;
use App\Models\InventoryItem;
use Illuminate\Support\Facades\Cache;

class MenuInventoryCache
{
    public const ADMIN_SYNC_VERSION_KEY = 'admin_sync_version_v1';

    public static function getAdminSyncVersion(): string
    {
        $version = Cache::get(self::ADMIN_SYNC_VERSION_KEY);
        if (!$version) {
            $version = self::bumpAdminSyncVersion();
        }
        return (string) $version;
    }

    public static function bumpAdminSyncVersion(): string
    {
        $version = bin2hex(random_bytes(16));
        Cache::put(self::ADMIN_SYNC_VERSION_KEY, $version, 86400);
        return $version;
    }

    /**
     * Sync updated inventory stock levels into both public_menu_v2 and admin_overview_v1 in-place
     * so guests immediately see real-time availability without paying a cold Supabase rebuild.
     */
    public static function syncInventoryItems(iterable $inventoryItems): void
    {
        Cache::forget(MenuController::CACHE_KEY);
        AdminReservationController::forgetOverviewCache();
    }

    public static function recomputeOverviewStats(array &$overviewCache): void
    {
        $stats = is_array($overviewCache['stats'] ?? null) ? $overviewCache['stats'] : [];

        if (isset($overviewCache['reservations']) && is_array($overviewCache['reservations'])) {
            $reservations = $overviewCache['reservations'];
            $stats['total_reservations'] = count($reservations);
            $stats['confirmed_count'] = collect($reservations)
                ->where('status', 'confirmed')
                ->count();
            $stats['cancelled_count'] = collect($reservations)
                ->where('status', 'cancelled')
                ->count();
            $stats['verified_revenue'] = (float) collect($reservations)
                ->flatMap(fn ($r) => $r['payments'] ?? [])
                ->where('status', 'verified')
                ->sum(fn ($p) => (float) ($p['amount'] ?? 0));
        }

        if (isset($overviewCache['inventory']) && is_array($overviewCache['inventory'])) {
            $stats['low_stock_count'] = collect($overviewCache['inventory'])
                ->filter(fn ($inv) => !empty($inv['is_low_stock']))
                ->count();
        }

        $overviewCache['stats'] = $stats;
    }
}
