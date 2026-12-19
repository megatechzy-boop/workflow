<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Models\ClientMessage;
use App\Models\Reshoot;
use App\Models\Task;
use App\Models\User;
use App\Models\WhatsAppChat;
use App\Notifications\WorkflowNotification;
use App\Support\ClientWhatsApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** "Ask for reshoot": editor => client => new video => editor */
class ReshootTest extends TestCase
{
    use RefreshDatabase;

    private Client $acme;

    private User $customer;

    private User $smm;

    private User $editor;

    private CalendarItem $reel;

    private Task $task;

    private Asset $old;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Notification::fake();
        $this->travelTo('2026-12-16 11:00');
        $this->acme = Client::create(['name' => 'Acme', 'phone' => '98222 33344']);
        ClientMessage::query()->delete(); // onboarding
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->acme->id]);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->editor = User::factory()->create(['role' => Role::VideoEditor]);
        $calendar = Calendar::create(['client_id' => $this->acme->id, 'month' => '2026-12-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved]);
        $this->reel = $calendar->items()->create(['post_date' => '2026-12-17', 'post_types' => ['instagram_reel'], 'creative_copy' => 'Shop tour', 'client_status' => 'approved']);
        $this->task = $this->reel->task()->create(['assigned_to' => $this->editor->id, 'assigned_by' => $this->smm->id, 'deadline' => '2026-12-15']);
        $this->old = $this->file('old.mp4', 'video/mp4');
    }

    private function file(string $name, string $mime, bool $linked = true): Asset
    {
        return Asset::create(['client_id' => $this->acme->id, 'calendar_item_id' => $linked ? $this->reel->id : null, 'uploaded_by' => $this->customer->id,
            'path' => 'assets/'.$name, 'original_name' => $name, 'mime' => $mime, 'size' => 1000]);
    }

    private function ask(): void
    {
        $this->actingAs($this->editor)->from(route('tasks.show', $this->task))
            ->post(route('tasks.reshoot.store', $this->task), ['reason' => 'sound', 'note' => 'No voice after 0:15'])
            ->assertRedirect(route('tasks.show', $this->task))->assertSessionHasNoErrors();
    }

    private function upload(string $name, string $mime, array $headers = []): void
    {
        $this->actingAs($this->customer)->from('/dashboard')->withHeaders($headers)->post('/assets', ['client_id' => $this->acme->id, 'calendar_item_id' => $this->reel->id,
            'files' => [UploadedFile::fake()->create($name, 500, $mime)]])->assertRedirect('/dashboard');
        $this->flushHeaders();
    }

    private function assertTold(User $user, string $title, int $times = 1): void
    {
        $this->assertCount($times, Notification::sent($user, WorkflowNotification::class)->filter(fn ($n) => $n->toArray($user)['title'] === $title), $title);
    }

    public function test_editor_asks_client_uploads_editor_goes_on(): void
    {
        $this->actingAs($this->editor)->get(route('tasks.show', $this->task))->assertOk()->assertSee('Ask for reshoot')->assertSee('(Late)');
        $this->ask();
        $this->assertTold($this->customer, 'Please shoot your video again');
        $this->assertTold($this->smm, 'Reshoot asked from Acme');

        // Waiting: not late anywhere, no reminder, no second request
        $this->assertFalse($this->task->fresh()->isOverdue());
        $this->assertSame(0, Task::late()->count() + Task::sendDeadlineReminders());
        $this->get(route('tasks.show', $this->task))->assertSee('Sound is not clear: No voice after 0:15')->assertSee('Cancel request')->assertDontSee('Send to client');
        $this->get(route('tasks.index'))->assertSee('Waiting for client');
        $this->post(route('tasks.reshoot.store', $this->task), ['reason' => 'dark', 'note' => 'Too dark as well'])->assertForbidden();

        $this->actingAs($this->customer)->get('/dashboard')->assertOk()->assertSee('Reshoot needed')->assertSee('No voice after 0:15')->assertSee('Upload new video');

        // A photo is not the new video; of several files only the last one counts
        $this->upload('photo.jpg', 'image/jpeg');
        $this->upload('a.mp4', 'video/mp4', ['X-Upload-Part' => '1/2']);
        $this->assertNotNull($this->task->fresh()->waiting_since);
        $this->upload('b.mp4', 'video/mp4', ['X-Upload-Part' => '2/2']);

        $task = $this->task->fresh();
        $this->assertNull($task->waiting_since);
        $this->assertSame('2026-12-18', $task->deadline->toDateString()); // two days to edit
        $this->assertTold($this->editor, 'New video after the reshoot');
        $this->assertTold($this->smm, 'New video came late: check the post date'); // post date 17 Dec
        $this->get('/dashboard')->assertDontSee('Reshoot needed');

        $html = $this->actingAs($this->editor)->get(route('tasks.show', $task))->assertOk()->assertSee('Ask for reshoot')->getContent();
        $this->assertSame(1, substr_count($html, '>Old</span>'));
    }

    public function test_team_puts_the_new_video_under_the_post(): void
    {
        $this->ask();
        $new = $this->file('from-whatsapp.mp4', 'video/mp4', linked: false);
        $this->actingAs($this->smm)->patch(route('assets.link', $new), ['calendar_item_id' => $this->reel->id])->assertSessionHasNoErrors();
        $this->assertNotNull(Reshoot::sole()->done_at);
        $this->assertTold($this->editor, 'New video after the reshoot');
        $this->assertTold($this->editor, 'File added for a post', 0);
    }

    public function test_team_is_told_when_the_client_has_no_login(): void
    {
        $this->customer->update(['is_active' => false]);
        $this->ask();
        $this->assertStringContainsString('no active app login', Notification::sent($this->smm, WorkflowNotification::class)->sole()->toArray($this->smm)['message']);
        Notification::assertNotSentTo($this->customer, WorkflowNotification::class);
    }

    public function test_cancel_and_who_may_ask(): void
    {
        $other = User::factory()->create(['role' => Role::VideoEditor]);
        foreach ([$other, $this->customer, $this->smm] as $user) {
            $this->actingAs($user)->post(route('tasks.reshoot.store', $this->task), ['reason' => 'sound', 'note' => 'No voice'])->assertForbidden();
        }
        $this->actingAs($this->editor)->post(route('tasks.reshoot.store', $this->task), ['reason' => 'nope', 'note' => ''])->assertSessionHasErrors(['reason', 'note']);

        $this->ask();
        $this->actingAs($other)->delete(route('tasks.reshoot.destroy', $this->task))->assertForbidden();
        $this->actingAs($this->editor)->delete(route('tasks.reshoot.destroy', $this->task))->assertSessionHas('status');
        $this->assertNull($this->task->fresh()->waiting_since);
        $this->assertTold($this->customer, 'No new video needed');
        $this->actingAs($this->customer)->get('/dashboard')->assertDontSee('Reshoot needed');

        // No client video under the post: nothing to ask about
        $this->old->delete();
        $this->actingAs($this->editor)->post(route('tasks.reshoot.store', $this->task), ['reason' => 'sound', 'note' => 'No voice'])->assertForbidden();
    }

    public function test_whatsapp_normal_message_in_24_hours_else_the_template(): void
    {
        config(['services.meta.graph' => 'https://graph.facebook.com/v21.0', 'services.whatsapp' => ['token' => 't', 'waba_id' => 'WABA1', 'phone_id' => 'PHONE1', 'verify_token' => 'v']]);
        $body = ClientWhatsApp::readyTemplates()['reshoot_needed']['body'];
        Http::fake(fn (Request $r) => str_contains($r->url(), '/message_templates')
            ? Http::response(['data' => [['name' => 'reshoot_needed', 'language' => 'en', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => $body]]]]])
            : Http::response(['messages' => [['id' => 'wamid.'.uniqid()]]]));
        $sent = fn () => collect(Http::recorded())->map(fn ($p) => $p[0])->filter(fn ($r) => str_contains($r->url(), '/PHONE1/messages'))->last();

        $this->ask();
        $this->assertSame(1, ClientWhatsApp::run());
        $this->assertSame('reshoot_needed', $sent()['template']['name']);
        $this->assertSame(['Acme', 'the reel of 17 Dec', 'Sound is not clear: No voice after 0:15', route('dashboard')],
            collect($sent()['template']['components'][0]['parameters'])->pluck('text')->all());

        // The client wrote within 24 hours
        $this->delete(route('tasks.reshoot.destroy', $this->task));
        WhatsAppChat::query()->update(['last_inbound_at' => now()]);
        $this->ask();
        $this->assertSame(1, ClientWhatsApp::run());
        $this->assertStringContainsString('Reason: Sound is not clear: No voice after 0:15', $sent()['text']['body']);

        // Cancelled before it went out: nothing is sent
        $this->delete(route('tasks.reshoot.destroy', $this->task));
        $this->ask();
        $this->delete(route('tasks.reshoot.destroy', $this->task));
        $this->assertSame(0, ClientWhatsApp::run());
    }
}
