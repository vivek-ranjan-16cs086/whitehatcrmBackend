<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Target;
use App\Models\User;
use App\Services\DashboardMetrics;
use App\Services\FirebaseNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class VisitReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_assignee_is_reminded_once_and_an_unchanged_visit_is_cancelled_after_ten_minutes(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 5)->setTime(9, 59));
        $user = User::factory()->create();
        $lead = $this->visit($user, now()->addMinute());
        $done = $this->visit($user, now()->addMinute());
        $this->mock(FirebaseNotificationService::class)->shouldReceive('sendToUser')->twice();

        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);

        $this->travel(1)->minutes();
        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $this->assertSame(2, Notification::where('type', Notification::VISIT_DUE)->count());
        $done->refresh()->update(['visit_status' => 'visited']);

        $this->travel(9)->minutes();
        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $this->assertSame('scheduled', $lead->fresh()->visit_status);

        $this->travel(1)->minutes();
        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $this->assertSame('cancelled', $lead->fresh()->visit_status);
        $this->assertSame('visited', $done->fresh()->visit_status);
        $this->assertDatabaseCount('lead_timeline_events', 1);
    }

    public function test_old_visits_are_neither_reminded_nor_cancelled_and_rescheduling_reminds_again(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 5)->setTime(10, 0));
        $user = User::factory()->create();
        $old = $this->visit($user, now()->subDay());
        $lead = $this->visit($user, now());
        $this->mock(FirebaseNotificationService::class)->shouldReceive('sendToUser')->twice();

        $this->artisan('crm:visit-reminder')->assertSuccessful();
        $lead->refresh()->update(['visit_date' => now()->addHour()]);
        $this->travel(1)->hours();
        $this->artisan('crm:visit-reminder')->assertSuccessful();

        $this->assertSame('scheduled', $old->fresh()->visit_status);
        $this->assertSame('scheduled', $lead->fresh()->visit_status);
    }

    public function test_scheduled_visits_require_a_time_on_the_api_and_web(): void
    {
        $admin = User::factory()->create()->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $lead = Lead::create(['name' => 'Buyer', 'status' => 'active', 'assigned_to' => $admin->id]);
        $this->actingAs($admin, 'api');

        foreach (['scheduled', 're-visit-plan'] as $status) {
            $this->postJson("/api/v1/leads/update-lead-status/{$lead->id}", ['note' => 'x', 'visitStatus' => $status, 'visitDate' => '2027-02-01'])
                ->assertUnprocessable()->assertJsonValidationErrors('visitDate');
        }
        $this->postJson('/api/v1/create-lead', ['name' => 'New', 'visit_status' => 'scheduled', 'visit_date' => '2027-02-01'])
            ->assertUnprocessable()->assertJsonValidationErrors('visit_date');
        $this->postJson("/api/v1/leads/update-lead-status/{$lead->id}", ['note' => 'x', 'visitStatus' => 'scheduled', 'visitDate' => '2027-02-01T04:30:00Z'])
            ->assertOk()->assertJsonPath('data.visitDate', '2027-02-01T10:00:00+05:30');

        $this->actingAs($admin, 'web');
        $change = ['id' => $lead->id, 'field' => 'visit_status', 'value' => 're-visit-plan'];
        $this->postJson(route('lead-management.update-field'), $change)->assertUnprocessable();
        $this->postJson(route('lead-management.update-field'), $change + ['visit_date' => '2027-02-02T15:45'])->assertOk();
        $this->assertSame('2027-02-02 15:45', $lead->fresh()->visit_date->format('Y-m-d H:i'));
        $this->postJson(route('lead-management.update-field'), ['id' => $lead->id, 'field' => 'visit_date', 'value' => '2027-02-03'])
            ->assertUnprocessable();
    }

    public function test_existing_dated_visits_are_moved_to_ten_am(): void
    {
        $migration = require database_path('migrations/2027_01_02_000001_add_visit_time_to_leads_table.php');
        $migration->down();
        DB::table('leads')->insert([['name' => 'Dated', 'visit_date' => '2026-04-18'], ['name' => 'Undated', 'visit_date' => null]]);
        $migration->up();

        $this->assertSame('2026-04-18 10:00:00', Lead::where('name', 'Dated')->value('visit_date')->format('Y-m-d H:i:s'));
        $this->assertNull(Lead::where('name', 'Undated')->value('visit_date'));
    }

    public function test_leads_can_still_be_saved_before_the_visit_time_migration_has_run(): void
    {
        $migration = require database_path('migrations/2027_01_02_000001_add_visit_time_to_leads_table.php');
        $migration->down();
        $admin = User::factory()->create()->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));

        $this->actingAs($admin, 'web')
            ->postJson(route('lead-managment.store'), ['name' => 'Early', 'phone' => '1234567890', 'source_website' => 'facebook.com'])
            ->assertOk();
        Lead::where('name', 'Early')->firstOrFail()->update(['visit_status' => 'visited']);

        $this->assertDatabaseHas('leads', ['name' => 'Early', 'visit_status' => 'visited']);
    }

    public function test_target_cards_show_done_against_required_with_monthly_bookings(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 20)->setTime(12, 0));
        $user = User::factory()->create();
        $project = Project::create(['name' => 'Sample', 'email' => 'sample@example.test', 'phone' => '1234567890']);
        $target = fn (string $start, string $end, int $visits, int $bookings, string $status = 'active') => Target::create([
            'user_id' => $user->id, 'project_id' => $project->id, 'start_day' => $start, 'end_day' => $end,
            'site_visited' => $visits, 'booking_set' => $bookings, 'status' => $status,
        ]);
        $target('2027-01-18', '2027-01-24', 2, 2);
        $target('2027-01-04', '2027-01-10', 5, 1);
        $target('2026-12-07', '2026-12-13', 9, 9, 'completed');

        $cards = collect(app(DashboardMetrics::class)->forUser($user, now())['cards'])->keyBy('key');
        $this->assertSame('0/7', $cards['weekly_visit_target']['display']);
        $this->assertSame('0/3', $cards['monthly_booking_target']['display']);
        $this->assertSame('Monthly Target (Booking)', $cards['monthly_booking_target']['label']);

        Lead::create(['name' => 'Visited', 'assigned_to' => $user->id, 'visit_status' => 'visited', 'visit_date' => '2027-01-24 18:00']);
        Lead::create(['name' => 'Booked', 'assigned_to' => $user->id, 'status' => 'booked']);
        $cards = collect(app(DashboardMetrics::class)->forUser($user, now())['cards'])->keyBy('key');
        $this->assertSame('1/7', $cards['weekly_visit_target']['display']);
        $this->assertSame('1/3', $cards['monthly_booking_target']['display']);
    }

    private function visit(User $user, $at): Lead
    {
        return Lead::create(['name' => 'Buyer', 'assigned_to' => $user->id, 'status' => 'active',
            'visit_status' => 'scheduled', 'visit_date' => $at]);
    }
}
