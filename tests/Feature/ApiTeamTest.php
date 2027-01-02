<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadResponse;
use App\Models\LeadTimelineEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ApiTeamTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_executive_receives_assignments_on_login_profile_and_team_requests(): void
    {
        [$manager, $seller] = User::factory()->count(2)->create();
        $seller->assignRole(Role::findOrCreate('Business Executive', 'web'));
        $first = Project::create(['name' => 'A', 'email' => 'a@example.test', 'phone' => '1234567890', 'enable' => true]);
        $second = Project::create(['name' => 'B', 'email' => 'b@example.test', 'phone' => '1234567890', 'enable' => true]);
        $team = Team::create(['name' => 'North', 'team_lead_id' => $manager->id, 'project_id' => $first->id]);
        $team->projects()->attach([$first->id, $second->id]);
        $team->members()->attach($seller);
        $team->memberProjects()->attach($second->id, ['user_id' => $seller->id]);

        $token = $this->postJson('/api/v1/sign-in', ['email' => $seller->email, 'password' => 'password'])
            ->assertOk()->assertJsonPath('data.user.teams.0.name', 'North')
            ->assertJsonPath('data.user.projects.0.id', $second->id)->json('data.access_token');
        $this->withToken($token);
        $this->getJson('/api/v1/user')->assertOk()->assertJsonPath('data.teams.0.projects.0.name', 'B')
            ->assertJsonCount(1, 'data.projects');
        $this->postJson('/api/v1/update-profile', ['address' => 'North'])->assertOk()
            ->assertJsonPath('data.teams.0.id', $team->id)->assertJsonPath('data.projects.0.name', 'B');
        $this->getJson('/api/v1/teams')->assertOk()->assertJsonCount(1, 'data.teams.0.projects')
            ->assertJsonPath('data.teams.0.project.id', $second->id);
        $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second->id);
    }

    public function test_one_team_per_seller_and_project_access_within_that_team(): void
    {
        [$admin, $manager, $seller] = User::factory()->count(3)->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $seller->assignRole(Role::findOrCreate('Sales Person', 'web'));
        [$a, $b, $c, $outside] = collect(['A', 'B', 'C', 'D'])->map(fn ($name) => Project::create([
            'name' => $name, 'email' => "$name@example.test", 'phone' => '1234567890', 'enable' => true,
        ]));
        $payload = [
            'name' => 'North', 'team_lead_id' => $manager->id, 'members' => [$seller->id],
            'project_ids' => [$a->id, $b->id, $c->id],
            'member_projects' => [$seller->id => [$a->id, $b->id]],
        ];
        $this->actingAs($admin, 'api');
        $this->postJson('/api/v1/teams', array_replace($payload, [
            'member_projects' => [$seller->id => [$outside->id]],
        ]))->assertUnprocessable();
        $this->postJson('/api/v1/teams', $payload)->assertCreated()->assertJsonCount(3, 'data.projects');
        $team = Team::sole();
        $this->postJson('/api/v1/teams', $payload)->assertUnprocessable();
        $this->getJson('/api/v1/users/'.$seller->id)->assertOk()->assertJsonCount(2, 'data.teams.0.projects');
        $this->actingAs($seller, 'api')->getJson('/api/v1/projects')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/projects/'.$c->id)->assertNotFound();
        $this->getJson('/api/v1/teams')->assertOk()->assertJsonCount(2, 'data.teams.0.projects');
        foreach ([$a, $b, $c, $outside] as $project) {
            Lead::create(['name' => 'Buyer', 'assigned_to' => $seller->id, 'project_name' => $project->name]);
        }
        $this->actingAs($manager, 'api')->getJson('/api/v1/projects')->assertOk()->assertJsonCount(3, 'data');
        $this->getJson("/api/v1/teams/$team->id/activity?tab=leads")->assertOk()->assertJsonPath('data.total', 2);
        $this->actingAs($admin, 'web')->get(route('admin.teams.index'))->assertOk()->assertSee('North');
        $url = route('admin.users.team', $seller);
        $same = ['previous_id' => $team->id, 'team_id' => $team->id];
        $this->patchJson($url, $same + ['project_ids' => [$outside->id]])->assertUnprocessable();
        $this->patchJson($url, $same + ['project_ids' => [$b->id, $c->id]])->assertOk();
        $this->assertEqualsCanonicalizing([$b->id, $c->id], $seller->assignedProjectIds());
    }

    public function test_salesperson_only_sees_their_team_roster(): void
    {
        $seller = User::factory()->create();
        $seller->assignRole(Role::findOrCreate('Sales Person', 'web'));
        $project = Project::create(['name' => 'Vista', 'email' => 'vista@example.test', 'phone' => '1234567890', 'enable' => true]);
        $team = Team::create(['name' => 'East', 'project_id' => $project->id]);
        $other = Team::create(['name' => 'West', 'project_id' => $project->id]);
        $team->members()->attach($seller);
        $this->withToken(JWTAuth::fromUser($seller));
        $this->postJson('/api/v1/sidebar')->assertJsonFragment(['Team Management']);
        $this->getJson("/api/v1/teams?team_id=$other->id")->assertOk()
            ->assertJsonPath('data.read_only', true)->assertJsonCount(1, 'data.teams')
            ->assertJsonPath('data.teams.0.id', $team->id)
            ->assertJsonPath('data.teams.0.project.id', $project->id)
            ->assertJsonPath('data.teams.0.members.0.id', $seller->id);
        $this->getJson("/api/v1/teams/$team->id/activity")->assertNotFound();
        $this->getJson("/api/v1/teams/$other->id/activity")->assertNotFound();
        $team->members()->detach($seller);
        $this->getJson('/api/v1/teams')->assertForbidden();
        $this->postJson('/api/v1/sidebar')->assertJsonMissing(['Team Management']);
    }

    public function test_android_team_scope_and_read_only_access(): void
    {
        $this->getJson('/api/v1/teams')->assertUnauthorized();
        [$manager, $seller, $other] = User::factory()->count(3)->create();
        foreach (['edit.lead', 'view_team.lead'] as $name) {
            $manager->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $project = Project::create(['name' => 'East', 'email' => 'east@example.test', 'phone' => '1234567890']);
        $team = Team::create(['name' => 'East sales', 'project_id' => $project->id, 'team_lead_id' => $manager->id]);
        $otherTeam = Team::create(['name' => 'Private', 'project_id' => $project->id, 'team_lead_id' => $other->id]);
        $team->members()->attach($seller);
        $lead = Lead::create(['name' => 'Buyer', 'project_name' => $project->name, 'assigned_to' => $seller->id]);
        $outside = Lead::create(['name' => 'Outside', 'assigned_to' => $seller->id]);
        foreach ([[$seller, $lead], [$other, $lead], [$seller, $outside]] as [$actor, $buyer]) {
            LeadTimelineEvent::create(['user_id' => $actor->id, 'lead_id' => $buyer->id, 'event_type' => 'CALL', 'message' => 'Called']);
        }
        LeadTimelineEvent::create(['user_id' => $seller->id, 'lead_id' => $lead->id, 'event_type' => 'STATUS', 'follow_up_date' => now()]);
        $path = 'call_recordings/example.mp3';
        Storage::fake('public')->put($path, 'audio');
        LeadResponse::create(['lead_id' => $lead->id, 'user_id' => $seller->id, 'note' => 'Interested', 'call_recording' => $path]);

        $this->withToken(JWTAuth::fromUser($manager));
        $this->postJson('/api/v1/teams')->assertForbidden();
        $this->postJson("/api/v1/teams/{$team->id}/update")->assertForbidden();
        $this->postJson("/api/v1/teams/{$team->id}/delete")->assertForbidden();
        $this->deleteJson("/api/v1/teams/{$team->id}")->assertForbidden();
        $this->postJson('/api/v1/sidebar')->assertJsonFragment(['Team Management']);
        $this->getJson('/api/v1/teams')->assertOk()->assertJsonCount(1, 'data.teams')
            ->assertJsonPath('data.read_only', true)->assertJsonPath('data.teams.0.members.0.id', $seller->id);
        $url = "/api/v1/teams/{$team->id}/activity";
        $this->getJson("/api/v1/teams/{$otherTeam->id}/activity")->assertNotFound();
        $this->getJson($url.'?member='.$other->id)->assertNotFound();
        $this->getJson($url.'?tab=calls&member='.$seller->id)->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson($url.'?tab=leads')->assertJsonPath('data.total', 1);
        $this->getJson($url.'?tab=follow-ups')->assertJsonPath('data.total', 1);
        $this->getJson($url.'?lead_id='.$outside->id)->assertJsonPath('data.total', 0);
        $audio = $this->getJson($url.'?tab=responses')->assertOk()->assertDontSee($path)->json('data.items.0.recording_url');
        $this->getJson($audio)->assertOk();
        $this->postJson("/api/v1/leads/{$lead->id}/assign", ['assigned_to' => $manager->id])->assertForbidden();
        $this->postJson("/api/v1/leads/{$lead->id}/comments", ['message' => 'Denied'])->assertNotFound();
        $this->postJson("/api/v1/leads/update-lead-status/{$lead->id}", ['status' => 'active'])->assertNotFound();
        $this->assertSame((int) $seller->id, (int) $lead->fresh()->assigned_to);
        $team->members()->detach();
        $this->getJson($audio)->assertNotFound();
        $this->getJson($url)->assertJsonPath('data.total', 0);
    }

    public function test_team_recordings_and_project_filter_match_leads_by_project_name(): void
    {
        [$manager, $seller] = User::factory()->count(2)->create();
        $project = Project::create(['name' => 'East Side', 'email' => 'east@example.test', 'phone' => '1234567890']);
        $team = Team::create(['name' => 'East sales', 'project_id' => $project->id, 'team_lead_id' => $manager->id]);
        $team->members()->attach($seller);
        $path = 'call_recordings/example.mp3';
        Storage::fake('public')->put($path, 'audio');
        [$inside, $outside] = collect(['east-side', 'Elsewhere'])->map(fn ($name) => LeadResponse::create([
            'lead_id' => Lead::create(['name' => $name, 'assigned_to' => $seller->id, 'project_name' => $name])->id,
            'user_id' => $seller->id, 'note' => 'Called', 'call_recording' => $path,
        ]));
        $this->withToken(JWTAuth::fromUser($manager));

        $this->getJson(route('api.teams.recording', [$team, $inside]))->assertOk();
        $this->getJson(route('api.teams.recording', [$team, $outside]))->assertNotFound();
        foreach (['leads', 'responses'] as $tab) {
            $this->getJson("/api/v1/teams/$team->id/activity?tab=$tab&project_id=$project->id")->assertOk()
                ->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.project_id', $project->id);
        }
    }

    public function test_admin_manages_teams(): void
    {
        [$admin, $lead, $seller] = User::factory()->count(3)->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $project = Project::create(['name' => 'East', 'email' => 'east@example.test', 'phone' => '1234567890']);
        $this->withToken(JWTAuth::fromUser($admin));
        $url = '/api/v1/teams';
        $data = ['name' => 'East', 'project_id' => $project->id, 'team_lead_id' => $lead->id];
        $this->postJson($url, $data + ['members' => [$admin->id]])->assertStatus(422);
        $id = $this->postJson($url, $data + ['members' => [$seller->id]])->assertCreated()->json('data.id');
        $data['name'] = 'New team';
        $this->postJson("$url/$id/update", $data)->assertOk()->assertJsonPath('data.name', 'New team');
        $this->assertTrue(Team::findOrFail($id)->members->contains($seller));
        $this->postJson("$url/$id/update", $data + ['members' => []])->assertOk();
        $this->assertCount(0, Team::findOrFail($id)->members);
        $this->postJson("$url/$id/delete")->assertOk();
        $this->assertDatabaseMissing('teams', ['id' => $id]);
        $other = Team::create($data);
        $this->deleteJson("$url/$other->id")->assertOk();
        $this->assertModelMissing($other);
    }

    public function test_admin_sees_all_teams(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        Team::create(['name' => 'Other team']);
        $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/v1/teams')
            ->assertOk()->assertJsonPath('data.read_only', false)->assertJsonCount(1, 'data.teams');
    }
}
