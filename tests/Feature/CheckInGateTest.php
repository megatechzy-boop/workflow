<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Attendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Owner's rule: every team member checks in before using the app (not the Customer, not on Sunday) */
class CheckInGateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['business.check_in_gate' => true]);
        Carbon::setTestNow('2026-12-16 10:00'); // a Wednesday
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_team_member_must_check_in_first_then_goes_on(): void
    {
        foreach ([Role::Admin, Role::GraphicDesigner, Role::SalesExecutive] as $role) {
            $user = User::factory()->create(['role' => $role]);
            $this->actingAs($user)->get('/chat')->assertRedirect(route('attendance.gate'));
            $this->actingAs($user)->get(route('attendance.gate'))->assertOk()->assertSee('Check in to start your day.');

            $this->actingAs($user)->post(route('attendance.checkIn'), ['gate' => 1])->assertRedirect('/chat');
            $this->assertNotNull(Attendance::where('user_id', $user->id)->value('check_in_at'));
            $this->actingAs($user)->get('/chat')->assertOk();
            $this->actingAs($user)->get(route('attendance.gate'))->assertRedirect(route('dashboard'));
        }
    }

    public function test_background_calls_and_logout_are_not_stopped(): void
    {
        $user = User::factory()->create(['role' => Role::SocialMediaManager]);
        $this->actingAs($user)->getJson('/chat')->assertStatus(200);
        $this->actingAs($user)->get('/chat', ['Sec-Fetch-Mode' => 'no-cors'])->assertOk(); // a picture / video on a page
        $this->actingAs($user)->post(route('logout'))->assertRedirect();
    }

    public function test_customer_sunday_and_a_day_the_admin_marked_are_free(): void
    {
        $client = User::factory()->create(['role' => Role::Client]);
        $this->actingAs($client)->get(route('dashboard'))->assertOk();

        $editor = User::factory()->create(['role' => Role::VideoEditor]);
        Attendance::create(['user_id' => $editor->id, 'date' => today(), 'status' => 'leave']);
        $this->actingAs($editor)->get(route('dashboard'))->assertOk();

        Carbon::setTestNow('2026-12-20 10:00'); // Sunday
        $designer = User::factory()->create(['role' => Role::GraphicDesigner]);
        $this->actingAs($designer)->get(route('dashboard'))->assertOk();
    }
}
