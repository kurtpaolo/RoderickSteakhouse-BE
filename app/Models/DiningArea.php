<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiningArea extends Model
{
    protected $fillable = [
        'name',
    ];

    public function tables(): HasMany
    {
        return $this->hasMany(DiningTable::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }
}
