<?php

return [
    // Hard-delete cancelled reservations this many days after their reserved date
    'prune_cancelled_after_days' => max(1, (int) env('RESERVATION_PRUNE_CANCELLED_DAYS', 30)),
];
