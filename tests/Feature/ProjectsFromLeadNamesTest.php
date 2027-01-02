<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProjectsFromLeadNamesTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_lead_project_name_gets_one_project_record(): void
    {
        Project::create(['name' => 'Anantara World', 'email' => 'p@example.test', 'phone' => '1234567890']);
        foreach (['anantara-world', 'ace-arte', 'ace-arte', 'Ace Arte', '', null] as $name) {
            Lead::create(['name' => 'Buyer', 'project_name' => $name]);
        }
        $migration = require database_path('migrations/2027_01_02_000002_create_projects_from_lead_names.php');

        $migration->up();
        $migration->up();

        $this->assertSame(['Ace Arte', 'Anantara World'], Project::orderBy('name')->pluck('name')->all());
    }
}
