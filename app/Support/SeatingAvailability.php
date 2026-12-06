<?php

namespace App\Support;

use App\Models\DiningTable;
use App\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

final class SeatingAvailability
{
    public static function duration(int $guests): int
    {
        return $guests > 6 ? (int)config('reservations.large_party_minutes', 150) : (int)config('reservations.seating_minutes', 120);
    }

    public static function open(string $date, string $slot): bool
    {
        $day = Carbon::parse($date);
        if (in_array($date, config('reservations.closed_dates', []), true)) return false;
        // Lunch is Wednesday through Sunday; dinner is daily.
        if (in_array($slot, ['11:30:00','13:00:00'], true) && in_array($day->dayOfWeek, [1,2], true)) return false;
        return Carbon::parse($date.' '.$slot)->gt(now());
    }

    public static function tables(int $areaId, string $date, string $slot, int $guests, ?int $ignore = null, bool $lock = false): Collection
    {
        if (!self::open($date, $slot)) return collect();
        $query = DiningTable::where('dining_area_id',$areaId)->where('status','!=','maintenance')->orderBy('id');
        if ($lock) $query->lockForUpdate();
        $tables = $query->get();
        $start = Carbon::parse($date.' '.$slot);
        $end = $start->copy()->addMinutes(self::duration($guests));
        $bookings = Reservation::where('dining_area_id',$areaId)->where('reservation_date',$date)
            ->whereNotIn('status',['cancelled','completed'])->where(fn($q)=>$q->whereNotIn('status',['pending_payment','pending_verification'])->orWhereNull('hold_expires_at')->orWhere('hold_expires_at','>',now()))->when($ignore, fn($q)=>$q->where('id','!=',$ignore))->get()
            ->filter(function ($r) use ($start,$end) {
                $otherStart=Carbon::parse($r->reservation_date.' '.$r->time_slot);
                return $otherStart->lt($end) && $otherStart->copy()->addMinutes(self::duration((int)$r->guest_count))->gt($start);
            });
        $taken = $bookings->pluck('dining_table_id')->filter()->all();
        // Accommodate legacy unassigned pending bookings without subtracting unrelated party sizes.
        foreach ($bookings->whereNull('dining_table_id')->sortByDesc('guest_count') as $r) {
            $table=$tables->filter(fn($t)=>!in_array($t->id,$taken,true) && $t->min_capacity<=$r->guest_count && $t->max_capacity>=$r->guest_count)->sortBy('max_capacity')->first();
            if (!$table) return collect();
            $taken[]=$table->id;
        }
        return $tables->filter(fn($t)=>!in_array($t->id,$taken,true) && $t->min_capacity <= $guests && $t->max_capacity >= $guests)->sortBy('max_capacity')->values();
    }
}
