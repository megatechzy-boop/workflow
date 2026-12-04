<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\Content;
use App\Models\MetaAdAccount;
use App\Models\MetaBoost;
use App\Models\MetaConnection;
use App\Models\MetaPage;
use App\Models\MetaPost;
use App\Models\Task;
use App\Models\User;
use App\Support\MetaPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MetaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.meta.app_id' => '123', 'services.meta.app_secret' => 'secret']);
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => Role::Admin]);
    }

    private function approvedPost(array $postTypes = ['instagram_post', 'facebook_post'], ?MetaPage $page = null): Content
    {
        $client = Client::create(['name' => 'Acme', 'meta_page_id' => $page?->id]);
        $calendar = Calendar::create(['client_id' => $client->id, 'month' => '2026-11-01', 'created_by' => $this->admin->id, 'status' => CalendarStatus::ClientApproved]);
        $item = $calendar->items()->create(['post_date' => '2026-11-05', 'post_types' => $postTypes]);
        $task = Task::forceCreate(['calendar_item_id' => $item->id, 'assigned_to' => $this->admin->id, 'assigned_by' => $this->admin->id, 'deadline' => '2026-11-03']);
        $content = Content::forceCreate(['task_id' => $task->id, 'post_type' => 'post', 'approver_id' => $this->admin->id, 'status' => ContentStatus::Approved, 'current_version' => 1]);
        $version = $content->versions()->create(['number' => 1, 'caption' => 'Diwali offer', 'hashtags' => '#yoga', 'submitted_by' => $this->admin->id]);
        Storage::disk('local')->put('contents/1/v1/a.jpg', 'x');
        $version->media()->create(['kind' => 'image', 'path' => 'contents/1/v1/a.jpg', 'original_name' => 'a.jpg', 'sort_order' => 1]);

        return $content;
    }

    public function test_admin_connects_facebook_and_pages_are_saved(): void
    {
        Http::fake([
            '*/oauth/access_token*' => Http::response(['access_token' => 'user-token']),
            '*/me/adaccounts*' => Http::response(['data' => [['id' => 'act_55', 'name' => 'Acme Ads', 'currency' => 'INR', 'account_status' => 1], ['id' => 'act_66', 'name' => 'Closed', 'account_status' => 2]]]),
            '*/me/accounts*' => Http::response(['data' => [
                ['id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'instagram_business_account' => ['id' => '999', 'username' => 'acmeyoga']],
            ]]),
        ]);

        $redirect = $this->actingAs($this->admin)->get(route('admin.meta.connect'))->headers->get('Location');
        $this->assertStringContainsString('instagram_content_publish', $redirect);
        parse_str(parse_url($redirect, PHP_URL_QUERY), $query);

        $this->actingAs($this->admin)->get(route('admin.meta.callback', ['code' => 'abc', 'state' => $query['state']]))
            ->assertSessionHas('status', '1 Page(s) and 1 ad account(s) connected. Now link each client to its Page and ad account (Clients > Edit).');

        $page = MetaPage::sole();
        $this->assertSame('acmeyoga', $page->ig_username);
        $this->assertSame('page-token', $page->access_token);
        $this->assertNotSame('page-token', \DB::table('meta_pages')->value('access_token')); // stored encrypted
    }

    public function test_callback_rejects_wrong_state_and_non_admins(): void
    {
        $this->actingAs($this->admin)->get(route('admin.meta.callback', ['code' => 'abc', 'state' => 'forged']))
            ->assertSessionHas('status', 'Facebook connection was cancelled.');
        $this->actingAs(User::factory()->create(['role' => Role::Manager]))->get(route('admin.meta.index'))->assertForbidden();
    }

    public function test_publish_needs_a_linked_page(): void
    {
        $content = $this->approvedPost();
        $this->actingAs($this->admin)->post(route('contents.meta', $content))
            ->assertSessionHas('status', 'Link this client to a Facebook Page first (Clients > Edit).');
        $this->assertSame(0, MetaPost::count());
    }

    public function test_queued_posts_go_to_facebook_and_instagram_then_content_is_published(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999', 'ig_username' => 'acmeyoga']);
        $content = $this->approvedPost(page: $page);
        Http::fake([
            '*/111/photos' => Http::response(['id' => 'photo1', 'post_id' => '111_fb1']),
            '*/999/media' => Http::response(['id' => 'container1']),
            '*/container1*' => Http::response(['status_code' => 'FINISHED']),
            '*/999/media_publish' => Http::response(['id' => 'ig1']),
        ]);

        $this->actingAs($this->admin)->post(route('contents.meta', $content))->assertSessionHas('status', 'Queued. It will be posted within a minute or two.');
        $this->assertSame(2, MetaPost::where('status', 'queued')->count());

        $this->artisan('meta:publish')->assertSuccessful();

        $this->assertSame(['111_fb1', 'ig1'], MetaPost::orderBy('platform')->pluck('post_id')->all());
        $this->assertSame(ContentStatus::Published, $content->fresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/999/media')
            && $r['caption'] === "Diwali offer\n\n#yoga" && str_contains($r['image_url'], 'signature='));
    }

    public function test_failed_post_shows_error_and_can_be_retried(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token']);
        $content = $this->approvedPost(['facebook_post'], $page);
        Http::fake(['*/111/photos' => Http::response(['error' => ['message' => 'Invalid image']], 400)]);

        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->artisan('meta:publish');
        $this->assertSame('Invalid image', MetaPost::sole()->error);
        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertSee('Try again');

        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->assertSame('queued', MetaPost::sole()->status);
    }

    public function test_instagram_reel_is_uploaded_then_retried_and_shows_instagrams_reason(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999', 'ig_username' => 'acmeyoga']);
        $content = $this->approvedPost(['facebook_reel', 'instagram_reel'], $page);
        $content->forceFill(['post_type' => 'reel'])->save();
        $content->versions()->first()->media()->update(['kind' => 'video']);
        Storage::disk('local')->put('contents/1/v1/cover.jpg', 'x');
        $content->versions()->first()->media()->create(['kind' => 'cover', 'path' => 'contents/1/v1/cover.jpg', 'original_name' => 'cover.jpg', 'sort_order' => 2]);
        Http::fake([
            'rupload.facebook.com/*' => Http::response(['success' => true, 'message' => 'Upload successful.']),
            '*/111/videos' => Http::response(['id' => 'vid1']),
            '*/vid1*' => Http::sequence()->push([])->push(['source' => 'https://video.xx.fbcdn.net/v1.mp4']), // processing, then ready
            '*/999/media' => Http::response(['id' => 'container1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v21.0/upload1']),
            '*/container1*' => Http::sequence()
                ->push(['status_code' => 'ERROR'])->push(['status' => 'Error: Media upload has failed with error code 2207076'])
                ->push(['status_code' => 'ERROR'])->push(['status' => 'Error: Media upload has failed with error code 2207077'])
                ->push(['status_code' => 'ERROR'])->push(['status' => 'Error: unsupported format 2207026']),
        ]);

        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->artisan('meta:publish'); // Facebook posted, then Instagram gets the video bytes (no link to fetch)
        Http::assertSent(fn (Request $r) => $r->url() === 'https://rupload.facebook.com/ig-api-upload/v21.0/upload1'
            && $r->hasHeader('Authorization', 'OAuth page-token') && $r->hasHeader('offset', '0') && $r->hasHeader('file_size', '1'));

        // a failed container is made again 5 minutes later (3 containers in all), then the post fails with Instagram's reason
        $instagram = MetaPost::where('platform', 'instagram')->sole();
        $this->assertSame(['queued', null, 1], [$instagram->status, $instagram->container_id, $instagram->container_tries]);
        $this->assertStringStartsWith('Try 1 of 3 failed', $instagram->error);
        $this->artisan('meta:publish'); // not yet
        $this->assertSame(1, $instagram->fresh()->container_tries);
        $this->travel(6)->minutes();
        $this->artisan('meta:publish');
        $this->assertSame(['queued', 2], [$instagram->fresh()->status, $instagram->fresh()->container_tries]);
        $this->travel(6)->minutes();
        $this->artisan('meta:publish'); // try 3 waits while Facebook still processes its copy
        $this->assertSame('queued', $instagram->fresh()->status);
        $this->artisan('meta:publish');
        $this->assertSame(['failed', 3], [$instagram->fresh()->status, $instagram->fresh()->container_tries]);
        $this->assertSame('Instagram could not process the media (ERROR). Error: unsupported format 2207026', $instagram->fresh()->error);

        // tries 1-2: upload (try 1 with the cover), try 3: Facebook's copy as a link, no cover
        $containers = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/999/media'))->map(fn ($pair) => $pair[0])->values();
        $this->assertSame(['resumable', 'resumable', null], $containers->map(fn ($r) => $r['upload_type'] ?? null)->all());
        $this->assertSame('https://video.xx.fbcdn.net/v1.mp4', $containers[2]['video_url']);
        $this->assertSame([true, false, false], $containers->map(fn ($r) => isset($r['cover_url']))->all());
        $this->assertCount(2, Http::recorded(fn (Request $r) => str_contains($r->url(), 'rupload.facebook.com')));
    }

    public function test_failed_reel_upload_is_tried_again_then_facebooks_copy_is_used(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999', 'ig_username' => 'acmeyoga']);
        $content = $this->approvedPost(['facebook_reel', 'instagram_reel'], $page);
        $content->forceFill(['post_type' => 'reel'])->save();
        $content->versions()->first()->media()->update(['kind' => 'video']);
        Http::fake([
            'rupload.facebook.com/*' => Http::response(['debug_info' => ['message' => 'Request processing failed']], 500),
            '*/111/videos' => Http::response(['id' => 'vid1']),
            '*/vid1*' => Http::response(['source' => 'https://video.xx.fbcdn.net/v1.mp4']),
            '*/999/media_publish' => Http::response(['id' => 'ig1']),
            '*/999/media' => Http::response(['id' => 'container1', 'uri' => 'https://rupload.facebook.com/ig-api-upload/v21.0/upload1']),
            '*/container1*' => Http::response(['status_code' => 'FINISHED']),
        ]);

        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->artisan('meta:publish'); // try 1: upload fails, not Failed yet
        $instagram = MetaPost::where('platform', 'instagram')->sole();
        $this->assertSame(['queued', 1], [$instagram->status, $instagram->container_tries]);
        $this->assertStringStartsWith('Try 1 of 3 failed', $instagram->error);
        $this->assertStringContainsString('Request processing failed', $instagram->error);

        $this->travel(6)->minutes();
        $this->artisan('meta:publish'); // try 2: upload fails again
        $this->assertSame(['queued', 2], [$instagram->fresh()->status, $instagram->fresh()->container_tries]);

        $this->travel(6)->minutes();
        $this->artisan('meta:publish'); // try 3: Facebook's copy as a link
        $this->assertSame(['done', 'ig1', 3], [$instagram->fresh()->status, $instagram->fresh()->post_id, $instagram->fresh()->container_tries]);
        $this->assertSame(ContentStatus::Published, $content->fresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/999/media') && ($r['video_url'] ?? null) === 'https://video.xx.fbcdn.net/v1.mp4');
    }

    public function test_schedule_shows_the_post_on_its_scheduled_day(): void
    {
        $this->travelTo('2026-11-20 09:00'); // fixed "today": the publish time below must stay in the future
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999', 'ig_username' => 'acmeyoga']);
        $content = $this->approvedPost(page: $page); // calendar post date: 5 Nov 2026
        $card = route('tasks.show', $content->task); // the post's card links to its task
        $this->actingAs($this->admin)->get('/schedule?month=2026-11')->assertSee($card);

        $this->actingAs($this->admin)->post(route('contents.meta', $content), ['publish_at' => '2026-12-02 10:30']);
        $this->actingAs($this->admin)->get('/schedule?month=2026-11')->assertDontSee($card);
        $this->actingAs($this->admin)->get('/schedule?month=2026-12')->assertSee($card)->assertSee('10:30 AM · moved from 05 Nov');
    }

    public function test_customer_opens_the_post_from_the_schedule(): void
    {
        $content = $this->approvedPost(); // Approved: the Customer may see it
        $customer = User::factory()->create(['role' => Role::Client, 'client_id' => $content->task->item->calendar->client_id]);
        $post = route('contents.show', $content);
        $calendar = route('calendars.show', $content->task->item->calendar);

        $this->actingAs($customer)->get('/schedule?month=2026-11')->assertSee($post)->assertDontSee($calendar)->assertDontSee(route('tasks.show', $content->task));
        $this->get($post)->assertOk();

        // Still with the team: the card opens the calendar, as before
        $content->update(['status' => ContentStatus::Submitted]);
        $this->get('/schedule?month=2026-11')->assertSee($calendar)->assertDontSee($post);

        // The team still goes to the task
        $this->actingAs($this->admin)->get('/schedule?month=2026-11')->assertSee(route('tasks.show', $content->task));
    }

    public function test_no_caption_no_scheduling(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999', 'ig_username' => 'acmeyoga']);
        $content = $this->approvedPost(page: $page);
        $content->versions()->update(['caption' => ' ']);
        $msg = 'Add the caption first: a post without a caption cannot be scheduled or published.';

        $this->actingAs($this->admin)->post(route('contents.meta', $content), ['publish_at' => now()->addDay()->format('Y-m-d H:i')])->assertSessionHas('status', $msg);
        $this->assertSame(0, MetaPost::count());
        $this->actingAs($this->admin)->post(route('contents.status', $content))->assertSessionHas('status', 'Add the caption first: a post without a caption cannot be scheduled.');
        $this->assertSame(ContentStatus::Approved, $content->fresh()->status);

        $content->versions()->update(['caption' => 'Diwali offer']);
        $this->actingAs($this->admin)->post(route('contents.status', $content));
        $this->assertSame(ContentStatus::Scheduled, $content->fresh()->status);
    }

    public function test_media_link_needs_a_valid_signature(): void
    {
        $content = $this->approvedPost();
        $media = $content->versions()->first()->media()->first();

        $this->get(route('meta.media', $media))->assertForbidden();
        $this->get(\URL::temporarySignedRoute('meta.media', now()->addHour(), ['media' => $media->id]))->assertOk();
    }

    public function test_boost_a_published_facebook_post_on_the_clients_ad_account(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token']);
        $content = $this->approvedPost(['facebook_post'], $page);
        $account = MetaAdAccount::create(['account_id' => 'act_55', 'name' => 'Acme Ads', 'currency' => 'INR']);
        $content->task->item->calendar->client->update(['meta_ad_account_id' => $account->id]);
        MetaConnection::create(['user_token' => 'user-token']);
        $post = MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'facebook', 'status' => 'done', 'post_id' => '111_fb1']);
        $content->update(['status' => ContentStatus::Published]);
        Http::fake([
            '*/search*' => Http::response(['data' => [['key' => '1035921', 'name' => 'Solapur']]]),
            '*/act_55/campaigns' => Http::response(['id' => 'c1']),
            '*/act_55/adsets' => Http::response(['id' => 's1']),
            '*/act_55/adcreatives' => Http::response(['id' => 'cr1']),
            '*/act_55/ads' => Http::response(['id' => 'ad1']),
        ]);

        $this->actingAs($this->admin)->post(route('contents.boost', $post), ['daily_budget' => 300, 'days' => 7, 'city' => 'Solapur', 'radius_km' => 15, 'age_min' => 25, 'age_max' => 50])
            ->assertSessionHas('status', 'Boost is live: ₹300/day for 7 day(s).');

        $boost = MetaBoost::sole();
        $this->assertSame(['active', 'c1', 's1', 'ad1'], [$boost->status, $boost->campaign_id, $boost->adset_id, $boost->ad_id]);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/act_55/adsets') && $r['daily_budget'] === 30000
            && json_decode($r['targeting'], true)['geo_locations']['cities'][0] === ['key' => '1035921', 'radius' => 15, 'distance_unit' => 'kilometer']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/act_55/adcreatives') && $r['object_story_id'] === '111_fb1');

        // Designers can't boost
        $designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->actingAs($designer)->post(route('contents.boost', $post), ['daily_budget' => 300, 'days' => 7, 'age_min' => 25, 'age_max' => 50])->assertForbidden();
    }

    public function test_scheduled_post_waits_for_its_time_and_can_be_cancelled(): void
    {
        $this->travelTo('2026-11-01 09:00:00');
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token']);
        $content = $this->approvedPost(['facebook_post'], $page);
        Http::fake(['*/111/photos' => Http::response(['id' => 'photo1', 'post_id' => '111_fb1'])]);

        $this->actingAs($this->admin)->post(route('contents.meta', $content), ['publish_at' => '2026-11-01T08:00'])->assertSessionHasErrors('publish_at');
        $this->actingAs($this->admin)->post(route('contents.meta', $content), ['publish_at' => '2026-11-03T10:00'])
            ->assertSessionHas('status', 'Scheduled for 03 Nov, 10:00 AM.');
        $this->assertSame(ContentStatus::Scheduled, $content->fresh()->status);

        $this->artisan('meta:publish');
        Http::assertNothingSent();

        // Cancel and schedule again, then the time comes
        $this->actingAs($this->admin)->delete(route('contents.meta.unschedule', $content))->assertSessionHas('status', 'Schedule cancelled.');
        $this->assertSame(0, MetaPost::count());
        $this->actingAs($this->admin)->post(route('contents.meta', $content->fresh()), ['publish_at' => '2026-11-03T10:00']);
        $this->travelTo('2026-11-03 10:01:00');
        $this->artisan('meta:publish');
        $this->assertSame('111_fb1', MetaPost::sole()->post_id);
        $this->assertSame(ContentStatus::Published, $content->fresh()->status);
    }

    public function test_published_post_can_retry_a_failed_platform(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999']);
        $content = $this->approvedPost(page: $page);
        $content->update(['status' => ContentStatus::Published]);
        MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'facebook', 'status' => 'done', 'post_id' => '111_1']);
        $ig = MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'instagram', 'status' => 'failed', 'error' => 'Only photo or video']);

        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertSee('Try again');
        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->assertSame('queued', $ig->fresh()->status);
        $this->assertSame('done', MetaPost::where('platform', 'facebook')->value('status')); // Facebook not posted twice

        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertDontSee('Try again');
    }

    public function test_instagram_retry_is_not_a_schedule_and_a_missing_platform_can_be_sent(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999']);
        $content = $this->approvedPost(page: $page);
        MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'facebook', 'status' => 'done', 'post_id' => '111_1']);
        $ig = MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'instagram', 'status' => 'queued',
            'publish_at' => now()->addMinutes(5), 'container_tries' => 1, 'error' => 'Try 1 of 3 failed']);

        // waiting to retry: "Trying again", no "Cancel schedule", and cancelling keeps it
        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertSee('Trying again at')->assertDontSee('Cancel schedule');
        $this->actingAs($this->admin)->delete(route('contents.meta.unschedule', $content));
        $this->assertTrue($ig->exists());

        // a platform with no entry (e.g. removed earlier) gets its own publish button
        $ig->delete();
        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertSee('Publish to Instagram');
        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->assertSame(['done', 'queued'], [MetaPost::where('platform', 'facebook')->value('status'), MetaPost::where('platform', 'instagram')->value('status')]);
    }

    public function test_post_marked_published_by_hand_can_still_be_sent(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999']);
        $content = $this->approvedPost(page: $page);
        $content->update(['status' => ContentStatus::Published]); // "Mark Published" clicked, nothing sent

        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertSee('Publish to');
        $this->actingAs($this->admin)->post(route('contents.meta', $content));
        $this->assertSame(2, MetaPost::where('content_id', $content->id)->where('status', 'queued')->count());

        // once sent (nothing failed) the button goes away: no double posting
        MetaPost::where('content_id', $content->id)->update(['status' => 'done']);
        $this->actingAs($this->admin)->get(route('contents.show', $content))->assertDontSee('Publish to');
    }

    public function test_instagram_uses_facebooks_copy_of_the_photo(): void
    {
        $page = MetaPage::create(['page_id' => '111', 'name' => 'Acme Yoga', 'access_token' => 'page-token', 'ig_user_id' => '999']);
        $content = $this->approvedPost(page: $page);
        $fb = MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'facebook', 'status' => 'queued']);
        $ig = MetaPost::create(['content_id' => $content->id, 'meta_page_id' => $page->id, 'platform' => 'instagram', 'status' => 'queued']);
        Http::fake([
            '*/111_222?*' => Http::response(['attachments' => ['data' => [['target' => ['id' => '333']]]]]),
            '*/333?*' => Http::response(['images' => [['source' => 'https://scontent.fbcdn.net/big.jpg'], ['source' => 'https://scontent.fbcdn.net/small.jpg']]]),
            '*/999/media' => Http::response(['id' => 'cont1']),
            '*/cont1?*' => Http::response(['status_code' => 'IN_PROGRESS']),
        ]);

        MetaPublisher::process($ig->fresh());
        $this->assertSame([0, 'queued'], [$ig->fresh()->attempts, $ig->fresh()->status]); // waits for Facebook

        $fb->update(['status' => 'done', 'post_id' => '111_222']);
        MetaPublisher::process($ig->fresh());
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/999/media') && $r['image_url'] === 'https://scontent.fbcdn.net/big.jpg');
        $this->assertSame('cont1', $ig->fresh()->container_id);
    }

    public function test_png_is_sent_to_meta_as_jpeg(): void
    {
        $content = $this->approvedPost();
        $png = UploadedFile::fake()->image('a.png', 20, 20);
        Storage::disk('local')->put('contents/1/v1/a.png', file_get_contents($png->getPathname()));
        $media = $content->versions()->first()->media()->create(['kind' => 'image', 'path' => 'contents/1/v1/a.png', 'original_name' => 'a.png', 'sort_order' => 2]);

        $response = $this->get(\URL::temporarySignedRoute('meta.media', now()->addHour(), ['media' => $media->id]))->assertOk();
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertSame('image/jpeg', getimagesize($response->getFile()->getPathname())['mime']);
    }
}
