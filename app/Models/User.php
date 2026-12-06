<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $attributes = ['is_active' => true];

    protected $fillable = [
        'role_id',
        'email',
        'password',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    // Link user to their access role (customer, staff, admin)
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    // Link user to their customer profile if they are a patron
    public function customer(): HasOne
    {
        return $this->hasOne(Customer::class);
    }

    // Link user to their staff profile if they work at the restaurant
    public function staff(): HasOne
    {
        return $this->hasOne(Staff::class);
    }

    // Return the role name string cleanly
    public function roleName(): string
    {
        return $this->role?->name ?? 'customer';
    }

    // Ensure any staff/admin user promoted in Supabase has a matching staff row for audit foreign keys
    public function ensureStaffProfile(): Staff
    {
        $this->loadMissing(['staff', 'customer']);

        if ($this->staff) {
            return $this->staff;
        }

        $firstName = $this->customer?->first_name ?: ucfirst(explode('@', $this->email)[0] ?: 'Admin');
        $lastName = $this->customer?->last_name ?: 'Staff';

        $staff = Staff::firstOrCreate(
            ['user_id' => $this->id],
            [
                'first_name' => $firstName,
                'last_name'  => $lastName,
            ]
        );

        $this->setRelation('staff', $staff);

        return $staff;
    }
}
