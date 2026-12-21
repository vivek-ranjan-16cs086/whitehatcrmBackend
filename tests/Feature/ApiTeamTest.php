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
        $lead = Lead::create(['name' => 'Buyer', 'project_id' => $project->id, 'assigned_to' => $seller->id]);
        $outside = Lead::create(['name' => 'Outside', 'assigned_to' => $seller->id]);
        foreach ([[$seller, $lead], [$other, $lead], [$seller, $outside]] as [$actor, $buyer]) {
            LeadTimelineEvent::create(['user_id' => $actor->id, 'lead_id' => $buyer->id, 'event_type' => 'CALL', 'message' => 'Called']);
        }
        LeadTimelineEvent::create(['user_id' => $seller->id, 'lead_id' => $lead->id, 'event_type' => 'STATUS', 'follow_up_date' => now()]);
        $path = 'call_recordings/example.mp3';
        Storage::fake('public')->put($path, 'audio');
        LeadResponse::create(['lead_id' => $lead->id, 'user_id' => $seller->id, 'note' => 'Interested', 'call_recording' => $path]);

        $this->withToken(JWTAuth::fromUser($manager));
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

    public function test_admin_sees_all_teams(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        Team::create(['name' => 'Other team']);
        $this->withToken(JWTAuth::fromUser($admin))->getJson('/api/v1/teams')
            ->assertOk()->assertJsonPath('data.read_only', false)->assertJsonCount(1, 'data.teams');
    }
}
