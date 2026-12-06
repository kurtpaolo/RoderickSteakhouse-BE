<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class PaymentLedger
{
    public static function summary(int $reservationId, float $total): array
    {
        $received = (float)DB::table('payments')->where('reservation_id',$reservationId)->whereIn('status',['verified','refunded'])->sum('amount');
        $credit = self::credit($reservationId);
        return ['received'=>round($received,2), 'refunded'=>round($received-$credit,2), 'credit'=>$credit, 'balance'=>max(0,round($total-$credit,2)), 'overpayment'=>max(0,round($credit-$total,2))];
    }

    public static function credit(int $reservationId): float
    {
        $received = DB::table('payments')->where('reservation_id', $reservationId)->whereIn('status', ['verified', 'refunded'])->sum('amount');
        $returned = DB::table('payment_events')->join('payments', 'payments.id', '=', 'payment_events.payment_id')
            ->where('payments.reservation_id', $reservationId)->where('payment_events.action', 'refund')->sum('payment_events.amount');
        return round((float)$received - (float)$returned, 2);
    }
}
