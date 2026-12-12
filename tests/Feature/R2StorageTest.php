<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\Content;
use App\Models\ContentMedia;
use App\Models\Task;
use App\Models\User;
use App\Notifications\WorkflowNotification;
use App\Support\StorageRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class R2StorageTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $smm;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['filesystems.disks.r2' => array_merge(config('filesystems.disks.r2'), ['key' => 'k', 'secret' => 's', 'bucket' => 'b', 'endpoint' => 'https://r2.test'])]);
        Storage::fake('local');
        Storage::fake('r2');
        Storage::disk('r2')->buildTemporaryUrlsUsing(fn ($path) => 'https://r2.test/signed/'.$path);
        $this->client = Client::create(['name' => 'Acme']);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->client->id]);
    }

    private function asset(string $name, array $extra = []): Asset
    {
        Storage::disk('local')->put("assets/{$this->client->id}/$name", 'bytes-of-'.$name);
        $by = $extra['uploaded_by'] ?? $this->customer->id;
        unset($extra['uploaded_by']);
        $asset = Asset::create(['client_id' => $this->client->id, 'uploaded_by' => $by, 'path' => "assets/{$this->client->id}/$name",
            'original_name' => $name, 'mime' => str_ends_with($name, '.mp4') ? 'video/mp4' : 'image/jpeg', 'size' => 100]);
        $asset->forceFill(['created_at' => now()->subHour()] + $extra)->save();

        return $asset->fresh();
    }

    /** a post with versions of one image each; returns [content, [v1 media, v2 media ...]] */
    private function makePost(ContentStatus $status, int $versions): array
    {
        $calendar = Calendar::create(['client_id' => $this->client->id, 'month' => '2026-12-01', 'status' => CalendarStatus::ClientApproved, 'created_by' => $this->smm->id]);
        $item = $calendar->items()->create(['post_date' => '2026-12-05', 'post_types' => ['instagram_post']]);
        $task = Task::forceCreate(['calendar_item_id' => $item->id, 'assigned_to' => $this->smm->id, 'assigned_by' => $this->smm->id, 'deadline' => '2026-12-03']);
        $content = Content::forceCreate(['task_id' => $task->id, 'post_type' => 'post', 'approver_id' => $this->smm->id, 'status' => $status, 'current_version' => $versions]);
        $media = [];
        for ($n = 1; $n <= $versions; $n++) {
            $v = $content->versions()->create(['number' => $n, 'submitted_by' => $this->smm->id]);
            Storage::disk('local')->put("contents/{$content->id}/v$n/a.jpg", "v$n");
            $media[$n] = $v->media()->create(['kind' => 'image', 'path' => "contents/{$content->id}/v$n/a.jpg", 'original_name' => 'a.jpg', 'sort_order' => 1]);
        }

        return [$content, $media];
    }

    public function test_new_brand_file_is_kept_60_days_and_shows_its_date(): void
    {
        $asset = $this->asset('shoot.jpg');

        $this->assertSame(now()->addDays(60)->toDateString(), $asset->delete_after->toDateString());
        $this->actingAs($this->smm)->get(route('assets.index', ['client' => $this->client->id]))
            ->assertSee('Deletes on '.$asset->delete_after->format('d M Y'))->assertSee('Pin');
        $this->actingAs($this->customer)->get(route('assets.index'))->assertSee('Deletes on')->assertDontSee('assets/'.$asset->id.'/pin');
    }

    public function test_team_uploads_stay_on_the_server_and_are_never_deleted(): void
    {
        Notification::fake();
        $logo = $this->asset('logo.png', ['uploaded_by' => $this->smm->id]);
        $this->assertNull($logo->delete_after);

        StorageRules::offload(0);
        $this->travel(90)->days();
        StorageRules::cleanup();

        $this->assertSame('local', $logo->fresh()->disk);
        Storage::disk('local')->assertExists($logo->path);
        Notification::assertNothingSent();
        $this->actingAs($this->smm)->get(route('assets.index', ['client' => $this->client->id]))->assertDontSee('Deletes on')
            ->assertDontSee(route('assets.pin', $logo));
        $this->post(route('assets.pin', $logo))->assertForbidden(); // nothing to pin: it is kept anyway
    }

    public function test_team_pins_a_file_customer_cannot(): void
    {
        $asset = $this->asset('logo.png');

        $this->actingAs($this->customer)->post(route('assets.pin', $asset))->assertForbidden();
        $this->actingAs($this->smm)->post(route('assets.pin', $asset))->assertRedirect();
        $this->assertTrue($asset->fresh()->pinned);
        $this->assertNull($asset->fresh()->delete_after);

        $this->post(route('assets.pin', $asset)); // unpin: 60 days from today again
        $this->assertFalse($asset->fresh()->pinned);
        $this->assertSame(now()->addDays(60)->toDateString(), $asset->fresh()->delete_after->toDateString());
    }

    public function test_offload_moves_files_not_pinned_to_r2_and_brings_pinned_back(): void
    {
        $raw = $this->asset('raw.mp4');
        $logo = $this->asset('logo.png', ['pinned' => true]);
        $fresh = $this->asset('just-now.jpg');
        $fresh->forceFill(['created_at' => now()])->save(); // still being worked on: waits a few minutes
        $back = $this->asset('kit.jpg');
        Storage::disk('r2')->put($back->path, Storage::disk('local')->get($back->path));
        Storage::disk('local')->delete($back->path);
        $back->forceFill(['disk' => 'r2', 'pinned' => true])->save();

        [$up, $down, $failed] = StorageRules::offload(0);

        $this->assertSame([1, 1, 0], [$up, $down, $failed]);
        $this->assertSame('r2', $raw->fresh()->disk);
        Storage::disk('r2')->assertExists($raw->path);
        Storage::disk('local')->assertMissing($raw->path);
        $this->assertSame('local', $logo->fresh()->disk);
        $this->assertSame('local', $fresh->fresh()->disk);
        $this->assertSame('local', $back->fresh()->disk);
        Storage::disk('local')->assertExists($back->path);
        Storage::disk('r2')->assertMissing($back->path);
    }

    public function test_a_failed_upload_stops_the_job_for_15_minutes(): void
    {
        $gone = $this->asset('gone.mp4');
        Storage::disk('local')->delete($gone->path); // missing on the server: skipped, never blocks the rest
        $first = $this->asset('first.mp4');
        $second = $this->asset('second.mp4');
        // R2 refuses the first file: the run stops there and the job waits
        $working = Storage::disk('r2');
        $r2 = \Mockery::mock($working)->makePartial();
        $r2->shouldReceive('writeStream')->andThrow(new \RuntimeException('handshake failure'));
        Storage::set('r2', $r2);

        $this->assertSame([0, 0, 1], StorageRules::offload(0));
        $this->assertSame('local', $first->fresh()->disk);
        $this->assertSame([0, 0, 0], StorageRules::offload(0)); // paused: R2 is not called again

        Storage::set('r2', $working);
        $this->travel(16)->minutes();
        $this->assertSame([2, 0, 0], StorageRules::offload(0));
        $this->assertSame('local', $gone->fresh()->disk);
        $this->assertSame('r2', $second->fresh()->disk);
    }

    public function test_nothing_moves_without_r2_keys(): void
    {
        config(['filesystems.disks.r2.key' => null]);
        $raw = $this->asset('raw.mp4');

        $this->assertSame([0, 0, 0], StorageRules::offload(0));
        $this->assertSame('local', $raw->fresh()->disk);
        $this->artisan('storage:offload')->expectsOutput('R2 / B2 keys are not in the .env: nothing moved.')->assertSuccessful();
    }

    public function test_a_file_on_r2_opens_through_a_signed_r2_link(): void
    {
        $asset = $this->asset('raw.mp4');
        StorageRules::offload(0);

        $this->actingAs($this->customer)->get(route('assets.show', $asset))->assertRedirect('https://r2.test/signed/'.$asset->path);
        $this->get(route('assets.download', $asset))->assertRedirect('https://r2.test/signed/'.$asset->path);
        $this->actingAs(User::factory()->create(['role' => Role::Client]))->get(route('assets.show', $asset))->assertForbidden(); // other brand
    }

    public function test_customer_and_team_are_told_15_days_before_then_files_go(): void
    {
        Notification::fake();
        $old = $this->asset('old.mp4', ['delete_after' => now()->addDays(14)]);
        $later = $this->asset('later.jpg');
        $pinned = $this->asset('logo.png', ['pinned' => true, 'delete_after' => null]);

        StorageRules::cleanup();
        Notification::assertSentTo($this->customer, WorkflowNotification::class);
        $this->assertNotNull($old->fresh()->delete_notice_at);
        $this->assertNull($later->fresh()->delete_notice_at);

        $this->travel(15)->days();
        StorageRules::cleanup();
        $this->assertNull(Asset::find($old->id));
        Storage::disk('local')->assertMissing($old->path);
        $this->assertNotNull(Asset::find($later->id));
        $this->assertNotNull(Asset::find($pinned->id));
    }

    public function test_never_deleted_without_a_notice_first(): void
    {
        $missed = $this->asset('missed.jpg', ['delete_after' => now()->subDay()]); // the daily job did not run for a while

        StorageRules::cleanup();

        $this->assertNotNull(Asset::find($missed->id));
        $this->assertNotNull($missed->fresh()->delete_notice_at);
    }

    public function test_old_versions_go_7_days_after_publish_and_final_files_move_to_r2(): void
    {
        [$content, $media] = $this->makePost(ContentStatus::Approved, 2);
        $content->update(['status' => ContentStatus::Published]);
        $this->assertNotNull($content->fresh()->published_at);

        StorageRules::cleanup();
        StorageRules::offload(0);
        $this->assertNotNull(ContentMedia::find($media[1]->id)); // not 7 days yet
        $this->assertSame('local', $media[2]->fresh()->disk);  // not a day yet

        $this->travel(2)->days();
        StorageRules::offload(0);
        $this->assertSame('r2', $media[2]->fresh()->disk);
        Storage::disk('r2')->assertExists($media[2]->path);
        $this->assertSame('local', $media[1]->fresh()->disk); // old versions never move: they are deleted

        $this->travel(6)->days();
        StorageRules::cleanup();
        $this->assertNull(ContentMedia::find($media[1]->id));
        Storage::disk('local')->assertMissing($media[1]->path);
        $this->assertNotNull(ContentMedia::find($media[2]->id));
        $this->assertSame(2, $content->versions()->count()); // history stays

        $this->actingAs($this->smm)->get(route('media.show', $media[2]))->assertRedirect('https://r2.test/signed/'.$media[2]->path);
    }

    public function test_posts_not_published_keep_all_versions(): void
    {
        [, $media] = $this->makePost(ContentStatus::Approved, 2);
        $this->travel(30)->days();

        StorageRules::cleanup();
        StorageRules::offload(0);

        $this->assertNotNull(ContentMedia::find($media[1]->id));
        $this->assertSame('local', $media[2]->fresh()->disk);
    }

    public function test_zip_of_a_version_works_with_files_on_r2(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The zip temp file is not readable back on the Windows dev machine; runs on Linux.');
        }
        [$content, $media] = $this->makePost(ContentStatus::Published, 1);
        Storage::disk('r2')->put($media[1]->path, 'v1');
        Storage::disk('local')->delete($media[1]->path);
        $media[1]->forceFill(['disk' => 'r2'])->save();

        $this->actingAs($this->smm)->get(route('contents.downloadAll', $content))->assertOk()->assertDownload();
    }

    public function test_admin_storage_page_shows_where_files_are(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $this->asset('raw.mp4');                                          // Customer upload: to R2
        $this->asset('logo.png', ['uploaded_by' => $this->smm->id]);      // team upload: stays
        $this->asset('old.jpg', ['delete_after' => now()->addDays(5)]);   // deleted soon
        StorageRules::offload(0);

        $page = $this->actingAs($admin)->get(route('admin.storage.index'))->assertOk();
        $page->assertSeeInOrder(['Cloudflare R2', 'of 10.00 GB free', 'This server'])
            ->assertSeeInOrder(['Customer uploads', '0', '2', 'Team uploads', '1', '0'])
            ->assertSee('1 Customer upload(s) deleted in the next 15 days:')->assertSee('Acme');

        $this->actingAs($this->smm)->get(route('admin.storage.index'))->assertForbidden();
        $this->actingAs($this->customer)->get(route('admin.storage.index'))->assertForbidden();
    }

    private function withB2(): void
    {
        config(['filesystems.disks.b2' => array_merge(config('filesystems.disks.b2'), ['key' => 'k', 'secret' => 's', 'bucket' => 'lib', 'endpoint' => 'https://b2.test'])]);
        Storage::fake('b2');
        Storage::disk('b2')->buildTemporaryUrlsUsing(fn ($path) => 'https://b2.test/signed/'.$path);
    }

    public function test_with_b2_team_uploads_and_pinned_files_go_there_and_follow_pin_changes(): void
    {
        $this->withB2();
        $logo = $this->asset('logo.png', ['uploaded_by' => $this->smm->id]);
        $kept = $this->asset('kept.jpg', ['pinned' => true, 'delete_after' => null]);
        $raw = $this->asset('raw.mp4');

        $this->assertSame([3, 0, 0], StorageRules::offload(0));
        $this->assertSame(['b2', 'b2', 'r2'], [$logo->fresh()->disk, $kept->fresh()->disk, $raw->fresh()->disk]);
        Storage::disk('b2')->assertExists($logo->path);
        Storage::disk('local')->assertMissing($logo->path);

        // unpin: B2 -> R2 (and 60 days again); pin: R2 -> B2
        $this->actingAs($this->smm)->post(route('assets.pin', $kept));
        $this->post(route('assets.pin', $raw));
        $this->assertSame([2, 0, 0], StorageRules::offload(0));
        $this->assertSame(['r2', 'b2'], [$kept->fresh()->disk, $raw->fresh()->disk]);
        Storage::disk('r2')->assertExists($kept->path);
        Storage::disk('b2')->assertMissing($kept->path);

        $this->get(route('assets.download', $logo))->assertRedirect('https://b2.test/signed/'.$logo->path);
        $this->assertSame([0, 0, 0], StorageRules::offload(0)); // all in place
    }

    public function test_a_broken_b2_does_not_stop_r2(): void
    {
        $this->withB2();
        $logo = $this->asset('logo.png', ['uploaded_by' => $this->smm->id]);
        $raw = $this->asset('raw.mp4');
        $b2 = \Mockery::mock(Storage::disk('b2'))->makePartial();
        $b2->shouldReceive('writeStream')->andThrow(new \RuntimeException('B2 down'));
        Storage::set('b2', $b2);

        $this->assertSame([1, 0, 1], StorageRules::offload(0));
        $this->assertSame(['local', 'r2'], [$logo->fresh()->disk, $raw->fresh()->disk]);
        $this->assertTrue(StorageRules::paused('b2'));
        $this->assertFalse(StorageRules::paused('r2'));
    }

    public function test_storage_page_shows_b2(): void
    {
        $this->withB2();
        $this->asset('logo.png', ['uploaded_by' => $this->smm->id]);
        StorageRules::offload(0);

        $this->actingAs(User::factory()->create(['role' => Role::Admin]))->get(route('admin.storage.index'))->assertOk()
            ->assertSeeInOrder(['Cloudflare R2', 'Backblaze B2', 'of 10.00 GB free', 'This server'])
            ->assertSeeInOrder(['Team uploads', '0', '0', '1']); // server, R2, B2
    }

    public function test_only_one_run_moves_files_at_a_time(): void
    {
        $raw = $this->asset('raw.mp4');
        $lock = Cache::lock('storage-offload-run', 60);
        $lock->get(); // the every-minute job is running

        $this->assertSame([0, 0, 0], StorageRules::offload(0));
        $this->artisan('storage:offload')->expectsOutput('The every-minute job is moving files right now. Try again in a minute.')->assertSuccessful();
        $this->assertSame('local', $raw->fresh()->disk);

        $lock->release();
        $this->assertSame([1, 0, 0], StorageRules::offload(0));
    }
}
