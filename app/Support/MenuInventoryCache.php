<?php

namespace App\Support;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Api\MenuController;
use App\Models\InventoryItem;
use Illuminate\Support\Facades\Cache;

class MenuInventoryCache
{
    /**
     * Sync updated inventory stock levels into both public_menu_v2 and admin_overview_v1 in-place
     * so guests immediately see real-time availability without paying a cold Supabase rebuild.
     */
    public static function syncInventoryItems(iterable $inventoryItems): void
    {
        $byInvId = [];
        $byMenuId = [];

        foreach ($inventoryItems as $inv) {
            if (!$inv instanceof InventoryItem) {
                continue;
            }
            $stockInt = max(0, (int) floor((float) $inv->current_stock));
            $row = [
                'id'                => (int) $inv->id,
                'menu_item_id'      => $inv->menu_item_id ? (int) $inv->menu_item_id : null,
                'item_name'         => $inv->item_name,
                'category'          => $inv->category,
                'unit'              => $inv->unit,
                'current_stock'     => (float) $inv->current_stock,
                'minimum_threshold' => (float) $inv->minimum_threshold,
                'is_low_stock'      => $inv->isLowStock(),
            ];
            $byInvId[$row['id']] = $row;
            if ($row['menu_item_id']) {
                $byMenuId[$row['menu_item_id']] = [
                    'stock_remaining'   => $stockInt,
                    'in_stock'          => $stockInt > 0,
                    'unit'              => $row['unit'],
                    'minimum_threshold' => $row['minimum_threshold'],
                    'is_low_stock'      => $row['is_low_stock'],
                ];
            }
        }

        if (empty($byInvId) && empty($byMenuId)) {
            return;
        }

        $publicCache = Cache::get(MenuController::CACHE_KEY);
        if (is_array($publicCache) && isset($publicCache['items']) && !empty($byMenuId)) {
            $publicCache['items'] = collect($publicCache['items'])
                ->map(function ($item) use ($byMenuId) {
                    $menuId = (int) ($item['id'] ?? 0);
                    if (isset($byMenuId[$menuId])) {
                        $item['stock_remaining'] = $byMenuId[$menuId]['stock_remaining'];
                        $item['in_stock'] = $byMenuId[$menuId]['in_stock'];
                    }
                    return $item;
                })
                ->values()
                ->all();

            Cache::put(MenuController::CACHE_KEY, $publicCache, 1800);
        }

        $overviewCache = Cache::get(AdminReservationController::OVERVIEW_CACHE_KEY);
        if (is_array($overviewCache)) {
            if (isset($overviewCache['inventory'])) {
                $invCollection = collect($overviewCache['inventory'])
                    ->reject(fn ($row) => isset($byInvId[(int) ($row['id'] ?? 0)]));
                foreach ($byInvId as $updatedRow) {
                    $invCollection->push($updatedRow);
                }
                $overviewCache['inventory'] = $invCollection
                    ->sortBy([['category', 'asc'], ['item_name', 'asc']])
                    ->values()
                    ->all();
            }

            if (isset($overviewCache['menu_items']) && !empty($byMenuId)) {
                $overviewCache['menu_items'] = collect($overviewCache['menu_items'])
                    ->map(function ($item) use ($byMenuId) {
                        $menuId = (int) ($item['id'] ?? 0);
                        if (isset($byMenuId[$menuId])) {
                            $item['stock_remaining'] = $byMenuId[$menuId]['stock_remaining'];
                            $item['in_stock'] = $byMenuId[$menuId]['in_stock'];
                            $item['inventory_unit'] = $byMenuId[$menuId]['unit'];
                            $item['minimum_threshold'] = $byMenuId[$menuId]['minimum_threshold'];
                            $item['is_low_stock'] = $byMenuId[$menuId]['is_low_stock'];
                        }
                        return $item;
                    })
                    ->values()
                    ->all();
            }

            self::recomputeOverviewStats($overviewCache);
            Cache::put(AdminReservationController::OVERVIEW_CACHE_KEY, $overviewCache, 300);
        }
    }

    /**
     * Recompute overview stat cards from cached arrays so totals/counts never drift.
     */
    public static function recomputeOverviewStats(array &$overviewCache): void
    {
        $stats = is_array($overviewCache['stats'] ?? null) ? $overviewCache['stats'] : [];

        if (isset($overviewCache['reservations']) && is_array($overviewCache['reservations'])) {
            $reservations = $overviewCache['reservations'];
            $stats['total_reservations'] = count($reservations);
            $stats['pending_count'] = collect($reservations)
                ->where('status', 'pending_verification')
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
