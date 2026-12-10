<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ReservationController;
use App\Http\Controllers\Controller;
use App\Models\DiningTable;
use App\Models\Reservation;
use App\Support\DatabaseExceptionMapper;
use App\Support\MenuInventoryCache;
use App\Support\ReservationFormatter;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class AdminTableController extends Controller
{
    // Relies on the PostgreSQL trg_guard_table_maintenance trigger (RSH04) and trg_audit_dining_tables trigger.
    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $staff = $user->ensureStaffProfile();
        $data = $request->validate([
            'status'          => ['required', 'in:available,maintenance'],
            'expected_status' => ['required', 'in:available,maintenance'],
        ]);

        try {
            $table = DB::transaction(function () use ($id, $data, $user, $staff) {
                DatabaseExceptionMapper::setActorContext((int) $user->id, (int) $staff->id);

                $table = DiningTable::lockForUpdate()->findOrFail($id);
                $current = $table->status === 'maintenance' ? 'maintenance' : 'available';
                abort_unless($current === $data['expected_status'], 409, 'The table status changed. Refresh before trying again.');

                // trg_guard_table_maintenance automatically raises RSH04 if active/future bookings exist.
                $table->update(['status' => $data['status']]);

                return $table;
            }, 3);
        } catch (QueryException $e) {
            if ($mapped = DatabaseExceptionMapper::toResponse($e)) {
                return $mapped;
            }
            throw $e;
        }

        $this->invalidate();

        return response()->json([
            'success' => true,
            'data'    => ['id' => $table->id, 'status' => $table->status],
        ]);
    }

    // Reassign an upcoming confirmed booking via CALL public.sp_reassign_reservation_table().
    public function reassign(Request $request, int $id)
    {
        $user = $request->user();
        $staff = $user->ensureStaffProfile();
        $data = $request->validate([
            'dining_table_id' => ['required', 'integer', 'exists:dining_tables,id'],
        ]);

        try {
            DB::transaction(function () use ($id, $data, $staff, $user) {
                DB::selectOne(
                    'CALL public.sp_reassign_reservation_table(?, ?, ?, ?, NULL)',
                    [$id, (int) $data['dining_table_id'], (int) $staff->id, (int) $user->id]
                );
            }, 3);
        } catch (QueryException $e) {
            if ($mapped = DatabaseExceptionMapper::toResponse($e)) {
                return $mapped;
            }
            throw $e;
        }

        $reservation = Reservation::findOrFail($id);
        $this->invalidate();

        return response()->json([
            'success' => true,
            'data'    => ReservationFormatter::format($reservation),
        ]);
    }

    private function invalidate(): void
    {
        Cache::forget(ReservationController::AREAS_CACHE_KEY);
        Cache::forget(ReservationController::TABLES_CACHE_KEY);
        Cache::put(ReservationController::AVAILABILITY_VER_KEY, bin2hex(random_bytes(12)), 3600);
        AdminReservationController::forgetOverviewCache();
    }
}
