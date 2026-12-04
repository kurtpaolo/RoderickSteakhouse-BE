<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    // Block access if the logged-in user does not have one of the allowed roles
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Please sign in first.',
            ], 401);
        }

        $user->loadMissing('role');

        if (!in_array($user->roleName(), $roles, true)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to access this area.',
            ], 403);
        }

        return $next($request);
    }
}
