<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\SalesEmail;
use App\Support\SalesEmails;
use App\Support\SalesMailbox;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Sales > Email: the shared sales@ inbox, one conversation per email address (App\Support\SalesEmails) */
class SalesEmailController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $match = fn ($q) => $q->when($search, fn ($w) => $w->where(fn ($x) => $x->where('contact_email', 'like', "%$search%")
            ->orWhere('contact_name', 'like', "%$search%")->orWhere('subject', 'like', "%$search%")));

        $conversations = SalesEmail::with('lead:id,name', 'user:id,name')
            ->whereIn('id', $match(SalesEmail::selectRaw('max(id)'))->groupBy('contact_email'))
            ->orderByDesc('sent_at')->paginate(30)->withQueryString();
        $unread = SalesEmail::where('direction', 'in')->whereNull('read_at')
            ->whereIn('contact_email', $conversations->pluck('contact_email'))->groupBy('contact_email')
            ->selectRaw('contact_email, count(*) as n')->pluck('n', 'contact_email');

        return view('crm.email.index', ['conversations' => $conversations, 'unread' => $unread, 'search' => $search, 'ready' => SalesMailbox::ready()]);
    }

    public function show(Request $request, string $address): View
    {
        $address = strtolower($address);
        $mails = SalesEmail::with('user:id,name')->where('contact_email', $address)->orderBy('sent_at')->orderBy('id')->get();
        SalesEmail::where('contact_email', $address)->where('direction', 'in')->whereNull('read_at')->update(['read_at' => now()]);
        $lastIn = $mails->where('direction', 'in')->last();
        $lead = SalesEmails::leadFor($address);

        return view('crm.email.show', [
            'address' => $address, 'mails' => $mails, 'replyTo' => $lastIn,
            'name' => $mails->whereNotNull('contact_name')->last()?->contact_name ?? $lead?->name,
            'lead' => $lead && Lead::visibleTo($request->user())->whereKey($lead->id)->exists() ? $lead : null,
            'subject' => self::reSubject($mails->last()?->subject), 'ready' => SalesMailbox::ready(),
        ]);
    }

    public function create(Request $request): View
    {
        $lead = $request->integer('lead') ? Lead::visibleTo($request->user())->find($request->integer('lead')) : null;

        return view('crm.email.create', ['to' => $lead?->email ?? (string) $request->query('to'), 'lead' => $lead, 'ready' => SalesMailbox::ready()]);
    }

    public function send(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'to' => ['required', 'email', 'max:190'],
            'subject' => ['required', 'string', 'max:200'],
            'body' => ['required', 'string', 'max:20000'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['file', 'max:10240'],
            'reply_to' => ['nullable', 'integer', 'exists:sales_emails,id'],
        ]);
        try {
            $email = SalesEmails::send($request->user(), $data['to'], $data['subject'], $data['body'], $request->file('files', []),
                isset($data['reply_to']) ? SalesEmail::find($data['reply_to']) : null);
        } catch (Throwable $e) {
            report($e);

            return back()->withInput()->withErrors(['body' => 'Not sent: '.$e->getMessage()]);
        }

        return redirect()->route('crm.email.show', ['address' => $email->contact_email])->with('status', 'Email sent to '.$email->contact_email.'.');
    }

    public function file(SalesEmail $email, int $index): StreamedResponse
    {
        $file = $email->attachments[$index] ?? null;
        abort_unless($file && $file['path'] && Storage::disk('local')->exists($file['path']), 404);

        return Storage::disk('local')->download($file['path'], $file['name']);
    }

    private static function reSubject(?string $subject): string
    {
        $subject = trim((string) $subject);

        return $subject === '' ? '' : (preg_match('/^re:/i', $subject) ? $subject : 'Re: '.$subject);
    }
}
