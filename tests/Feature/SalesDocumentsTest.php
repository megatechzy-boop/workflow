<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Lead;
use App\Models\SalesDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Sales > Documents: Admin uploads, the sales team opens and sends them on WhatsApp */
class SalesDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create(['role' => Role::Admin]);
        $this->sales = User::factory()->create(['role' => Role::SalesExecutive]);
    }

    private function upload(string $name = 'Rate card 2027.pdf', string $folder = 'Rate card')
    {
        return $this->actingAs($this->admin)->post(route('crm.documents.store'), [
            'folder' => $folder, 'files' => [UploadedFile::fake()->create($name, 200, 'application/pdf')],
        ]);
    }

    public function test_admin_uploads_and_the_sales_team_opens_and_shares(): void
    {
        $this->upload()->assertRedirect(route('crm.documents.index', ['folder' => 'Rate card']));
        $doc = SalesDocument::firstOrFail();
        $this->assertSame('Rate card 2027', $doc->title);
        Storage::disk('local')->assertExists($doc->path);

        $this->actingAs($this->sales)->get(route('crm.documents.index'))->assertOk()
            ->assertSee('Rate card 2027')->assertSee('data-share-file', false)->assertDontSee('Upload</button>', false);
        $this->actingAs($this->sales)->get(route('crm.documents.file', $doc))->assertOk();
        $this->actingAs($this->sales)->get(route('crm.documents.file', [$doc, 'download' => 1]))->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="Rate card 2027.pdf"');
        $this->actingAs($this->sales)->get('/dashboard')->assertSee(route('crm.documents.index')); // in the menu
    }

    public function test_only_admin_uploads_edits_and_deletes(): void
    {
        $this->upload();
        $doc = SalesDocument::firstOrFail();

        $this->actingAs($this->sales)->post(route('crm.documents.store'), ['folder' => 'X', 'files' => [UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')]])->assertForbidden();
        $this->actingAs($this->sales)->put(route('crm.documents.update', $doc), ['folder' => 'X', 'title' => 'Y'])->assertForbidden();
        $this->actingAs($this->sales)->delete(route('crm.documents.destroy', $doc))->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => Role::GraphicDesigner]))->get(route('crm.documents.index'))->assertForbidden();

        $this->actingAs($this->admin)->put(route('crm.documents.update', $doc), ['folder' => 'Pricing', 'title' => 'Price list'])->assertRedirect();
        $this->assertSame(['Pricing', 'Price list'], [$doc->fresh()->folder, $doc->fresh()->title]);
        $this->actingAs($this->admin)->delete(route('crm.documents.destroy', $doc))->assertRedirect();
        $this->assertDatabaseCount('sales_documents', 0);
        Storage::disk('local')->assertMissing($doc->path);
    }

    public function test_unknown_file_types_are_refused(): void
    {
        $this->actingAs($this->admin)->post(route('crm.documents.store'), [
            'folder' => 'X', 'files' => [UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload')],
        ])->assertSessionHasErrors('files.0');
        $this->assertDatabaseCount('sales_documents', 0);
    }

    public function test_client_link_opens_without_login_only_when_signed(): void
    {
        $this->upload();
        $doc = SalesDocument::firstOrFail();

        $this->get($doc->shareUrl())->assertOk();
        $this->get(route('sales-documents.public', $doc))->assertForbidden(); // no signature
        $this->travel(SalesDocument::LINK_DAYS + 1)->days();
        $this->get($doc->shareUrl())->assertOk(); // a new link works
    }

    public function test_lead_page_sends_a_document_to_the_lead_on_whatsapp(): void
    {
        $this->upload();
        $lead = Lead::create(['name' => 'Ravi', 'phone' => '9000000001', 'channel' => 'manual', 'assigned_to' => $this->sales->id]);

        $this->actingAs($this->sales)->get(route('crm.leads.show', $lead))->assertOk()
            ->assertSee('Send a document on WhatsApp')->assertSee('https://wa.me/919000000001?text=Hi%20Ravi', false);
    }
}
