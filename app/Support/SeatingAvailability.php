<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Thin PHP wrapper around the PostgreSQL fn_available_tables() function.
final class SeatingAvailability
{
    public static function duration(int $guests): int
    {
        return $guests > 6
            ? (int) config('reservations.large_party_minutes', 150)
            : (int) config('reservations.seating_minutes', 120);
    }

    public static function open(string $date, string $slot): bool
    {
        $day = Carbon::parse($date);
        if (in_array($date, config('reservations.closed_dates', []), true)) {
            return false;
        }
        // Lunch is Wednesday through Sunday; dinner is daily.
        if (in_array($slot, ['11:30:00', '13:00:00'], true) && in_array($day->dayOfWeek, [1, 2], true)) {
            return false;
        }

        return Carbon::parse($date . ' ' . $slot, 'Asia/Manila')->gt(now('Asia/Manila'));
    }

    public static function tables(
        int $areaId,
        string $date,
        string $slot,
        int $guests,
        ?int $ignore = null,
        bool $lock = false,
        ?int $duration = null
    ): Collection {
        if (in_array($date, config('reservations.closed_dates', []), true)) {
            return collect();
        }

        $rows = DB::select(
            'SELECT id, dining_area_id, table_number, min_capacity, max_capacity, status
             FROM public.fn_available_tables(?, ?, ?, ?, ?, ?, ?)',
            [
                $areaId,
                $date,
                $slot,
                $guests,
                $ignore,
                $duration ?? self::duration($guests),
                $lock,
            ]
        );

        return collect($rows);
    }
}
