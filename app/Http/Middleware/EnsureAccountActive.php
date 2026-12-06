<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Http\Request;
final class EnsureAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->is_active,403,'This account is disabled. Contact the restaurant.');
        $response=$next($request);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }
}
