<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ApiLeadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_project_filters_apply_before_pagination_and_preserve_lead_and_project_access(): void
    {
        $viewer = $this->userWithLeadViewPermission('sales');
        $other = User::factory()->create();
        $east = Project::create(['name' => 'East', 'phone' => '1234567890', 'email' => 'east@example.test', 'enable' => true]);
        $west = Project::create(['name' => 'West', 'phone' => '1234567890', 'email' => 'west@example.test', 'enable' => true]);
        $viewer->update(['project_id' => $east->id]);
        foreach ([[$viewer, $east], [$other, $east], [$viewer, $west], [$viewer, null]] as [$owner, $project]) {
            Lead::create(['name' => 'Buyer', 'assigned_to' => $owner->id, 'status' => 'follow_up_expired', 'project_name' => $project?->name]);
        }
        $this->actingAs($viewer, 'api');
        foreach (['leads', 'get-leads', 'followup-leads', 'due_followup_leads'] as $route) {
            $url = "/api/v1/$route?attention=overdue&project_id=";
            $total = in_array($route, ['leads', 'get-leads']) ? 'data.total_leads' : 'data.total';
            $this->getJson($url.$east->id)->assertOk()->assertJsonPath($total, 1)
                ->assertJsonPath('data.leads.0.project_id', $east->id);
            $this->getJson($url.$west->id)->assertOk()->assertJsonPath($total, 1);
            $this->getJson($url.'999')->assertOk()->assertJsonPath($total, 0);
        }
        $admin = $other->assignRole(Role::findOrCreate('super-admin', 'web'));
        $this->actingAs($admin, 'api')->getJson('/api/v1/leads?'.http_build_query([
            'project_ids' => [$east->id, $west->id], 'status' => 'follow_up_expired', 'per_page' => 2,
        ]))->assertOk()->assertJsonPath('data.total_leads', 3)->assertJsonPath('data.last_page', 2)
            ->assertJsonCount(2, 'data.leads');
        $this->getJson('/api/v1/leads?project_id=bad')->assertUnprocessable();
        $this->getJson('/api/v1/leads?project_id=1&project_ids[]=2')->assertUnprocessable();
    }

    public function test_follow_up_list_includes_all_follow_up_statuses_and_combines_optional_filters(): void
    {
        $admin = User::factory()->create()->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $assignee = User::factory()->create();
        $default = Lead::create(['name' => 'Pending', 'assigned_to' => $assignee->id, 'status' => 'follow_up']);
        $attributes = [
            'name' => 'Expired', 'assigned_to' => $assignee->id, 'status' => 'follow_up_expired',
            'type' => 'warm', 'visit_status' => 'scheduled', 'visit_date' => '2026-11-30',
            'follow_up_date' => '2026-11-28 18:30:00',
        ];
        $match = Lead::create($attributes);
        $completed = Lead::create(array_replace($attributes, ['status' => 'follow_up_complete']));
        Lead::create(array_replace($attributes, ['status' => 'active']));
        foreach ([
            'assigned_to' => $admin->id, 'type' => 'cold', 'visit_status' => 'visited',
            'visit_date' => '2026-12-01', 'follow_up_date' => '2026-11-29 18:30:00',
        ] as $field => $value) {
            Lead::create(array_replace($attributes, [$field => $value]));
        }

        $this->actingAs($admin, 'api')->getJson('/api/v1/followup-leads')
            ->assertOk()->assertJsonPath('data.total', 8)
            ->assertJsonFragment(['id' => $default->id, 'status' => 'follow_up'])
            ->assertJsonFragment(['id' => $completed->id, 'status' => 'follow_up_complete']);

        $this->getJson('/api/v1/followup-leads?status=active')
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $filters = [
            'status' => 'follow_up_expired', 'assigned_to' => $assignee->id, 'type' => 'warm',
            'visit_status' => 'scheduled', 'visit_date' => '2026-11-30', 'follow_up_date' => '2026-11-28',
            'per_page' => 1,
        ];
        $this->getJson('/api/v1/followup-leads?'.http_build_query($filters))
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.leads.0.id', $match->id)
            ->assertJsonPath('data.per_page', 1);
        $this->getJson('/api/v1/followup-leads?visit_date=2026-02-30')
            ->assertUnprocessable()->assertJsonValidationErrors('visit_date');
    }

    public function test_follow_up_assignee_filter_cannot_expand_personal_scope(): void
    {
        $user = $this->userWithLeadViewPermission();
        $other = User::factory()->create();
        $own = Lead::create(['name' => 'My lead', 'assigned_to' => $user->id, 'status' => 'follow_up_expired']);
        Lead::create(['name' => 'Private lead', 'assigned_to' => $other->id, 'status' => 'follow_up_expired']);

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/followup-leads?status=follow_up_expired&assigned_to='.$other->id)
            ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.leads.0.id', $own->id);
    }

    public function test_source_and_visit_filters_work_individually_together_and_on_both_routes(): void
    {
        $user = $this->userWithLeadViewPermission();
        $match = Lead::create(['name' => 'Matching', 'assigned_to' => $user->id, 'source_website' => 'Facebook', 'visit_status' => 'scheduled']);
        Lead::create(['name' => 'Other visit', 'assigned_to' => $user->id, 'source_website' => 'Facebook', 'visit_status' => 'not_scheduled']);
        Lead::create(['name' => 'Other source', 'assigned_to' => $user->id, 'source_website' => 'Referral', 'visit_status' => 'scheduled']);
        Lead::create(['name' => 'Private match', 'assigned_to' => User::factory()->create()->id, 'source_website' => 'Facebook', 'visit_status' => 'scheduled']);

        $this->actingAs($user, 'api');
        foreach (['/api/v1/leads', '/api/v1/get-leads'] as $route) {
            foreach ([
                ['source_website' => 'Facebook'],
                ['visit_status' => 'scheduled'],
            ] as $filters) {
                $this->getJson($route.'?'.http_build_query($filters))
                    ->assertOk()->assertJsonPath('data.total_leads', 2)->assertJsonCount(2, 'data.leads');
            }
            $this->getJson($route.'?'.http_build_query(['source_website' => 'Facebook', 'visit_status' => 'scheduled', 'status' => 'active', 'type' => 'hot']))
                ->assertOk()->assertJsonPath('data.total_leads', 1)
                ->assertJsonPath('data.leads.0.id', $match->id)->assertJsonCount(1, 'data.leads');
            $this->getJson($route.'?source_website=&visit_status=')
                ->assertOk()->assertJsonPath('data.total_leads', 3);
            $this->getJson($route.'?source_website=Unknown')
                ->assertOk()->assertJsonPath('data.total_leads', 0)->assertJsonCount(0, 'data.leads');
            $this->getJson($route.'?lead_source=Facebook&visit_status=scheduled')
                ->assertOk()->assertJsonPath('data.total_leads', 1)
                ->assertJsonPath('data.leads.0.lead_source', 'Facebook')
                ->assertJsonPath('data.leads.0.source_website', 'Facebook');
        }
    }

    public function test_source_filter_includes_website_leads_without_bypassing_other_filters_or_visibility(): void
    {
        $user = $this->userWithLeadViewPermission();
        $websiteLead = Lead::create(['name' => 'Website lead', 'assigned_to' => $user->id, 'source_website' => 'whitehat.realty', 'visit_status' => 'scheduled']);
        Lead::create(['name' => 'Manual lead', 'assigned_to' => $user->id, 'source_website' => 'Whitehat', 'visit_status' => 'scheduled']);
        Lead::create(['name' => 'Other visit', 'assigned_to' => $user->id, 'source_website' => 'whitehat.realty', 'visit_status' => 'not_scheduled']);
        Lead::create(['name' => 'Private website lead', 'assigned_to' => User::factory()->create()->id, 'source_website' => 'whitehat.realty', 'visit_status' => 'scheduled']);
        Lead::create(['name' => 'Unrelated lead', 'assigned_to' => $user->id, 'source_website' => 'facebook.com', 'visit_status' => 'scheduled']);

        $this->actingAs($user, 'api');
        foreach (['/api/v1/leads', '/api/v1/get-leads'] as $route) {
            foreach (['Whitehat', 'whitehat', ' Whitehat '] as $source) {
                $this->getJson($route.'?'.http_build_query(['source_website' => $source, 'visit_status' => 'scheduled']))
                    ->assertOk()->assertJsonPath('data.total_leads', 2)->assertJsonCount(2, 'data.leads');
            }
            $this->getJson($route.'?source_website=whitehat.realty&visit_status=scheduled')
                ->assertOk()->assertJsonPath('data.total_leads', 1)->assertJsonPath('data.leads.0.id', $websiteLead->id);
        }
    }

    public function test_source_and_visit_filters_reject_non_string_and_oversized_values(): void
    {
        $this->actingAs($this->userWithLeadViewPermission(), 'api');
        foreach (['source_website', 'visit_status'] as $field) {
            foreach ([['scheduled'], str_repeat('x', 256)] as $value) {
                $this->getJson('/api/v1/leads?'.http_build_query([$field => $value]))
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }
    }

    public function test_guest_cannot_list_leads_from_either_api_route(): void
    {
        $this->getJson('/api/v1/leads')->assertUnauthorized();
        $this->getJson('/api/v1/get-leads')->assertUnauthorized();
    }

    public function test_authenticated_user_without_view_permission_cannot_list_leads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/leads')
            ->assertForbidden();
    }

    public function test_user_with_view_permission_can_list_leads(): void
    {
        $user = $this->userWithLeadViewPermission();

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_super_admin_can_list_leads_without_an_explicit_permission(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'super-admin',
            'guard_name' => 'web',
        ]);
        $user = User::factory()->create();
        $user->assignRole($role);

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/leads')
            ->assertOk()
            ->assertJsonPath('status', true);
    }

    public function test_facebook_webhook_retry_updates_the_existing_lead_and_form_page_name(): void
    {
        config(['services.erp.key' => 'test-api-key']);
        $notifications = $this->mock(NotificationService::class);
        $notifications->shouldReceive('sendToRole')->once();

        $payload = [
            'external_id' => '1893247868694559',
            'source_website' => 'facebook.com',
            'name' => 'Rakesh Mathur',
            'phone' => '+919711389347',
            'email' => 'rakesh@example.com',
            'source_page_name' => 'Forest Walk Diwali 2026',
            'message' => 'Facebook Lead Ads | Form: Forest Walk Diwali 2026 | Purchase timeline: Immediate',
        ];

        $this->postJson('/api/v1/leads/store', $payload, ['x-api-key' => 'test-api-key'])
            ->assertOk()
            ->assertJsonPath('data.project_name', 'Forest Walk Diwali 2026');

        $payload['source_page_name'] = 'Old form name';
        $payload['message'] = 'Facebook Lead Ads | Form: Forest Walk Diwali 2026 Updated | Purchase timeline: Immediate';

        $this->postJson('/api/v1/leads/store', $payload, ['x-api-key' => 'test-api-key'])
            ->assertOk()
            ->assertJsonPath('data.project_name', 'Forest Walk Diwali 2026 Updated')
            ->assertJsonPath('data.message', $payload['message']);

        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseHas('leads', [
            'external_id' => '1893247868694559',
            'source_website' => 'facebook.com',
            'project_name' => 'Forest Walk Diwali 2026 Updated',
            'message' => $payload['message'],
        ]);
    }

    public function test_meta_app_name_is_saved_without_changing_the_facebook_form_page_name(): void
    {
        config(['services.erp.key' => 'test-api-key']);
        $notifications = $this->mock(NotificationService::class);
        $notifications->shouldReceive('sendToRole')->once();

        $payload = [
            'external_id' => '1893247868694560',
            'source_website' => 'facebook.com',
            'name' => 'Wooden Strings Customer',
            'phone' => '9876543210',
            'source_page_name' => 'TWS Instant Form',
            'meta_app_name' => 'The Wooden Strings',
            'message' => 'Facebook Lead Ads | Form: TWS Instant Form | Property location: Pune',
        ];

        $this->postJson('/api/v1/leads/store', $payload, ['x-api-key' => 'test-api-key'])
            ->assertOk()
            ->assertJsonPath('data.project_name', 'TWS Instant Form')
            ->assertJsonPath('data.meta_app_name', 'The Wooden Strings')
            ->assertJsonPath('data.message', $payload['message']);

        $this->assertDatabaseHas('leads', [
            'external_id' => '1893247868694560',
            'source_website' => 'facebook.com',
            'project_name' => 'TWS Instant Form',
            'meta_app_name' => 'The Wooden Strings',
        ]);
    }

    public function test_website_lead_keeps_its_page_under_the_current_or_legacy_field(): void
    {
        config(['services.erp.key' => 'test-api-key']);
        $this->mock(NotificationService::class)->shouldReceive('sendToRole');

        foreach (['project_name' => '1111111111', 'source_page_name' => '2222222222'] as $field => $phone) {
            $this->postJson('/api/v1/leads/store', [
                'source_website' => 'whitehat.realty', 'name' => 'Website Buyer', 'phone' => $phone,
                $field => 'Smartworld Suites',
            ], ['x-api-key' => 'test-api-key'])->assertOk()->assertJsonPath('data.project_name', 'Smartworld Suites');

            $this->assertDatabaseHas('leads', ['phone' => $phone, 'project_name' => 'Smartworld Suites']);
        }
    }

    public function test_website_page_links_fill_the_project_name(): void
    {
        config(['services.erp.key' => 'test-api-key']);
        $this->mock(NotificationService::class)->shouldReceive('sendToRole');
        $link = 'https://www.360propguide.com/projects/crc-joyous?utm='.str_repeat('a', 300);

        foreach ([
            '3333333333' => ['submittedVia', $link, 'crc-joyous'],
            '4444444444' => ['source_page', 'Forest Walk', 'Forest Walk'],
            '5555555555' => ['submittedVia', 'https://www.360propguide.com/ready-to-move-flats', null],
        ] as $phone => [$field, $page, $expected]) {
            $this->postJson('/api/v1/leads/store', [
                'source_website' => '360propguide.com', 'name' => 'Website Buyer', 'phone' => (string) $phone, $field => $page,
            ], ['x-api-key' => 'test-api-key'])->assertOk()->assertJsonPath('data.project_name', $expected);
        }
    }

    public function test_lead_responses_carry_the_project_fields_the_mobile_apps_read(): void
    {
        $lead = Lead::create(['name' => 'Named', 'source_website' => 'whitehat.realty', 'project_name' => 'anantara-world']);
        $blank = Lead::create(['name' => 'Blank']);

        $named = (new \App\Http\Resources\LeadResource($lead->fresh()))->resolve();
        $this->assertSame(['id' => \App\Models\Project::sole()->id, 'name' => 'Anantara World'], $named['project']);
        $this->assertSame('anantara-world', $named['pageKey']);
        $this->assertNull((new \App\Http\Resources\LeadResource($blank->fresh()))->resolve()['project']);
    }

    public function test_duplicate_phone_with_a_different_facebook_lead_id_is_still_rejected(): void
    {
        config(['services.erp.key' => 'test-api-key']);
        $notifications = $this->mock(NotificationService::class);
        $notifications->shouldReceive('sendToRole')->twice();

        $this->postJson('/api/v1/leads/store', [
            'external_id' => '1001',
            'source_website' => 'facebook.com',
            'name' => 'Existing Facebook lead',
            'phone' => '1234567890',
        ], ['x-api-key' => 'test-api-key'])->assertOk();

        $this->postJson('/api/v1/leads/store', [
            'external_id' => '1002',
            'source_website' => 'facebook.com',
            'name' => 'Different Facebook lead',
            'phone' => '1234567890',
        ], ['x-api-key' => 'test-api-key'])->assertStatus(409);

        $this->assertDatabaseCount('leads', 1);
    }

    public function test_renamed_view_only_role_cannot_fetch_another_users_lead_by_id(): void
    {
        $user = $this->userWithLeadViewPermission('business-associate');
        $lead = Lead::create([
            'name' => 'Private lead',
            'assigned_to' => User::factory()->create()->id,
        ]);

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/leads/'.$lead->id)
            ->assertNotFound();
    }

    private function userWithLeadViewPermission(string $roleName = 'lead-reader'): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::firstOrCreate([
            'name' => 'view.lead',
            'guard_name' => 'web',
        ]);
        $role = Role::create([
            'name' => $roleName,
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permission);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }
}
