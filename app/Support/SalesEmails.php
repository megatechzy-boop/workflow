<?php

namespace App\Support;

use App\Enums\Permission;
use App\Enums\Role;
use App\Mail\SalesMessage;
use App\Models\Lead;
use App\Models\SalesEmail;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Sales > Email: the shared sales@ mailbox. mail:sales (every 2 minutes) saves new Inbox mails and tells the team;
 * the team replies / writes from the app (sent as sales@, signed with the sender's name, copied to the Sent folder).
 * Mails are matched to a lead by its email address; one conversation per address.
 */
class SalesEmails
{
    /** Saves new Inbox mails; returns how many */
    public static function sync(): int
    {
        if (! SalesMailbox::ready()) {
            return 0;
        }
        $last = (int) SalesEmail::where('direction', 'in')->max('uid');
        $saved = 0;
        foreach (app(SalesMailbox::class)->fetchAfter($last) as $mail) {
            if (SalesEmail::where('uid', $mail['uid'])->exists() || ! $mail['from_email']) {
                continue;
            }
            $lead = self::leadFor($mail['from_email']);
            $email = SalesEmail::create([
                'direction' => 'in', 'uid' => $mail['uid'], 'message_id' => $mail['message_id'],
                'contact_email' => $mail['from_email'], 'contact_name' => $mail['from_name'], 'from_email' => $mail['from_email'],
                'to' => $mail['to'], 'cc' => $mail['cc'], 'subject' => Str::limit((string) $mail['subject'], 250, ''),
                'body' => $mail['body'], 'lead_id' => $lead?->id, 'sent_at' => $mail['date'],
            ]);
            $files = [];
            foreach ($mail['attachments'] as $file) {
                $name = self::safeName($file['name']);
                if ($file['content'] === null) {
                    $files[] = ['name' => $name, 'path' => null, 'size' => $file['size']]; // too big: open it in webmail
                    continue;
                }
                $path = "sales-mail/{$email->id}/".Str::random(6).'-'.$name;
                Storage::disk('local')->put($path, $file['content']);
                $files[] = ['name' => $name, 'path' => $path, 'size' => $file['size']];
            }
            $files && $email->update(['attachments' => $files]);
            $lead?->log('email', 'Email received: '.($email->subject ?: '(no subject)'));

            $who = $email->contact_name ?: $email->contact_email;
            Notify::send(self::people($lead), 'New email from '.$who.($lead ? ' (lead)' : ''),
                Str::limit(($email->subject ?: '(no subject)').' · '.preg_replace('/\s+/', ' ', $email->body), 140),
                route('crm.email.show', ['address' => $email->contact_email]), false);
            $saved++;
        }

        return $saved;
    }

    /**
     * Send from sales@ (a reply when $replyTo is given). The text is signed with the sender's name.
     *
     * @param  array<int, UploadedFile>  $uploads
     */
    public static function send(User $by, string $to, string $subject, string $body, array $uploads = [], ?SalesEmail $replyTo = null): SalesEmail
    {
        throw_unless(SalesMailbox::ready(), RuntimeException::class, 'The sales@ mailbox is not set up yet (SALES_MAIL_PASSWORD in the server .env).');
        $to = strtolower(trim($to));
        $messageId = Str::uuid().'@'.Str::after((string) config('services.sales_mail.username'), '@');
        $text = rtrim($body)."\n\n-- \n{$by->name}\n".config('business.name')."\n".config('services.sales_mail.username');

        $folder = 'sales-mail/out-'.Str::random(10);
        $files = collect($uploads)->map(function (UploadedFile $file) use ($folder) {
            $name = self::safeName($file->getClientOriginalName());

            return ['name' => $name, 'path' => $file->storeAs($folder, $name, 'local'), 'size' => $file->getSize()];
        })->values()->all();

        $sent = Mail::mailer('sales')->send(new SalesMessage($to, $subject, $text, $files, $messageId, $replyTo?->message_id));

        $lead = $replyTo?->lead ?? self::leadFor($to);
        $email = SalesEmail::create([
            'direction' => 'out', 'message_id' => $messageId, 'contact_email' => $to,
            'contact_name' => $replyTo?->contact_name ?? $lead?->name, 'from_email' => strtolower((string) config('services.sales_mail.username')),
            'to' => [$to], 'subject' => Str::limit($subject, 250, ''), 'body' => $text, 'attachments' => $files ?: null,
            'lead_id' => $lead?->id, 'user_id' => $by->id, 'sent_at' => now(), 'read_at' => now(),
        ]);
        $lead?->log('email', 'Email sent: '.$subject, $by);

        // A copy in the mailbox's Sent folder, so webmail / the phone show it too (never fails the send)
        if ($sent) {
            try {
                app(SalesMailbox::class)->appendSent($sent->toString());
            } catch (Throwable $e) {
                ProblemLog::record('background', 'Sales email: not copied to Sent', Str::limit($e->getMessage(), 300), null, $by->id, 'sales-mail-sent');
            }
        }

        return $email;
    }

    /** The lead with this email address (the main one, not a duplicate) */
    public static function leadFor(string $email): ?Lead
    {
        return $email ? Lead::primary()->whereRaw('lower(email) = ?', [strtolower($email)])->latest('id')->first() : null;
    }

    /** Who is told of a new mail: a lead's own Sales Executive + the Admins; any other mail, everyone with "Sales email" */
    public static function people(?Lead $lead = null): Collection
    {
        $all = User::where('is_active', true)->where('role', '!=', Role::Client)->get()
            ->filter(fn (User $u) => $u->hasPermission(Permission::SalesEmail));

        return $lead?->assigned_to ? $all->filter(fn (User $u) => $u->isAdmin() || $u->id === $lead->assigned_to)->values() : $all->values();
    }

    private static function safeName(string $name): string
    {
        $base = Str::slug(pathinfo($name, PATHINFO_FILENAME)) ?: 'file';
        $ext = preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($name, PATHINFO_EXTENSION)));

        return Str::limit($base, 80, '').($ext ? '.'.$ext : '');
    }
}
