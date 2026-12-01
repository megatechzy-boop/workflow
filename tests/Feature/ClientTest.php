<?php

namespace Tests\Feature;

use App\Enums\CalendarStatus;
use App\Enums\Role;
use App\Models\Calendar;
use App\Models\Client;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClientTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_manager_can_manage_clients(): void
    {
        foreach ([Role::Admin, Role::Manager] as $i => $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get('/clients')->assertOk();
            $this->actingAs($user)->post('/clients', ['name' => "Brand $i", 'is_active' => '1'])
                ->assertRedirect('/clients');
        }

        $this->assertSame(2, Client::count());
    }

    public function test_a_client_with_calendars_or_bills_is_not_deleted(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $planned = Client::create(['name' => 'Planned']);
        Calendar::create(['client_id' => $planned->id, 'month' => '2026-11-01', 'created_by' => $admin->id, 'status' => CalendarStatus::ClientApproved]);
        $billed = Client::create(['name' => 'Billed']);
        $bill = Invoice::create(['client_id' => $billed->id, 'invoice_date' => '2026-12-01', 'due_date' => '2026-12-05', 'items' => [['name' => 'Starter package', 'qty' => 1, 'rate' => 5000]]]);
        $bill->payments()->create(['date' => '2026-12-02', 'method' => 'UPI', 'amount' => 5000]);

        foreach ([$planned, $billed] as $client) {
            $this->actingAs($admin)->delete("/clients/{$client->id}")->assertRedirect('/clients');
            $this->actingAs($admin)->get('/clients')->assertSee("{$client->name} was not deleted");
            $this->assertModelExists($client);
        }
        $this->assertModelExists($bill);
        $this->assertSame(1, $bill->payments()->count());

        $empty = Client::create(['name' => 'Empty']);
        $this->actingAs($admin)->delete("/clients/{$empty->id}")->assertSessionHas('status', 'Client deleted.');
        $this->assertModelMissing($empty);
    }

    public function test_other_roles_cannot_open_clients(): void
    {
        foreach ([Role::SocialMediaManager, Role::GraphicDesigner, Role::Client] as $role) {
            $user = User::factory()->create(['role' => $role]);

            $this->actingAs($user)->get('/clients')->assertForbidden();
        }
    }

    public function test_client_role_user_must_be_linked_to_a_client(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $client = Client::create(['name' => 'Acme']);
        $payload = [
            'name' => 'Acme Owner', 'email' => 'owner@acme.test', 'role' => 'client',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ];

        $this->actingAs($admin)->post('/admin/users', $payload)->assertSessionHasErrors('client_id');

        $this->actingAs($admin)->post('/admin/users', $payload + ['client_id' => $client->id])
            ->assertRedirect('/admin/users');
        $this->assertTrue($client->users()->where('email', 'owner@acme.test')->exists());
    }

    public function test_client_id_is_cleared_for_non_client_roles(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin]);
        $client = Client::create(['name' => 'Acme']);

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Staff', 'email' => 'staff@acme.test', 'role' => 'graphic_designer', 'client_id' => $client->id,
            'password' => 'password123', 'password_confirmation' => 'password123',
        ]);

        $this->assertNull(User::where('email', 'staff@acme.test')->value('client_id'));
    }
}
