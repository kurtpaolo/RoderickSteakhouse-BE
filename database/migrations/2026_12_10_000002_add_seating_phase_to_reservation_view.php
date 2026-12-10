<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Automatically derive the live seating phase from Philippine time (Asia/Manila)
        // without adding any new columns or requiring manual host check-in.
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE VIEW public.vw_reservation_details
WITH (security_invoker = true) AS
SELECT
    r.id,
    r.reservation_code,
    r.customer_id,
    r.attendee_name,
    r.dining_area_id,
    r.dining_table_id,
    r.reservation_date,
    r.time_slot,
    r.guest_count,
    r.duration_minutes,
    r.table_deposit_amount,
    r.meal_deposit_amount,
    r.total_amount,
    r.special_requests,
    r.status,
    r.decision_note,
    r.cancellation_reason,
    r.cancelled_at,
    r.created_at,
    r.updated_at,
    c.first_name,
    c.last_name,
    c.phone,
    u.email,
    da.name AS dining_area_name,
    dt.table_number,
    CASE
        WHEN r.status = 'cancelled' THEN 'voided'
        WHEN ((r.reservation_date + r.time_slot) + make_interval(mins => r.duration_minutes)) <= (NOW() AT TIME ZONE 'Asia/Manila') THEN 'completed'
        WHEN (r.reservation_date + r.time_slot) <= (NOW() AT TIME ZONE 'Asia/Manila') THEN 'in_progress'
        ELSE 'upcoming'
    END AS seating_phase
FROM public.reservations r
JOIN public.customers c ON c.id = r.customer_id
JOIN public.users u ON u.id = c.user_id
JOIN public.dining_areas da ON da.id = r.dining_area_id
LEFT JOIN public.dining_tables dt ON dt.id = r.dining_table_id;
SQL);
    }

    public function down(): void
    {
        // View remains backward-compatible; seating_phase is purely additive.
    }
};
