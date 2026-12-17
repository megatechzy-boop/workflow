<?php

use Illuminate\Foundation\Inspiring;
use App\Models\MetaPost;
use App\Models\Task;
use App\Models\GoogleAccount;
use App\Support\GbpPublisher;
use App\Support\GbpReviews;
use App\Support\LeadIntake;
use App\Support\MetaInbox;
use App\Support\MetaPublisher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// 9 am task digest. On cPanel run once a day via cron: php artisan tasks:remind
Artisan::command('tasks:remind', function () {
    $this->info(Task::sendDeadlineReminders().' member(s) got their task list.');
})->purpose('Email each member one list of tasks overdue, due today or due tomorrow');

// Scheduled as callbacks (in the same PHP process): the host disables proc_open, which Schedule::command needs
Schedule::call(fn () => Artisan::call('tasks:remind'))->name('tasks-remind')->dailyAt('09:00');

// 9:30 am: the Admin gets the daily tasks missed on the last working day (none missed = no message)
Artisan::command('daily-tasks:missed', function () {
    $this->info(\App\Support\DailyTasks::sendMissedSummary().' person(s) missed daily tasks.');
})->purpose('Tell the Admin which daily tasks were not ticked on the last working day');
Schedule::call(fn () => Artisan::call('daily-tasks:missed'))->name('daily-tasks-missed')->dailyAt('09:30')->when(fn () => ! today()->isSunday());

// Facebook / Instagram posts queued from approved content (Instagram videos need a few checks)
Artisan::command('meta:publish', function () {
    $posts = MetaPost::whereIn('status', ['queued', 'processing'])
        ->where(fn ($q) => $q->whereNull('publish_at')->orWhere('publish_at', '<=', now()))
        ->with('content', 'page')->orderBy('id')->limit(10)->get();
    $posts->each(fn ($post) => MetaPublisher::process($post));
    $this->info($posts->count().' post(s) processed.');
})->purpose('Send queued Facebook / Instagram posts');
Schedule::call(fn () => Artisan::call('meta:publish'))->name('meta-publish')->everyMinute()->withoutOverlapping();

// New comments on our posts + new lead-form leads
Artisan::command('meta:sync', function () {
    $this->info(MetaInbox::syncComments().' comment(s), '.MetaInbox::syncLeads().' lead(s) added.');
})->purpose('Fetch new Facebook / Instagram comments and leads');
Schedule::call(fn () => Artisan::call('meta:sync'))->name('meta-sync')->everyTenMinutes()->withoutOverlapping();

// 9 am: tell the team + Customer which Meta leads have a follow-up today (or a missed one)
Artisan::command('leads:followups', function () {
    $this->info(MetaInbox::remindFollowUps().' lead follow-up(s) due.');
})->purpose('Remind about Meta lead follow-ups due today');
Schedule::call(fn () => Artisan::call('leads:followups'))->name('leads-followups')->dailyAt('09:00');

// 9 am: CRM (Mega Techzy's own leads): each person's follow-ups due today + missed; Admin hears the team's missed ones
Artisan::command('crm:followups', function () {
    $this->info(LeadIntake::remindFollowUps().' person(s) reminded.');
})->purpose('Remind about CRM follow-ups due today or missed');
Schedule::call(fn () => Artisan::call('crm:followups'))->name('crm-followups')->dailyAt('09:00');

// DPDP: leads older than 2 years (last enquiry) are deleted, unless they became a client (see LeadIntake::deleteOld)
Artisan::command('crm:delete-old', function () {
    $this->info(LeadIntake::deleteOld().' old lead(s) deleted.');
})->purpose('Delete CRM leads 2 years after the last enquiry (not clients)');
Schedule::call(fn () => Artisan::call('crm:delete-old'))->name('crm-delete-old')->dailyAt('03:30');

// Google reviews: new ones every 15 minutes (rules in GbpReviews), due auto replies every minute
Artisan::command('gbp:reviews', function () {
    if (! GoogleAccount::current()) {
        return $this->info('Google is not connected.');
    }
    $this->info(GbpReviews::syncAll().' new review(s).');
})->purpose('Fetch new Google reviews and apply the reply rules');
Schedule::call(fn () => Artisan::call('gbp:reviews'))->name('gbp-reviews')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('gbp:replies', function () {
    $this->info(GbpReviews::sendDue().' auto reply(s) sent.');
})->purpose('Send Google review auto replies that are due');
Schedule::call(fn () => Artisan::call('gbp:replies'))->name('gbp-replies')->everyMinute()->withoutOverlapping();

