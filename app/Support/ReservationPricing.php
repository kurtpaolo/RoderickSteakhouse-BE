<?php
namespace App\Support;

final class ReservationPricing
{
    public static function quote(float $tableDeposit, float $meals): array
    {
        $additional = round($meals, 2);
        return ['table_deposit' => $tableDeposit, 'additional_preorder' => $additional,
            'required_payment' => round($tableDeposit + $additional, 2), 'preordered_meals' => round($meals, 2)];
    }
}
