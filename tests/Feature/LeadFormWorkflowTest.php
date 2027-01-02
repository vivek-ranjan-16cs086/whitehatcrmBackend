<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeadFormWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_project_choices_and_lead_creation_and_reassignment(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $first = Project::create(['name' => 'East', 'email' => 'east@example.test', 'phone' => '1234567890']);
        $second = Project::create(['name' => 'West', 'email' => 'west@example.test', 'phone' => '1234567890']);
        // 'east' is how leads already spell this project, so the filters keep a single choice for it.
        Lead::withoutEvents(fn () => Lead::create(['name' => 'Older', 'project_name' => 'east']));
        $this->actingAs($admin, 'api');

        $id = $this->postJson('/api/v1/create-lead', ['name' => 'Buyer', 'project_id' => $second->id])
            ->assertOk()->assertJsonPath('data.project_id', $second->id)->json('data.id');
        $this->assertDatabaseHas('leads', ['id' => $id, 'project_name' => 'West']);
        Lead::whereKey($id)->update(['status' => 'deactive', 'deactivate_reason' => 'Budget']);
        $url = "/api/v1/leads/update-lead-status/$id";

        $this->postJson($url, ['note' => 'Changed project', 'project_id' => $first->id])
            ->assertOk()->assertJsonPath('data.project_id', $first->id)->assertJsonPath('data.project.id', $first->id);
        $this->assertDatabaseHas('leads', ['id' => $id, 'project_name' => 'east', 'deactivate_reason' => 'Budget']);
        $this->assertDatabaseHas('lead_timeline_events', ['lead_id' => $id, 'message' => "Project: West to east\nNote: Changed project"]);

        $this->postJson($url, ['note' => 'Same project', 'project_id' => $first->id])->assertOk();
        $this->assertDatabaseHas('lead_timeline_events', ['lead_id' => $id, 'message' => 'Note: Same project']);
        $this->postJson($url, ['note' => 'Not sent'])->assertOk()->assertJsonPath('data.project_id', $first->id);
        $this->postJson($url, ['note' => 'Unknown', 'project_id' => 999])->assertUnprocessable()->assertJsonValidationErrors('project_id');
        $this->postJson($url, ['note' => 'Other key', 'projectId' => $second->id])->assertOk()->assertJsonPath('data.project_id', $second->id);

        $this->postJson($url, ['note' => 'Removed project', 'project_id' => null])
            ->assertOk()->assertJsonPath('data.project_id', null)->assertJsonPath('data.project', null);
        $this->assertDatabaseHas('leads', ['id' => $id, 'project_name' => null]);

        // A name without a record reads as a null id; sending that back must not erase the name.
        Lead::whereKey($id)->update(['project_name' => 'No Record']);
        $this->postJson($url, ['note' => 'Echoed null', 'project_id' => null])->assertOk();
        $this->assertDatabaseHas('leads', ['id' => $id, 'project_name' => 'No Record']);
    }

    public function test_team_member_can_keep_but_not_choose_a_project_outside_their_team(): void
    {
        $seller = User::factory()->create();
        $seller->assignRole(Role::findOrCreate('Sales Person', 'web'));
        $seller->givePermissionTo(\Spatie\Permission\Models\Permission::findOrCreate('edit.lead', 'web'));
        [$own, $outside, $other] = collect(['Own', 'Outside', 'Other'])->map(fn ($name) => Project::create([
            'name' => $name, 'email' => "$name@example.test", 'phone' => '1234567890', 'enable' => true,
        ]));
        \App\Models\Team::create(['name' => 'East', 'project_id' => $own->id])->members()->attach($seller);
        $lead = Lead::create(['name' => 'Buyer', 'assigned_to' => $seller->id, 'project_name' => 'Outside', 'status' => 'active']);
        $url = "/api/v1/leads/update-lead-status/$lead->id";
        $this->actingAs($seller, 'api');

        $this->postJson($url, ['note' => 'Kept', 'project_id' => $outside->id, 'type' => 'hot'])->assertOk();
        $this->postJson($url, ['note' => 'Denied', 'project_id' => $other->id])->assertUnprocessable();
        $this->assertSame('Outside', $lead->fresh()->project_name);
        $this->postJson($url, ['note' => 'Allowed', 'project_id' => $own->id])->assertOk();
        $this->assertSame('Own', $lead->fresh()->project_name);
    }

    public function test_add_and_edit_have_matching_fields_and_edit_locks_original_details(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $html = $this->actingAs($admin)->get(route('lead-management.index'))->assertOk()->getContent();
        $document = new \DOMDocument();
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);
        $fields = [];
        foreach (['addLeadForm', 'editLeadForm'] as $form) {
            foreach ($xpath->query("//*[@id='{$form}']//*[@name and not(@type='hidden')]") as $input) {
                $fields[$form][$input->getAttribute('name')] = $input;
            }
        }
        $this->assertSame(array_keys($fields['addLeadForm']), array_keys($fields['editLeadForm']));
        foreach (['name', 'phone', 'email', 'message', 'source_page_name'] as $field) {
            $this->assertTrue($fields['editLeadForm'][$field]->hasAttribute('readonly'));
            $this->assertFalse($fields['addLeadForm'][$field]->hasAttribute('readonly'));
        }
        foreach (['addLeadForm', 'editLeadForm'] as $form) {
            $this->assertFalse($fields[$form]['project_id']->hasAttribute('disabled'));
        }
        $this->assertFalse($fields['editLeadForm']['assigned_to']->hasAttribute('disabled'));
    }

    public function test_add_and_edit_save_all_workflow_fields_and_preserve_original_details(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $project = Project::create(['name' => 'Project', 'email' => 'project@example.com', 'phone' => '1234567890']);
        $this->actingAs($admin);
        $payload = [
            'name' => 'Original buyer', 'phone' => '1234567890',
            'status' => 'visit', 'type' => 'ready-to-buy', 'visit_status' => 're-visit-plan',
            'visit_date' => '2026-11-10T11:00', 'follow_up_date' => '2026-11-09T14:35',
            'source_website' => 'Referral', 'inventory' => '3 BHK', 'project_id' => $project->id,
            'budget_min' => 100000, 'budget_max' => 200000, 'notes' => 'Buyer notes',
        ];
        // Dropdown choices are supplied by existing database values.
        \Illuminate\Support\Facades\DB::table('leads')->insert([
            'name' => 'Existing options', 'status' => 'visit', 'type' => 'ready-to-buy',
            'visit_status' => 're-visit-plan', 'source_website' => 'Referral', 'inventory' => '3 BHK',
        ]);
        Lead::create(['name' => 'Existing visit', 'visit_status' => 'visited']);
        $id = $this->postJson(route('lead-managment.store'), $payload)->assertOk()->json('data.id');
        $lead = Lead::findOrFail($id);
        $this->assertEquals($project->id, $lead->project_id);
        $this->assertSame('14:35', $lead->follow_up_date->format('H:i'));
        $this->assertSame('Buyer notes', $lead->notes);
        $this->assertSame('Referral', $lead->source_website);
        $this->assertSame('100000.00', $lead->budget_min);
        $this->postJson(route('lead-managment.update'), [
            'id' => $id, 'name' => 'Tampered', 'phone' => '9999999999', 'source_website' => 'Calling',
            'project_id' => null, 'email' => 'tampered@example.com', 'message' => 'Tampered message',
            'source_page_name' => 'Tampered page', 'assigned_to' => $admin->id,
            'follow_up_date' => '2026-11-10T16:45', 'notes' => 'Updated notes', 'visit_status' => 'visited',
        ])->assertOk();
        $lead->refresh();
        $this->assertSame('Original buyer', $lead->name);
        $this->assertNull($lead->project_id);
        $this->assertNull($lead->email);
        $this->assertNull($lead->message);
        $this->assertSame('1234567890', $lead->phone);
        $this->assertNull($lead->source_page_name);
        $this->assertEquals($admin->id, $lead->assigned_to);
        $this->assertSame('Calling', $lead->source_website);
        $this->assertSame('16:45', $lead->follow_up_date->format('H:i'));
        $this->assertSame('Updated notes', $lead->notes);
        $this->assertSame('visited', $lead->visit_status);
    }

    public function test_dropdown_keeps_visit_and_assignees_use_numeric_ids(): void
    {
        $admin = User::factory()->create(['name' => 'Directory person']);
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        Lead::create(['name' => 'Existing', 'source_website' => 'Existing source', 'inventory' => 'Penthouse', 'type' => 'ready-to-buy']);
        $this->actingAs($admin)->get(route('lead-management.index'))->assertOk()
            ->assertViewHas('leadOptions', fn ($options) => in_array(['label' => 'Visit', 'value' => 'visit'], $options['status'], true))
            ->assertSee('id="add_type"', false)->assertSee('datetime-local');
        $this->getJson(route('lead-management.assignees', ['q' => 'Directory person']))->assertOk()
            ->assertJsonPath('results.0.id', $admin->id)->assertJsonPath('pagination.more', false);
    }
}
