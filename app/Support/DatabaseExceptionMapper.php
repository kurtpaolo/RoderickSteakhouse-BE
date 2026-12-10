<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Maps custom PostgreSQL PL/pgSQL SQLSTATE codes (RSH01-RSH08) into clean HTTP responses
// and sets transaction-local actor IDs so database audit triggers know who made each change.
final class DatabaseExceptionMapper
{
    private const STATUS_MAP = [
        'RSH01' => 409, // No table available / overlap conflict
        'RSH02' => 422, // Insufficient stock / sold out
        'RSH03' => 409, // Total price mismatch during checkout
        'RSH04' => 409, // Table maintenance blocked by active/future bookings
        'RSH05' => 422, // Invalid business state transition or closed hours
        'RSH06' => 409, // Stale optimistic inventory count
        'RSH07' => 422, // Missing or unavailable entity
        'RSH08' => 409, // Duplicate key caught inside PL/pgSQL
        '23505' => 409, // Native unique violation fallback
        '23514' => 422, // Native check constraint fallback
    ];

    public static function setActorContext(?int $userId, ?int $staffId = null): void
    {
        DB::selectOne(
            "SELECT set_config('app.current_user_id', ?, true), set_config('app.current_staff_id', ?, true)",
            [$userId !== null ? (string) $userId : '', $staffId !== null ? (string) $staffId : '']
        );
    }

    public static function sqlState(QueryException $e): string
    {
        return (string) ($e->errorInfo[0] ?? $e->getCode() ?? '');
    }

    public static function cleanMessage(QueryException $e): string
    {
        $raw = (string) ($e->errorInfo[2] ?? $e->getMessage());
        $firstLine = trim(explode("\n", $raw)[0] ?? $raw);
        $cleaned = preg_replace('/^ERROR:\s*/i', '', $firstLine);

        return trim((string) $cleaned) ?: 'Database rule check failed.';
    }

    public static function toResponse(QueryException $e, array $statusOverrides = []): ?JsonResponse
    {
        $state = self::sqlState($e);
        $status = $statusOverrides[$state] ?? (self::STATUS_MAP[$state] ?? null);

        if ($status === null) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code'    => $state,
            'message' => self::cleanMessage($e),
        ], $status);
    }
}
