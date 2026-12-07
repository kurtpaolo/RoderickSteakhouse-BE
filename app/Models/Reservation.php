<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    protected static function booted(): void
    {
        static::saving(function (self $reservation) {
            if ($reservation->status === 'confirmed') $reservation->was_confirmed = true;
        });
        static::saved(function (self $reservation) {
            if (!$reservation->wasRecentlyCreated && !$reservation->wasChanged('status')) return;
            $code=$reservation->reservation_code; $status=$reservation->status; $id=$reservation->id;
            \Illuminate\Support\Facades\DB::afterCommit(function () use ($id,$code,$status) {
                try {
                    $guest=self::find($id)?->customer?->user;
                    $guest?->notify(new \App\Notifications\ReservationNotice($code,$status));
                } catch (\Throwable $error) {
                    report($error); // Delivery failures must not undo a committed booking.
                }
            });
        });
    }

    protected $fillable = [
        'reservation_code',
        'customer_id',
        'dining_area_id',
        'dining_table_id',
        'reservation_date',
        'time_slot',
        'guest_count', 'duration_minutes', 'was_confirmed',
        'table_deposit_amount',
        'meal_deposit_amount',
        'total_amount',
        'special_requests',
        'status', 'decision_note', 'hold_expires_at', 'cancellation_reason', 'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'table_deposit_amount' => 'float',
            'meal_deposit_amount' => 'float',
            'total_amount' => 'float',
            'duration_minutes' => 'integer', 'was_confirmed' => 'boolean',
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

    public function requests(): HasMany
    {
        return $this->hasMany(ReservationRequest::class);
    }
}
