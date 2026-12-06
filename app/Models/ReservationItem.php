<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReservationItem extends Model
{
    protected $fillable = [
        'reservation_id',
        'menu_item_id', 'item_name',
        'quantity',
        'unit_price',
        'subtotal',
        'cooking_preference',
        'special_instructions',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'float',
            'subtotal' => 'float',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function menuItem(): BelongsTo
    {
        return $this->belongsTo(MenuItem::class);
    }
}
