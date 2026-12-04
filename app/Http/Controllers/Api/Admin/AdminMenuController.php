<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Support\MenuInventoryCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminMenuController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = Category::orderBy('id')->get(['id', 'name']);

        $items = MenuItem::with(['category:id,name', 'inventoryItem'])
            ->orderBy('category_id')
            ->orderBy('id')
            ->get()
            ->map(fn (MenuItem $item) => $this->formatItem($item));

        return response()->json([
            'success' => true,
            'data'    => [
                'categories' => $categories,
                'items'      => $items,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id'       => ['required', 'integer', 'exists:categories,id'],
            'name'              => ['required', 'string', 'max:120'],
            'description'       => ['required', 'string'],
            'price'             => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'is_available'      => ['sometimes', 'boolean'],
            'image'             => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp,avif', 'max:4096'],
            'unit'              => ['nullable', 'in:kg,cuts,bottles,grams,liters,pieces'],
            'current_stock'     => ['nullable', 'numeric', 'min:0'],
            'minimum_threshold' => ['nullable', 'numeric', 'min:0'],
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = Storage::disk('r2_public')->putFile('menu', $request->file('image'));
        }

        $category = Category::findOrFail($validated['category_id']);
        $catLower = strtolower($category->name);
        $defaultUnit = str_contains($catLower, 'wine') ? 'bottles' : (str_contains($catLower, 'steak') ? 'cuts' : 'pieces');

        try {
            [$item, $inv] = DB::transaction(function () use ($validated, $imagePath, $category, $defaultUnit) {
                $item = MenuItem::create([
                    'category_id'  => $validated['category_id'],
                    'name'         => $validated['name'],
                    'description'  => $validated['description'],
                    'price'        => $validated['price'],
                    'image_path'   => $imagePath,
                    'is_available' => (bool) ($validated['is_available'] ?? true),
                ]);

                $inv = InventoryItem::create([
                    'menu_item_id'      => $item->id,
                    'item_name'         => $item->name,
                    'category'          => $category->name,
                    'unit'              => $validated['unit'] ?? $defaultUnit,
                    'current_stock'     => $validated['current_stock'] ?? 12,
                    'minimum_threshold' => $validated['minimum_threshold'] ?? 4,
                ]);

                return [$item, $inv];
            });
        } catch (\Throwable $e) {
            if ($imagePath) {
                Storage::disk('r2_public')->delete($imagePath);
            }
            throw $e;
        }

        $item->setRelation('category', $category);
        $item->setRelation('inventoryItem', $inv);
        $formatted = $this->formatItem($item);
        $this->syncCachesAfterMenuChange($formatted);
        MenuInventoryCache::syncInventoryItems([$inv]);

        return response()->json([
            'success' => true,
            'message' => 'Menu item created and linked to inventory.',
            'data'    => $formatted,
        ], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $item = MenuItem::findOrFail($id);

        $validated = $request->validate([
            'category_id'       => ['sometimes', 'integer', 'exists:categories,id'],
            'name'              => ['sometimes', 'string', 'max:120'],
            'description'       => ['sometimes', 'string'],
            'price'             => ['sometimes', 'numeric', 'min:0', 'max:999999.99'],
            'is_available'      => ['sometimes', 'boolean'],
            'image'             => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp,avif', 'max:4096'],
            'unit'              => ['nullable', 'in:kg,cuts,bottles,grams,liters,pieces'],
            'current_stock'     => ['nullable', 'numeric', 'min:0'],
            'minimum_threshold' => ['nullable', 'numeric', 'min:0'],
        ]);

        $oldImagePath = $item->image_path;
        $newImagePath = null;

        if ($request->hasFile('image')) {
            $newImagePath = Storage::disk('r2_public')->putFile('menu', $request->file('image'));
            $validated['image_path'] = $newImagePath;
        }

        $menuFields = collect($validated)
            ->only(['category_id', 'name', 'description', 'price', 'image_path'])
            ->all();
        if (array_key_exists('is_available', $validated)) {
            $menuFields['is_available'] = (bool) $validated['is_available'];
        }

        try {
            $staff = $request->user()->ensureStaffProfile();
            DB::transaction(function () use ($item, $menuFields, $validated, $staff) {
                $item->update($menuFields);
                $item->load(['category:id,name']);
                $catName = $item->category?->name ?? 'Menu';

                $inv = InventoryItem::where('menu_item_id', $item->id)->lockForUpdate()->first();
                if ($inv) {
                    $prevStock = (float) $inv->current_stock;
                    $invUpdates = [
                        'item_name' => $item->name,
                        'category'  => $catName,
                    ];
                    if (!empty($validated['unit'])) {
                        $invUpdates['unit'] = $validated['unit'];
                    }
                    if (array_key_exists('minimum_threshold', $validated) && $validated['minimum_threshold'] !== null) {
                        $invUpdates['minimum_threshold'] = (float) $validated['minimum_threshold'];
                    }
                    if (array_key_exists('current_stock', $validated) && $validated['current_stock'] !== null) {
                        $invUpdates['current_stock'] = (float) $validated['current_stock'];
                    }

                    $inv->update($invUpdates);

                    if (
                        array_key_exists('current_stock', $validated) &&
                        $validated['current_stock'] !== null &&
                        abs((float) $validated['current_stock'] - $prevStock) > 0.0001
                    ) {
                        InventoryTransaction::create([
                            'inventory_item_id'  => $inv->id,
                            'transaction_type'   => 'adjustment',
                            'quantity'           => (float) $validated['current_stock'],
                            'reference_note'     => 'Updated via Admin Menu edit',
                            'logged_by_staff_id' => $staff->id,
                        ]);
                    }
                } else {
                    $catLower = strtolower($catName);
                    $defaultUnit = str_contains($catLower, 'wine') ? 'bottles' : (str_contains($catLower, 'steak') ? 'cuts' : 'pieces');
                    $inv = InventoryItem::create([
                        'menu_item_id'      => $item->id,
                        'item_name'         => $item->name,
                        'category'          => $catName,
                        'unit'              => $validated['unit'] ?? $defaultUnit,
                        'current_stock'     => $validated['current_stock'] ?? 12,
                        'minimum_threshold' => $validated['minimum_threshold'] ?? 4,
                    ]);
                }

                $item->setRelation('inventoryItem', $inv);
            });
        } catch (\Throwable $e) {
            if ($newImagePath) {
                Storage::disk('r2_public')->delete($newImagePath);
            }
            throw $e;
        }

        if ($newImagePath && $this->isR2Key($oldImagePath)) {
            Storage::disk('r2_public')->delete($oldImagePath);
        }

        $formatted = $this->formatItem($item);
        $this->syncCachesAfterMenuChange($formatted);
        if ($item->inventoryItem) {
            MenuInventoryCache::syncInventoryItems([$item->inventoryItem]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Menu item updated.',
            'data'    => $formatted,
        ]);
    }

    public function toggleAvailability(int $id): JsonResponse
    {
        $item = MenuItem::findOrFail($id);
        $item->update(['is_available' => !$item->is_available]);

        $formatted = $this->formatItem($item->load(['category:id,name', 'inventoryItem']));
        $this->syncCachesAfterMenuChange($formatted);

        return response()->json([
            'success' => true,
            'message' => $item->is_available ? 'Dish marked available.' : 'Dish marked sold out.',
            'data'    => $formatted,
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $item = MenuItem::findOrFail($id);

        if ($item->reservationItems()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This dish has past pre-orders and cannot be deleted. Mark it sold out instead.',
            ], 409);
        }

        $imagePath = $item->image_path;
        $item->delete();

        if ($this->isR2Key($imagePath)) {
            Storage::disk('r2_public')->delete($imagePath);
        }

        $this->syncCachesAfterMenuChange(null, $id);

        return response()->json([
            'success' => true,
            'message' => 'Menu item deleted.',
        ]);
    }

    private function formatItem(MenuItem $item): array
    {
        $inv = $item->inventoryItem;
        $stockRemaining = $inv ? max(0, (int) floor((float) $inv->current_stock)) : null;

        return [
            'id'                => (int) $item->id,
            'category_id'       => (int) $item->category_id,
            'category'          => $item->category?->name,
            'name'              => $item->name,
            'description'       => $item->description,
            'price'             => (float) $item->price,
            'image_path'        => $item->image_path,
            'image_url'         => $item->imageUrl(),
            'is_available'      => (bool) $item->is_available,
            'stock_remaining'   => $stockRemaining,
            'in_stock'          => $stockRemaining === null ? true : $stockRemaining > 0,
            'inventory_unit'    => $inv?->unit,
            'minimum_threshold' => $inv ? (float) $inv->minimum_threshold : null,
            'is_low_stock'      => $inv ? $inv->isLowStock() : false,
        ];
    }

    // Update cached public menu & admin overview in-place to avoid cold DB rebuilds
    private function syncCachesAfterMenuChange(?array $item, ?int $deletedId = null): void
    {
        $targetId = $deletedId ?? ($item['id'] ?? null);
        if (!$targetId) {
            return;
        }

        $publicCache = Cache::get(MenuController::CACHE_KEY);
        if (is_array($publicCache) && isset($publicCache['items'])) {
            $items = collect($publicCache['items'])
                ->reject(fn ($i) => (int) ($i['id'] ?? 0) === $targetId);

            if ($item && !empty($item['is_available'])) {
                $items->push([
                    'id'              => $item['id'],
                    'category_id'     => $item['category_id'],
                    'name'            => $item['name'],
                    'description'     => $item['description'],
                    'price'           => $item['price'],
                    'image_url'       => $item['image_url'],
                    'is_available'    => true,
                    'stock_remaining' => $item['stock_remaining'] ?? null,
                    'in_stock'        => $item['in_stock'] ?? true,
                ]);
            }

            $sortedItems = $items->sortBy([['category_id', 'asc'], ['id', 'asc']])->values();
            $categories = collect($publicCache['categories'] ?? []);
            if ($item && !empty($item['is_available']) && !$categories->contains(fn ($c) => (int) ($c['id'] ?? 0) === $item['category_id'])) {
                $categories->push([
                    'id'   => $item['category_id'],
                    'name' => $item['category'] ?? 'Category',
                ]);
            }

            Cache::put(MenuController::CACHE_KEY, [
                'categories' => $categories->sortBy('id')->values()->all(),
                'items'      => $sortedItems->all(),
            ], 1800);
        }

        $overviewCache = Cache::get(AdminReservationController::OVERVIEW_CACHE_KEY);
        if (is_array($overviewCache) && isset($overviewCache['menu_items'])) {
            $menuItems = collect($overviewCache['menu_items'])
                ->reject(fn ($i) => (int) ($i['id'] ?? 0) === $targetId);

            if ($item) {
                $menuItems->push($item);
            }

            $overviewCache['menu_items'] = $menuItems
                ->sortBy([['category_id', 'asc'], ['id', 'asc']])
                ->values()
                ->all();

            if ($deletedId !== null && isset($overviewCache['inventory'])) {
                $overviewCache['inventory'] = collect($overviewCache['inventory'])
                    ->reject(fn ($inv) => (int) ($inv['menu_item_id'] ?? 0) === $deletedId)
                    ->values()
                    ->all();
            }

            MenuInventoryCache::recomputeOverviewStats($overviewCache);
            Cache::put(AdminReservationController::OVERVIEW_CACHE_KEY, $overviewCache, 300);
        }
    }

    private function isR2Key(?string $path): bool
    {
        return $path && !str_starts_with($path, 'http://') && !str_starts_with($path, 'https://') && !str_starts_with($path, '/');
    }
}
