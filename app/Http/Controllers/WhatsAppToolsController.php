<?php

namespace App\Http\Controllers;

use App\Enums\Permission;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\SalesDocument;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppMenu;
use App\Models\WhatsAppReply;
use App\Support\CaptionAi;
use App\Support\LeadIntake;
use App\Support\Notify;
use App\Support\WhatsAppSend;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/** What can be done from an open WhatsApp chat besides writing, and the quick replies (Settings > WhatsApp) */
class WhatsAppToolsController extends WhatsAppController
{
    /** "No reply needed": out of Needs reply until the client writes again */
    public function done(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        $this->allow($request, $chat);
        $chat->update(['waiting_since' => null]);

        return $this->toChat($request, $chat)->with('status', 'Marked as no reply needed.');
    }

    /** Who handles this chat (not for Sales Executives: their chats follow their leads) */
    public function assign(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        abort_if($user->isSalesExecutive(), 403);
        $people = $chat->handlers();
        $data = $request->validate(['assigned_to' => ['nullable', Rule::in($people->pluck('id'))]]);
        $to = $people->firstWhere('id', (int) ($data['assigned_to'] ?? 0));
        $changed = $chat->assigned_to !== $to?->id;
        $chat->update(['assigned_to' => $to?->id]);
        if ($changed && $to && $to->id !== $user->id) {
            Notify::send([$to], 'WhatsApp chat for you', $chat->title(), route('whatsapp.show', $chat));
        }

        return $this->toChat($request, $chat)->with('status', $to ? 'Chat given to '.$to->name.'.' : 'Chat is open to everyone.');
    }

    /** "Add as lead": a number that is not in the CRM yet (people with the CRM) */
    public function addLead(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        abort_unless($user->hasPermission(Permission::CrmAccess), 403);
        $data = $request->validate([
            'lead_name' => ['required', 'string', 'max:100'],
            'business' => ['nullable', 'string', 'max:150'],
            'assigned_to' => [Rule::excludeIf(! $user->isAdmin()), 'nullable', Rule::in(LeadIntake::people()->pluck('id'))],
        ]);
        if (LeadIntake::existing($chat->wa_id)) {
            return back()->withErrors(['lead_name' => 'This number is already a lead.']);
        }
        $lead = LeadIntake::capture(['name' => $data['lead_name'], 'business' => $data['business'] ?? null, 'phone' => '+'.$chat->wa_id,
            'whatsapp_chat_id' => $chat->id], 'whatsapp', $user, LeadIntake::people()->firstWhere('id', (int) ($data['assigned_to'] ?? 0)));
        $chat->name || $chat->update(['name' => $lead->name]);

        return $this->toChat($request, $chat)->with('status', 'Lead added'.($lead->assignee ? ' and given to '.$lead->assignee->name : '').'.');
    }

    /** An unpaid bill of this client, as a message with its link (Admin) */
    public function bill(Request $request, WhatsAppChat $chat, Invoice $invoice): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        $client = WhatsAppChat::people([$chat], $user)[$chat->id]['client'] ?? null;
        abort_unless($user->isAdmin() && $client && $invoice->client_id === $client->id, 403);

        return $this->attempt($request, $chat, fn () => WhatsAppSend::billLink($chat, $invoice, $user), 'Bill '.$invoice->number.' sent.');
    }

    /** A file of Sales > Documents */
    public function document(Request $request, WhatsAppChat $chat): RedirectResponse
    {
        $user = $this->allow($request, $chat);
        abort_unless($user->hasPermission(Permission::CrmAccess), 403);
        $document = SalesDocument::findOrFail($request->validate(['document' => ['required', 'integer']])['document']);

        return $this->attempt($request, $chat, fn () => WhatsAppSend::document($chat, $document, $user), $document->title.' sent.');
    }

    /** "Write with AI": a draft for the message box only, never sent by itself. Off until WHATSAPP_AI_DRAFTS=true */
    public function ai(Request $request, WhatsAppChat $chat): JsonResponse
    {
        $this->allow($request, $chat);
        abort_unless(CaptionAi::whatsAppReady(), 404);
        try {
            return response()->json(['reply' => CaptionAi::whatsAppReply($chat)]);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'AI could not write a reply: '.Str::limit($e->getMessage(), 200)], 422);
        }
    }

    // ---- Settings > WhatsApp > Quick replies (Admin) ---------------------------------------------------

    public function storeReply(Request $request): RedirectResponse
    {
        WhatsAppReply::create($this->replyData($request));

        return back()->with('status', 'Quick reply added.');
    }

    public function updateReply(Request $request, WhatsAppReply $reply): RedirectResponse
    {
        $reply->update($this->replyData($request));

        return back()->with('status', 'Quick reply saved.');
    }

    public function destroyReply(WhatsAppReply $reply): RedirectResponse
    {
        $reply->delete();

        return back()->with('status', 'Quick reply deleted.');
    }

    /** Settings > WhatsApp > Auto menu */
    public function menu(Request $request): RedirectResponse
    {
        $max = WhatsAppMenu::TITLE_MAX;
        $data = $request->validate([
            'greeting' => ['required', 'string', 'max:1000'],
            'buttons' => ['required', 'array', 'max:'.WhatsAppMenu::BUTTONS],
            'buttons.*.title' => ['nullable', 'string', 'max:'.$max, 'distinct:ignore_case', 'required_with:buttons.*.answer'],
            'buttons.*.answer' => ['nullable', 'string', 'max:1000', 'required_with:buttons.*.title'],
        ], ['buttons.*.title.max' => "A button can have at most {$max} letters.", 'buttons.*.title.distinct' => 'Each button needs its own name.',
            'buttons.*.*.required_with' => 'A button needs both a name and an answer.']);
        $buttons = array_values(array_filter($data['buttons'], fn ($b) => filled($b['title'] ?? null)));
        if (! $buttons) {
            return back()->withInput()->withErrors(['greeting' => 'Fill in at least one button.']);
        }
        $menu = WhatsAppMenu::current();
        $menu->fill(['enabled' => $request->boolean('enabled'), 'greeting' => $data['greeting'], 'buttons' => $buttons])->save();

        return back()->with('status', $menu->enabled ? 'Auto menu saved. It is on.' : 'Auto menu saved. It is off.');
    }

    private function replyData(Request $request): array
    {
        $data = $request->validate(['reply_title' => ['required', 'string', 'max:60'], 'reply_body' => ['required', 'string', 'max:1000']],
            [], ['reply_title' => 'name', 'reply_body' => 'message']);

        return ['title' => $data['reply_title'], 'body' => $data['reply_body']];
    }

    private function attempt(Request $request, WhatsAppChat $chat, \Closure $send, string $done): RedirectResponse
    {
        try {
            $send();
        } catch (Throwable $e) {
            return back()->withErrors(['whatsapp' => $e->getMessage()]);
        }

        return $this->toChat($request, $chat)->with('status', $done);
    }
}
