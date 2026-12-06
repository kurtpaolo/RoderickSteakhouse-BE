<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Admin\AdminReservationController;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\Reservation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

class PaymentController extends Controller
{
    // Upload an additional payment proof (such as adding a meal pre-order payment later)
    public function storeAdditionalPayment(Request $request, string $reservationCode): JsonResponse
    {
        $reservation = Reservation::where('reservation_code', $reservationCode)->firstOrFail();
        $user = $request->user()->loadMissing(['role', 'customer']);

        $isOwner = $user->customer && $user->customer->id === $reservation->customer_id;
        $isStaff = in_array($user->roleName(), ['admin'], true);

        if (!$isOwner && !$isStaff) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot submit payments for another guest\'s reservation.',
            ], 403);
        }

        if (!in_array($reservation->status, ['pending_verification','pending_payment','confirmed','cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'This booking no longer accepts payment submissions.',
            ], 422);
        }

        if (is_string($request->input('payment_reference_no'))) $request->merge(['payment_reference_no'=>strtoupper(preg_replace('/[\s-]+/','',$request->input('payment_reference_no')))]);
        $validated = $request->validate([
            'payment_type'         => ['required', 'in:table_deposit,meal_preorder'],
            'payment_method'       => ['required', 'in:gcash'],
            'payment_reference_no' => ['required', 'string', 'max:80', 'unique:payments,payment_reference_no'],
            'amount'               => ['required', 'numeric', 'min:0.01', 'max:99999999.99', 'regex:/^\d{1,8}(\.\d{1,2})?$/'],
            'proof_file'           => ['required', 'file', 'mimes:jpeg,jpg,png,webp,avif,pdf', 'max:4096'],
            'notes'                => ['nullable', 'string', 'max:500'],
        ]);

        $proofHash = hash_file('sha256', $request->file('proof_file')->getRealPath());
        abort_if(Payment::where('proof_sha256',$proofHash)->exists(),409,'This proof was already submitted.');
        $proofPath = Storage::disk('r2_private')->putFile('proofs', $request->file('proof_file'));

        try {
            $payment = \Illuminate\Support\Facades\DB::transaction(function () use ($reservation,$validated,$proofPath,$proofHash) {
                $locked=Reservation::lockForUpdate()->findOrFail($reservation->id);
                abort_unless(in_array($locked->status,['pending_verification','pending_payment','confirmed','cancelled'],true),422,'This booking no longer accepts payment submissions.');
                if ($locked->status === 'pending_payment') {
                    if ($locked->hold_expires_at && \Carbon\Carbon::parse($locked->hold_expires_at)->lte(now())) {
                        $locked->update(['status'=>'cancelled','cancellation_reason'=>'expired','cancelled_at'=>now(),'dining_table_id'=>null]);
                        \App\Support\InventoryHold::release($locked,null,'Payment proof arrived after hold expiry');
                        \App\Support\MenuInventoryCache::syncInventoryItems([]);
                    } else $locked->update(['status'=>'pending_verification']);
                }
                return Payment::create([
                'reservation_id'       => $reservation->id,
                'payment_type'         => $validated['payment_type'],
                'payment_method'       => $validated['payment_method'],
                'proof_image_path'     => $proofPath,
                'proof_sha256' => $proofHash,
                'table_component' => !$locked->payments()->exists() ? min((float)$validated['amount'],(float)$locked->table_deposit_amount) : ($validated['payment_type'] === 'table_deposit' ? $validated['amount'] : 0),
                'meal_component' => !$locked->payments()->exists() ? min(max(0,(float)$validated['amount']-(float)$locked->table_deposit_amount),(float)$locked->meal_deposit_amount) : ($validated['payment_type'] === 'meal_preorder' ? $validated['amount'] : 0),
                'payment_reference_no' => $validated['payment_reference_no'] ?? null,
                'amount'               => $validated['amount'],
                'status'               => 'pending_verification',
                'admin_notes'          => $validated['notes'] ?? null,
                ]);
            });
        } catch (\Throwable $e) {
            Storage::disk('r2_private')->delete($proofPath);
            if ($e instanceof \Illuminate\Database\QueryException && ($e->errorInfo[0] ?? null) === '23505') abort(409,'This payment reference or proof was already submitted.');
            throw $e;
        }

        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
        \App\Support\MenuInventoryCache::bumpAdminSyncVersion();
        Cache::put(\App\Http\Controllers\Api\ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Payment proof uploaded for administrator verification.',
            'data'    => [
                'payment_id'       => $payment->id,
                'reservation_code' => $reservation->reservation_code,
                'payment_type'     => $payment->payment_type,
                'amount'           => $payment->amount,
                'status'           => $payment->status,
                'proof_url'        => $payment->proofUrl(),
            ],
        ], 201);
    }
}
