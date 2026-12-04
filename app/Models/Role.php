<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    protected $fillable = [
        'name',
    ];

    // Get all user accounts assigned to this role
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
