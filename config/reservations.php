<?php

return [
    'seating_minutes' => 120,
    'large_party_minutes' => 150,
    'verification_minutes' => 30,
    'closing_time' => '23:00:00',
    'closed_dates' => [],
    'allow_permanent_deletion' => false,
    // Hard-delete cancelled reservations this many days after their reserved date
    'prune_cancelled_after_days' => max(1, (int) env('RESERVATION_PRUNE_CANCELLED_DAYS', 30)),
];
