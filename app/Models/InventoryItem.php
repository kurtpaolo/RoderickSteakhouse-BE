<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InventoryItem extends Model
{
    public const LOW_STOCK_THRESHOLD = 5;
    protected $fillable = [
        'menu_item_id',
        'item_name',
        'category',
        'current_stock',
        'minimum_threshold',
    ];

    protected function casts(): array
    {
        return [
            'menu_item_id' => 'integer',
            'current_stock' => 'float',
            'minimum_threshold' => 'float',
        ];
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(InventoryTransaction::class);
    }

    // Flag items that are at or below their minimum stock warning threshold
    public function isLowStock(): bool
    {
        return $this->current_stock <= self::LOW_STOCK_THRESHOLD;
    }
}
