<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CustomerTodoTest extends TestCase
{
    use RefreshDatabase;

    private Client $acme;

    private User $customer;

    private User $smm;

    private User $editor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo('2026-12-10 11:00');
        $this->acme = Client::create(['name' => 'Acme']);
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->acme->id]);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->editor = User::factory()->create(['role' => Role::VideoEditor]);
    }

    public function test_home_lists_what_is_left_with_its_buttons(): void
    {
        $approved = Calendar::create(['client_id' => $this->acme->id, 'month' => '2026-12-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved]);
        $reel = $approved->items()->create(['post_date' => '2026-12-20', 'post_types' => ['instagram_reel'], 'creative_copy' => 'Shop tour', 'client_status' => 'later']);
        $post = $approved->items()->create(['post_date' => '2026-12-14', 'post_types' => ['instagram_post'], 'creative_copy' => 'Winter offer', 'client_status' => 'approved']);
        $approved->items()->create(['post_date' => '2027-01-20', 'post_types' => ['instagram_post'], 'creative_copy' => 'Too far ahead']);
        $toCheck = Calendar::create(['client_id' => $this->acme->id, 'month' => '2027-01-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ApproverApproved]);
        $toCheck->items()->create(['post_date' => '2027-01-05', 'post_types' => ['instagram_post']]);
        // Another brand's post never shows
        $other = Calendar::create(['client_id' => Client::create(['name' => 'Other'])->id, 'month' => '2026-12-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved]);
        $other->items()->create(['post_date' => '2026-12-12', 'post_types' => ['instagram_post'], 'creative_copy' => 'Not yours']);

        $this->actingAs($this->customer)->get('/dashboard')->assertOk()
            ->assertSee('Your to-do')
            ->assertSee('20 Dec · Instagram Reel · Shop tour')->assertSee('Upload reel')->assertSee('Upload it, then approve.')
            ->assertDontSee('Winter offer')->assertDontSee('+ Add files') // only Reels, calendars and posts to approve
            ->assertSee('Calendar · January 2027')->assertSee('Approve calendar')
            ->assertDontSee('Too far ahead')->assertDontSee('Not yours');

        // A file sent from Home goes into that row; then the Reel can be approved from Home, which makes its task
        $this->actingAs($this->customer)->from('/dashboard')->post('/assets', [
            'client_id' => $this->acme->id, 'calendar_item_id' => $reel->id, 'files' => [UploadedFile::fake()->create('tour.mp4', 500, 'video/mp4')],
        ])->assertRedirect('/dashboard');
        $this->assertSame($reel->id, Asset::sole()->calendar_item_id);
        $this->actingAs($this->customer)->get('/dashboard')->assertSee('1 file(s) sent. Approve once all are there');

        $this->actingAs($this->customer)->from('/dashboard')->post(route('calendars.items.review', [$approved, $reel]), ['action' => 'approved'])
            ->assertRedirect('/dashboard');
        $this->assertSame('approved', $reel->fresh()->client_status);
        $this->assertNotNull($reel->fresh()->task);

        // The team's Home has no customer list
        $this->actingAs($this->smm)->get('/dashboard')->assertDontSee('Your to-do');
    }

    public function test_team_puts_a_customer_file_under_a_post(): void
    {
        $calendar = Calendar::create(['client_id' => $this->acme->id, 'month' => '2026-12-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved]);
        $row = $calendar->items()->create(['post_date' => '2026-12-18', 'post_types' => ['instagram_reel'], 'creative_copy' => 'Shop tour', 'client_status' => 'approved']);
        $row->task()->create(['assigned_to' => $this->editor->id, 'assigned_by' => $this->smm->id, 'deadline' => '2026-12-16', 'status' => 'pending']);
        $late = $calendar->items()->create(['post_date' => '2026-12-05', 'post_types' => ['instagram_reel'], 'creative_copy' => 'Late reel', 'client_status' => 'approved']);
        $late->task()->create(['assigned_to' => $this->editor->id, 'assigned_by' => $this->smm->id, 'deadline' => '2026-12-03', 'status' => 'pending']);
        // An approved Reel whose editor has not started and that has no video: the Customer may send theirs from Home
        $this->actingAs($this->customer)->get('/dashboard')->assertSee('18 Dec · Instagram Reel · Shop tour')->assertSee('05 Dec · Instagram Reel · Late reel')
            ->assertSee('Upload it for the editor')->assertSee('Upload reel')->assertDontSee('>Approve</button>', false);
        $this->actingAs($this->customer)->post('/assets', ['client_id' => $this->acme->id, 'files' => [UploadedFile::fake()->create('tour.mp4', 500, 'video/mp4')]]);
        $asset = Asset::sole();

        $this->actingAs($this->smm)->get('/assets?client='.$this->acme->id)->assertSee('Not for a post')->assertSee('Post: 18 Dec · Instagram Reel · Shop tour');
        $this->actingAs($this->customer)->get('/assets?client='.$this->acme->id)->assertDontSee('Not for a post'); // Customer: no picker
        $this->actingAs($this->editor)->patch(route('assets.link', $asset), ['calendar_item_id' => $row->id])->assertForbidden();

        $this->actingAs($this->smm)->patch(route('assets.link', $asset), ['calendar_item_id' => $row->id])->assertSessionHasNoErrors();
        $this->assertSame($row->id, $asset->fresh()->calendar_item_id);
        $this->assertSame(1, $this->editor->notifications()->count()); // the Editor is told
        $this->actingAs($this->customer)->get('/dashboard')->assertDontSee('18 Dec · Instagram Reel · Shop tour')->assertSee('Late reel'); // has its video now
        $this->actingAs($this->editor)->get(route('tasks.show', $row->task))->assertSee('tour.mp4');

        // Another brand's post is refused; "Not for a post" takes it off
        $foreign = Calendar::create(['client_id' => Client::create(['name' => 'Other'])->id, 'month' => '2026-12-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved])
            ->items()->create(['post_date' => '2026-12-18', 'post_types' => ['instagram_post']]);
        $this->actingAs($this->smm)->patch(route('assets.link', $asset), ['calendar_item_id' => $foreign->id])->assertStatus(422);
        $this->actingAs($this->smm)->patch(route('assets.link', $asset), ['calendar_item_id' => ''])->assertSessionHasNoErrors();
        $this->assertNull($asset->fresh()->calendar_item_id);
    }
}
