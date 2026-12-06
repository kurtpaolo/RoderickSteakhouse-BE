<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class MenuController extends Controller
{
    public const CACHE_KEY = 'public_menu_v2';

    // Return cached public menu (1 single SQL JOIN query on cache miss, <2ms on cache hit)
    public function index(): JsonResponse
    {
        $data = Cache::remember(self::CACHE_KEY, 1800, function () {
            $rows = DB::table('menu_items')
                ->join('categories', 'categories.id', '=', 'menu_items.category_id')
                ->leftJoin('inventory_items', 'inventory_items.menu_item_id', '=', 'menu_items.id')
                ->where('menu_items.is_available', true)->whereNull('menu_items.archived_at')
                ->orderBy('menu_items.category_id')
                ->orderBy('menu_items.id')
                ->select([
                    'menu_items.id',
                    'menu_items.category_id',
                    'categories.name as category_name',
                    'menu_items.name',
                    'menu_items.description',
                    'menu_items.price',
                    'menu_items.image_path',
                    'menu_items.is_available',
                    'inventory_items.current_stock',
                ])
                ->get();

            $categories = $rows->unique('category_id')
                ->map(fn ($r) => [
                    'id'   => (int) $r->category_id,
                    'name' => $r->category_name,
                ])
                ->values();

            $items = $rows->map(function ($r) {
                $model = new MenuItem(['image_path' => $r->image_path]);
                $stockRemaining = $r->current_stock !== null ? max(0, (int) floor((float) $r->current_stock)) : null;

                return [
                    'id'              => (int) $r->id,
                    'category_id'     => (int) $r->category_id,
                    'name'            => $r->name,
                    'description'     => $r->description,
                    'price'           => (float) $r->price,
                    'image_url'       => $model->imageUrl(),
                    'is_available'    => (bool) $r->is_available,
                    'stock_remaining' => $stockRemaining,
                    'in_stock'        => $stockRemaining !== null && $stockRemaining > 0,
                ];
            })->values();

            return [
                'categories' => $categories,
                'items'      => $items,
            ];
        });

        return response()->json([
            'success' => true,
            'data'    => $data,
        ]);
    }
}
