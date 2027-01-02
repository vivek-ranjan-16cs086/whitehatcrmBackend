<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TeamManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_team_activity_is_read_only_and_scoped_to_roster_and_project(): void
    {
        $this->admin();
        [$manager, $seller, $other] = User::factory()->count(3)->create();
        $project = Project::create(['name' => 'South', 'email' => 'south@example.com', 'phone' => '1234567890']);
        $payload = ['name' => 'South Team', 'project_id' => $project->id, 'team_lead_id' => $manager->id];
        $this->post(route('admin.teams.store'), $payload + ['members' => [$seller->id]])->assertSessionHasNoErrors();
        $team = Team::sole();
        $buyer = Lead::create(['name' => 'Buyer', 'assigned_to' => $seller->id, 'project_name' => $project->name]);
        $outside = Lead::create(['name' => 'Outside', 'assigned_to' => $seller->id]);
        foreach ([[$seller, $buyer, 'My call'], [$other, $buyer, 'Private call'], [$seller, $outside, 'Outside call']] as [$actor, $lead, $message]) {
            \App\Models\LeadTimelineEvent::create(['lead_id' => $lead->id, 'user_id' => $actor->id, 'event_type' => 'CALL', 'message' => $message]);
        }
        $path = 'call_recordings/team.mp3';
        \Illuminate\Support\Facades\Storage::fake('public')->put($path, 'audio');
        $response = \App\Models\LeadResponse::create(['lead_id' => $buyer->id, 'user_id' => $seller->id, 'note' => 'Customer interested', 'call_recording' => $path]);
        $audio = route('admin.teams.recording', [$team, $response]);
        $url = route('admin.teams.activity', $team);
        $this->actingAs($other)->get($url)->assertNotFound();
        $this->actingAs($manager)->get(route('admin.teams.index'))->assertOk()->assertSee('South Team')->assertDontSee('Save Team');
        foreach (['timeline', 'calls'] as $tab) {
            $this->get($url.'?tab='.$tab)->assertOk()->assertSee('My call')->assertDontSee('Private call')->assertDontSee('Outside call');
        }
        $this->get($url.'?tab=leads')->assertSee('Buyer')->assertDontSee('Outside');
        $this->get($url.'?tab=responses')->assertSee('Customer interested');
        $this->get($url.'?member='.$other->id)->assertNotFound();
        $this->put(route('admin.teams.update', $team), $payload)->assertForbidden();
        $this->delete(route('admin.teams.destroy', $team))->assertForbidden();
        $this->postJson(route('lead-managment.update'), ['id' => $buyer->id, 'status' => 'active'])->assertForbidden();
        foreach (['view_team.lead', 'edit.lead', 'delete.lead'] as $permission) {
            $manager->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate($permission, 'web'));
        }
        $this->assertFalse($manager->canViewAllLeads());
        $this->deleteJson(route('lead-management.destroy', $buyer))->assertNotFound();
        $this->postJson(route('lead-management.update-field'), [
            'id' => $buyer->id, 'field' => 'project_name', 'value' => null,
        ])->assertNotFound();
        $this->get($audio)->assertOk();
        $this->actingAs(User::role('super-admin')->first())->put(route('admin.teams.update', $team), $payload + ['members' => []])->assertSessionHasNoErrors();
        $this->actingAs($manager)->get($audio)->assertNotFound();
        $this->get($url)->assertDontSee('My call');
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $this->actingAs($admin);
        return $admin;
    }

    public function test_saved_project_inventory_and_team_project_picker(): void
    {
        $admin = $this->admin();
        $this->get(route('admin.teams.index'))->assertSee('Create a project first');
        $this->post(route('admin.projects.store'), [
            'name' => 'Example Heights', 'email' => 'project@example.test', 'phone' => '1234567890',
            'enable' => 1, 'inventory' => '4 BHK', 'address' => 'Example Road',
        ])->assertSessionHasNoErrors()->assertRedirect();
        $project = Project::sole();
        $this->assertSame('4 BHK', $project->inventory);
        $this->get(route('admin.teams.index'))->assertSee('name="project_ids[]" value="'.$project->id.'"', false)->assertSee('Example Heights');
        $this->post(route('admin.teams.store'), [
            'name' => 'Sales & Support', 'project_id' => $project->id, 'team_lead_id' => $admin->id,
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertTrue(Team::sole()->project->is($project));
    }

    public function test_teams_can_be_created_searched_updated_and_deleted(): void
    {
        $admin = $this->admin();
        $project = Project::create(['name' => 'Team Project', 'email' => 'project@example.com', 'phone' => '1234567890']);
        $payload = ['name' => 'Sales Team', 'project_id' => $project->id, 'team_lead_id' => $admin->id];
        $this->post(route('admin.teams.store'), $payload)->assertRedirect(route('admin.teams.index'));
        $team = Team::firstOrFail();
        $this->get(route('admin.teams.index', ['search' => 'Team Project']))->assertOk()->assertSee('Sales Team')->assertSee($admin->name);
        $this->get(route('admin.teams.index', ['search' => 'no-match']))->assertOk()->assertDontSee('Sales Team');
        $payload['name'] = 'Updated Team';
        $this->put(route('admin.teams.update', $team), $payload)->assertRedirect();
        $this->assertSame('Updated Team', $team->fresh()->name);
        $menus = $this->getJson(route('admin.sidebar.menu'))->json('data.menus');
        $labels = array_column($menus, 'label');
        $this->assertSame('Team Management', $labels[array_search('User Management', $labels) + 1]);
        $this->assertSame('Access Control', end($labels));
        $this->delete(route('admin.teams.destroy', $team))->assertRedirect();
        $this->assertDatabaseMissing('teams', ['id' => $team->id]);
    }

    public function test_team_management_requires_admin_access_and_valid_references(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.teams.index'))->assertForbidden();
        $this->postJson(route('admin.teams.store'), ['name' => 'Unauthorized'])->assertForbidden();
        $this->admin();
        $this->postJson(route('admin.teams.store'), ['name' => 'Invalid', 'project_id' => 999, 'team_lead_id' => 999])
            ->assertUnprocessable()->assertJsonValidationErrors(['project_id', 'team_lead_id']);
    }

    public function test_deactivation_requires_a_valid_reason_and_saves_it_for_reopening(): void
    {
        $this->admin();
        Lead::create(['name' => 'Active option', 'status' => 'active']);
        $lead = Lead::create(['name' => 'Buyer', 'status' => 'deactive']);
        $lead->forceFill(['deactivate_reason' => 'Budget'])->save();
        $payload = ['id' => $lead->id, 'status' => 'deactive'];
        $this->postJson(route('lead-managment.update'), $payload)->assertUnprocessable()->assertJsonValidationErrors('deactivate_reason');
        $this->postJson(route('lead-managment.update'), $payload + ['deactivate_reason' => 'Invalid reason'])
            ->assertUnprocessable()->assertJsonValidationErrors('deactivate_reason');
        $this->postJson(route('lead-managment.update'), $payload + ['deactivate_reason' => 'Budget'])->assertOk();
        $this->assertSame('Budget', $lead->fresh()->deactivate_reason);
        $this->getJson(route('lead-management.ajax-list', ['start' => 0, 'length' => 20]))
            ->assertOk()->assertJsonPath('data.0.edit_data.deactivate_reason', 'Budget');
        $this->postJson(route('lead-managment.update'), ['id' => $lead->id, 'status' => 'active'])->assertOk();
        $this->assertNull($lead->fresh()->deactivate_reason);
    }
}
