<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Enums\Role;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\SalesDocument;
use App\Models\User;
use App\Models\WhatsAppChat;
use App\Models\WhatsAppReply;
use App\Support\WhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** The tools of the WhatsApp inbox: quick replies, needs reply, add as lead, give a chat, bill, documents, search, AI draft */
class WhatsAppToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $sam;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.whatsapp' => ['token' => 'wa-token', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'v']]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->manager = User::factory()->create(['role' => Role::Manager]);
        $this->sam = User::factory()->create(['role' => Role::SalesExecutive, 'name' => 'Sam']);
        DB::table('user_permissions')->insert(['user_id' => $this->sam->id, 'permission' => Permission::WhatsAppChat->value]);
    }

    private function fakeMeta(array $templates = []): void
    {
        Http::preventStrayRequests();
        Http::fake(['*/message_templates*' => Http::response(['data' => $templates]), '*/PHONE1/media' => Http::response(['id' => 'MEDIA1']),
            '*/PHONE1/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]])]);
    }

    private function chat(string $phone = '9822233344', ?string $name = 'Riya Shah', bool $open = true): WhatsAppChat
    {
        return WhatsAppChat::create(['wa_id' => '91'.$phone, 'name' => $name, 'last_message_at' => now(), 'last_inbound_at' => $open ? now()->subHour() : now()->subDays(3)]);
    }

    private function in(string $id, string $text, string $from = '919822233344', string $type = 'text'): void
    {
        WhatsApp::handle(['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [
            ['from' => $from, 'id' => $id, 'timestamp' => (string) time(), 'type' => $type] + ($type === 'text' ? ['text' => ['body' => $text]] : [$type => ['emoji' => $text]]),
        ]]]]]]]);
    }

    public function test_needs_reply_starts_with_a_client_message_and_ends_with_a_persons_answer(): void
    {
        $this->fakeMeta();
        $this->in('a', 'Price please');
        $chat = WhatsAppChat::sole();
        $since = $chat->waiting_since;
        $this->assertNotNull($since);

        $this->travel(30)->minutes();
        $this->in('b', 'Hello?');
        $this->assertTrue($since->equalTo($chat->fresh()->waiting_since)); // since the first one
        $later = $this->chat('9000000002', 'Later');
        $later->update(['waiting_since' => now(), 'last_message_at' => now()->addMinute()]);
        $this->actingAs($this->manager)->get(route('whatsapp.index', ['show' => 'reply']))->assertOk()->assertSeeInOrder(['+919822233344', 'Later']);

        // the app's own message does not answer; a person's does, and the filter is kept
        WhatsApp::sendTemplate($chat->fresh(), ['name' => 't', 'language' => 'en', 'body' => 'Hi'], [], null, null);
        $this->assertNotNull($chat->fresh()->waiting_since);
        $this->post(route('whatsapp.send', ['chat' => $chat, 'show' => 'reply']), ['text' => 'Sending now'])->assertRedirect(route('whatsapp.show', ['chat' => $chat, 'show' => 'reply']));
        $this->assertNull($chat->fresh()->waiting_since);

        // a reaction needs no answer; an answer from the phone counts; "No reply needed"
        $this->in('c', '👍', type: 'reaction');
        $this->assertNull($chat->fresh()->waiting_since);
        $this->in('d', 'And the reels?');
        $this->getJson(route('whatsapp.poll', $chat))->assertJsonPath('waiting', $chat->fresh()->waitingFor());
        WhatsApp::handle(['entry' => [['changes' => [['field' => 'smb_message_echoes', 'value' => ['message_echoes' => [
            ['to' => '919822233344', 'id' => 'e', 'timestamp' => (string) (now()->timestamp + 5), 'type' => 'text', 'text' => ['body' => 'Yes']]]]]]]]]);
        $this->assertNull($chat->fresh()->waiting_since);
        $this->post(route('whatsapp.done', $later))->assertRedirect(route('whatsapp.show', $later));
        $this->assertNull($later->fresh()->waiting_since);
    }

    public function test_add_as_lead_only_for_people_with_the_crm(): void
    {
        $this->fakeMeta();
        $chat = $this->chat(name: null);
        $this->actingAs($this->manager)->get(route('whatsapp.show', $chat))->assertOk()->assertDontSee('Add as lead');
        $this->post(route('whatsapp.add-lead', $chat), ['lead_name' => 'Riya'])->assertForbidden();

        $this->actingAs($this->admin)->get(route('whatsapp.show', $chat))->assertOk()->assertSee('Add as lead');
        $this->post(route('whatsapp.add-lead', $chat), ['lead_name' => 'Riya', 'business' => 'Riya Yoga'])->assertSessionHasNoErrors()->assertRedirect(route('whatsapp.show', $chat));
        $lead = Lead::sole();
        $this->assertSame(['whatsapp', $this->sam->id, '9822233344', $chat->id], [$lead->channel, $lead->assigned_to, $lead->phone_key, $lead->whatsapp_chat_id]);
        $this->assertSame('Riya', $chat->fresh()->name);
        $this->post(route('whatsapp.add-lead', $chat), ['lead_name' => 'Again'])->assertSessionHasErrors('lead_name');
        $this->assertSame(1, Lead::count());
        $this->get(route('whatsapp.show', $chat))->assertDontSee('Add as lead')->assertSee('Add a follow-up');

        // Sam now has the chat, notes the lead from there and comes back to it
        $this->actingAs($this->sam)->from(route('whatsapp.show', $chat))->post(route('crm.leads.notes', $lead), ['body' => 'Wants reels'])->assertRedirect(route('whatsapp.show', $chat));
        $this->get(route('whatsapp.show', $chat))->assertOk()->assertSee('Wants reels')->assertDontSee('Who handles this chat');
        $this->post(route('whatsapp.assign', $chat), ['assigned_to' => $this->sam->id])->assertForbidden();
    }

    public function test_a_chat_is_given_only_to_someone_who_may_see_it_and_only_they_get_the_alert(): void
    {
        $this->fakeMeta();
        $chat = $this->chat();
        $this->actingAs($this->admin)->post(route('whatsapp.assign', $chat), ['assigned_to' => $this->sam->id])->assertSessionHasErrors('assigned_to'); // not Sam's lead
        $this->post(route('whatsapp.assign', $chat), ['assigned_to' => $this->manager->id])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->manager->notifications()->count());

        $this->in('a', 'Hello');
        $this->assertSame(2, $this->manager->notifications()->count());
        $this->assertSame(0, $this->admin->notifications()->count());
        $this->actingAs($this->manager)->getJson(route('whatsapp.index', ['list' => 1, 'show' => 'mine']))->assertJsonPath('counts.mine', 1)
            ->assertJsonPath('html', fn ($html) => str_contains($html, 'Riya Shah'));
        $this->post(route('whatsapp.assign', $chat), ['assigned_to' => ''])->assertSessionHasNoErrors();
        $this->assertNull($chat->fresh()->assigned_to);
    }

    public function test_admin_sends_an_unpaid_bill_from_the_chat(): void
    {
        $this->fakeMeta([['name' => 'bill_ready', 'language' => 'en', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}} {{2}} {{3}} {{4}} {{5}}']]]]);
        $client = Client::create(['name' => 'Sunrise Yoga', 'phone' => '98222 33344']);
        $other = Client::create(['name' => 'Other', 'phone' => '9000000003']);
        $bill = fn (Client $c) => Invoice::create(['client_id' => $c->id, 'invoice_date' => now(), 'due_date' => now()->addDays(5), 'sent_at' => now(),
            'items' => [['name' => 'Package', 'qty' => 1, 'rate' => 15000, 'kind' => 'package']]]);
        $mine = $bill($client);
        $chat = $this->chat();

        $this->actingAs($this->manager)->post(route('whatsapp.bill', [$chat, $mine]))->assertForbidden();
        $this->actingAs($this->admin)->post(route('whatsapp.bill', [$chat, $bill($other)]))->assertForbidden(); // never another client's bill
        $this->post(route('whatsapp.bill', [$chat, $mine]))->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => ($r['type'] ?? '') === 'text' && str_contains($r['text']['body'], '15,000') && str_contains($r['text']['body'], '/bill/'.$mine->id.'?signature='));

        $chat->update(['last_inbound_at' => now()->subDays(2)]);
        $this->post(route('whatsapp.bill', [$chat, $mine]))->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $r) => ($r['type'] ?? '') === 'template' && $r['template']['name'] === 'bill_ready' && count($r['template']['components'][0]['parameters']) === 5);
    }

    public function test_sales_documents_go_as_a_file_or_as_a_link(): void
    {
        Storage::fake('local');
        $this->fakeMeta();
        $doc = function (string $name, string $mime, int $size) {
            Storage::disk('local')->put('sales-documents/'.$name, 'x');

            return SalesDocument::create(['folder' => 'Rate card', 'title' => 'Doc '.$name, 'path' => 'sales-documents/'.$name, 'original_name' => $name, 'mime' => $mime, 'size' => $size, 'uploaded_by' => $this->admin->id]);
        };
        $pdf = $doc('rates.pdf', 'application/pdf', 1000);
        $video = $doc('work.mp4', 'video/mp4', 1000);
        $chat = $this->chat();
        Lead::create(['name' => 'Riya', 'phone' => '9822233344', 'channel' => 'manual', 'assigned_to' => $this->sam->id]);

        $this->actingAs($this->manager)->post(route('whatsapp.document', $chat), ['document' => $pdf->id])->assertForbidden(); // no CRM
        $this->actingAs($this->sam)->get(route('whatsapp.show', $chat))->assertSee('Doc rates.pdf');
        $this->post(route('whatsapp.document', $chat), ['document' => $pdf->id])->assertSessionHasNoErrors();
        $sent = $chat->messages()->latest('id')->first();
        $this->assertSame(['document', 'Doc rates.pdf.pdf'], [$sent->type, $sent->file_name]);
        $this->assertNotSame($pdf->path, $sent->media_path); // its own copy
        Storage::disk('local')->assertExists($sent->media_path);

        $this->post(route('whatsapp.document', $chat), ['document' => $video->id])->assertSessionHasNoErrors();
        $this->assertStringContainsString('/d/'.$video->id, $chat->messages()->latest('id')->first()->body);
        $chat->update(['last_inbound_at' => now()->subDays(2)]);
        $this->post(route('whatsapp.document', $chat), ['document' => $pdf->id])->assertSessionHasErrors('whatsapp');
    }

    public function test_search_finds_a_word_in_the_messages_and_opens_there(): void
    {
        $this->fakeMeta();
        $chat = $this->chat();
        $say = fn (string $text, $at) => $chat->messages()->create(['direction' => 'in', 'type' => 'text', 'body' => $text, 'sent_at' => $at]);
        $old = $say('We want a drone video of the hall', now()->subDays(40));
        foreach (range(1, 160) as $i) {
            $say('Line '.$i, now()->subDays(30)->addMinutes($i));
        }
        $this->chat('9000000004', 'Nobody');

        $this->actingAs($this->manager)->get(route('whatsapp.index', ['q' => 'drone']))->assertOk()->assertSee('Riya Shah')->assertSee('drone video')
            ->assertDontSee('Nobody')->assertSee('m='.$old->id, false);
        $this->get(route('whatsapp.show', $chat))->assertDontSee('drone video of the hall');
        $this->get(route('whatsapp.show', ['chat' => $chat, 'm' => $old->id]))->assertOk()->assertSee('drone video of the hall');
    }

    public function test_voice_and_video_play_in_the_chat(): void
    {
        $this->fakeMeta();
        $chat = $this->chat();
        foreach (['audio', 'video', 'image'] as $type) {
            $chat->messages()->create(['direction' => 'in', 'type' => $type, 'media_id' => 'M1', 'sent_at' => now()]);
        }
        $this->actingAs($this->manager)->get(route('whatsapp.show', $chat))->assertOk()->assertSee('<audio controls', false)->assertSee('<video controls', false)->assertSee('data-photo', false);
    }

    public function test_quick_replies_are_written_by_the_admin_and_carry_the_name(): void
    {
        $this->fakeMeta();
        $this->assertGreaterThan(0, WhatsAppReply::count()); // a few to start with
        $this->actingAs($this->manager)->post(route('admin.whatsapp.replies.store'), ['reply_title' => 'Hours', 'reply_body' => 'x'])->assertForbidden();
        $this->actingAs($this->admin)->post(route('admin.whatsapp.replies.store'), ['reply_title' => 'Hours', 'reply_body' => 'Hi {name}, we open at ten.'])->assertSessionHasNoErrors();
        $reply = WhatsAppReply::where('title', 'Hours')->sole();
        $chat = $this->chat();
        $this->get(route('whatsapp.show', $chat))->assertOk()->assertSee('Hi Riya, we open at ten.');
        $this->put(route('admin.whatsapp.replies.update', $reply), ['reply_title' => 'Hours', 'reply_body' => 'Ten to seven.'])->assertSessionHasNoErrors();
        $this->assertSame('Ten to seven.', $reply->fresh()->body);
        $this->delete(route('admin.whatsapp.replies.destroy', $reply));
        $this->assertNull($reply->fresh());
    }

    public function test_auto_menu_answers_only_a_new_number_once_and_its_buttons(): void
    {
        $this->fakeMeta();
        $sent = fn () => \App\Models\WhatsAppMessage::where('direction', 'out')->count();
        $this->in('off', 'Hi', '919000000010');
        $this->assertSame(0, $sent()); // off until turned on

        $menu = \App\Models\WhatsAppMenu::current();
        $form = ['enabled' => 1, 'greeting' => 'Hi {name}, welcome.', 'buttons' => [['title' => 'Packages', 'answer' => 'Tell us your city.'], ['title' => 'Talk to team', 'answer' => 'We will reply.'], ['title' => '', 'answer' => '']]];
        $this->actingAs($this->manager)->put(route('admin.whatsapp.menu'), $form)->assertForbidden();
        $this->actingAs($this->admin)->put(route('admin.whatsapp.menu'), ['buttons' => [['title' => str_repeat('x', 21), 'answer' => 'a']]] + $form)->assertSessionHasErrors('buttons.0.title');
        $this->put(route('admin.whatsapp.menu'), $form)->assertSessionHasNoErrors();
        $this->assertCount(2, \App\Models\WhatsAppMenu::sole()->buttons);
        $this->get(route('admin.whatsapp.settings'))->assertOk()->assertSee('Auto menu')->assertSee('Tell us your city.');

        $this->in('a', 'Hi');
        Http::assertSent(fn (Request $r) => ($r['type'] ?? '') === 'interactive' && $r['interactive']['body']['text'] === 'Hi there, welcome.'
            && count($r['interactive']['action']['buttons']) === 2 && $r['interactive']['action']['buttons'][0]['reply'] === ['id' => 'menu-0', 'title' => 'Packages']);
        $chat = WhatsAppChat::where('wa_id', '919822233344')->sole();
        $this->assertSame(1, $chat->unread); // still waits for the team
        $this->assertNotNull($chat->waiting_since);

        $tap = fn (string $id) => WhatsApp::handle(['entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [['from' => '919822233344', 'id' => $id,
            'timestamp' => (string) time(), 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'menu-0', 'title' => 'Packages']]]]]]]]]]);
        $tap('b');
        $tap('b'); // Meta sends the same webhook again
        $this->in('c', 'Solapur');
        $this->assertSame(2, $sent()); // greeting + one answer, nothing for the next text
        $this->assertSame('Tell us your city.', $chat->messages()->where('direction', 'out')->latest('id')->first()->body);

        // known numbers get nothing: the old chat, a client, a lead, a phone contact
        Client::create(['name' => 'Old client', 'phone' => '90000 00011']);
        Lead::create(['name' => 'L', 'phone' => '9000000012', 'channel' => 'manual', 'assigned_to' => $this->sam->id]);
        WhatsAppChat::create(['wa_id' => '919000000013', 'name' => 'Mom', 'is_phone_contact' => true]);
        foreach (['10', '11', '12', '13'] as $n) {
            $this->in('k'.$n, 'Hi', '9190000000'.$n);
        }
        $this->assertSame(2, $sent());
    }

    public function test_ai_draft_is_off_until_switched_on_and_never_sends(): void
    {
        $chat = $this->chat();
        $chat->messages()->create(['direction' => 'in', 'type' => 'text', 'body' => 'Kitna charge hai?', 'sent_at' => now()]);
        config(['services.groq.key' => 'g', 'services.groq.url' => 'https://groq.test/chat', 'services.groq.model' => 'm']);
        Http::preventStrayRequests();
        Http::fake(['groq.test/*' => Http::response(['choices' => [['message' => ['content' => '{"reply": "Team aapko batayegi."}']]]]), '*/message_templates*' => Http::response(['data' => []])]);

        $this->actingAs($this->manager)->get(route('whatsapp.show', $chat))->assertOk()->assertDontSee('Write with AI');
        $this->postJson(route('whatsapp.ai', $chat))->assertNotFound();

        config(['services.whatsapp.ai_drafts' => true]);
        $this->get(route('whatsapp.show', $chat))->assertSee('Write with AI');
        $this->postJson(route('whatsapp.ai', $chat))->assertOk()->assertJson(['reply' => 'Team aapko batayegi.']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'groq') && str_contains($r['messages'][1]['content'], 'Kitna charge hai?') && ! str_contains($r['messages'][1]['content'], '9822233344'));
        $this->assertSame(1, $chat->messages()->count());
    }
}
