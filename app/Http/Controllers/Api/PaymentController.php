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
        $isStaff = in_array($user->roleName(), ['admin', 'staff'], true);

        if (!$isOwner && !$isStaff) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot submit payments for another guest\'s reservation.',
            ], 403);
        }

        if ($reservation->status === 'cancelled') {
            return response()->json([
                'success' => false,
                'message' => 'Cannot submit payment for a cancelled reservation.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_type'         => ['required', 'in:table_deposit,meal_preorder'],
            'payment_method'       => ['required', 'in:gcash,maya,bank_transfer,card'],
            'payment_reference_no' => ['nullable', 'string', 'max:80'],
            'amount'               => ['required', 'numeric', 'min:100'],
            'proof_file'           => ['required', 'file', 'mimes:jpeg,jpg,png,webp,avif,pdf', 'max:4096'],
            'notes'                => ['nullable', 'string', 'max:500'],
        ]);

        $proofPath = Storage::disk('r2_private')->putFile('proofs', $request->file('proof_file'));

        try {
            $payment = Payment::create([
                'reservation_id'       => $reservation->id,
                'payment_type'         => $validated['payment_type'],
                'payment_method'       => $validated['payment_method'],
                'proof_image_path'     => $proofPath,
                'payment_reference_no' => $validated['payment_reference_no'] ?? null,
                'amount'               => $validated['amount'],
                'status'               => 'pending_verification',
                'admin_notes'          => $validated['notes'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Storage::disk('r2_private')->delete($proofPath);
            throw $e;
        }

        Cache::forget(AdminReservationController::OVERVIEW_CACHE_KEY);
        Cache::put(\App\Http\Controllers\Api\ReservationController::AVAILABILITY_VER_KEY, time(), 3600);

        return response()->json([
            'success' => true,
            'message' => 'Payment proof uploaded for staff verification.',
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
