<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Payment extends Model
{
    protected $fillable = [
        'reservation_id',
        'receipt_number',
        'payment_type',
        'payment_method',
        'proof_image_path',
        'payment_reference_no',
        'amount',
        'proof_sha256', 'table_component', 'meal_component',
        'status',
        'verified_by_staff_id',
        'verified_at',
        'admin_notes',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'float',
            'verified_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function verifiedByStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'verified_by_staff_id');
    }

    // Generate a 30-minute signed link for private Cloudflare R2 proof screenshots
    public function proofUrl(): ?string
    {
        if (!$this->proof_image_path) {
            return null;
        }

        if (str_starts_with($this->proof_image_path, 'http://') || str_starts_with($this->proof_image_path, 'https://') || str_starts_with($this->proof_image_path, '/')) {
            return $this->proof_image_path;
        }

        return Storage::disk('r2_private')->temporaryUrl(
            $this->proof_image_path,
            now()->addMinutes(30)
        );
    }
}
