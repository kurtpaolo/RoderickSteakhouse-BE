<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryTransaction extends Model
{
    protected $fillable = [
        'inventory_item_id',
        'reservation_id',
        'transaction_type',
        'quantity', 'released_quantity',
        'reference_note',
        'logged_by_staff_id',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'released_quantity' => 'integer',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function loggedByStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'logged_by_staff_id');
    }
}
