<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ReservationRequest extends Model
{
    protected $fillable = [
        'reservation_id',
        'customer_id',
        'request_type',
        'status',
        'reason',
        'proof_image_path',
        'payment_reference_no',
        'requested_date',
        'requested_time_slot',
        'refund_channel',
        'refund_account_name',
        'refund_account_number',
        'resolved_by_staff_id',
        'resolved_at',
        'admin_response',
    ];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function resolvedByStaff(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'resolved_by_staff_id');
    }

    // Generate a 30-minute signed link for private Cloudflare R2 appeal screenshots
    public function proofUrl(): ?string
    {
        if (!$this->proof_image_path) {
            return null;
        }

        if (
            str_starts_with($this->proof_image_path, 'http://') ||
            str_starts_with($this->proof_image_path, 'https://') ||
            str_starts_with($this->proof_image_path, '/')
        ) {
            return $this->proof_image_path;
        }

        return Storage::disk('r2_private')->temporaryUrl(
            $this->proof_image_path,
            now()->addMinutes(30)
        );
    }
}
