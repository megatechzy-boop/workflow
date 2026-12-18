<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\ContentStatus;
use App\Enums\Role;
use App\Models\Asset;
use App\Models\Calendar;
use App\Models\CalendarItem;
use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssetBulkTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    private User $admin;

    private User $smm;

    private User $customer;

    private User $designer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = Client::create(['name' => 'Acme']);
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->smm = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->client->id]);
    }

    private function asset(User $by, string $name = 'photo.jpg', array $more = []): Asset
    {
        static $n = 0;
        $path = 'assets/'.(++$n).'.jpg';
        Storage::disk('local')->put($path, $name.$n);

        return Asset::create($more + ['client_id' => $this->client->id, 'uploaded_by' => $by->id, 'path' => $path, 'original_name' => $name, 'mime' => 'image/jpeg', 'size' => 1000]);
    }

    private function row(Client $client): CalendarItem
    {
        return Calendar::create(['client_id' => $client->id, 'month' => today()->startOfMonth(), 'created_by' => $this->smm->id, 'status' => CalendarStatus::ClientApproved])
            ->items()->create(['post_date' => today()->addDay(), 'post_types' => ['instagram_post'], 'client_status' => 'approved']);
    }

    /** Names inside the downloaded ZIP */
    private function names($response): array
    {
        $zip = new \ZipArchive;
        $zip->open($response->assertOk()->baseResponse->getFile()->getPathname());
        $names = array_map(fn ($i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
        $zip->close();

        return $names;
    }

    public function test_page_offers_select_only_with_several_files(): void
    {
        $this->asset($this->smm);
        $page = fn () => $this->actingAs($this->smm)->get(route('assets.index', ['client' => $this->client->id]))->assertOk();
        $page()->assertDontSee("on ? 'Cancel' : 'Select'", false);
        $this->asset($this->smm);
        $page()->assertSee("on ? 'Cancel' : 'Select'", false)->assertSee('Select all');
    }

    public function test_sort_by_name_size_and_date(): void
    {
        $this->asset($this->smm, 'beta.jpg', ['size' => 9000]);
        $this->asset($this->smm, 'alpha.jpg', ['size' => 2000]);
        $this->asset($this->smm, 'gamma.jpg', ['size' => 5000]);
        $order = fn (array $more = []) => $this->actingAs($this->smm)->get(route('assets.index', ['client' => $this->client->id] + $more))->assertOk()
            ->viewData('assets')->pluck('original_name')->map(fn ($n) => $n[0])->implode('');

        $this->assertSame('gab', $order());
        $this->assertSame('abg', $order(['sort' => 'name']));
        $this->assertSame('bga', $order(['sort' => 'size']));
        $this->assertSame('gab', $order(['sort' => 'wrong']));
        $this->get(route('assets.index', ['client' => $this->client->id, 'folder' => 'photos', 'sort' => 'name']))->assertOk()->assertViewHas('sort', 'name');
        $this->get(route('assets.index', ['client' => $this->client->id, 'folder' => 'photos', 'sort' => 'size']))->assertOk()->assertViewHas('sort', 'newest');
    }

    public function test_several_files_come_as_one_zip_and_one_as_itself(): void
    {
        $a = $this->asset($this->smm);
        $b = $this->asset($this->customer);
        $this->assertSame(['photo.jpg', 'photo (2).jpg'], $this->names($this->actingAs($this->customer)->get(route('assets.zip', ['ids' => [$a->id, $b->id]]))));
        $this->get(route('assets.zip', ['ids' => [$a->id]]))->assertDownload('photo.jpg');

        // Another brand's file in the list: nothing
        $other = User::factory()->create(['role' => Role::Client, 'client_id' => Client::create(['name' => 'Other'])->id]);
        $this->actingAs($other)->get(route('assets.zip', ['ids' => [$a->id, $b->id]]))->assertForbidden();
    }

    public function test_too_big_or_missing_files_are_told_not_half_downloaded(): void
    {
        $ok = $this->asset($this->smm);
        $big = $this->asset($this->smm, 'big.mp4', ['size' => 400 * 1048576]);
        $this->actingAs($this->smm)->get(route('assets.zip', ['ids' => [$ok->id, $big->id]]))->assertSessionHasErrors('bulk');

        $gone = $this->asset($this->smm, 'gone.jpg');
        Storage::disk('local')->delete($gone->path);
        $this->get(route('assets.zip', ['ids' => [$ok->id, $gone->id]]))->assertSessionHasErrors('bulk');
    }

    public function test_published_files_zip(): void
    {
        $task = $this->row($this->client)->task()->create(['assigned_to' => $this->designer->id, 'assigned_by' => $this->smm->id, 'deadline' => today()]);
        $content = $task->contents()->create(['post_type' => 'carousel', 'status' => ContentStatus::Published, 'current_version' => 1, 'approver_id' => $this->smm->id]);
        $version = $content->versions()->create(['number' => 1, 'submitted_by' => $this->designer->id]);
        $ids = [];
        foreach ([1, 2] as $n) {
            Storage::disk('local')->put("contents/$n.jpg", 'x');
            $ids[] = $version->media()->create(['path' => "contents/$n.jpg", 'original_name' => "$n.jpg", 'mime' => 'image/jpeg', 'kind' => 'image', 'sort_order' => $n])->id;
        }
        $names = $this->names($this->actingAs($this->customer)->get(route('assets.zip', ['type' => 'media', 'ids' => $ids])));
        $this->assertStringEndsWith('carousel-slide-1.jpg', $names[0]);
        $this->assertStringEndsWith('carousel-slide-2.jpg', $names[1]);

        $other = User::factory()->create(['role' => Role::Client, 'client_id' => Client::create(['name' => 'Other'])->id]);
        $this->actingAs($other)->get(route('assets.zip', ['type' => 'media', 'ids' => $ids]))->assertForbidden();
    }

    public function test_delete_takes_only_the_files_one_may_delete(): void
    {
        $mine = $this->asset($this->customer);
        $teams = $this->asset($this->smm);
        $this->actingAs($this->customer)->post(route('assets.bulk'), ['action' => 'delete', 'ids' => [$mine->id, $teams->id]])
            ->assertSessionHas('status', '1 file deleted. 1 left as it was.');
        $this->assertModelMissing($mine);
        $this->assertModelExists($teams);
        Storage::disk('local')->assertMissing($mine->path);
        $this->post(route('assets.bulk'), ['action' => 'delete', 'ids' => [$teams->id]])->assertForbidden();

        $more = $this->asset($this->customer);
        $this->actingAs($this->admin)->post(route('assets.bulk'), ['action' => 'delete', 'ids' => [$teams->id, $more->id]])->assertSessionHas('status', '2 files deleted.');
        $this->assertSame(0, Asset::count());
    }

    public function test_pin_keeps_customer_files_for_good(): void
    {
        $a = $this->asset($this->customer);
        $b = $this->asset($this->customer);
        $this->assertNotNull($a->delete_after);
        $this->actingAs($this->smm)->post(route('assets.bulk'), ['action' => 'pin', 'ids' => [$a->id, $b->id]])->assertSessionHas('status');
        $this->assertTrue($a->fresh()->pinned && $b->fresh()->pinned);
        $this->assertNull($a->fresh()->delete_after);
    }

    public function test_files_go_under_a_post_and_the_designer_is_told_once(): void
    {
        $row = $this->row($this->client);
        $row->task()->create(['assigned_to' => $this->designer->id, 'assigned_by' => $this->smm->id, 'deadline' => today()]);
        $ids = [$this->asset($this->customer)->id, $this->asset($this->customer)->id];

        $this->actingAs($this->smm)->post(route('assets.bulk'), ['action' => 'link', 'ids' => $ids])->assertSessionHasErrors('calendar_item_id');
        $this->post(route('assets.bulk'), ['action' => 'link', 'ids' => $ids, 'calendar_item_id' => $row->id])->assertSessionHas('status');
        $this->assertSame(2, $row->assets()->count());
        $this->assertSame(1, $this->designer->notifications()->count());

        // Never under another brand's post, never by the Customer
        $this->post(route('assets.bulk'), ['action' => 'link', 'ids' => $ids, 'calendar_item_id' => $this->row(Client::create(['name' => 'Other']))->id])->assertStatus(422);
        $this->actingAs($this->customer)->post(route('assets.bulk'), ['action' => 'link', 'ids' => $ids, 'calendar_item_id' => $row->id])->assertForbidden();
    }
}
