<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Support\DatabaseExceptionMapper;
use App\Support\MenuInventoryCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminInventoryController extends Controller
{
    // Read stock items directly from the PostgreSQL vw_inventory_status view plus recent stock logs.
    public function index(): JsonResponse
    {
        $items = DB::table('vw_inventory_status')
            ->get()
            ->map(fn ($item) => [
                'id'            => (int) $item->id,
                'menu_item_id'  => (int) $item->menu_item_id,
                'item_name'     => $item->item_name,
                'category'      => $item->category,
                'unit'          => $item->unit,
                'current_stock' => (int) $item->current_stock,
                'is_low_stock'  => (bool) $item->is_low_stock,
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
                'logged_by'        => $tx->loggedByStaff
                    ? trim($tx->loggedByStaff->first_name . ' ' . $tx->loggedByStaff->last_name)
                    : null,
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

    // Record stock_in, stock_out, or adjustment via CALL public.sp_adjust_inventory().
    public function storeTransaction(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->roleName() !== 'admin' && !in_array($request->input('transaction_type'), ['stock_in', 'stock_out'], true)) {
            abort(403, 'Only admins may correct inventory counts.');
        }
        $staff = $user->ensureStaffProfile();

        $validated = $request->validate([
            'inventory_item_id' => ['required', 'integer', 'exists:inventory_items,id'],
            'reservation_id'    => ['prohibited'],
            'transaction_type'  => ['required', 'in:stock_in,stock_out,adjustment'],
            'quantity'          => ['required', 'integer', 'min:0', 'max:2147483647'],
            'reference_note'    => ['nullable', 'string', 'max:255'],
            'expected_quantity' => ['required_if:transaction_type,adjustment', 'integer', 'min:0'],
        ]);

        try {
            $result = DB::transaction(function () use ($validated, $staff, $user) {
                return DB::selectOne(
                    'CALL public.sp_adjust_inventory(?, ?, ?, ?, ?, ?, ?, NULL, NULL, NULL, NULL)',
                    [
                        (int) $validated['inventory_item_id'],
                        (int) $staff->id,
                        (int) $user->id,
                        $validated['transaction_type'],
                        (int) $validated['quantity'],
                        isset($validated['expected_quantity']) ? (int) $validated['expected_quantity'] : null,
                        $validated['reference_note'] ?? null,
                    ]
                );
            }, 3);
        } catch (QueryException $e) {
            if (DatabaseExceptionMapper::sqlState($e) === 'RSH02') {
                $latest = InventoryItem::find($validated['inventory_item_id']);
                if ($latest) {
                    MenuInventoryCache::syncInventoryItems([$latest]);
                }

                return response()->json([
                    'success' => false,
                    'code'    => 'INSUFFICIENT_STOCK',
                    'message' => DatabaseExceptionMapper::cleanMessage($e),
                    'data'    => $latest ? [
                        'item_id'           => (int) $latest->id,
                        'menu_item_id'      => $latest->menu_item_id ? (int) $latest->menu_item_id : null,
                        'unit'              => 'quantity',
                        'current_stock'     => (float) $latest->current_stock,
                        'remaining_stock'   => (float) $latest->current_stock,
                        'is_low_stock'      => $latest->isLowStock(),
                        'low_stock_warning' => $latest->isLowStock(),
                    ] : null,
                ], 409);
            }

            if ($mapped = DatabaseExceptionMapper::toResponse($e)) {
                return $mapped;
            }
            throw $e;
        }

        $newStock = (int) ($result->out_new_stock ?? 0);
        $isLowStock = $newStock <= InventoryItem::LOW_STOCK_THRESHOLD;
        MenuInventoryCache::syncInventoryItems([]);

        return response()->json([
            'success' => true,
            'message' => 'Inventory transaction logged.',
            'version' => MenuInventoryCache::getAdminSyncVersion(),
            'data'    => [
                'transaction_id'    => $result->out_transaction_id ? (int) $result->out_transaction_id : null,
                'item_id'           => (int) $validated['inventory_item_id'],
                'transaction_type'  => $result->out_recorded_type ?? null,
                'quantity'          => (int) ($result->out_recorded_qty ?? 0),
                'current_stock'     => (float) $newStock,
                'remaining_stock'   => $newStock,
                'is_low_stock'      => $isLowStock,
                'low_stock_warning' => $isLowStock,
            ],
        ], 201);
    }
}
