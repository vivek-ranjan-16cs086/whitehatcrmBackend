<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ProjectLeadNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_projects_list_lead_names_linked_to_matching_records(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $project = Project::create(['name' => 'Anantara World', 'email' => 'p@example.test', 'phone' => '1234567890']);
        Lead::create(['name' => 'One', 'project_name' => 'anantara-world']);
        Lead::create(['name' => 'Two', 'project_name' => 'anantara-world']);
        Lead::create(['name' => 'Three', 'project_name' => 'forest-walk']);
        Lead::create(['name' => 'Blank']);
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($admin)];

        $this->getJson('/api/v1/projects', $headers)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('lead_projects', [
                ['name' => 'Anantara World', 'page_key' => 'anantara-world', 'project_id' => $project->id, 'leads_count' => 2],
                ['name' => 'Forest Walk', 'page_key' => 'forest-walk', 'project_id' => null, 'leads_count' => 1],
            ]);

        $leads = collect($this->getJson('/api/v1/leads', $headers)->assertOk()->json('data.leads'))->keyBy('name');
        $this->assertSame(['id' => $project->id, 'name' => 'Anantara World'], $leads['One']['project']);
        $this->assertNull($leads['Three']['project']['id']);
    }
}
