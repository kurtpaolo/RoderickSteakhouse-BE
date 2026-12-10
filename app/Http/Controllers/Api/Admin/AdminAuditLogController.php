<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Read-only admin view of trigger-generated audit_logs entries.
class AdminAuditLogController extends Controller
{
    private const ALLOWED_TABLES = [
        'all',
        'reservations',
        'dining_tables',
        'menu_items',
        'inventory_transactions',
    ];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'page'       => ['nullable', 'integer', 'min:1', 'max:100000'],
            'table_name' => ['nullable', 'in:' . implode(',', self::ALLOWED_TABLES)],
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $tableFilter = $validated['table_name'] ?? 'all';
        $perPage = 15;

        $baseQuery = DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.actor_user_id')
            ->leftJoin('staff as s', 's.id', '=', 'al.actor_staff_id')
            ->leftJoin('customers as c', 'c.user_id', '=', 'al.actor_user_id')
            ->when($tableFilter !== 'all', fn ($q) => $q->where('al.table_name', $tableFilter));

        $total = (clone $baseQuery)->count();

        $rows = $baseQuery
            ->orderByDesc('al.created_at')
            ->orderByDesc('al.id')
            ->offset(($page - 1) * $perPage)
            ->limit($perPage)
            ->select([
                'al.id',
                'al.table_name',
                'al.record_id',
                'al.action',
                'al.summary',
                'al.old_data',
                'al.new_data',
                'al.created_at',
                'u.email as actor_email',
                's.first_name as staff_first_name',
                's.last_name as staff_last_name',
                'c.first_name as customer_first_name',
                'c.last_name as customer_last_name',
            ])
            ->get()
            ->map(function ($row) {
                $staffName = trim(($row->staff_first_name ?? '') . ' ' . ($row->staff_last_name ?? ''));
                $customerName = trim(($row->customer_first_name ?? '') . ' ' . ($row->customer_last_name ?? ''));
                $actorName = $staffName ?: ($customerName ?: ($row->actor_email ?: 'System / Database'));

                return [
                    'id'          => (int) $row->id,
                    'table_name'  => $row->table_name,
                    'record_id'   => (int) $row->record_id,
                    'action'      => $row->action,
                    'summary'     => $row->summary,
                    'actor_name'  => $actorName,
                    'actor_email' => $row->actor_email,
                    'old_data'    => $row->old_data ? json_decode($row->old_data, true) : null,
                    'new_data'    => $row->new_data ? json_decode($row->new_data, true) : null,
                    'created_at'  => $row->created_at,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'data'    => $rows,
            'meta'    => [
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / $perPage)),
                'total'        => $total,
            ],
        ]);
    }
}
