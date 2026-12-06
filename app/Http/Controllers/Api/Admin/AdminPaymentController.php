<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use App\Support\MenuInventoryCache;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminPaymentController extends Controller
{
    public function review(Request $request, int $id)
    {
        $data = $request->validate(['decision'=>['required','in:verify,reject'], 'reason'=>['required','string','min:3','max:500']]);
        $staff = $request->user()->ensureStaffProfile();
        DB::transaction(function () use ($id, $data, $staff) {
            $reservationId = Payment::findOrFail($id)->reservation_id;
            Reservation::lockForUpdate()->findOrFail($reservationId);
            $payment = Payment::lockForUpdate()->findOrFail($id);
            abort_unless(in_array($payment->status, ['pending_verification','rejected'], true), 409, 'This payment has already been verified or refunded.');
            $verified = $data['decision'] === 'verify';
            $payment->update(['status'=>$verified?'verified':'rejected','verified_by_staff_id'=>$staff->id,'verified_at'=>now(),
                'receipt_number'=>$verified ? ($payment->receipt_number ?: 'REC-'.Str::uuid()) : $payment->receipt_number, 'admin_notes'=>$data['reason']]);
            DB::table('payment_events')->insert(['payment_id'=>$id,'staff_id'=>$staff->id,'action'=>$verified?'verify':'reject','amount'=>$payment->amount,'reason'=>$data['reason']]);
        });
        $this->invalidate();
        return response()->json(['success'=>true,'message'=>'Payment decision recorded.']);
    }

    public function refund(Request $request, int $id)
    {
        // This records an actual, externally completed GCash payout; it never initiates a transfer.
        $data = $request->validate(['amount'=>['required','numeric','min:0.01','regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'reference'=>['required','string','max:80','unique:payment_events,reference'], 'reason'=>['required','string','min:3','max:500']]);
        $staff = $request->user()->ensureStaffProfile();
        try {
        DB::transaction(function () use ($id, $data, $staff) {
            $reservationId = Payment::findOrFail($id)->reservation_id;
            Reservation::lockForUpdate()->findOrFail($reservationId);
            $payment = Payment::lockForUpdate()->findOrFail($id);
            abort_unless($payment->status === 'verified', 422, 'Only verified funds can be refunded.');
            $returned = (float)DB::table('payment_events')->where('payment_id',$id)->where('action','refund')->sum('amount');
            abort_if(round($returned + (float)$data['amount'],2) > (float)$payment->amount, 422, 'Refund exceeds the remaining received amount.');
            DB::table('payment_events')->insert(['payment_id'=>$id,'staff_id'=>$staff->id,'action'=>'refund','amount'=>$data['amount'],'reference'=>$data['reference'],'reason'=>$data['reason']]);
            if (round($returned + (float)$data['amount'],2) === (float)$payment->amount) $payment->update(['status'=>'refunded']);
        });
        } catch (\Illuminate\Database\QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '23505') abort(409,'This payout reference was already recorded.');
            throw $error;
        }
        $this->invalidate();
        return response()->json(['success'=>true,'message'=>'Completed GCash refund recorded.']);
    }

    private function invalidate(): void
    {
        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
        Cache::put(\App\Http\Controllers\Api\ReservationController::AVAILABILITY_VER_KEY, (string)Str::uuid(), 3600);
        MenuInventoryCache::bumpAdminSyncVersion();
    }
}
