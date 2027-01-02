<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

class ProjectsFromLeadNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_lead_project_name_gets_one_project_record(): void
    {
        Project::create(['name' => 'Anantara World', 'email' => 'p@example.test', 'phone' => '1234567890']);
        foreach (['anantara-world', 'ace-arte', 'ace-arte', 'Ace Arte', '', null] as $name) {
            Lead::withoutEvents(fn () => Lead::create(['name' => 'Buyer', 'project_name' => $name]));
        }
        $migration = require database_path('migrations/2027_01_02_000002_create_projects_from_lead_names.php');

        $migration->up();
        $migration->up();

        $this->assertSame(['Ace Arte', 'Anantara World'], Project::orderBy('name')->pluck('name')->all());
    }

    public function test_a_new_project_name_on_a_lead_adds_one_project(): void
    {
        $lead = Lead::create(['name' => 'Buyer', 'project_name' => 'forest-walk']);
        Lead::create(['name' => 'Second', 'project_name' => 'Forest Walk']);
        Lead::create(['name' => 'Blank']);
        $this->assertSame(['Forest Walk'], Project::pluck('name')->all());

        $lead->update(['project_name' => 'Ace Arte']);
        $this->assertSame(['Ace Arte', 'Forest Walk'], Project::orderBy('name')->pluck('name')->all());

        // A deleted project does not return because of unrelated edits to its leads.
        Project::query()->delete();
        $lead->fresh()->update(['notes' => 'Called']);
        $this->assertSame(0, Project::count());
    }

    public function test_salesperson_gets_the_project_id_without_being_assigned_to_the_project(): void
    {
        $sales = User::factory()->create();
        $sales->givePermissionTo(Permission::findOrCreate('view.lead', 'web'));
        $lead = Lead::create(['name' => 'Buyer', 'project_name' => 'forest-walk', 'assigned_to' => $sales->id]);
        $project = ['id' => Project::sole()->id, 'name' => 'Forest Walk'];
        $headers = ['Authorization' => 'Bearer '.JWTAuth::fromUser($sales)];

        $this->getJson('/api/v1/get-leads', $headers)->assertOk()->assertJsonPath('data.leads.0.project', $project);
        $this->getJson("/api/v1/leads/{$lead->id}", $headers)->assertOk()->assertJsonPath('data.project', $project);
    }

    public function test_a_project_failure_does_not_lose_the_lead(): void
    {
        $this->mock(\App\Services\LeadProjects::class)->shouldReceive('addMissing')->andThrow(new \RuntimeException('down'));
        Lead::create(['name' => 'Buyer', 'project_name' => 'forest-walk']);
        $this->assertDatabaseHas('leads', ['name' => 'Buyer']);
    }
}
