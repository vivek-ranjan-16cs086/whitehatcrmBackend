<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Notification;
use App\Models\Project;
use App\Models\Target;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ApiHomeTest extends TestCase
{
    use RefreshDatabase;

    public function test_home_requires_authentication_and_lead_permission(): void
    {
        $this->getJson('/api/v1/home')->assertUnauthorized();
        $this->homeFor(User::factory()->create())->assertForbidden();
    }

    public function test_sales_home_uses_token_identity_even_if_request_asks_for_team_data(): void
    {
        $sales = $this->viewer('sales');
        $other = User::factory()->create();
        Lead::create(['name' => 'My follow-up', 'status' => 'follow_up', 'assigned_to' => $sales->id, 'follow_up_date' => now()->addHour()]);
        Lead::create(['name' => 'My completed follow-up', 'status' => 'follow_up_complete', 'assigned_to' => $sales->id]);
        Lead::create(['name' => 'My deactivated lead', 'status' => 'deactive', 'assigned_to' => $sales->id]);
        Lead::create(['name' => 'My lead without a status', 'status' => null, 'assigned_to' => $sales->id]);
        Lead::create(['name' => 'Unassigned']);
        Lead::create(['name' => 'Other follow-up', 'status' => 'follow_up', 'assigned_to' => $other->id, 'follow_up_date' => now()->addHour()]);
        Notification::create(['user_id' => $sales->id, 'title' => 'Mine', 'message' => 'Test', 'type' => 'TEST', 'is_read' => false]);
        Notification::create(['user_id' => $other->id, 'title' => 'Other', 'message' => 'Test', 'type' => 'TEST', 'is_read' => false]);

        $response = $this->homeFor($sales, '?scope=team&role=super-admin&user_id='.$other->id)
            ->assertOk()
            ->assertJsonPath('data.user.id', $sales->id)
            ->assertJsonPath('data.user.roles', ['sales'])
            ->assertJsonPath('data.scope', 'self')
            ->assertJsonPath('data.unread_notifications', 1)
            ->assertJsonPath('data.follow_up_counts', [
                ['status' => 'follow_up', 'count' => 1],
                ['status' => 'follow_up_expired', 'count' => 0],
                ['status' => 'follow_up_complete', 'count' => 1],
            ])
            ->assertJsonPath('data.decision_focus', null)
            ->assertJsonPath('data.next_best_actions.due_followups.count', 1);

        $cards = array_column($response->json('data.cards'), 'value', 'key');
        $this->assertSame(2, $cards['total_leads']);
        $this->assertSame(2, array_sum(array_column($response->json('data.distribution'), 'count')));
        $this->getJson('/api/v1/due_followup_leads?window_hours=12', ['Authorization' => 'Bearer '.JWTAuth::fromUser($sales)])
            ->assertOk()->assertJsonCount(1, 'data.leads')->assertJsonPath('data.leads.0.name', 'My follow-up');
        $this->getJson('/api/v1/leads', ['Authorization' => 'Bearer '.JWTAuth::fromUser($sales)])
            ->assertOk()
            ->assertJsonPath('data.total_leads', $cards['total_leads']);
        $this->assertSame(1, $cards['followups']);
        $this->assertSame('Follow ups', array_column($response->json('data.cards'), 'label', 'key')['followups']);
        $this->assertArrayNotHasKey('unassigned_leads', $cards);
        $this->assertSame(0, $cards['expired_leads']);
    }

    public function test_super_admin_home_can_see_team_metrics_and_aggregates_weekly_targets(): void
    {
        $admin = $this->viewer('super-admin');
        $project = Project::create(['name' => 'Sample Project', 'email' => 'project@example.test', 'phone' => '1234567890']);
        foreach (User::factory()->count(2)->create() as $agent) {
            Target::create([
                'user_id' => $agent->id, 'project_id' => $project->id,
                'start_day' => now()->toDateString(), 'end_day' => now()->addDays(6)->toDateString(),
            ]);
            Lead::create([
                'name' => 'Booking', 'project_id' => $project->id, 'assigned_to' => $agent->id, 'status' => 'booked',
                'visit_date' => now()->toDateString(), 'visit_status' => 'visited',
            ]);
        }
        Lead::create(['name' => 'Unassigned']);
        Lead::create(['name' => 'Expired', 'status' => 'follow_up_expired', 'assigned_to' => $admin->id, 'follow_up_date' => now()->subDay()]);
        Lead::create(['name' => 'Unassigned completed', 'status' => 'follow_up_complete']);

        $response = $this->homeFor($admin)
            ->assertOk()
            ->assertJsonPath('data.scope', 'team')
            ->assertJsonPath('data.follow_up_counts', [
                ['status' => 'follow_up', 'count' => 0],
                ['status' => 'follow_up_expired', 'count' => 1],
                ['status' => 'follow_up_complete', 'count' => 0],
            ])
            ->assertJsonPath('data.decision_focus.breakdown.overdue_followups', 1)
            ->assertJsonPath('data.next_best_actions.due_followups.scope', 'self');
        $cards = array_column($response->json('data.cards'), 'value', 'key');
        $this->assertSame(5, $cards['total_leads']);
        $this->assertSame(2, $cards['unassigned_leads']);
        $this->assertSame(0, $cards['followups']);
        $this->assertSame(1, $cards['expired_leads']);
        $this->assertSame(2, $cards['weekly_visit_target']);
        $this->assertSame(2, $cards['monthly_booking_target']);
        Lead::create(['name' => 'Other project', 'assigned_to' => $agent->id, 'status' => 'booked']);
        $this->actingAs($admin, 'api')->getJson('/api/v1/counts')->assertOk()
            ->assertJsonPath('data.booked_leads', 3)
            ->assertJsonPath('data.monthly_booking_target', 2);
    }

    public function test_custom_team_viewer_gets_team_scope_from_permissions(): void
    {
        $manager = $this->viewer('manager');
        $manager->givePermissionTo(Permission::create(['name' => 'view_team.lead', 'guard_name' => 'web']));

        $this->homeFor($manager)->assertOk()
            ->assertJsonPath('data.scope', 'team')
            ->assertJsonPath('data.user.roles', ['manager']);
    }

    public function test_presence_and_call_history_are_scoped_to_the_employee(): void
    {
        $this->freezeTime();
        $admin = $this->viewer('super-admin');
        $lead = Lead::create(['name' => 'Test', 'assigned_to' => $admin->id]);
        foreach (['CALL', 'CALL', 'NOTE'] as $type) {
            \App\Models\LeadTimelineEvent::create([
                'user_id' => $admin->id, 'lead_id' => $lead->id, 'event_type' => $type,
            ]);
        }
        $lead->update(['status' => 'follow_up', 'follow_up_date' => now()]);
        $this->actingAs($admin->refresh(), 'api')->postJson('/api/v1/heartbeat')->assertOk()
            ->assertJsonPath('reminders.0.id', $lead->id);
        $this->getJson('/api/v1/heartbeat')->assertOk()->assertJsonPath('data.0.is_online', true);
        $this->getJson('/api/v1/users/'.$admin->id)->assertOk()
            ->assertJsonPath('data.call_attempts', 2)
            ->assertJsonPath('data.last_call_at', now()->startOfSecond()->toIso8601String());
        $this->travel(3)->minutes();
        $this->getJson('/api/v1/heartbeat')->assertJsonPath('data.0.is_online', false);
    }

    public function test_overdue_counts_and_lists_match_admin_monitor_for_each_scope(): void
    {
        $admin = $this->viewer('super-admin');
        $sales = $this->viewer('sales');
        foreach ([$sales->id, $admin->id, null] as $owner) {
            Lead::create(['name' => 'Expired', 'status' => 'follow_up_expired', 'assigned_to' => $owner]);
        }
        Lead::create(['name' => 'Pending', 'status' => 'follow_up', 'assigned_to' => $sales->id, 'follow_up_date' => now()->subDay()]);

        foreach ([[$admin, 3], [$sales, 1]] as [$viewer, $count]) {
            $this->actingAs($viewer, 'api')->getJson('/api/v1/home')->assertOk()
                ->assertJsonPath('data.next_best_actions.overdue_followups.count', $count)
                ->assertJsonCount($count, 'data.expired_followups')
                ->assertJsonPath('data.expired_followups.0.status', 'follow_up_expired');
            foreach (['leads', 'get-leads', 'followup-leads', 'due_followup_leads'] as $route) {
                $this->getJson("/api/v1/$route?attention=overdue")->assertOk()
                    ->assertJsonCount($count, 'data.leads')
                    ->assertJsonPath('data.leads.0.status', 'follow_up_expired');
            }
        }
        $this->actingAs($admin, 'api')->getJson('/api/v1/due_followup_leads')
            ->assertOk()->assertJsonPath('data.total', 3)->assertJsonCount(3, 'data.leads');
        $this->getJson('/api/v1/due_followup_leads?attention=upcoming')->assertOk()->assertJsonCount(0, 'data.leads');
        $this->getJson('/api/v1/due_followup_leads?attention=overdue&window_hours=12')->assertUnprocessable();
    }

    public function test_home_active_leads_are_only_for_the_signed_in_user(): void
    {
        $admin = $this->viewer('super-admin');
        $sales = $this->viewer('sales');
        Lead::create(['name' => 'Admin active', 'status' => 'active', 'assigned_to' => $admin->id]);
        Lead::create(['name' => 'Sales active', 'status' => 'active', 'assigned_to' => $sales->id]);
        Lead::create(['name' => 'Admin follow-up', 'status' => 'follow_up', 'assigned_to' => $admin->id, 'follow_up_date' => now()->addHour()]);

        $this->actingAs($admin, 'api')->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(1, 'data.active_leads')
            ->assertJsonPath('data.active_leads.0.name', 'Admin active')
            ->assertJsonPath('data.active_leads.0.status', 'active');
        $this->actingAs($sales, 'api')->getJson('/api/v1/home')->assertOk()
            ->assertJsonCount(1, 'data.active_leads')
            ->assertJsonPath('data.active_leads.0.name', 'Sales active')
            ->assertJsonPath('data.active_leads.0.status', 'active');
    }

    public function test_sales_can_select_projects_without_managing_them(): void
    {
        $sales = $this->viewer('sales');
        $project = Project::create(['name' => 'Sample', 'email' => 'project@example.test', 'phone' => '1234567890']);
        $this->actingAs($sales, 'api')->getJson('/api/v1/projects')->assertOk()->assertJsonCount(0, 'data');
        $sales->update(['project_id' => $project->id]);
        $this->getJson('/api/v1/projects')->assertOk()
            ->assertJsonPath('data.0.name', 'Sample')->assertJsonMissingPath('data.0.email');
        $this->postJson('/api/v1/projects')->assertForbidden();
        $this->getJson('/api/v1/heartbeat')->assertForbidden();
        $this->actingAs($sales, 'web')->get(route('admin.projects.index'))->assertForbidden();
    }

    public function test_profile_returns_assigned_project_and_can_clear_optional_fields(): void
    {
        $user = $this->viewer('sales');
        $project = Project::create(['name' => 'Sample', 'email' => 'sample@example.test', 'phone' => '1234567890']);
        $user->update(['project_id' => $project->id, 'address' => 'Old address']);
        $this->actingAs($user, 'api')->postJson('/api/v1/update-profile', [
            'address' => '', 'alternate_phone' => '+911234567890', 'project_id' => null,
        ])->assertOk()->assertJsonPath('data.address', null)
            ->assertJsonPath('data.project_name', 'Sample')
            ->assertJsonPath('data.alternate_phone', '+911234567890');
        $this->postJson('/api/v1/update-profile', ['date_of_birth' => 'bad'])->assertUnprocessable();
    }

    private function viewer(string $name): User
    {
        $role = Role::create(['name' => $name, 'guard_name' => 'web']);
        if ($name !== 'super-admin') {
            $role->givePermissionTo(Permission::create(['name' => 'view.lead', 'guard_name' => 'web']));
        }

        return User::factory()->create()->assignRole($role);
    }

    private function homeFor(User $user, string $query = ''): TestResponse
    {
        config(['jwt.secret' => str_repeat('test-key-', 8)]);

        return $this->getJson('/api/v1/home'.$query, ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)]);
    }
}
