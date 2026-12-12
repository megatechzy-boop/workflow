<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WhatsApp message templates, made and sent for review from Settings > WhatsApp (Meta reviews them, usually in minutes).
 * The app's own sends use the READY templates by name; they are worded as Utility (no offer, no link) so Meta
 * charges the low Utility price, but Meta decides the category and may make one Marketing.
 */
class WhatsAppTemplates
{
    public const WELCOME = 'lead_welcome';

    public const REMINDER = 'follow_up_reminder';

    public const BILL = 'bill_document';

    public const PAYMENT = 'payment_reminder';

    /** @return array<string, array{label: string, category: string, header: ?string, body: string, examples: array<int, string>}> */
    public static function ready(): array
    {
        $biz = config('business.name');

        return [
            self::WELCOME => ['label' => 'Welcome to a new lead', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, thank you for your enquiry with {$biz} about {{2}}. We have received it and our team will call you within 24 hours. Reply here if you want to add anything.",
                'examples' => ['Asha', 'social media marketing']],
            self::REMINDER => ['label' => 'Follow-up reminder', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, this is a reminder of your {{2}} with {$biz} on {{3}} about {{4}}. Reply here to confirm or to pick another time.",
                'examples' => ['Asha', 'call', '12 Dec, 11:00 am', 'social media marketing']],
            self::BILL => ['label' => 'Invoice / receipt PDF', 'category' => 'UTILITY', 'header' => 'DOCUMENT',
                'body' => "Hi {{1}}, please find attached your {{2}} no. {{3}} from {$biz} for {{4}}. Reply here if you have any question.",
                'examples' => ['Sunrise Yoga', 'invoice', 'A00324', 'Rs. 15,000']],
            self::PAYMENT => ['label' => 'Payment reminder', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, this is a reminder that invoice {{2}} from {$biz} for {{3}} is due on {{4}}. If you have already paid, please ignore this message. Reply here if you have any question.",
                'examples' => ['Sunrise Yoga', 'A00324', 'Rs. 15,000', '15 Dec 2026']],
        ];
    }

    /** Every template of the WhatsApp account with its review status (not cached: Settings page only) */
    public static function all(): array
    {
        $response = WhatsApp::graph()->get(WhatsApp::url('/'.config('services.whatsapp.waba_id').'/message_templates'), [
            'limit' => 100, 'fields' => 'name,language,category,status,rejected_reason,components',
        ]);
        WhatsApp::fail($response);

        return collect($response->json('data') ?? [])->map(fn ($t) => [
            'name' => $t['name'], 'language' => $t['language'] ?? '', 'category' => $t['category'] ?? '', 'status' => $t['status'] ?? '',
            'reason' => ($t['rejected_reason'] ?? 'NONE') === 'NONE' ? null : $t['rejected_reason'],
            'body' => (string) (collect($t['components'] ?? [])->firstWhere('type', 'BODY')['text'] ?? ''),
            'header' => collect($t['components'] ?? [])->firstWhere('type', 'HEADER')['format'] ?? null,
        ])->sortBy('name')->values()->all();
    }

    /**
     * Send a template to Meta for review.
     *
     * @param  array<int, string>  $examples  sample values for {{1}}, {{2}}… (Meta needs them to review)
     */
    public static function create(string $name, string $category, string $body, array $examples, ?string $header = null, string $language = 'en'): void
    {
        $components = [];
        if ($header === 'DOCUMENT') {
            $components[] = ['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => [self::uploadSample()]]];
        }
        $body = ['type' => 'BODY', 'text' => $body];
        if ($examples) {
            $body['example'] = ['body_text' => [array_values($examples)]];
        }
        $components[] = $body;

        WhatsApp::fail(WhatsApp::graph()->post(WhatsApp::url('/'.config('services.whatsapp.waba_id').'/message_templates'), [
            'name' => $name, 'language' => $language, 'category' => $category, 'components' => $components,
        ]));
        WhatsApp::templates(true);
    }

    public static function delete(string $name): void
    {
        WhatsApp::fail(WhatsApp::graph()->delete(WhatsApp::url('/'.config('services.whatsapp.waba_id').'/message_templates?name='.rawurlencode($name))));
        WhatsApp::templates(true);
    }

    /** The approved template with this name, or null (not made yet, in review, or rejected) */
    public static function approved(string $name): ?array
    {
        return collect(rescue(fn () => WhatsApp::templates(), [], true))->firstWhere('name', $name);
    }

    /** Meta needs a sample file for a PDF header: a one-page PDF, sent with the resumable upload API */
    private static function uploadSample(): string
    {
        $pdf = self::samplePdf();
        $token = (string) config('services.whatsapp.token');
        $session = Http::withToken($token)->timeout(60)->post(WhatsApp::url('/'.config('services.meta.app_id').'/uploads').'?'.http_build_query([
            'file_name' => 'sample-invoice.pdf', 'file_length' => strlen($pdf), 'file_type' => 'application/pdf',
        ]));
        WhatsApp::fail($session);
        $upload = Http::withHeaders(['Authorization' => 'OAuth '.$token, 'file_offset' => '0'])->timeout(60)
            ->withBody($pdf, 'application/pdf')->post(WhatsApp::url('/'.$session->json('id')));
        WhatsApp::fail($upload);

        return (string) ($upload->json('h') ?? throw new RuntimeException('Meta did not take the sample PDF.'));
    }

    private static function samplePdf(): string
    {
        $text = 'Sample invoice - '.config('business.name');
        $stream = "BT /F1 18 Tf 72 760 Td ({$text}) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
