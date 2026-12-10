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

    // Read active public dishes and live stock directly from the PostgreSQL vw_public_menu view.
    public function index(): JsonResponse
    {
        $data = Cache::remember(self::CACHE_KEY, 1800, function () {
            $rows = DB::table('vw_public_menu')->get();

            $categories = $rows->unique('category_id')
                ->map(fn ($r) => [
                    'id'   => (int) $r->category_id,
                    'name' => $r->category_name,
                ])
                ->values();

            $items = $rows->map(function ($r) {
                $model = new MenuItem(['image_path' => $r->image_path]);
                $stockRemaining = $r->stock_remaining !== null ? (int) $r->stock_remaining : null;

                return [
                    'id'              => (int) $r->id,
                    'category_id'     => (int) $r->category_id,
                    'name'            => $r->name,
                    'description'     => $r->description,
                    'price'           => (float) $r->price,
                    'image_url'       => $model->imageUrl(),
                    'is_available'    => (bool) $r->is_available,
                    'stock_remaining' => $stockRemaining,
                    'in_stock'        => (bool) $r->in_stock,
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
