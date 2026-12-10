<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\MenuItem;
use App\Support\DatabaseExceptionMapper;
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
            'description'       => ['required', 'string', 'max:5000'],
            'price'             => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'is_available'      => ['sometimes', 'boolean'],
            'image'             => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp,avif', 'max:4096'],
            'unit'              => ['prohibited'],
            'current_stock'     => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'minimum_threshold' => ['prohibited'],
        ]);

        $imagePath = null;
        if ($request->hasFile('image')) {
            $imagePath = Storage::disk('r2_public')->putFile('menu', $request->file('image'));
        }

        $category = Category::findOrFail($validated['category_id']);

        $user = $request->user();
        $staff = $user->ensureStaffProfile();

        try {
            [$item, $inv] = DB::transaction(function () use ($validated, $imagePath, $category, $user, $staff) {
                DatabaseExceptionMapper::setActorContext((int) $user->id, (int) $staff->id);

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
                    'current_stock'     => $validated['current_stock'] ?? 0,
                ]);

                if ($inv->current_stock > 0) {
                    InventoryTransaction::create(['inventory_item_id' => $inv->id, 'transaction_type' => 'stock_in', 'quantity' => $inv->current_stock, 'reference_note' => 'Opening quantity', 'logged_by_staff_id' => $staff->id]);
                }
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
            'description'       => ['sometimes', 'string', 'max:5000'],
            'price'             => ['sometimes', 'numeric', 'min:0', 'max:999999.99'],
            'is_available'      => ['sometimes', 'boolean'],
            'image'             => ['nullable', 'file', 'mimes:jpeg,jpg,png,webp,avif', 'max:4096'],
            'unit'              => ['prohibited'],
            'current_stock'     => ['prohibited'],
            'minimum_threshold' => ['prohibited'],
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
            if ($menuFields['is_available']) $menuFields['archived_at'] = null;
        }

        try {
            $user = $request->user();
            $staff = $user->ensureStaffProfile();
            DB::transaction(function () use ($item, $menuFields, $validated, $user, $staff) {
                DatabaseExceptionMapper::setActorContext((int) $user->id, (int) $staff->id);
                $item->update($menuFields);
                $item->load(['category:id,name']);
                $catName = $item->category?->name ?? 'Menu';

                $inv = InventoryItem::where('menu_item_id', $item->id)->lockForUpdate()->first();
                if ($inv) {
                    $inv->update(['item_name' => $item->name, 'category' => $catName]);
                } else {
                    $inv = InventoryItem::create([
                        'menu_item_id'      => $item->id,
                        'item_name'         => $item->name,
                        'category'          => $catName,
                        'current_stock'     => $validated['current_stock'] ?? 0,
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
        $user = request()->user();
        $staff = $user->ensureStaffProfile();
        $item = DB::transaction(function () use ($id, $user, $staff) {
            DatabaseExceptionMapper::setActorContext((int) $user->id, (int) $staff->id);
            $item = MenuItem::lockForUpdate()->findOrFail($id);
            abort_if($item->archived_at && $user->roleName() !== 'admin', 403, 'Only admins can restore archived menu items.');
            $item->update(['is_available' => !$item->is_available, 'archived_at' => null]);
            return $item;
        });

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
        $user = request()->user();
        $staff = $user->ensureStaffProfile();
        $item = DB::transaction(function () use ($id, $user, $staff) {
            DatabaseExceptionMapper::setActorContext((int) $user->id, (int) $staff->id);
            $item = MenuItem::lockForUpdate()->findOrFail($id);
            $item->update(['is_available' => false, 'archived_at' => now()]);
            return $item;
        });
        $this->syncCachesAfterMenuChange($this->formatItem($item->load(['category', 'inventoryItem'])));
        return response()->json(['success' => true, 'message' => 'Dish archived; history retained.']);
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
            'is_archived' => $item->archived_at !== null,
            'stock_remaining'   => $stockRemaining,
            'in_stock'          => $stockRemaining !== null && $stockRemaining > 0,
            'inventory_unit'    => 'quantity',
            'is_low_stock'      => $inv ? $inv->isLowStock() : false,
        ];
    }

    // Clear cached public menu and admin overview after any menu change
    private function syncCachesAfterMenuChange(?array $item, ?int $deletedId = null): void
    {
        Cache::forget(MenuController::CACHE_KEY);
        AdminReservationController::forgetOverviewCache();
    }

    private function isR2Key(?string $path): bool
    {
        return $path && !str_starts_with($path, 'http://') && !str_starts_with($path, 'https://') && !str_starts_with($path, '/');
    }
}
