<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * WhatsApp message templates, made and sent for review from Settings > WhatsApp (Meta reviews them, usually in minutes).
 * The app's own sends use the READY templates by name (the sales ones are sent by hand from the chat); they are worded as Utility (no offer, no link) so Meta
 * charges the low Utility price, but Meta decides the category and may make one Marketing.
 */
class WhatsAppTemplates
{
    public const WELCOME = 'lead_welcome';

    public const REMINDER = 'follow_up_reminder';

    public const BILL = 'bill_document';

    public const BILL_PAY = 'bill_with_payment'; // invoice PDF + free UPI + the card / netbanking link

    public const PAYMENT = 'payment_reminder';

    // Sales team's templates (sent by hand from the WhatsApp chat)
    public const MISSED_CALL = 'missed_call';

    public const PACKAGES = 'package_details';

    public const PROPOSAL = 'sales_proposal';

    public const MEETING = 'meeting_confirmed';

    public const NO_REPLY = 'enquiry_follow_up';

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
            // Sales
            self::MISSED_CALL => ['label' => 'Missed call', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, we tried calling you from {$biz} about {{2}} but could not reach you. Please tell us a good time to call, or reply here.",
                'examples' => ['Asha', 'social media marketing']],
            self::PACKAGES => ['label' => 'Package details (PDF)', 'category' => 'UTILITY', 'header' => 'DOCUMENT',
                'body' => "Hi {{1}}, as discussed, please find attached the {$biz} packages for {{2}}. Reply here if you have any question.",
                'examples' => ['Asha', 'social media marketing']],
            self::PROPOSAL => ['label' => 'Proposal (PDF)', 'category' => 'UTILITY', 'header' => 'DOCUMENT',
                'body' => "Hi {{1}}, please find attached our proposal for {{2}}. It is valid till {{3}}. Reply here to discuss or confirm.",
                'examples' => ['Asha', 'social media marketing', '31 Dec 2026']],
            self::MEETING => ['label' => 'Meeting confirmed', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, your meeting with {$biz} is confirmed for {{2}} at {{3}}. Reply here if you need to change it.",
                'examples' => ['Asha', '16 Dec, 11:00 am', 'our office, Pune']],
            self::NO_REPLY => ['label' => 'No reply follow-up', 'category' => 'UTILITY', 'header' => null,
                'body' => "Hi {{1}}, we are checking on your enquiry with {$biz} about {{2}}. Are you still interested? Reply YES and we will call you.",
                'examples' => ['Asha', 'social media marketing']],
            self::BILL_PAY => ['label' => 'Invoice PDF with ways to pay', 'category' => 'UTILITY', 'header' => 'DOCUMENT',
                'body' => "Hi {{1}}, your invoice {{2}} from {$biz} for {{3}} is attached, due on {{4}}.\n\n"
                    ."*FREE:* pay by UPI to {{5}} or scan the QR code in the PDF.\n\n"
                    ."*Card / netbanking:* pay here {{6}} . A payment company charge may be added and is shown before you pay.\n\n"
                    .'Reply here if you have any question.',
                'examples' => ['Sunrise Yoga', 'A00324', 'Rs. 15,000', '15 Dec 2026', 'business@upi', url('/pay/324?signature=abc123')]],
        ] + ClientWhatsApp::readyTemplates();
    }

    /**
     * What the team sees when sending by hand: name of the message, when to use it and a plain name + example per blank.
     * fields: [label, example, true = filled with the chat's name]. A template not listed here shows Meta's own samples.
     */
    private const GUIDE = [
        'lead_welcome' => ['Welcome to a new lead', 'A new enquiry came in. Website and hand-added leads get it by themselves.', [
            ["Client's name", 'Asha', true], ['Service they asked about', 'social media marketing']]],
        'missed_call' => ['Missed call', 'You called and the lead did not pick up.', [
            ["Client's name", 'Asha', true], ['Service they asked about', 'social media marketing']]],
        'sales_proposal' => ['Proposal (PDF)', 'Send the proposal or quotation. Attach the PDF.', [
            ["Client's name", 'Asha', true], ['Service', 'social media marketing'], ['Valid till', '31 Dec 2026']]],
        'meeting_confirmed' => ['Meeting confirmed', 'A meeting is fixed with the lead.', [
            ["Client's name", 'Asha', true], ['Date and time', '16 Dec, 11:00 am'], ['Place or link', 'our office, Pune']]],
        'enquiry_follow_up' => ['No reply follow-up', 'The lead has not answered for some days.', [
            ["Client's name", 'Asha', true], ['Service they asked about', 'social media marketing']]],
        'package_details' => ['Package details (PDF)', 'After a call, when the lead asks for the packages on WhatsApp. Attach the packages PDF.', [
            ["Client's name", 'Asha', true], ['Service they want', 'social media marketing']]],
        'follow_up_reminder' => ['Call / meeting reminder', 'Before a call or meeting that is fixed with the lead.', [
            ["Client's name", 'Asha', true], ['Call or meeting', 'call'], ['Date and time', '15 Dec, 11:00 am'], ['What it is about', 'social media marketing']]],
        'payment_reminder' => ['Payment reminder', 'A bill is not paid yet. The app also sends it by itself around the due date.', [
            ["Client's name", 'Sunrise Yoga', true], ['Invoice number', 'A00324'], ['Amount to pay', 'Rs. 15,000'], ['Due date', '15 Dec 2026']]],
        'bill_document' => ['Invoice / receipt (PDF)', 'Easier from the bill itself: Accounts > the bill > Send on WhatsApp.', [
            ["Client's name", 'Sunrise Yoga', true], ['Invoice or payment receipt', 'invoice'], ['Its number', 'A00324'], ['Amount', 'Rs. 15,000']]],
        'bill_with_payment' => ['Invoice with ways to pay (PDF)', 'Easier from the bill itself: Accounts > the bill > Send on WhatsApp fills everything.', [
            ["Client's name", 'Sunrise Yoga', true], ['Invoice number', 'A00324'], ['Amount to pay', 'Rs. 15,000'], ['Due date', '15 Dec 2026'],
            ['Your UPI ID', 'business@upi'], ["The bill's payment link", 'https://workflow.megatechzy.com/pay/…']]],
        'content_approval' => ['Posts ready for approval', 'The client has to approve a calendar or posts in the app.', [
            ["Client's name", 'Asha', true], ['What is ready', 'the January content calendar'], ['Brand', 'Sunrise Yoga']]],
        'content_needed' => ['Ask for photos / details', 'You need something from the client to make the posts.', [
            ["Client's name", 'Asha', true], ['What you need', '5 photos of your studio'], ['By which date', '15 Dec 2026']]],
        'onboarding_form' => ['Onboarding form link', 'A new client has to fill the onboarding form. Copy the link from Clients > Edit.', [
            ["Client's name", 'Asha', true], ['Form link', 'https://workflow.megatechzy.com/onboarding/…']]],
        'monthly_report' => ['Monthly report (PDF)', 'The report of the month is ready. Attach the PDF.', [
            ["Client's name", 'Asha', true], ['Month', 'December 2026'], ['Brand', 'Sunrise Yoga']]],
    ];

    /**
     * @param  array  $template  one of WhatsApp::templates()
     * @return array{label: string, when: string, fields: array<int, array{label: string, example: string, name: bool}>}
     */
    public static function guide(array $template): array
    {
        [$label, $when, $known] = self::GUIDE[$template['name']] ?? [str($template['name'])->replace('_', ' ')->ucfirst()->toString(), '', []];
        $fields = [];
        for ($i = 0; $i < $template['params']; $i++) {
            $fields[] = ['label' => $known[$i][0] ?? 'Blank '.($i + 1), 'example' => $known[$i][1] ?? $template['examples'][$i] ?? '', 'name' => $known[$i][2] ?? false];
        }

        return compact('label', 'when', 'fields');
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
