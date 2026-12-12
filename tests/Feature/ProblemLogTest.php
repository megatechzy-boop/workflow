<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Attendance;
use App\Models\Problem;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\ProblemLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

class ProblemLogTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $smm;

    protected function setUp(): void
    {
        parent::setUp();
        Route::middleware(['web', 'auth'])->group(function () {
            Route::post('_test/boom', fn () => throw new RuntimeException('Object 123 failed https://graph.test/x?access_token=SECRET1 token=SECRET2'));
            Route::post('_test/sql', fn () => DB::table('users')->insert(['name' => 'typed text', 'email' => request()->user()->email, 'password' => 'hashhash']));
            Route::post('_test/no', fn () => abort(403, 'Not yours.'));
        });
        Route::middleware('web')->post('_test/expired/{token}', fn () => abort(419));
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
    }

    public function test_app_error_is_one_line_with_a_count_and_one_alert_without_email(): void
    {
        Notification::fake();
        $this->actingAs($this->smm)->post('/_test/boom')->assertStatus(500);
        $this->post('/_test/boom');
        $this->actingAs(User::factory()->create(['role' => Role::Manager]))->post('/_test/boom'); // the same error of another person

        $problem = Problem::where('user_id', $this->smm->id)->sole();
        $this->assertSame(['error', 2, 'POST /_test/boom'], [$problem->kind, $problem->times, $problem->page]);
        $this->assertStringNotContainsString('SECRET', $problem->detail);
        $this->assertSame(2, Problem::count());
        Notification::assertSentToTimes($this->admin, WorkflowNotification::class, 1);
        Notification::assertSentTo($this->admin, fn (WorkflowNotification $n) => ! $n->mail);
    }

    public function test_the_log_file_does_not_keep_access_tokens(): void
    {
        $file = storage_path('framework/testing/tokens-'.uniqid().'.log');
        config(['logging.channels.single.path' => $file]);
        app('log')->forgetChannel('single');
        $e = new RuntimeException('cURL error 7 for https://graph.test/1_2/comments?access_token=SECRET1&fields=id', 0, new RuntimeException('https://graph.test/x?fields=id&access_token=SECRET2'));
        app('log')->channel('single')->error($e->getMessage(), ['exception' => $e]);

        $text = file_get_contents($file);
        app('log')->forgetChannel('single');
        @unlink($file);
        $this->assertStringContainsString('cURL error 7 for https://graph.test/1_2/comments?access_token=[hidden]&fields=id', $text);
        $this->assertStringContainsString('[previous exception]', $text);
        $this->assertStringNotContainsString('SECRET', $text);
    }

    public function test_typed_values_of_a_database_error_are_not_kept(): void
    {
        $this->actingAs($this->smm)->post('/_test/sql')->assertStatus(500);
        $problem = Problem::sole();
        $this->assertSame('Database refused it: linked or duplicate data', $problem->title);
        foreach (['typed text', 'hashhash', $this->smm->email] as $value) {
            $this->assertStringNotContainsString($value, $problem->detail);
        }
    }

    public function test_refused_forms_are_listed_but_bots_and_secret_links_are_not(): void
    {
        $this->actingAs($this->smm)->from('/dashboard')->post('/_test/no')->assertForbidden();
        $this->assertSame(['refused', $this->smm->id], [Problem::sole()->kind, Problem::sole()->user_id]);

        auth()->logout();
        $this->flushHeaders()->post('/_test/expired/bot')->assertStatus(419);
        $this->assertSame(1, Problem::count());
        $secret = str_repeat('a1', 20);
        $this->from('/login')->post("/_test/expired/$secret")->assertStatus(419);
        $this->assertStringNotContainsString($secret, Problem::latest('id')->first()->page);
    }

    public function test_background_job_error_has_no_user(): void
    {
        report(new RuntimeException('Meta is down'));
        $this->assertSame(['background', null], [Problem::sole()->kind, Problem::sole()->user_id]);
    }

    public function test_upload_failure_from_the_browser(): void
    {
        $send = ['path' => '/tasks/116/contents?x=1', 'file' => 'post.png', 'percent' => 91, 'reason' => 'network', 'at' => now()->getTimestampMs()];
        $this->postJson(route('problems.upload'), $send)->assertUnauthorized();
        $this->actingAs($this->smm)->postJson(route('problems.upload'), $send)->assertNoContent();
        $this->postJson(route('problems.upload'), ['reason' => 'other'] + $send)->assertStatus(422);

        $problem = Problem::sole();
        $this->assertSame(['upload', 'POST /tasks/116/contents'], [$problem->kind, $problem->page]);
        $this->assertStringContainsString('post.png stopped at 91%', $problem->detail);
    }

    public function test_stuck_upload_and_lost_answer_are_logged(): void
    {
        $send = ['path' => '/contents/60/resubmit', 'file' => 'slide.jpg', 'at' => now()->getTimestampMs()];
        $this->actingAs($this->smm)->postJson(route('problems.upload'), ['reason' => 'stalled', 'percent' => 17] + $send)->assertNoContent();
        $this->postJson(route('problems.upload'), ['reason' => 'noanswer', 'percent' => 100] + $send)->assertNoContent();

        $this->assertEqualsCanonicalizing(['Upload stopped: no progress (connection stuck)', 'No answer after the upload (check if it was saved)'],
            Problem::pluck('title')->all());
    }

    public function test_only_the_admin_sees_filters_and_solves_and_it_comes_back(): void
    {
        ProblemLog::record('upload', 'Broke upload', 'a.png', 'POST /x', $this->smm->id);
        ProblemLog::record('background', 'Meta job', null, null, null);
        $this->actingAs($this->smm)->get(route('admin.problems.index'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.problems.index'))->assertOk()->assertSee('Broke upload')->assertSee('Meta job');
        $this->get(route('admin.problems.index', ['kind' => 'upload', 'user' => $this->smm->id, 'from' => today()->toDateString(), 'to' => today()->toDateString()]))
            ->assertSee('Broke upload')->assertDontSee('Meta job');
        $this->get(route('admin.problems.index', ['to' => today()->subDay()->toDateString()]))->assertDontSee('Broke upload');

        $problem = Problem::where('kind', 'upload')->sole();
        $this->post(route('admin.problems.solve', $problem))->assertSessionHas('status');
        $this->get(route('admin.problems.index'))->assertDontSee('Broke upload');
        $this->get(route('admin.problems.index', ['show' => 'solved']))->assertSee('Broke upload');
        ProblemLog::record('upload', 'Broke upload', 'a.png', 'POST /x', $this->smm->id);
        $this->assertNull($problem->fresh()->solved_at);
        $this->assertSame(2, $problem->fresh()->times);
    }

    public function test_old_lines_are_removed(): void
    {
        ProblemLog::record('upload', 'Old', null, 'POST /x', null);
        Problem::query()->update(['last_at' => now()->subDays(31)]);
        ProblemLog::record('upload', 'New', null, 'POST /x', null);
        ProblemLog::prune();
        $this->assertSame('New', Problem::sole()->title);
    }

    public function test_user_with_work_or_attendance_is_not_deleted(): void
    {
        $this->actingAs($this->admin);
        Attendance::forceCreate(['user_id' => $this->smm->id, 'date' => today(), 'status' => 'present']);
        $this->delete(route('admin.users.destroy', $this->smm))->assertSessionHas('error');
        $this->assertModelExists($this->smm);

        $creator = User::factory()->create(['role' => Role::SocialMediaManager]);
        $client = \App\Models\Client::create(['name' => 'Acme']);
        \App\Models\Calendar::forceCreate(['client_id' => $client->id, 'month' => today()->startOfMonth(), 'status' => 'draft', 'created_by' => $creator->id]);
        $this->delete(route('admin.users.destroy', $creator))->assertSessionHas('error'); // the database refuses it
        $this->assertModelExists($creator);

        $free = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->delete(route('admin.users.destroy', $free))->assertSessionHas('status');
        $this->assertModelMissing($free);
    }
}
