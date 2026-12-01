<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** The Customer approves some rows: their tasks start at once, the rest of the calendar stays open */
class CalendarPartialTest extends TestCase
{
    use RefreshDatabase;

    private User $smm;

    private User $ops;

    private User $admin;

    private User $designer;

    private User $editor;

    private User $customer;

    private Calendar $calendar;

    private CalendarItem $carousel;

    private CalendarItem $post;

    private CalendarItem $reel;

    protected function setUp(): void
    {
        parent::setUp();
        $client = Client::create(['name' => 'Acme']);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->ops = User::factory()->create(['role' => Role::Manager]);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->editor = User::factory()->create(['role' => Role::VideoEditor]);
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $client->id]);

        $this->calendar = Calendar::create(['client_id' => $client->id, 'month' => '2026-11-01', 'created_by' => $this->smm->id, 'status' => CalendarStatus::ApproverApproved]);
        $make = fn ($day, $type) => $this->calendar->items()->create(['post_date' => "2026-11-$day", 'post_types' => ["instagram_$type"], 'creative_copy' => "Copy $type"]);
        $this->carousel = $make('05', 'carousel');
        $this->post = $make('07', 'post');
        $this->reel = $make('09', 'reel');
    }

    private function answer(CalendarItem $item, string $action, ?string $comment = null)
    {
        return $this->actingAs($this->customer)->post("/calendars/{$this->calendar->id}/items/{$item->id}/review", array_filter(['action' => $action, 'comment' => $comment]));
    }

    private function bulk(CalendarItem ...$items)
    {
        return $this->actingAs($this->customer)->post("/calendars/{$this->calendar->id}/items-review", ['ids' => array_column($items, 'id')]);
    }

    private function hasTask(CalendarItem $item): bool
    {
        return $item->task()->exists();
    }

    public function test_approved_rows_start_at_once_and_the_calendar_says_what_is_pending(): void
    {
        Notification::fake();
        $this->bulk($this->carousel, $this->post);
        $this->assertSame(CalendarStatus::ApproverApproved, $this->calendar->fresh()->status);
        $this->assertTrue($this->hasTask($this->carousel) && $this->hasTask($this->post));
        $this->assertFalse($this->hasTask($this->reel));
        Notification::assertSentToTimes($this->designer, WorkflowNotification::class, 1); // two tasks, one message
        Notification::assertNotSentTo($this->editor, WorkflowNotification::class);
        Notification::assertSentTo($this->smm, fn (WorkflowNotification $n) => $n->title === 'Calendar partially approved' && ! $n->mail);

        foreach ([$this->smm, $this->customer, $this->designer] as $user) { // the Designer sees only the own rows, but the same label
            $this->actingAs($user)->get('/calendars?month=all')->assertSee('Partially approved · Reel pending');
            $this->get("/calendars/{$this->calendar->id}")->assertOk()->assertSee('Partially approved · Reel pending');
        }
        $this->actingAs($this->editor)->get("/calendars/{$this->calendar->id}")->assertRedirect(); // nothing for the Editor yet

        $this->answer($this->reel, 'approved');
        $this->assertSame(CalendarStatus::ClientApproved, $this->calendar->fresh()->status);
        $this->assertSame($this->editor->id, $this->reel->task()->first()->assigned_to);
        $this->assertSame(3, \App\Models\Task::count());
        $this->get('/calendars?month=all')->assertDontSee('Partially approved');
    }

    public function test_started_row_cannot_be_sent_back_in_the_calendar_check(): void
    {
        $this->answer($this->post, 'approved');
        $this->answer($this->post, 'revision', 'Other text')->assertSessionHas('popup');
        $this->assertSame('approved', $this->post->fresh()->client_status);
        $this->answer($this->carousel, 'revision', 'Shorter');
        $this->assertFalse($this->hasTask($this->carousel));
        $this->actingAs($this->smm)->get("/calendars/{$this->calendar->id}")->assertSee('Partially approved · Reel pending, Carousel revision');
    }

    public function test_revision_goes_back_after_all_rows_and_started_rows_are_locked(): void
    {
        $this->bulk($this->carousel, $this->post);
        $this->answer($this->reel, 'revision', 'New hook');
        $this->assertSame(CalendarStatus::Draft, $this->calendar->fresh()->status);

        $this->actingAs($this->smm)->get("/calendars/{$this->calendar->id}")->assertSee('Approved, with the team')->assertSee('Draft · partially approved · Reel revision');
        $row = "/calendars/{$this->calendar->id}/items/{$this->post->id}";
        $this->get("$row/edit")->assertSessionHas('popup');
        $this->put($row, ['post_date' => '2026-11-20', 'post_types' => ['instagram_post']])->assertSessionHas('popup');
        $this->delete($row)->assertSessionHas('popup');
        $this->assertSame('2026-11-07', $this->post->fresh()->post_date->toDateString());
        $this->delete("/calendars/{$this->calendar->id}")->assertForbidden(); // the SMM could delete a Draft before
        $this->assertTrue($this->admin->can('delete', $this->calendar->fresh()));

        // the Designer keeps the work and the rows while the calendar is a draft again
        $this->actingAs($this->designer)->get("/calendars/{$this->calendar->id}")->assertOk()->assertSee('Copy post')->assertDontSee('Copy reel');
        $this->get('/calendars?month=all')->assertSee('Acme');
        $this->get('/tasks/'.$this->post->task()->first()->id)->assertOk();

        $this->actingAs($this->smm)->put("/calendars/{$this->calendar->id}/items/{$this->reel->id}", ['post_date' => '2026-11-10', 'post_types' => ['instagram_reel']]);
        $this->post("/calendars/{$this->calendar->id}/submit");
        $this->actingAs($this->ops)->post("/calendars/{$this->calendar->id}/review", ['action' => 'approved']);
        $this->assertSame(CalendarStatus::ApproverApproved, $this->calendar->fresh()->status);
        $this->answer($this->reel, 'approved');
        $this->assertSame(CalendarStatus::ClientApproved, $this->calendar->fresh()->status);
        $this->assertSame(3, \App\Models\Task::count());
    }

    public function test_removed_revision_row_leaves_nothing_to_ask_the_customer(): void
    {
        $this->bulk($this->carousel, $this->post);
        $this->answer($this->reel, 'revision', 'Not needed');
        $this->actingAs($this->smm)->delete("/calendars/{$this->calendar->id}/items/{$this->reel->id}");
        $this->post("/calendars/{$this->calendar->id}/submit");
        $this->actingAs($this->ops)->post("/calendars/{$this->calendar->id}/review", ['action' => 'approved']);
        $this->assertSame(CalendarStatus::ClientApproved, $this->calendar->fresh()->status);
    }

    public function test_assignee_can_be_changed_only_on_approved_rows(): void
    {
        $this->answer($this->post, 'approved');
        $other = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->actingAs($this->ops)->get("/calendars/{$this->calendar->id}")->assertSee('Save Assignments');
        $this->post("/calendars/{$this->calendar->id}/assign", ['assign' => [$this->post->id => $other->id, $this->carousel->id => $other->id]]);
        $this->assertSame($other->id, $this->post->task()->first()->assigned_to);
        $this->assertFalse($this->hasTask($this->carousel));
    }

    public function test_calendar_steps_reach_the_right_people_of_the_brand(): void
    {
        $otherBrand = User::factory()->create(['role' => Role::SocialMediaManager]);
        $otherBrand->brands()->attach(Client::create(['name' => 'Other'])->id);
        $off = User::factory()->create(['role' => Role::Manager, 'is_active' => false]);
        $titles = fn (User $u) => $u->notifications()->pluck('data')->pluck('title')->all();

        $this->calendar->update(['status' => CalendarStatus::Draft]);
        $this->actingAs($this->smm)->post("/calendars/{$this->calendar->id}/submit");
        $this->assertContains('Calendar needs approval', $titles($this->ops));
        $this->assertNotContains('Calendar needs approval', $titles($this->smm)); // sent it
        $this->assertNotContains('Calendar needs approval', $titles($this->designer));

        $this->calendar->update(['status' => CalendarStatus::ApproverApproved]);
        $this->bulk($this->carousel, $this->post);
        $this->answer($this->reel, 'later');
        $this->answer($this->reel, 'approved');
        foreach (['Calendar partially approved', 'Calendar approved', 'Reel approved'] as $title) {
            $this->assertContains($title, $titles($this->smm));
            $this->assertContains($title, $titles($this->admin));
        }
        $this->assertSame([], $titles($otherBrand));
        $this->assertSame([], $titles($off));
    }

    public function test_single_video_later_reel_is_approved_later(): void
    {
        $this->bulk($this->carousel, $this->post);
        $this->answer($this->reel, 'later');
        $this->assertSame(CalendarStatus::ClientApproved, $this->calendar->fresh()->status);
        $this->answer($this->reel, 'approved')->assertRedirect()->assertSessionHas('status'); // was a 500
        $this->assertTrue($this->hasTask($this->reel));
    }
}
