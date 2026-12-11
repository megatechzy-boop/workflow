<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Client;
use App\Models\DailyTask;
use App\Models\User;
use App\Support\DailyTasks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Daily tasks: Admin gives an SMM work for every day but Sunday; the SMM ticks it; missed days go to the Admin */
class DailyTaskTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $smm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-09 10:00'); // a Wednesday
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager, 'name' => 'Riya SMM']);
    }

    public function test_admin_adds_tasks_and_the_smm_ticks_them_on_home(): void
    {
        $yoga = Client::create(['name' => 'Sunrise Yoga']);
        $gym = Client::create(['name' => 'Iron Gym']);
        $this->smm->brands()->attach([$yoga->id, $gym->id]);

        $this->actingAs($this->admin)->get(route('admin.daily-tasks.index'))->assertOk()->assertSee('Riya SMM')->assertSee('Add from the ready list');
        $this->post(route('admin.daily-tasks.store'), ['user_id' => $this->smm->id, 'title' => 'Post 2 stories', 'client_id' => $yoga->id])->assertSessionHas('status');
        // ready list: "comments" once per ticked brand, "approvals" once
        $this->post(route('admin.daily-tasks.ready'), ['user_id' => $this->smm->id, 'ready' => [0, 7], 'brands' => [$yoga->id, $gym->id]]);
        $this->post(route('admin.daily-tasks.ready'), ['user_id' => $this->smm->id, 'ready' => [0], 'brands' => [$yoga->id]]); // no duplicates
        $this->assertSame(4, DailyTask::count());

        $story = DailyTask::where('title', 'Post 2 stories')->sole();
        $this->actingAs($this->smm)->get(route('dashboard'))->assertSee('checklist')->assertSee('Sunrise Yoga: Post 2 stories')->assertSee('0/4 done');
        $this->post(route('daily-tasks.done', $story), ['note' => 'https://instagram.com/s/1'])->assertRedirect();
        $this->post(route('daily-tasks.done', $story)); // twice = still one tick
        $this->get(route('dashboard'))->assertSee('1/4 done')->assertSee('instagram.com/s/1');
        $this->delete(route('daily-tasks.undo', $story));
        $this->get(route('dashboard'))->assertSee('0/4 done');

        // someone else's task cannot be ticked
        $other = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->actingAs($other)->post(route('daily-tasks.done', $story))->assertForbidden();
        $this->actingAs($this->smm)->get(route('admin.daily-tasks.index'))->assertForbidden();
    }

    public function test_untouched_day_is_missed_sunday_is_off_and_admin_gets_a_summary(): void
    {
        $task = DailyTask::create(['user_id' => $this->smm->id, 'title' => 'Reply to DMs', 'starts_on' => '2026-12-09']);
        $done = DailyTask::create(['user_id' => $this->smm->id, 'title' => 'Check approvals', 'starts_on' => '2026-12-09']);
        $done->checks()->create(['date' => '2026-12-09', 'done_at' => now()]);

        $this->travelTo('2026-12-10 09:30'); // Thursday: Wednesday's DMs were missed
        $this->assertSame(1, DailyTasks::sendMissedSummary());
        $note = $this->admin->notifications()->sole();
        $this->assertStringContainsString('Riya SMM missed 1: Reply to DMs', $note->data['message'] ?? json_encode($note->data));
        $this->actingAs($this->smm)->get(route('dashboard'))->assertSee('Missed on Wed, 09 Dec')->assertSee('Reply to DMs');
        $this->post(route('daily-tasks.done', $task))->assertRedirect(); // today's tick, not yesterday's
        $this->assertSame(['2026-12-10'], $task->checks()->get()->map(fn ($c) => $c->date->toDateString())->all());

        $this->actingAs($this->admin)->get(route('admin.daily-tasks.index', ['date' => '2026-12-09']))->assertSee('Missed')->assertSee('Done');
        $this->assertSame(50, DailyTasks::monthPercent($this->smm, today()));

        // Sunday: nothing due, and Monday's summary is about Saturday
        $this->travelTo('2026-12-13 10:00');
        $this->assertTrue(DailyTasks::day($this->smm, today())->isEmpty());
        $this->travelTo('2026-12-14 09:30');
        $this->assertSame('2026-12-12', DailyTasks::previousWorkingDay()->toDateString());

        // a deleted task stops from the next day, its past days stay
        $this->travelTo('2026-12-15 10:00');
        $this->actingAs($this->admin)->delete(route('admin.daily-tasks.destroy', $task));
        $this->assertCount(1, DailyTasks::day($this->smm, today()->addDay()));
        $this->assertCount(2, DailyTasks::day($this->smm, today()->subDay()));
    }
}
