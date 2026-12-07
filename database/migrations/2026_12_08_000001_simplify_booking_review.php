<?php

use App\Models\Reservation;
use App\Support\InventoryHold;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::statement('ALTER TABLE reservations ADD COLUMN IF NOT EXISTS decision_note text');
        DB::table('reservations')->where('status', 'completed')->update(['status'=>'confirmed', 'was_confirmed'=>true]);
        Reservation::where('status', 'pending_payment')->lockForUpdate()->chunkById(100, function ($holds) {
            foreach ($holds as $hold) {
                if ($hold->payments()->whereNotNull('proof_image_path')->exists()) {
                    DB::table('reservations')->where('id', $hold->id)->update(['status'=>'pending_verification',
                        'hold_expires_at'=>\App\Support\ReservationDeadline::start($hold)]);
                    continue;
                }
                InventoryHold::release($hold, null, 'Retired unpaid checkout hold');
                DB::table('reservations')->where('id', $hold->id)->update(['status'=>'cancelled',
                    'cancellation_reason'=>'checkout_abandoned', 'dining_table_id'=>null, 'cancelled_at'=>now()]);
            }
        });
        DB::statement("ALTER TABLE reservations ALTER COLUMN status SET DEFAULT 'pending_verification',
            DROP CONSTRAINT reservations_status_check,
            ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending_verification','confirmed','cancelled'))");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE reservations ALTER COLUMN status SET DEFAULT 'pending_payment',
            DROP CONSTRAINT reservations_status_check,
            ADD CONSTRAINT reservations_status_check CHECK (status IN ('pending_payment','pending_verification','confirmed','completed','cancelled'))");
    }
};
