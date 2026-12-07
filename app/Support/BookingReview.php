<?php

namespace App\Support;

final class BookingReview
{
    // Both paginated guest history and the admin queue use reservations aliased as r.
    public const UNPAID_APPROVED_REFUND_SQL = "r.status='cancelled' AND
        (SELECT q.request_type || ':' || q.status FROM reservation_requests q WHERE q.reservation_id=r.id ORDER BY q.id DESC LIMIT 1)='refund:approved'
        AND EXISTS (SELECT 1 FROM payments p WHERE p.reservation_id=r.id AND p.status='verified')";

    public const STATUS_SQL = "CASE
        WHEN EXISTS (SELECT 1 FROM reservation_requests q WHERE q.reservation_id=r.id AND q.status='pending')
            THEN 'pending_verification'
        WHEN r.status='pending_verification' THEN 'pending_verification'
        WHEN ".self::UNPAID_APPROVED_REFUND_SQL." THEN 'pending_verification'
        WHEN r.status='confirmed' THEN 'confirmed'
        WHEN EXISTS (SELECT 1 FROM payments p WHERE p.reservation_id=r.id AND p.status='refunded')
            AND NOT EXISTS (SELECT 1 FROM payments p WHERE p.reservation_id=r.id AND p.status='verified') THEN 'confirmed' 
        WHEN (SELECT q.request_type FROM reservation_requests q WHERE q.reservation_id=r.id AND q.status='approved'
              ORDER BY q.id DESC LIMIT 1) IN ('refund','cancel') THEN 'confirmed'
        ELSE NULL END";
}
