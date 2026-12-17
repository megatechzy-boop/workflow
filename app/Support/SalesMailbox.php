<?php

namespace App\Support;

use Carbon\Carbon;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Message;

/**
 * IMAP side of the shared sales@ mailbox: reads new Inbox mails (without marking them read, so phone / webmail keep
 * their own state) and puts the app's sent mails into its Sent folder. Tests swap this class for a fake.
 */
class SalesMailbox
{
    /** At most this many new mails per run (the next run takes the rest) */
    public const BATCH = 30;

    /** A bigger attachment is not saved in the app (it stays in webmail) */
    public const MAX_ATTACHMENT = 15 * 1024 * 1024;

    private ?Client $client = null;

    public static function ready(): bool
    {
        return (bool) (config('services.sales_mail.username') && config('services.sales_mail.password'));
    }

    /**
     * Inbox mails with a UID above $uid, oldest first.
     *
     * @return array<int, array{uid: int, message_id: ?string, from_email: string, from_name: ?string, to: array<int, string>, cc: array<int, string>,
     *     subject: ?string, body: string, date: Carbon, attachments: array<int, array{name: string, content: ?string, size: int}>}>
     */
    public function fetchAfter(int $uid): array
    {
        $messages = $this->client()->getFolderByName('INBOX')->query()->setFetchOrder('asc')->getByUidGreater($uid);

        return $messages->sortBy(fn (Message $m) => $m->getUid())->take(self::BATCH)->map(function (Message $m) {
            $from = $m->getFrom()->first();
            $html = (string) $m->getHTMLBody();
            $text = trim((string) $m->getTextBody()) ?: self::htmlToText($html);

            return [
                'uid' => (int) $m->getUid(),
                'message_id' => self::id((string) $m->getMessageId()),
                'from_email' => strtolower((string) ($from->mail ?? '')),
                'from_name' => ($from->personal ?? null) ?: null,
                'to' => collect($m->getTo()->toArray())->map(fn ($a) => strtolower((string) $a->mail))->filter()->values()->all(),
                'cc' => collect($m->getCc()->toArray())->map(fn ($a) => strtolower((string) $a->mail))->filter()->values()->all(),
                'subject' => ((string) $m->getSubject()) ?: null,
                'body' => $text,
                'date' => rescue(fn () => Carbon::instance($m->getDate()->toDate()), now(), false),
                'attachments' => $m->getAttachments()->map(fn ($a) => [
                    'name' => (string) ($a->getName() ?: 'file'),
                    'size' => (int) $a->getSize(),
                    'content' => $a->getSize() <= self::MAX_ATTACHMENT ? $a->getContent() : null,
                ])->values()->all(),
            ];
        })->values()->all();
    }

    /** Put a mail the app sent into the mailbox's Sent folder */
    public function appendSent(string $raw): void
    {
        $sent = collect($this->client()->getFolders(false))->first(fn ($f) => preg_match('/^(inbox[.\/])?sent( items| mail)?$/i', $f->path));
        $sent?->appendMessage($raw, ['\\Seen']);
    }

    private function client(): Client
    {
        if (! $this->client) {
            $this->client = (new ClientManager(['options' => ['fetch' => \Webklex\PHPIMAP\IMAP::FT_PEEK, 'soft_fail' => true]]))->make([
                'host' => config('services.sales_mail.host'), 'port' => config('services.sales_mail.imap_port'), 'encryption' => 'ssl',
                'validate_cert' => true, 'username' => config('services.sales_mail.username'),
                'password' => config('services.sales_mail.password'), 'protocol' => 'imap', 'timeout' => 30,
            ]);
            $this->client->connect();
        }

        return $this->client;
    }

    /** <abc@x.com> → abc@x.com */
    public static function id(?string $messageId): ?string
    {
        $id = trim((string) $messageId, " <>\t\r\n");

        return $id !== '' ? $id : null;
    }

    /** A mail with only an HTML part: plain text with its line breaks (the app never shows mail HTML) */
    public static function htmlToText(string $html): string
    {
        $html = preg_replace('#<(script|style|head)\b.*?</\1>#is', '', $html);
        $html = preg_replace('#<br\s*/?>|</(p|div|tr|li|h[1-6])>#i', "\n", (string) $html);
        $text = str_replace("\u{A0}", ' ', html_entity_decode(strip_tags((string) $html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $lines = array_map(fn ($line) => trim(preg_replace('/[ \t]+/', ' ', $line)), explode("\n", str_replace("\r", '', $text)));

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }
}
