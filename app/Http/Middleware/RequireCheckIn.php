<?php

namespace App\Http\Middleware;

use App\Enums\Role;
use App\Models\Attendance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Owner's rule: every team member (Admin too, not the Customer) checks in before using the app each day.
 * Until then, opening a page goes to the check-in screen; Sundays are off. A day the Admin already marked
 * (half day / leave) counts. Only page opens are stopped: background calls, uploads and pictures go on.
 */
class RequireCheckIn
{
    /** Routes open without a check-in */
    public const OPEN = ['attendance.*', 'logout', 'push.*', 'problems.upload', 'password.*', 'verification.*'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && config('business.check_in_gate') && $user->role !== Role::Client && $request->isMethod('GET') && ! $request->expectsJson()
            && $request->header('Sec-Fetch-Mode', 'navigate') === 'navigate'
            && $request->route() && ! $request->routeIs(...self::OPEN) && $this->needsLogin($request->route()->gatherMiddleware())
            && ! today()->isSunday()
            && ! Attendance::where('user_id', $user->id)->whereDate('date', today())->exists()) {
            $request->session()->put('url.intended', $request->fullUrl());

            return redirect()->route('attendance.gate');
        }

        return $next($request);
    }

    private function needsLogin(array $middleware): bool
    {
        foreach ($middleware as $m) {
            if (is_string($m) && ($m === 'auth' || str_starts_with($m, 'auth:'))) {
                return true;
            }
        }

        return false;
    }
}
