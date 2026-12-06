<?php

namespace App\Support;

use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use App\Models\Reservation;

final class InventoryHold
{
    /** Caller must hold the reservation row lock in a transaction. */
    public static function release(Reservation $reservation, ?int $staffId, string $reason): array
    {
        $held = InventoryTransaction::where('reservation_id', $reservation->id)
            ->where('transaction_type', 'reservation_hold')->selectRaw('inventory_item_id, SUM(quantity) AS total')
            ->groupBy('inventory_item_id')->pluck('total', 'inventory_item_id');
        $released = InventoryTransaction::where('reservation_id', $reservation->id)
            ->where('transaction_type', 'stock_in')->where('reference_note', 'like', 'Hold release:%')
            ->selectRaw('inventory_item_id, SUM(quantity) AS total')->groupBy('inventory_item_id')->pluck('total', 'inventory_item_id');
        $items = InventoryItem::whereIn('id', $held->keys())->orderBy('id')->lockForUpdate()->get();
        $changed = [];
        foreach ($items as $item) {
            $quantity = max(0, (int)$held[$item->id] - (int)($released[$item->id] ?? 0));
            if ($quantity === 0) continue;
            $item->increment('current_stock', $quantity);
            InventoryTransaction::create([
                'inventory_item_id' => $item->id, 'reservation_id' => $reservation->id,
                'transaction_type' => 'stock_in', 'quantity' => $quantity,
                'reference_note' => 'Hold release: '.$reason.' ('.$reservation->reservation_code.')',
                'logged_by_staff_id' => $staffId,
            ]);
            $changed[] = $item;
        }
        return $changed;
    }
}
