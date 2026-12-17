<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/** A plain-text mail from the shared sales@ mailbox (Sales > Email) */
class SalesMessage extends Mailable
{
    /**
     * @param  array<int, array{name: string, path: string}>  $files  on the local disk
     */
    public function __construct(
        public string $toEmail,
        public string $subjectLine,
        public string $text,
        public array $files,
        public string $messageId,
        public ?string $inReplyTo = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(from: new Address(config('services.sales_mail.username'), config('services.sales_mail.name')),
            to: [$this->toEmail], subject: $this->subjectLine);
    }

    public function headers(): Headers
    {
        return new Headers(messageId: $this->messageId, references: array_filter([$this->inReplyTo]),
            text: $this->inReplyTo ? ['In-Reply-To' => '<'.$this->inReplyTo.'>'] : []);
    }

    public function content(): Content
    {
        return new Content(text: 'emails.sales-text', with: ['text' => $this->text]);
    }

    public function attachments(): array
    {
        return array_map(fn ($f) => Attachment::fromStorageDisk('local', $f['path'])->as($f['name']), $this->files);
    }
}
