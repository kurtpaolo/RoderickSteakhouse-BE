<?php

namespace App\Support;

final class BookingDates
{
    public const MAX_DAYS_AHEAD = 90;

    public static function rules(string $required = 'required'): array
    {
        $today = now('Asia/Manila');
        return [$required, 'nullable', 'date_format:Y-m-d', 'after:'.$today->toDateString(),
            'before_or_equal:'.$today->copy()->addDays(self::MAX_DAYS_AHEAD)->toDateString()];
    }

    public static function allowed(string $date): bool
    {
        $today = now('Asia/Manila');
        return $date > $today->toDateString() && $date <= $today->copy()->addDays(self::MAX_DAYS_AHEAD)->toDateString();
    }
}
