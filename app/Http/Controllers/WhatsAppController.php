<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\SalesDocument;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppReply;
use App\Support\WhatsApp;
use App\Support\WhatsAppTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** Team inbox of the company WhatsApp number (Admins + people with the "WhatsApp inbox" permission) */
class WhatsAppController extends Controller
{
    private const FILE_RULES = ['file', 'max:16384', 'mimes:pdf,jpg,jpeg,png,webp,doc,docx,xls,xlsx'];

    /** The inbox; with ?list=1 (the open page asks every 10 seconds) only the chat rows, and only when they changed */
    public function index(Request $request): View|JsonResponse
    {
        $this->allow($request);
        $inbox = $this->inbox($request);
        if (! $request->boolean('list')) {
            return view('whatsapp.inbox', $inbox + ['chat' => null, 'ready' => WhatsApp::ready(), 'templates' => $this->templates()]);
        }
        $html = view('whatsapp._list', $inbox + ['active' => $request->integer('active')])->render();
        $sig = md5($html);

        return response()->json(['sig' => $sig, 'counts' => $inbox['counts']] + ($sig === $request->query('sig') ? [] : ['html' => $html]));
    }

    public function show(Request $request, WhatsAppChat $chat): View
    {
        $user = $this->allow($request, $chat);
        $chat->update(['unread' => 0]);
        $who = WhatsAppChat::people([$chat], $user)[$chat->id] ?? [];
        $crm = $user->hasPermission(Permission::CrmAccess);
        $name = \App\Support\WhatsAppSend::firstName((string) ($who['lead'] ?? null)?->name ?: (string) $chat->name);

        return view('whatsapp.inbox', $this->inbox($request) + ['chat' => $chat, 'messages' => $this->recent($chat, $request->integer('m')), 'templates' => $this->templates(),
            'ready' => WhatsApp::ready(), 'who' => $who, 'crm' => $crm, 'found' => $request->integer('m'),
            'replies' => WhatsAppReply::orderBy('title')->get()->map(fn ($r) => ['title' => $r->title, 'body' => str_replace('{name}', $name, $r->body)]),
            'documents' => $crm ? SalesDocument::orderBy('folder')->orderBy('title')->get() : collect(),
            'handlers' => $user->isSalesExecutive() ? null : $chat->handlers(),
            'leadPeople' => $crm && ! $who && $user->isAdmin() ? \App\Support\LeadIntake::people() : collect(),
            'notes' => $crm && ($who['lead'] ?? null) ? $who['lead']->activities()->with('user:id,name')->where('type', 'note')->limit(3)->get() : collect(),
            'bills' => ($who['client'] ?? null) && $user->isAdmin()
                ? Invoice::with('payments')->where('client_id', $who['client']->id)->whereNotNull('sent_at')->whereNull('paid_at')->whereNull('carried_to_id')->orderBy('due_date')->get()
                : null]);
    }

