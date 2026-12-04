<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Support\MenuInventoryCache;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminInventoryController extends Controller
{
    // List all Meat Vault & Cellar stock levels plus recent stock audit logs
    public function index(): JsonResponse
    {
        $items = InventoryItem::orderBy('category')
            ->orderBy('item_name')
            ->get()
            ->map(fn (InventoryItem $item) => [
                'id'                => $item->id,
                'menu_item_id'      => $item->menu_item_id,
                'item_name'         => $item->item_name,
                'category'          => $item->category,
                'unit'              => $item->unit,
                'current_stock'     => $item->current_stock,
                'minimum_threshold' => $item->minimum_threshold,
                'is_low_stock'      => $item->isLowStock(),
            ]);

        $recentTransactions = InventoryTransaction::with(['inventoryItem', 'loggedByStaff'])
            ->orderByDesc('created_at')
            ->limit(25)
            ->get()
            ->map(fn (InventoryTransaction $tx) => [
                'id'               => $tx->id,
                'item_name'        => $tx->inventoryItem?->item_name,
                'transaction_type' => $tx->transaction_type,
                'quantity'         => $tx->quantity,
                'reference_note'   => $tx->reference_note,
                'logged_by'        => $tx->loggedByStaff ? trim($tx->loggedByStaff->first_name . ' ' . $tx->loggedByStaff->last_name) : null,
                'created_at'       => $tx->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'items'               => $items,
                'recent_transactions' => $recentTransactions,
            ],
        ]);
    }

    // Add a new primal cut or cellar bottle to track in the Meat Vault
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'menu_item_id'      => ['nullable', 'integer', 'exists:menu_items,id', 'unique:inventory_items,menu_item_id'],
            'item_name'         => ['required', 'string', 'max:100'],
            'category'          => ['required', 'string', 'max:50'],
            'unit'              => ['required', 'in:kg,cuts,bottles,grams,liters,pieces'],
            'current_stock'     => ['required', 'numeric', 'min:0'],
            'minimum_threshold' => ['required', 'numeric', 'min:0'],
        ]);

        $item = InventoryItem::create($validated);

        $newEntry = [
            'id'                => (int) $item->id,
            'menu_item_id'      => $item->menu_item_id ? (int) $item->menu_item_id : null,
            'item_name'         => $item->item_name,
            'category'          => $item->category,
            'unit'              => $item->unit,
            'current_stock'     => (float) $item->current_stock,
            'minimum_threshold' => (float) $item->minimum_threshold,
            'is_low_stock'      => $item->isLowStock(),
        ];

        MenuInventoryCache::syncInventoryItems([$item]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory item created.',
            'data'    => $newEntry,
        ], 201);
    }

    // Log a stock change (restock, reservation hold, kitchen usage, waste, or adjustment)
    public function storeTransaction(Request $request): JsonResponse
    {
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'inventory_item_id' => ['required', 'integer', 'exists:inventory_items,id'],
            'reservation_id'    => ['nullable', 'integer', 'exists:reservations,id'],
            'transaction_type'  => ['required', 'in:stock_in,stock_out,reservation_hold,waste,adjustment'],
            'quantity'          => ['required', 'numeric', 'min:0'],
            'reference_note'    => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['transaction_type'] !== 'adjustment' && (float) $validated['quantity'] <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Quantity must be greater than zero for this transaction type.',
            ], 422);
        }

        $result = DB::transaction(function () use ($validated, $staff) {
            $item = InventoryItem::lockForUpdate()->findOrFail($validated['inventory_item_id']);
            $qty = (float) $validated['quantity'];
            $type = $validated['transaction_type'];

            $newStock = match ($type) {
                'stock_in'   => $item->current_stock + $qty,
                'adjustment' => $qty,
                default      => $item->current_stock - $qty,
            };

            if ($newStock < 0) {
                abort(422, "Insufficient stock for {$item->item_name}. Available: {$item->current_stock} {$item->unit}.");
            }

            $item->update(['current_stock' => $newStock]);

            $transaction = InventoryTransaction::create([
                'inventory_item_id'  => $item->id,
                'reservation_id'     => $validated['reservation_id'] ?? null,
                'transaction_type'   => $type,
                'quantity'           => $qty,
                'reference_note'     => $validated['reference_note'] ?? null,
                'logged_by_staff_id' => $staff->id,
            ]);

            return [$item, $transaction];
        });

        [$item, $transaction] = $result;

        MenuInventoryCache::syncInventoryItems([$item]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory transaction logged.',
            'data'    => [
                'transaction_id'    => $transaction->id,
                'item_id'           => $item->id,
                'transaction_type'  => $transaction->transaction_type,
                'quantity'          => $transaction->quantity,
                'current_stock'     => (float) $item->current_stock,
                'remaining_stock'   => $item->current_stock,
                'is_low_stock'      => $item->isLowStock(),
                'low_stock_warning' => $item->isLowStock(),
            ],
        ], 201);
    }
}
