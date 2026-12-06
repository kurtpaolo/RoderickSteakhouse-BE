<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

class MenuItem extends Model
{
    protected $fillable = [
        'category_id',
        'name',
        'description',
        'price',
        'image_path',
        'is_available', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'float',
            'is_available' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function reservationItems(): HasMany
    {
        return $this->hasMany(ReservationItem::class);
    }

    public function inventoryItem(): HasOne
    {
        return $this->hasOne(InventoryItem::class);
    }

    // Build a full public URL whether the image lives on Cloudflare R2 or a static path.
    // Uses a signed S3-endpoint URL for R2 keys because *.r2.dev can time out on local ISPs.
    public function imageUrl(): ?string
    {
        if (!$this->image_path) {
            return null;
        }

        $catalogBase = rtrim((string) config('filesystems.disks.r2_public.url'), '/');
        if ($catalogBase !== '' && str_starts_with($this->image_path, $catalogBase.'/')) {
            return Storage::disk('r2_public')->temporaryUrl(
                substr($this->image_path, strlen($catalogBase) + 1), now()->addHours(12)
            );
        }

        if (str_starts_with($this->image_path, 'http://') || str_starts_with($this->image_path, 'https://') || str_starts_with($this->image_path, '/')) {
            return $this->image_path;
        }

        return Storage::disk('r2_public')->temporaryUrl(
            $this->image_path,
            now()->addHours(12)
        );
    }
}
