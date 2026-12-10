<?php

use App\Models\Reservation;
use App\Support\InventoryHold;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function () {
            // Release any unreleased pre-order inventory holds on legacy pending reservations before closing them.
            Reservation::whereIn('status', ['pending_payment', 'pending_verification'])
                ->lockForUpdate()
                ->chunkById(100, function ($pending) {
                    foreach ($pending as $reservation) {
                        InventoryHold::release($reservation, null, 'Closed legacy pending verification booking');
                        DB::table('reservations')->where('id', $reservation->id)->update([
                            'status' => 'cancelled',
                            'dining_table_id' => null,
                            'cancellation_reason' => $reservation->cancellation_reason ?: 'voided',
                            'decision_note' => $reservation->decision_note ?: 'Closed during instant checkout migration.',
                            'cancelled_at' => $reservation->cancelled_at ?: now(),
                        ]);
                    }
                });

            // Drop obsolete tables from the manual verification / appeal / idempotency flow.
            DB::statement('DROP TABLE IF EXISTS payment_events CASCADE');
            DB::statement('DROP TABLE IF EXISTS reservation_requests CASCADE');
            DB::statement('DROP TABLE IF EXISTS idempotency_requests CASCADE');

            // Update reservations table schema.
            DB::statement('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS attendee_name VARCHAR(120)');
            DB::statement('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS decision_note TEXT');

            DB::statement("
                UPDATE reservations r
                SET attendee_name = TRIM(CONCAT(c.first_name, ' ', c.last_name))
                FROM customers c
                WHERE r.customer_id = c.id
                  AND (r.attendee_name IS NULL OR TRIM(r.attendee_name) = '')
            ");

            DB::table('reservations')->where('status', 'completed')->update(['status' => 'confirmed']);
            DB::table('reservations')->whereNotIn('status', ['confirmed', 'cancelled'])->update([
                'status' => 'cancelled',
                'dining_table_id' => null,
                'cancellation_reason' => 'voided',
                'cancelled_at' => now(),
            ]);

            DB::statement('DROP INDEX IF EXISTS reservations_hold_expires_at_index');
            DB::statement('ALTER TABLE reservations DROP COLUMN IF EXISTS hold_expires_at');
            DB::statement('ALTER TABLE reservations DROP COLUMN IF EXISTS was_confirmed');

            DB::statement("ALTER TABLE reservations ALTER COLUMN status SET DEFAULT 'confirmed'");
            DB::statement('ALTER TABLE reservations DROP CONSTRAINT IF EXISTS reservations_status_check');
            DB::statement("ALTER TABLE reservations ADD CONSTRAINT reservations_status_check CHECK (status IN ('confirmed', 'cancelled'))");

            // Update payments table schema.
            DB::statement('ALTER TABLE payments ADD COLUMN IF NOT EXISTS payment_reference_no VARCHAR(80)');

            // Drop legacy constraints before normalizing payment values.
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_payment_method_check');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_status_check');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_proof_sha256_unique');
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_verified_by_staff_id_fkey');

            DB::statement("
                UPDATE payments
                SET payment_reference_no = COALESCE(NULLIF(payment_reference_no, ''), 'CARD-MIG-' || id)
            ");
            DB::statement("UPDATE payments SET payment_method = 'card' WHERE payment_method <> 'card'");
            DB::statement("
                UPDATE payments p
                SET status = CASE
                    WHEN r.status = 'cancelled' THEN 'refunded'
                    ELSE 'verified'
                END,
                verified_at = COALESCE(p.verified_at, p.created_at, NOW())
                FROM reservations r
                WHERE p.reservation_id = r.id
                  AND p.status NOT IN ('verified', 'refunded')
            ");

            DB::statement('ALTER TABLE payments DROP COLUMN IF EXISTS proof_image_path');
            DB::statement('ALTER TABLE payments DROP COLUMN IF EXISTS proof_sha256');
            DB::statement('ALTER TABLE payments DROP COLUMN IF EXISTS verified_by_staff_id');

            DB::statement("ALTER TABLE payments ALTER COLUMN status SET DEFAULT 'verified'");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_status_check CHECK (status IN ('verified', 'refunded'))");
            DB::statement("ALTER TABLE payments ADD CONSTRAINT payments_payment_method_check CHECK (payment_method = 'card')");
        });
    }

    public function down(): void
    {
        // Forward-only schema cleanup migration for the simulated card checkout flow.
    }
};
