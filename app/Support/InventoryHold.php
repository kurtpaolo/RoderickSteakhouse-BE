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
        $holds = InventoryTransaction::where('reservation_id', $reservation->id)
            ->where('transaction_type', 'reservation_hold')->whereColumn('released_quantity', '<', 'quantity')
            ->orderBy('inventory_item_id')->orderBy('id')->get()->groupBy('inventory_item_id');
        $items = InventoryItem::whereIn('id', $holds->keys())->orderBy('id')->lockForUpdate()->get();
        $changed = [];
        foreach ($items as $item) {
            $quantity = $holds[$item->id]->sum(fn ($hold) => (int)$hold->quantity - (int)$hold->released_quantity);
            if ($quantity === 0) continue;
            $item->increment('current_stock', $quantity);
            foreach ($holds[$item->id] as $hold) $hold->update(['released_quantity'=>(int)$hold->quantity]);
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