// 1st of the month, 9 am: monthly bills (package + last month's ad spend + previous balance), not sent: the Admin checks and sends
Artisan::command('billing:monthly', function () {
    $month = Carbon\CarbonImmutable::now()->startOfMonth();
    $made = App\Support\Billing::makeMonthly($month);
    if ($made) {
        App\Support\Notify::send(App\Models\User::where('role', App\Enums\Role::Admin)->get(), 'Bills ready to send',
            "$made monthly ".str('bill')->plural($made).' for '.$month->format('F').' are made. Check them (add ad spend or extras), then send.',
            route('admin.billing.index', ['month' => $month->format('Y-m')]));
    }
    $this->info("$made bill(s) made.");
})->purpose('Make this month\'s client bills (not sent yet)');
Schedule::call(fn () => Artisan::call('billing:monthly'))->name('billing-monthly')->monthlyOn(1, '09:00');

// 10 am: payment reminders to Customers (2 days before the due date, on it, then every 3 days while overdue) + Admin summary
Artisan::command('billing:reminders', function () {
    $this->info(App\Support\Billing::remind().' bill reminder(s) sent.');
})->purpose('Remind Customers about unpaid bills');
Schedule::call(fn () => Artisan::call('billing:reminders'))->name('billing-reminders')->dailyAt('10:00');

// Sales > Email: new mails of the shared sales@ Inbox (App\Support\SalesEmails), every 2 minutes
Artisan::command('mail:sales', function () {
    $this->info(App\Support\SalesEmails::sync().' new sales email(s).');
})->purpose('Fetch new mails of the shared sales@ mailbox');
Schedule::call(function () {
    try {
        Artisan::call('mail:sales');
    } catch (Throwable $e) { // mailbox down / password changed: Settings > Problem log, once per problem
        App\Support\ProblemLog::record('background', 'Sales email: inbox not read', mb_substr($e->getMessage(), 0, 300), null, null, 'sales-mail-sync');
    }
})->name('mail-sales')->everyTwoMinutes()->withoutOverlapping();

// Clients' own WhatsApp (App\Support\ClientWhatsApp): bill, payment, published post, files, onboarding, report on the 5th,
// approval + Reel video reminders from 10 am. Never 22:00–09:00.
Artisan::command('whatsapp:clients', function () {
    $this->info(App\Support\ClientWhatsApp::run().' client WhatsApp message(s) sent.');
})->purpose('Send the WhatsApp messages the app sends to clients by itself');
Schedule::call(fn () => Artisan::call('whatsapp:clients'))->name('whatsapp-clients')->everyMinute()->withoutOverlapping();

// Cloudflare R2 / Backblaze B2 (rules in App\Support\StorageRules): files move from this server to where they belong. Every minute, at most ~45 s of moving per run; --seconds=0 for the first big move.
Artisan::command('storage:offload {--seconds=45}', function () {
    if (! App\Support\FileStore::r2Ready() && ! App\Support\FileStore::b2Ready()) {
        return $this->info('R2 / B2 keys are not in the .env: nothing moved.');
    }
    if (! Illuminate\Support\Facades\Cache::lock('storage-offload-run')->get(fn () => true)) {
        return $this->info('The every-minute job is moving files right now. Try again in a minute.');
    }
    App\Support\StorageRules::unpause(); // run by hand: try now
    [$up, $down, $failed] = App\Support\StorageRules::offload((int) $this->option('seconds'));
    if ($failed) {
        $this->error('Stopped at the first failed file; the every-minute job waits '.App\Support\StorageRules::PAUSE_MINUTES.' minutes. Reason: Settings > Problem log or storage/logs.');
    }
    $this->info("$up file(s) moved to the cloud, $down back to this server, $failed failed.");
})->purpose('Move brand files and published posts\' files to Cloudflare R2 / Backblaze B2');

// Brand files not pinned: deleted 60 days after upload (told 15 days before); posts' old versions 7 days after Published; R2 alert
Artisan::command('storage:cleanup', function () {
    foreach (App\Support\StorageRules::cleanup() as $what => $n) {
        $this->line(str_replace('_', ' ', $what).': '.(is_bool($n) ? ($n ? 'yes' : 'no') : $n));
    }
})->purpose('Delete old brand files and old post versions, warn when R2 is nearly full');
Schedule::call(fn () => Artisan::call('storage:cleanup'))->name('storage-cleanup')->dailyAt('03:45');

// Settings > Problem log keeps 30 days
Schedule::call(fn () => App\Support\ProblemLog::prune())->name('problems-prune')->dailyAt('03:30');

// GBP posts that are due (3 tries, then Failed + team alert)
Artisan::command('gbp:posts', function () {
    $this->info(GbpPublisher::publishDue().' GBP post(s) processed.');
})->purpose('Publish due Google Business Profile posts');
Schedule::call(fn () => Artisan::call('gbp:posts'))->name('gbp-posts')->everyMinute()->withoutOverlapping();

