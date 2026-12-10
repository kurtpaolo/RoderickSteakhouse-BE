<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        DB::statement('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS decision_note text');
        if (!Schema::hasColumn('reservations', 'was_confirmed')) {
            return;
        }
        DB::table('reservations')->where('status', 'completed')->update(['status'=>'confirmed', 'was_confirmed'=>true]);
        DB::table('reservations')->where('status', 'pending_payment')->update([
            'status'=>'cancelled',
            'cancellation_reason'=>'checkout_abandoned',
            'dining_table_id'=>null,
            'cancelled_at'=>now(),
        ]);
        DB::statement("ALTER TABLE reservations ALTER COLUMN status SET DEFAULT 'pending_verification',
            DROP CONSTRAINT IF EXISTS reservations_status_check,
            ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending_verification','confirmed','cancelled'))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE reservations ALTER COLUMN status SET DEFAULT 'pending_payment',
            DROP CONSTRAINT IF EXISTS reservations_status_check,
            ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending_payment','pending_verification','confirmed','completed','cancelled'))");
    }
};
