<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Asset;
use App\Models\Client;
use App\Models\User;
use App\Support\ChunkedUploads;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ChunkedUploadTest extends TestCase
{
    use RefreshDatabase;

    private Client $acme;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->acme = Client::create(['name' => 'Acme']);
        $this->customer = User::factory()->create(['role' => Role::Client, 'client_id' => $this->acme->id]);
    }

    /** Send $bytes in $parts pieces as the browser does; returns the upload id */
    private function sendPieces(User $user, string $bytes, int $parts, array $skip = []): string
    {
        $id = (string) Str::uuid();
        $size = (int) ceil(strlen($bytes) / $parts);
        for ($i = 0; $i < $parts; $i++) {
            if (in_array($i, $skip, true)) {
                continue;
            }
            $this->actingAs($user)->postJson('/upload-chunk', [
                'id' => $id, 'index' => $i, 'total' => $parts,
                'chunk' => UploadedFile::fake()->createWithContent('blob', substr($bytes, $i * $size, $size)),
            ])->assertOk()->assertJson(['ok' => true]);
        }

        return $id;
    }

    public function test_pieces_are_joined_and_the_form_sees_a_normal_upload(): void
    {
        $fake = UploadedFile::fake()->image('shoot.jpg', 300, 200);
        $photo = file_get_contents($fake->getRealPath());
        $id = $this->sendPieces($this->customer, $photo, 3);
        $this->assertCount(3, Storage::disk('local')->files(ChunkedUploads::dir($this->customer->id, $id)));

        $this->actingAs($this->customer)->withHeaders(['X-Upload-Progress' => '1'])->post('/assets', [
            'client_id' => $this->acme->id,
            '_chunked' => [['field' => 'files[]', 'id' => $id, 'total' => 3, 'name' => 'shoot.jpg', 'type' => 'image/jpeg']],
        ])->assertOk()->assertJsonPath('errors', false);

        $asset = Asset::sole();
        $this->assertSame('shoot.jpg', $asset->original_name);
        $this->assertSame($photo, Storage::disk('local')->get($asset->path)); // same bytes, nothing resized
        $this->assertFalse(Storage::disk('local')->exists(ChunkedUploads::dir($this->customer->id, $id))); // pieces gone
    }

    public function test_a_missing_piece_or_someone_elses_upload_is_refused(): void
    {
        $fake = UploadedFile::fake()->image('a.jpg');
        $photo = file_get_contents($fake->getRealPath());
        $id = $this->sendPieces($this->customer, $photo, 3, skip: [1]);
        $this->actingAs($this->customer)->post('/assets', [
            'client_id' => $this->acme->id,
            '_chunked' => [['field' => 'files[]', 'id' => $id, 'total' => 3, 'name' => 'a.jpg', 'type' => 'image/jpeg']],
        ])->assertSessionHasErrors('files');

        // Pieces sent by one person cannot be used by another
        $id = $this->sendPieces($this->customer, $photo, 1);
        $other = User::factory()->create(['role' => Role::Client, 'client_id' => $this->acme->id]);
        $this->actingAs($other)->post('/assets', [
            'client_id' => $this->acme->id,
            '_chunked' => [['field' => 'files[]', 'id' => $id, 'total' => 1, 'name' => 'a.jpg', 'type' => 'image/jpeg']],
        ])->assertSessionHasErrors('files');
        $this->assertSame(0, Asset::count());

        // The piece route: login, a real id, a piece number inside the total
        auth()->logout();
        $this->postJson('/upload-chunk', ['id' => (string) Str::uuid(), 'index' => 0, 'total' => 1])->assertUnauthorized();
        $this->actingAs($this->customer)->postJson('/upload-chunk', [
            'id' => '../../etc', 'index' => 2, 'total' => 2, 'chunk' => UploadedFile::fake()->createWithContent('blob', 'x'),
        ])->assertUnprocessable()->assertJsonValidationErrors(['id', 'index']);
    }

    public function test_a_wrong_file_type_shows_its_message_instead_of_breaking_the_page(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($tmp, 'not a photo'); // a real file: its type is read from the bytes
        $this->actingAs($this->customer)->from('/assets?client='.$this->acme->id)->followingRedirects()->post('/assets', [
            'client_id' => $this->acme->id, 'files' => [new UploadedFile($tmp, 'a.jpg', 'image/jpeg', UPLOAD_ERR_OK, true)],
        ])->assertOk()->assertSee('Only photos (jpg/png/webp/gif) or videos (mp4/mov) are allowed.');
    }

    public function test_unfinished_uploads_are_removed_after_a_day(): void
    {
        $old = $this->sendPieces($this->customer, 'abcdef', 2, skip: [1]);
        touch(Storage::disk('local')->path(ChunkedUploads::dir($this->customer->id, $old).'/0.part'), now()->subHours(25)->getTimestamp());
        $new = $this->sendPieces($this->customer, 'abcdef', 2, skip: [1]);

        $this->assertSame(1, ChunkedUploads::clearOld());
        $this->assertFalse(Storage::disk('local')->exists(ChunkedUploads::dir($this->customer->id, $old)));
        $this->assertTrue(Storage::disk('local')->exists(ChunkedUploads::dir($this->customer->id, $new)));
    }

    public function test_real_visitor_ip_only_through_cloudflare(): void
    {
        Route::get('/_test-ip', fn (Request $request) => $request->ip());

        // Through Cloudflare: the visitor's IP
        $this->withServerVariables(['REMOTE_ADDR' => '162.158.10.20'])->withHeader('X-Forwarded-For', '49.36.12.34')
            ->get('/_test-ip')->assertSeeText('49.36.12.34');
        // Straight to the server: a made-up header is ignored
        $this->withServerVariables(['REMOTE_ADDR' => '49.36.99.99'])->withHeader('X-Forwarded-For', '1.2.3.4')
            ->get('/_test-ip')->assertSeeText('49.36.99.99');
    }
}
