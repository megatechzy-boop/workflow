<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Sales Executive opens only the pages listed here (logged-in pages; public forms stay open).
 * Everything else — calendars, tasks, content, assets, schedule, reports, clients, ads, settings, and any page
 * added later — is 403 for them until it is listed. CRM pages are added here when they are built.
 */
class RestrictSalesExecutive
{
    public const ALLOWED = [
        'dashboard', 'profile.*', 'logout', 'password.*', 'verification.*',
        'chat.*', 'leaderboard', 'attendance.checkIn', 'attendance.checkOut', 'attendance.gate',
        'notifications.*', 'push.*', 'problems.upload', 'uploads.chunk', 'crm.*',
        // WhatsApp inbox (when the Admin gives it): only their own leads' chats, never Settings > WhatsApp
        'whatsapp.index', 'whatsapp.show', 'whatsapp.poll', 'whatsapp.send', 'whatsapp.template', 'whatsapp.new', 'whatsapp.media', 'whatsapp.lead',
        'whatsapp.done', 'whatsapp.document', 'whatsapp.ai',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        if ($route && $request->user()?->isSalesExecutive() && $this->needsLogin($route->gatherMiddleware())
            && ! $request->routeIs(...self::ALLOWED)) {
            abort(403, 'You do not have access to this page.');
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
