<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Support\InventoryHold;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdminServiceController extends Controller
{
    public function update(Request $request, int $id)
    {
        $data=$request->validate(['action'=>['required','in:seat,complete,no_show'],'reason'=>['required','string','min:3','max:500']]);
        $staff=$request->user()->ensureStaffProfile();
        $reservation=DB::transaction(function () use ($id,$data,$staff) {
            $r=Reservation::lockForUpdate()->findOrFail($id);
            if ($data['action']==='seat') {
                abort_unless($r->status==='confirmed',422,'Only confirmed bookings can be seated.');
                abort_if($r->reservation_date!==now()->toDateString(),422,'Seat guests on their booked service date.');
                abort_if(\App\Support\PaymentLedger::credit($r->id) < (float)$r->total_amount,422,'Verify the outstanding balance before seating guests.');
                $r->update(['status'=>'seated']);
            } elseif ($data['action']==='complete') {
                abort_unless($r->status==='seated',422,'Seat guests before completing service.');
                $r->update(['status'=>'completed']);
            } else {
                abort_unless($r->status==='confirmed',422,'Only confirmed bookings can be marked no-show.');
                abort_if(Carbon::parse($r->reservation_date.' '.$r->time_slot)->addMinutes(15)->gt(now()),422,'The arrival grace period has not passed.');
                $r->update(['status'=>'cancelled','cancellation_reason'=>'no_show','cancelled_at'=>now()]);
                InventoryHold::release($r,$staff->id,'No-show: '.$data['reason']);
            }
            return $r;
        });
        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
        Cache::forget(\App\Http\Controllers\Api\MenuController::CACHE_KEY);
        Cache::put(\App\Http\Controllers\Api\ReservationController::AVAILABILITY_VER_KEY,bin2hex(random_bytes(12)),3600);
        MenuInventoryCache::bumpAdminSyncVersion();
        return response()->json(['success'=>true,'data'=>ReservationFormatter::format($reservation)]);
    }
}