    /** The chat list with its filters, who each number is, and the counts on the filters */
    private function inbox(Request $request): array
    {
        $user = $request->user();
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:60'], 'show' => ['nullable', 'in:all,reply,unread,open,mine']]);
        $q = trim($filters['q'] ?? '');
        $digits = preg_replace('/\D+/', '', $q);
        $show = $filters['show'] ?? null;
        $only = fn ($query, ?string $show) => match ($show) {
            'reply' => $query->whereNotNull('waiting_since'),
            'mine' => $query->where('assigned_to', $user->id),
            'unread' => $query->where('unread', '>', 0),
            'open' => $query->where('last_inbound_at', '>', now()->subDay()),
            default => $query,
        };
        $inText = mb_strlen($q) >= 3; // a word of the messages too
        $chats = $only(WhatsAppChat::visibleTo($user), $show)->with(['lastMessage.user:id,name', 'handler:id,name'])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w->where('name', 'like', '%'.$q.'%')
                ->when(strlen($digits) >= 3, fn ($w) => $w->orWhere('wa_id', 'like', '%'.$digits.'%'))
                ->when($inText, fn ($w) => $w->orWhereIn('id', WhatsAppMessage::where('body', 'like', '%'.$q.'%')->select('whatsapp_chat_id')))))
            ->when($show === 'reply', fn ($query) => $query->orderBy('waiting_since')) // longest waiting first
            ->orderByDesc('last_message_at')->paginate(40)->withPath(route('whatsapp.index'))->appends(array_filter($filters));

        // the newest message with the searched words, per chat
        $hits = $inText ? WhatsAppMessage::whereIn('whatsapp_chat_id', $chats->pluck('id'))->where('body', 'like', '%'.$q.'%')
            ->orderBy('sent_at')->get(['id', 'whatsapp_chat_id', 'body', 'sent_at'])->keyBy('whatsapp_chat_id') : collect();

        return ['chats' => $chats, 'filters' => $filters, 'people' => WhatsAppChat::people($chats->items(), $user), 'hits' => $hits,
            'counts' => collect(['reply', 'unread', 'open', 'mine'])->mapWithKeys(fn ($s) => [$s => $only(WhatsAppChat::visibleTo($user), $s)->count()])->all()];
    }

    /** The chat screen asks every few seconds; the list is sent again only when something changed */
    public function poll(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $this->allow($request, $chat);
        $messages = $this->recent($chat, $request->integer('m'));
        $waiting = ['waiting' => $chat->waitingFor()];
        $sig = $messages->max('id').'-'.$messages->max('updated_at');
        if ($chat->unread) {
            $chat->update(['unread' => 0]);
        }

        return response()->json($sig === $request->query('sig') ? ['sig' => $sig] + $waiting : $waiting + ['sig' => $sig,
            'html' => view('whatsapp._messages', ['messages' => $messages])->render(),
            'window' => $chat->fresh()->windowEndsAt()?->toIso8601String()]);
    }

    public function send(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        $data = $request->validate(['text' => ['nullable', 'string', 'max:4000', 'required_without:file'], 'file' => array_merge(['nullable'], self::FILE_RULES)]);
        try {
            $data['file'] ?? null
                ? WhatsApp::sendFile($chat, $data['file'], $data['text'] ?? null, $user)
                : WhatsApp::sendText($chat, $data['text'], $user);
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['text' => $e->getMessage()]);
        }

        return $this->toChat($request, $chat);
    }

    /** Template to a chat whose 24-hour window is closed */
    public function template(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        return $this->sendTemplate($request, $chat);
    }

    /** "New WhatsApp": a template to a number (a first message must be a template) */
    public function newChat(Request $request): RedirectResponse
    {
        return $this->sendTemplate($request, null);
    }

    private function sendTemplate(Request $request, ?WhatsAppChat $chat): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        $data = $request->validate([
            'number' => [$chat ? 'nullable' : 'required', 'string', 'max:25'],
            'name' => ['nullable', 'string', 'max:80'],
            'template' => ['required', 'string', 'max:200'],
            'params' => ['nullable', 'array', 'max:10'],
            'params.*' => ['nullable', 'string', 'max:500'],
            'file' => array_merge(['nullable'], self::FILE_RULES),
        ]);
        $template = collect($this->templates())->firstWhere('key', $data['template']);
        if (! $template) {
            return back()->withInput()->withErrors(['template' => 'Pick an approved template (Meta may still be reviewing it).']);
        }
        $params = array_slice(array_values($data['params'] ?? []), 0, $template['params']);
        if (count(array_filter($params, fn ($p) => trim((string) $p) !== '')) < $template['params']) {
            return back()->withInput()->withErrors(['template' => 'Fill in: '.implode(', ', array_column(\App\Support\WhatsAppTemplates::guide($template)['fields'], 'label')).'.']);
        }
        if (! $chat) {
            $waId = WhatsAppChat::normalise($data['number']);
            if (strlen($waId) < 11 || strlen($waId) > 15) {
                return back()->withInput()->withErrors(['number' => 'Type the number with country code, e.g. 98908 40101 or +971 50 123 4567.']);
            }
            if ($user->isSalesExecutive() && ! \App\Models\Lead::visibleTo($user)->where('phone_key', substr($waId, -10))->exists()) {
                return back()->withInput()->withErrors(['number' => 'You can message only your own leads. Add this number as a lead first.']);
            }
            $chat = WhatsAppChat::firstOrCreate(['wa_id' => $waId], ['name' => $data['name'] ?? null]);
            $chat->is_phone_contact && $chat->update(['is_phone_contact' => false]); // the team chose to message this number: a business chat now
        }
        try {
            WhatsApp::sendTemplate($chat, $template, $params, $data['file'] ?? null, $user);
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['template' => $e->getMessage()]);
        }

        return redirect()->route('whatsapp.show', $chat)->with('status', 'Template sent.');
    }

    /** The lead page's WhatsApp button: the lead's chat in the inbox (made if new) */
    public function lead(Request $request, \App\Models\Lead $lead): RedirectResponse
    {
        $user = $this->allow($request);
        abort_unless(\App\Models\Lead::visibleTo($user)->whereKey($lead->id)->exists(), 404);
        try {
            $chat = \App\Support\WhatsAppSend::leadChat($lead);
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => $e->getMessage()]);
        }

        return redirect()->route('whatsapp.show', $chat);
    }

    public function media(Request $request, WhatsAppMessage $message): BinaryFileResponse
    {
        $this->allow($request, $message->chat);
        abort_unless($message->hasFile(), 404);
        try {
            $path = WhatsApp::mediaPath($message);
        } catch (Throwable $e) {
            report($e);
            abort(404, 'WhatsApp file is not available any more.');
        }
        $name = $message->file_name ?: 'whatsapp-'.$message->id.'.'.Str::afterLast($path, '.');

        return $request->boolean('download')
            ? response()->download(Storage::disk('local')->path($path), $name)
            : response()->file(Storage::disk('local')->path($path), ['Content-Type' => $message->mime ?: 'application/octet-stream']);
    }

    // ---- Admin > WhatsApp ---------------------------------------------------------------------------

    public function settings(): View
    {
        $info = null;
        $error = null;
        if (WhatsApp::ready()) {
            try {
                $info = WhatsApp::phoneInfo();
            } catch (Throwable $e) {
                $error = $e->getMessage();
            }
        }

        $templates = null;
        $templatesError = null;
        if (WhatsApp::ready()) {
            try {
                $templates = WhatsAppTemplates::all();
            } catch (Throwable $e) {
                $templatesError = $e->getMessage() === $error ? null : $e->getMessage();
            }
        }

        // Spend: this month and last month from Meta, and the automatic client messages of this month
        $spend = [];
        $spendError = null;
        if (WhatsApp::ready()) {
            foreach ([now()->toImmutable(), now()->toImmutable()->subMonthNoOverflow()] as $month) {
                try {
                    $spend[$month->format('F Y')] = \App\Support\WhatsAppSpend::month($month);
                } catch (Throwable $e) {
                    $spendError ??= $e->getMessage();
                }
            }
        }
        $perClient = \App\Support\WhatsAppSpend::perClient(now()->toImmutable(), $spend[now()->format('F Y')] ?? null);

        return view('admin.whatsapp', ['ready' => WhatsApp::ready(), 'info' => $info, 'error' => $error, 'templates' => $templates, 'templatesError' => $templatesError,
            'spend' => $spend, 'spendError' => $spendError, 'perClient' => $perClient,
            'readyTemplates' => WhatsAppTemplates::ready(), 'replies' => WhatsAppReply::orderBy('title')->get(), 'menu' => \App\Models\WhatsAppMenu::current(),
            'webhook' => route('whatsapp.webhook'), 'hasVerifyToken' => (bool) config('services.whatsapp.verify_token'),
            'appId' => config('services.meta.app_id'), 'signupConfig' => config('services.whatsapp.signup_config_id'),
            'chats' => WhatsAppChat::count(), 'lastIn' => WhatsAppMessage::where('direction', 'in')->max('sent_at')]);
    }

    /** Subscribe our app to the number's webhooks and ask for the phone's contacts + chat history */
    public function connect(Request $request): RedirectResponse
    {
        abort_unless(WhatsApp::ready(), 422, 'Put WHATSAPP_TOKEN, WHATSAPP_WABA_ID and WHATSAPP_PHONE_ID in the server .env first.');
        try {
            WhatsApp::subscribe();
            $sync = $request->boolean('sync') ? WhatsApp::requestSync() : [];
            WhatsApp::templates(true);
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => 'Meta said: '.$e->getMessage()]);
        }

        return back()->with('status', 'Webhook subscribed.'.($sync
            ? ' Contacts sync: '.$sync['smb_app_state_sync'].'. Chat history: '.$sync['history'].' (it comes in over a few minutes).' : ''));
    }

    /** Embedded Signup finished in the browser: link the WhatsApp Business app number (coexistence) */
    public function linked(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => 'required|string|max:2000', 'waba_id' => 'required|regex:/^\d+$/', 'phone_id' => 'nullable|regex:/^\d+$/']);
        try {
            $link = WhatsApp::linkBusinessApp($data['code'], $data['waba_id'], $data['phone_id'] ?? null);
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => 'Meta said: '.$e->getMessage()]);
        }
        Log::info('WhatsApp Business app number linked', $link);

        $same = $link['waba_id'] === (string) config('services.whatsapp.waba_id') && $link['phone_id'] === (string) config('services.whatsapp.phone_id');

        return back()->with('status', 'Linked '.$link['number'].'. Contacts sync: '.$link['sync']['smb_app_state_sync']
            .'. Chat history: '.$link['sync']['history'].' (it comes in over a few minutes).'
            .($same ? '' : ' Now put WHATSAPP_WABA_ID='.$link['waba_id'].' and WHATSAPP_PHONE_ID='.$link['phone_id'].' in the server .env.'));
    }

    /** Settings > WhatsApp: add the app's ready templates (only the ones not made yet) */
    public function readyTemplates(): RedirectResponse
    {
        $have = collect(rescue(fn () => WhatsAppTemplates::all(), [], true))->pluck('name');
        $made = [];
        try {
            foreach (WhatsAppTemplates::ready() as $name => $t) {
                if (! $have->contains($name)) {
                    WhatsAppTemplates::create($name, $t['category'], $t['body'], $t['examples'], $t['header']);
                    $made[] = $t['label'];
                }
            }
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => 'Meta said: '.$e->getMessage()]);
        }

        return back()->with('status', $made ? 'Sent to Meta for review: '.implode(', ', $made).'. Approval usually takes a few minutes.' : 'All ready templates are already there.');
    }

    /** Settings > WhatsApp: a new template of your own, sent to Meta for review */
    public function storeTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/'],
            'category' => ['required', 'in:UTILITY,MARKETING'],
            'header' => ['nullable', 'in:DOCUMENT'],
            'body' => ['required', 'string', 'max:1024'],
            'examples' => ['nullable', 'string', 'max:1000'],
        ], ['name.regex' => 'Name: small letters, numbers and _ only, e.g. payment_due.']);
        preg_match_all('/\{\{(\d+)\}\}/', $data['body'], $m);
        $count = $m[1] ? max(array_map('intval', $m[1])) : 0;
        $examples = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($data['examples'] ?? ''))), 'strlen'));
        if (count($examples) < $count) {
            return back()->withInput()->withErrors(['examples' => "Give a sample value for each of the {$count} blank(s), one per line."]);
        }
        try {
            WhatsAppTemplates::create($data['name'], $data['category'], $data['body'], array_slice($examples, 0, $count), $data['header'] ?? null);
        } catch (Throwable $e) {
            return back()->withInput()->withErrors(['whatsapp' => 'Meta said: '.$e->getMessage()]);
        }

        return back()->with('status', "Template {$data['name']} sent to Meta for review.");
    }

    public function destroyTemplate(Request $request): RedirectResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9_]+$/']])['name'];
        try {
            WhatsAppTemplates::delete($name);
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => 'Meta said: '.$e->getMessage()]);
        }

        return back()->with('status', "Template {$name} deleted.");
    }
    /** The inbox permission; a chat of a personal phone contact (not in the CRM) is not there for anyone, another Sales Executive's lead's chat not for a Sales Executive */
    protected function allow(Request $request, ?WhatsAppChat $chat = null): \App\Models\User
    {
        abort_unless($request->user()->hasPermission(Permission::WhatsAppChat), 403);
        abort_if($chat && ! $chat->isVisibleTo($request->user()), 404);

        return $request->user();
    }

    /** Back to the open chat with the list's filter kept */
    protected function toChat(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        return redirect()->route('whatsapp.show', ['chat' => $chat] + array_filter(array_filter($request->query->all(), 'is_string')));
    }

    /** The last 150 messages; opened from a search ($from = the found message), back to that one */
    private function recent(WhatsAppChat $chat, int $from = 0)
    {
        $at = $from ? $chat->messages()->whereKey($from)->value('sent_at') : null;
        $limit = $at ? min(1000, max(150, $chat->messages()->where('sent_at', '>=', $at)->count() + 20)) : 150;

        return $chat->messages()->with('user:id,name')->latest('sent_at')->latest('id')->limit($limit)->get()->reverse()->values()
            ->each(fn ($m) => $m->setRelation('chat', $chat));
    }

    private function templates(): array
    {
        if (! WhatsApp::ready()) {
            return [];
        }

        return rescue(fn () => WhatsApp::templates(), [], true);
    }
}
