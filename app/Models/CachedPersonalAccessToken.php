<?php

namespace App\Models;

use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

class CachedPersonalAccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    private const CACHE_TTL_SECONDS = 180;
    private const LAST_USED_THROTTLE_SECONDS = 600;

    public static function cacheKey(int|string $id): string
    {
        return "sanctum_token_v1_{$id}";
    }

    public static function forgetCached(int|string $id): void
    {
        Cache::forget(self::cacheKey($id));
        Cache::forget("sanctum_ping_v1_{$id}");
    }

    // Resolve piped Bearer tokens from local cache while always verifying SHA-256 hash in constant time
    public static function findToken($token)
    {
        if (strpos($token, '|') === false) {
            return static::with([
                'tokenable' => fn ($q) => $q->with(['role', 'customer', 'staff']),
            ])->where('token', hash('sha256', $token))->first();
        }

        [$id, $plainText] = explode('|', $token, 2);

        if (!ctype_digit($id) || $plainText === '') {
            return null;
        }

        $cached = Cache::remember(self::cacheKey($id), self::CACHE_TTL_SECONDS, function () use ($id) {
            return static::with([
                'tokenable' => fn ($q) => $q->with(['role', 'customer', 'staff']),
            ])->find($id);
        });

        if (!$cached || !$cached->tokenable) {
            return null;
        }

        if (!hash_equals($cached->token, hash('sha256', $plainText))) {
            return null;
        }

        return clone $cached;
    }

    // Throttle Sanctum's per-request last_used_at write so warm API reads hit 0 remote DB writes
    public function save(array $options = []): bool
    {
        if ($this->exists && count($this->getDirty()) === 1 && $this->isDirty('last_used_at')) {
            $pingKey = "sanctum_ping_v1_{$this->id}";
            if (Cache::has($pingKey)) {
                return true;
            }
            Cache::put($pingKey, 1, self::LAST_USED_THROTTLE_SECONDS);
        }

        return parent::save($options);
    }

    public function delete(): ?bool
    {
        if ($this->id) {
            self::forgetCached($this->id);
        }

        return parent::delete();
    }
}
