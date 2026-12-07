<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\ReservationController;
use App\Models\DiningTable;
use App\Models\Reservation;
use App\Support\MenuInventoryCache;
use App\Support\ReservationDeadline;
use App\Support\ReservationFormatter;
use App\Support\SeatingAvailability;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdminTableController extends Controller
{
    public function update(Request $request, int $id)
    {
        $data = $request->validate(['status'=>['required','in:available,maintenance'],
            'expected_status'=>['required','in:available,maintenance']]);
        $table = DB::transaction(function () use ($id, $data) {
            $table = DiningTable::lockForUpdate()->findOrFail($id);
            $current = $table->status === 'maintenance' ? 'maintenance' : 'available';
            abort_unless($current === $data['expected_status'], 409, 'The table status changed. Refresh before trying again.');
            if ($data['status'] === 'maintenance') {
                $bookings = Reservation::where('dining_table_id', $id)
                    ->whereIn('status', ['pending_verification','confirmed'])
                    ->whereDate('reservation_date', '>=', now('Asia/Manila')->toDateString())->get();
                $affected = $bookings->filter(function ($booking) {
                    if ($booking->status !== 'confirmed') {
                        $deadline = ReservationDeadline::start($booking);
                        if (!$deadline->isFuture()) return false;
                    }
                    return ReservationDeadline::start($booking)->addMinutes((int)$booking->duration_minutes)->isFuture();
                })->count();
                abort_if($affected > 0, 409, "This table has {$affected} active or future booking(s). Reassign or resolve them before taking it out of service.");
            }
            $table->update(['status'=>$data['status']]);
            return $table;
        }, 3);
        $this->invalidate();
        return response()->json(['success'=>true,'data'=>['id'=>$table->id,'status'=>$table->status]]);
    }

    public function reassign(Request $request, int $id)
    {
        $data = $request->validate(['dining_table_id'=>['required','integer','exists:dining_tables,id']]);
        $reservation = DB::transaction(function () use ($id, $data) {
            $reservation = Reservation::lockForUpdate()->findOrFail($id);
            abort_unless($reservation->status === 'confirmed' && ReservationDeadline::start($reservation)->isFuture(),
                422, 'Only an upcoming confirmed booking can be reassigned.');
            $free = SeatingAvailability::tables((int)$reservation->dining_area_id, $reservation->reservation_date,
                $reservation->time_slot, (int)$reservation->guest_count, $reservation->id, true, (int)$reservation->duration_minutes);
            abort_unless($free->contains('id', (int)$data['dining_table_id']), 409,
                'Choose an in-service table in the same dining area with sufficient capacity and no overlapping booking.');
            $reservation->update(['dining_table_id'=>$data['dining_table_id']]);
            return $reservation;
        }, 3);
        $this->invalidate();
        return response()->json(['success'=>true,'data'=>ReservationFormatter::format($reservation)]);
    }

    private function invalidate(): void
    {
        Cache::forget(ReservationController::AREAS_CACHE_KEY);
        Cache::forget(ReservationController::TABLES_CACHE_KEY);
        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
        MenuInventoryCache::bumpAdminSyncVersion();
    }
}
