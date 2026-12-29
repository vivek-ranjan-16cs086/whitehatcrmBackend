<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiLeadTransferAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_user_can_transfer_their_own_lead_to_any_user(): void
    {
        $owner = User::factory()->create();
        $destination = User::factory()->create();
        $lead = Lead::create(['name' => 'My lead', 'assigned_to' => $owner->id]);

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/assign-lead', [
                'lead_id' => $lead->id,
                'assigned_to' => $destination->id,
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertSame($destination->id, $lead->fresh()->assigned_to);
    }

    public function test_assigned_user_cannot_transfer_a_lead_assigned_to_another_user(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $destination = User::factory()->create();
        $lead = Lead::create(['name' => 'Other lead', 'assigned_to' => $other->id]);

        $this->actingAs($owner, 'api')
            ->postJson('/api/v1/assign-lead', [
                'lead_id' => $lead->id,
                'assigned_to' => $destination->id,
            ])
            ->assertNotFound();

        $this->assertSame($other->id, $lead->fresh()->assigned_to);
    }

    public function test_team_lead_can_transfer_their_own_lead_but_not_a_member_lead(): void
    {
        $teamLead = User::factory()->create();
        $member = User::factory()->create();
        $destination = User::factory()->create();
        Team::create(['name' => 'North', 'team_lead_id' => $teamLead->id])->members()->attach($member);
        $ownLead = Lead::create(['name' => 'Team lead lead', 'assigned_to' => $teamLead->id]);
        $memberLead = Lead::create(['name' => 'Member lead', 'assigned_to' => $member->id]);

        $this->actingAs($teamLead, 'api')
            ->postJson('/api/v1/leads/' . $ownLead->id . '/assign', [
                'assigned_to' => $destination->id,
            ])
            ->assertOk();
        $this->assertSame($destination->id, $ownLead->fresh()->assigned_to);

        $this->actingAs($teamLead, 'api')
            ->postJson('/api/v1/leads/' . $memberLead->id . '/assign', [
                'assigned_to' => $destination->id,
            ])
            ->assertNotFound();
        $this->assertSame($member->id, $memberLead->fresh()->assigned_to);
    }

    public function test_super_admin_can_still_transfer_any_lead(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'super-admin', 'guard_name' => 'web']));
        $owner = User::factory()->create();
        $destination = User::factory()->create();
        $lead = Lead::create(['name' => 'Admin transfer', 'assigned_to' => $owner->id]);

        $this->actingAs($admin, 'api')
            ->postJson('/api/v1/assign-lead', [
                'lead_id' => $lead->id,
                'assigned_to' => $destination->id,
            ])
            ->assertOk();

        $this->assertSame($destination->id, $lead->fresh()->assigned_to);
    }
}
