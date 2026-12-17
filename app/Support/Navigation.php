<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\ChatMessage;
use App\Models\GbpLocation;
use App\Models\GbpPost;
use App\Models\GbpReview;
use App\Models\Lead;
use App\Models\MetaComment;
use App\Models\MetaLead;
use App\Models\Problem;
use App\Models\User;
use App\Models\WhatsAppChat;
use Illuminate\Support\Facades\Route;

/** One menu definition for the desktop sidebar, the phone tab bar and the phone "More" sheet */
class Navigation
{
    /** Sections in menu order with their icon ('' = Home, Chat… without a heading). "Social media" is only the Customer's heading. */
    public const SECTIONS = [
        '' => null,
        'Sales' => 'briefcase',
        'Clients' => 'building',
        'Content' => 'calendar',
        'Marketing' => 'megaphone',
        'Social media' => 'megaphone',
        'Team' => 'users',
        'Accounts' => 'banknotes',
        'Settings' => 'cog',
    ];

    /** Sales Executive's CRM pages (route => [label, icon]); they also make up the Sales Executive's phone bar */
    public const SALES_PAGES = [
        'crm.leads.index' => ['My Leads', 'inbox'],
        'crm.follow-ups.index' => ['Follow-ups', 'bell'],
    ];

    /** @return array<int, array{label: string, route: string, icon: string, active: string|string[], group: string, sub: string, badge?: int}> */
    public static function items(User $user): array
    {
        $isCustomer = $user->role === Role::Client;
        $seesTasks = $user->role->isCreator() || $user->hasPermission(Permission::ViewAllTasks);
        $seesApprovals = $isCustomer || $user->hasPermission(Permission::ApproveContent) || $user->hasPermission(Permission::ViewAllTasks);
        $publishes = $user->hasPermission(Permission::PublishContent);
        // The Customer keeps the old headings: Content and Social media
        $social = $isCustomer ? ['Social media', ''] : ['Marketing', 'Social Media'];
        $items = [];
        $add = function (array|string $group, string $label, string $route, string $icon, string|array $active, ?int $badge = null) use (&$items) {
            [$group, $sub] = (array) $group + [1 => ''];
            $items[] = ['label' => $label, 'route' => $route, 'icon' => $icon, 'active' => $active, 'group' => $group, 'sub' => $sub] + ($badge === null ? [] : ['badge' => $badge]);
        };

        $add('', 'Home', 'dashboard', 'home', 'dashboard');
        // WhatsApp sits above Chat, outside the Sections (owner's rule)
        if ($user->hasPermission(Permission::WhatsAppChat)) {
            $add('', 'WhatsApp', 'whatsapp.index', 'phone', ['whatsapp.index', 'whatsapp.show'], WhatsAppChat::visibleTo($user)->where('unread', '>', 0)->count());
        }
        $add('', 'Chat', 'chat.index', 'chat', 'chat.*', array_sum(ChatMessage::unreadCounts($user)));

        // CRM: Admin sees all leads ("Leads"), a Sales Executive their own ("My Leads"); badges = new leads / follow-ups due by tonight
        if ($user->hasPermission(Permission::CrmAccess)) {
            $mine = fn () => Lead::primary()->visibleTo($user);
            $badges = [
                'crm.leads.index' => $mine()->where('status', 'new')->count(),
                'crm.follow-ups.index' => $mine()->whereIn('status', Lead::OPEN)->where('next_follow_up_at', '<=', now()->endOfDay())->count(),
            ];
            if (! $user->isSalesExecutive()) { // a Sales Executive has it as Home
                $add('Sales', 'Dashboard', 'crm.dashboard', 'report', 'crm.dashboard'); // not on the phone bar (under More)
            }
            foreach (self::SALES_PAGES as $route => [$label, $icon]) {
                if (Route::has($route)) {
                    $add('Sales', $route === 'crm.leads.index' && $user->isAdmin() ? 'Leads' : $label, $route, $icon,
                        str_replace('.index', '.*', $route), $badges[$route] ?? null);
                }
            }
            if ($user->hasPermission(Permission::SalesEmail)) { // the shared sales@ inbox; badge = mails nobody opened yet
                $add('Sales', 'Email', 'crm.email.index', 'mail', 'crm.email.*', \App\Models\SalesEmail::unreadCount());
            }
            $add('Sales', 'Documents', 'crm.documents.index', 'folder', 'crm.documents.*'); // not on the phone bar (under More)
        }

        if ($user->hasPermission(Permission::ManageClients)) {
            $add('Clients', 'Clients', 'clients.index', 'building', 'clients.*');
        }
        if (! $isCustomer && $user->hasPermission(Permission::ViewAllTasks)) {
            $add('Clients', 'Reports', 'reports.monthly', 'report', 'reports.*');
        }

        $contentTeam = ! $user->isSalesExecutive(); // Sales Executives get no content pages
        if ($contentTeam) {
            $add('Content', 'Calendars', 'calendars.index', 'calendar', 'calendars.*');
        }
        if ($seesTasks) {
            $add('Content', $user->hasPermission(Permission::ViewAllTasks) ? 'Tasks' : 'My Tasks', 'tasks.index', 'check', 'tasks.*');
        }
        if ($seesApprovals) {
            $add('Content', 'Approvals', 'contents.index', 'inbox', 'contents.*');
        }
        if ($contentTeam) {
            $add('Content', 'Schedule', 'schedule', 'grid', 'schedule');
            $add('Content', 'Assets', 'assets.index', 'photo', 'assets.*');
        }

        if ($publishes) {
            $add($social, 'Comments', 'meta.comments', 'chat', 'meta.comments*',
                MetaComment::whereNull('replied_at')->whereNull('ignored_at')->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('client_id', $ids))->count());
        }
        if ($isCustomer || $publishes || $user->hasPermission(Permission::ManageClients)) {
            $add($social, 'Meta leads', 'meta.leads', 'users', 'meta.leads*', MetaLead::where('status', 'new')
                ->when($isCustomer, fn ($q) => $q->where('client_id', $user->client_id ?? 0))
                ->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('client_id', $ids))->count());
        }
        if ($publishes) {
            $add($social, 'Reviews', 'reviews.index', 'star', 'reviews.*', GbpReview::whereIn('status', ['pending', 'draft'])
                ->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('client_id', $ids))->count());
            $add($social, 'GBP Posts', 'gbp-posts.index', 'send', 'gbp-posts.*', GbpPost::where('status', 'failed')
                ->when($user->brandLimit(), fn ($q, $ids) => $q->whereIn('client_id', $ids))->count() ?: null);
        }
        if ($publishes || ($isCustomer && GbpLocation::where('client_id', $user->client_id ?? 0)->exists())) {
            $add($isCustomer ? '' : $social, 'Review QR', 'reviews.qr', 'star', 'reviews.qr');
        }
        if ($isCustomer) {
            $add('', 'Reports', 'reports.monthly', 'report', 'reports.*');
        }
        if ($publishes) {
            $add(['Marketing', 'Meta Ads'], 'Ads', 'ads.index', 'play', ['ads.index', 'ads.create']);
            $add(['Marketing', 'Meta Ads'], 'Audiences', 'ads.audiences', 'users', 'ads.audiences*');
            $add(['Marketing', 'Meta Ads'], 'Pixel', 'ads.pixel', 'search', 'ads.pixel*');
        }

        // Leaderboard is not in the menu (owner's rule); the page stays, Home's "My points" card opens it
        if ($user->isAdmin()) {
            $add('Team', 'Attendance', 'admin.attendance.index', 'calendar', 'admin.attendance.*');
            $add('Team', 'Daily tasks', 'admin.daily-tasks.index', 'check', 'admin.daily-tasks.*');
        }
        if ($user->isAdmin()) {
            $add('Accounts', 'Billing', 'admin.billing.index', 'report', 'admin.billing.*');
            $add('Accounts', 'Packages', 'admin.packages.index', 'tag', 'admin.packages.*');
            $add('Accounts', 'Salary', 'admin.salary.index', 'users', 'admin.salary.*');
            $add('Accounts', 'Expenses', 'admin.expenses.index', 'clipboard', 'admin.expenses.*');
        }
        if ($user->hasPermission(Permission::ManageUsers)) {
            $add('Settings', 'Users', 'admin.users.index', 'users', 'admin.users.*');
        }
        if ($user->isAdmin()) {
            $add('Settings', 'Roles', 'admin.roles.index', 'shield', 'admin.roles.*');
            $add('Settings', 'Facebook / IG', 'admin.meta.index', 'send', 'admin.meta.*');
            $add('Settings', 'Google Business', 'admin.google.index', 'building', 'admin.google.*');
            $add('Settings', 'WhatsApp', 'admin.whatsapp.settings', 'phone', 'admin.whatsapp.*');
            $add('Settings', 'Review templates', 'admin.review-templates.index', 'star', 'admin.review-templates.*');
            $add('Settings', 'Problem log', 'admin.problems.index', 'clipboard', 'admin.problems.*', Problem::open()->count());
            $add('Settings', 'Storage', 'admin.storage.index', 'folder', 'admin.storage.*');
            $add('Settings', 'Payments', 'admin.payments.index', 'banknotes', 'admin.payments.*');
        }

        // Section order (the Customer's Reports and Review QR join the top items)
        $order = array_flip(array_keys(self::SECTIONS));

        return collect($items)->sortBy(fn ($i, $at) => [$order[$i['group']], $at])->values()->all();
    }

    /**
     * Sections for the sidebar and the "More" sheet: name, icon, items, total badge, whether the open page is in it,
     * and its items split by sub heading ('' = none; Marketing has Social Media and Meta Ads)
     */
    public static function sections(User $user): array
    {
        return collect(self::items($user))->groupBy('group')->map(fn ($items, $name) => [
            'name' => $name,
            'icon' => self::SECTIONS[$name] ?? null,
            'items' => $items->all(),
            'subs' => $items->groupBy('sub')->all(),
            'badge' => $items->sum(fn ($i) => $i['badge'] ?? 0),
            'on' => $items->contains(fn ($i) => request()->routeIs(...(array) $i['active'])),
        ])->values()->all();
    }

    /** Phone tab bar: Home + the 3 most used for this role (the rest live under "More") */
    public static function primary(User $user): array
    {
        $items = collect(self::items($user))->keyBy('route');
        // Sales Executive: Home, My Leads, Follow-ups, Chat (the CRM tabs appear once those pages are built); Leaderboard is under More
        if ($user->isSalesExecutive()) {
            $tabs = ['dashboard', ...array_keys(self::SALES_PAGES), 'chat.index'];

            return $items->only($tabs)->sortBy(fn ($i, $route) => array_search($route, $tabs, true))->values()->all();
        }
        $work = $user->role->isCreator() ? 'tasks.index' : 'contents.index';
        $second = $user->role === Role::Client || $user->role->isCreator() ? 'calendars.index' : 'schedule';
        // Admin / Ops: WhatsApp instead of Schedule (when they have the WhatsApp inbox)
        if (in_array($user->role, [Role::Admin, Role::Manager], true) && $items->has('whatsapp.index')) {
            $second = 'whatsapp.index';
        }
        $tabs = $second === 'whatsapp.index' ? ['dashboard', $work, $second, 'chat.index'] : ['dashboard', $second, $work, 'chat.index'];

        return $items->only($tabs)->sortBy(fn ($i, $route) => array_search($route, $tabs, true))->values()->all();
    }
}
