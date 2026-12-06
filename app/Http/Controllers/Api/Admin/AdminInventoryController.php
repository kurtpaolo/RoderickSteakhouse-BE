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
                'unit'              => 'quantity',
                'current_stock'     => $item->current_stock,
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

    // Direct quantity edits are recorded as the equivalent positive stock-in/out movement.
    public function storeTransaction(Request $request): JsonResponse
    {
        if ($request->user()->roleName() !== 'admin' && !in_array($request->input('transaction_type'), ['stock_in', 'stock_out'], true)) {
            abort(403, 'Only admins may correct inventory counts.');
        }
        $staff = $request->user()->ensureStaffProfile();

        $validated = $request->validate([
            'inventory_item_id' => ['required', 'integer', 'exists:inventory_items,id'],
            'reservation_id'    => ['prohibited'],
            'transaction_type'  => ['required', 'in:stock_in,stock_out,adjustment'],
            'quantity'          => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reference_note'    => ['nullable', 'string', 'max:255'],
            'expected_quantity' => ['required_if:transaction_type,adjustment', 'integer', 'min:0'],
        ]);

        if ($validated['transaction_type'] !== 'adjustment' && (float) $validated['quantity'] <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Quantity must be greater than zero for this transaction type.',
            ], 422);
        }

        $result = DB::transaction(function () use ($validated, $staff) {
            $item = InventoryItem::lockForUpdate()->findOrFail($validated['inventory_item_id']);
            if ($validated['transaction_type'] === 'adjustment' && (int)$item->current_stock !== (int)$validated['expected_quantity']) { abort(409, 'Quantity changed. Refresh and recount before saving.'); }
            $qty = (int) $validated['quantity'];
            $type = $validated['transaction_type'];
            $previousStock = (int)$item->current_stock;

            $newStock = match ($type) {
                'stock_in'   => $item->current_stock + $qty,
                'adjustment' => $qty,
                default      => $item->current_stock - $qty,
            };

            if ($newStock < 0) {
                return [
                    'conflict' => true,
                    'item'     => $item,
                ];
            }

            $item->update(['current_stock' => $newStock]);

            $difference = (int)$newStock - $previousStock;

            $transaction = $difference === 0 ? null : InventoryTransaction::create([
                'inventory_item_id'  => $item->id,
                'reservation_id'     => $validated['reservation_id'] ?? null,
                'transaction_type'   => $difference > 0 ? 'stock_in' : 'stock_out',
                'quantity'           => abs($difference),
                'reference_note'     => null,
                'logged_by_staff_id' => $staff->id,
            ]);

            return [
                'conflict'    => false,
                'item'        => $item,
                'transaction' => $transaction,
            ];
        });

        if (!empty($result['conflict'])) {
            /** @var InventoryItem $latest */
            $latest = $result['item'];
            MenuInventoryCache::syncInventoryItems([$latest]);

            return response()->json([
                'success' => false,
                'code'    => 'INSUFFICIENT_STOCK',
                'message' => "Insufficient stock for {$latest->item_name}. Current stock is {$latest->current_stock}.",
                'data'    => [
                    'item_id'           => (int) $latest->id,
                    'menu_item_id'      => $latest->menu_item_id ? (int) $latest->menu_item_id : null,
                    'unit'              => 'quantity',
                    'current_stock'     => (float) $latest->current_stock,
                    'remaining_stock'   => (float) $latest->current_stock,
                    'is_low_stock'      => $latest->isLowStock(),
                    'low_stock_warning' => $latest->isLowStock(),
                ],
            ], 409);
        }

        /** @var InventoryItem $item */
        $item = $result['item'];
        /** @var InventoryTransaction $transaction */
        $transaction = $result['transaction'];

        MenuInventoryCache::syncInventoryItems([$item]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory transaction logged.',
            'version' => MenuInventoryCache::getAdminSyncVersion(),
            'data'    => [
                'transaction_id'    => $transaction?->id,
                'item_id'           => $item->id,
                'transaction_type'  => $transaction?->transaction_type,
                'quantity'          => $transaction?->quantity ?? 0,
                'current_stock'     => (float) $item->current_stock,
                'remaining_stock'   => $item->current_stock,
                'is_low_stock'      => $item->isLowStock(),
                'low_stock_warning' => $item->isLowStock(),
            ],
        ], 201);
    }
}
