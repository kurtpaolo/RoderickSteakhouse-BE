<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    protected $fillable = [
        'reservation_code',
        'customer_id',
        'dining_area_id',
        'dining_table_id',
        'reservation_date',
        'time_slot',
        'guest_count',
        'table_deposit_amount',
        'meal_deposit_amount',
        'total_amount',
        'special_requests',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'table_deposit_amount' => 'float',
            'meal_deposit_amount' => 'float',
            'total_amount' => 'float',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function diningArea(): BelongsTo
    {
        return $this->belongsTo(DiningArea::class);
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