// One-time clean-up before go-live: removes test work data, keeps users, roles, permissions and clients.
// No SSH on cPanel, so it runs from a one-time cron; the marker file stops a left-over cron from wiping real data.
Artisan::command('data:clear-work {--force}', function () {
    $marker = 'work-data-cleared';
    if (Storage::disk('local')->exists($marker)) {
        $this->error('Already done on '.Storage::disk('local')->get($marker).'. Remove the cron job.');

        return 1;
    }
    if (! $this->option('force')) {
        $this->error('This deletes calendars, content, tasks, chat, notifications, points and assets. Run with --force.');

        return 1;
    }

    $tables = ['point_entries', 'tasks', 'content_comments', 'content_media', 'content_versions', 'contents',
        'calendar_reviews', 'calendar_items', 'calendars', 'chat_reads', 'chat_messages', 'assets', 'notifications'];
    Schema::withoutForeignKeyConstraints(fn () => DB::transaction(function () use ($tables) {
        foreach ($tables as $table) {
            $this->line($table.': '.DB::table($table)->delete().' deleted');
        }
    }));
    foreach (['contents', 'chat', 'assets'] as $dir) {
        Storage::disk('local')->deleteDirectory($dir);
    }
    Storage::disk('local')->put($marker, now()->toDateTimeString());
    $this->info('Done. Users, roles, permissions and clients kept.');
})->purpose('One-time: delete test work data, keep users, roles and clients');

// CRM step 2, read-only: leads that share a phone number and what the data migration will do with them (nothing is written)
Artisan::command('crm:duplicates-report', function () {
    $driver = DB::getDriverName();
    // Read-only session: any write by mistake fails instead of changing data
    if (in_array($driver, ['mysql', 'mariadb'], true)) {
        DB::statement('SET SESSION TRANSACTION READ ONLY');
    } elseif ($driver === 'sqlite') {
        DB::statement('PRAGMA query_only = ON');
    }
    DB::beginTransaction();
    try {
        $leads = App\Support\LeadDuplicates::leads();
        $groups = App\Support\LeadDuplicates::groups();
    } finally {
        DB::rollBack();
        $driver === 'sqlite' ? DB::statement('PRAGMA query_only = OFF') : DB::statement('SET SESSION TRANSACTION READ WRITE');
    }

    $marked = $groups->sum(fn ($g) => $g->count() - 1);
    $this->info('Duplicate leads report (read-only, phone numbers masked) — '.DB::connection()->getDatabaseName().', '.now()->format('d M Y H:i'));
    $this->line("Leads: {$leads->count()}  ·  with a usable number (10+ digits): ".$leads->whereNotNull('phone_key')->count()
        .'  ·  number too short to check: '.$leads->whereNull('phone_key')->count());
    $this->line("Numbers used by 2+ leads: {$groups->count()}  ·  leads that will be marked duplicate: $marked  ·  deleted: 0");
    if ($groups->isEmpty()) {
        return $this->info('No duplicates. The migration will only fill phone_key.');
    }

    $rows = [];
    foreach ($groups as $key => $group) {
        $keep = $group->first();
        foreach ($group as $i => $lead) {
            $rows[] = [
                $i === 0 ? App\Support\LeadDuplicates::mask($key) : '',
                $i === 0 ? 'KEEP' : "duplicate of #{$keep->id}",
                '#'.$lead->id, Illuminate\Support\Carbon::parse($lead->created_at)->format('d M Y'),
                Illuminate\Support\Str::limit($lead->name, 24), Illuminate\Support\Str::limit((string) $lead->business, 24),
                App\Models\Lead::STATUSES[$lead->status] ?? $lead->status, App\Support\LeadDuplicates::mask($lead->phone),
                $i === 0 ? '' : implode('; ', App\Support\LeadDuplicates::warnings($keep, $lead)),
            ];
        }
    }
    $this->table(['Number', 'Will be', 'Lead', 'Date', 'Name', 'Business', 'Status', 'As typed', 'Check'], $rows);
    $this->line('A duplicate is never deleted: it gets duplicate_of_id = the kept lead, phone_key stays empty, and its details are copied to the kept lead\'s history.');
})->purpose('Read-only: leads that share a phone number (what CRM step 2 will mark as duplicates)');

// Last in the file: callbacks run one after another, so the slow file moving never holds up the jobs above
Schedule::call(fn () => App\Support\StorageRules::offload())->name('storage-offload')->everyMinute()->withoutOverlapping(30);
