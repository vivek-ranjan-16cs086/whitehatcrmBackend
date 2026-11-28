<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Services\LeadOptionsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LeadOptionsDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_retired_not_available_status_is_hidden_and_existing_leads_are_converted(): void
    {
        $legacy = Lead::create(['name' => 'Legacy lead', 'status' => 'not_available']);
        $deleted = Lead::create(['name' => 'Deleted lead', 'status' => 'not_available']);
        $deleted->delete();
        $unchanged = Lead::create(['name' => 'Booked lead', 'status' => 'booked']);

        $options = $this->getJson('/api/v1/lead-options')->assertOk();
        $statuses = array_column($options->json('data.status.options'), 'value');
        $this->assertContains('not_connected', $statuses);
        $this->assertNotContains('not_available', $statuses);

        $migration = require database_path('migrations/2026_11_25_000003_replace_not_available_lead_status.php');
        $migration->up();

        foreach ([$legacy, $deleted] as $lead) {
            $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => 'not_connected']);
        }
        $this->assertDatabaseHas('leads', ['id' => $unchanged->id, 'status' => 'booked']);
    }

    public function test_completed_visits_are_migrated_and_api_labels_visited_as_visit_done(): void
    {
        $legacy = Lead::create(['name' => 'Completed visit', 'visit_status' => 'completed']);
        $deleted = Lead::create(['name' => 'Deleted completed visit', 'visit_status' => 'completed']);
        $deleted->delete();
        $scheduled = Lead::create(['name' => 'Scheduled visit', 'visit_status' => 'scheduled']);

        $migration = require database_path('migrations/2026_11_26_000001_merge_completed_visit_status.php');
        $migration->up();

        $this->assertDatabaseHas('leads', ['id' => $legacy->id, 'visit_status' => 'visited']);
        $this->assertDatabaseHas('leads', ['id' => $deleted->id, 'visit_status' => 'visited']);
        $this->assertDatabaseHas('leads', ['id' => $scheduled->id, 'visit_status' => 'scheduled']);

        $choices = $this->getJson('/api/v1/visit-status-options')->assertOk()->json('data');
        $this->assertContains(['label' => 'Visit Done', 'value' => 'visited'], $choices);
        $this->assertNotContains('completed', array_column($choices, 'value'));
        $this->getJson('/api/v1/lead-options')->assertOk()->assertJsonPath('data.visit_status.options', $choices);
    }

    public function test_api_returns_shared_enum_choices_and_descriptions_before_any_leads_exist(): void
    {
        $response = $this->getJson('/api/v1/lead-options')
            ->assertOk()
            ->assertJsonPath('data.status.description', config('lead-enums.status.description'));

        foreach (config('lead-enums') as $field => $definition) {
            $this->assertSame($definition['values'], array_column($response->json("data.{$field}.options"), 'value'));
        }

        $this->getJson('/api/v1/status-list')
            ->assertOk()
            ->assertJsonPath('data.status', $response->json('data.status.options'));
    }

    public function test_status_list_can_return_only_follow_up_statuses(): void
    {
        $allStatuses = $this->getJson('/api/v1/status-list')->assertOk()->json('data.status');
        $this->assertContains(['label' => 'In Process', 'value' => 'in_process'], $allStatuses);

        $response = $this->getJson('/api/v1/status-list?type=follow_up')->assertOk();

        $this->assertEqualsCanonicalizing(
            ['follow_up', 'follow_up_expired', 'follow_up_complete'],
            array_column($response->json('data.status'), 'value')
        );
        $this->getJson('/api/v1/status-list?type=follow-ups')
            ->assertUnprocessable()->assertJsonValidationErrors('type');
    }

    public function test_reasons_match_the_api_without_counting_saved_leads(): void
    {
        $expected = ['Plot or Villa', 'Budget', 'Location', 'Ready To Move', 'Rent', 'Invalid Mobile Number', 'Others', 'Switch Off'];
        $service = app(LeadOptionsService::class);
        $this->assertSame($expected, $service->all()['deactivate_reason']);
        $user = User::factory()->create();
        $this->assertSame($expected, $service->filtersFor($user)['deactivate_reason']);
        $response = app(\App\Http\Controllers\Api\LeadController::class)->getDeactivateList()->getData(true);
        $this->assertSame($expected, array_column($response['data']['options'], 'label'));
        DB::table('leads')->insert(['name' => 'Legacy reason', 'deactivate_reason' => 'Custom reason']);
        $this->assertSame($expected, $service->all()['deactivate_reason']);
    }

    public function test_filter_sources_are_exact_saved_values_from_visible_non_deleted_leads(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        Lead::create(['name' => 'Visible', 'assigned_to' => $user->id, 'lead_source' => 'Exact CASE Source', 'source_website' => 'actual.example']);
        Lead::create(['name' => 'Private', 'assigned_to' => $other->id, 'lead_source' => 'Private source']);
        $deleted = Lead::create(['name' => 'Deleted', 'assigned_to' => $user->id, 'lead_source' => 'Deleted source']);
        $deleted->delete();
        $options = app(LeadOptionsService::class)->filtersFor($user);
        $this->assertSame(['Exact CASE Source'], $options['lead_source']);
        $this->assertSame(['actual.example'], $options['source_website']);
    }

    public function test_options_follow_database_values_without_static_fallbacks(): void
    {
        $service = app(LeadOptionsService::class);
        $this->assertSame([], $service->all()['lead_source']);
        DB::table('leads')->insert([
            'name' => 'Database options', 'status' => 'custom-status', 'type' => 'custom-type',
            'visit_status' => 'custom-visit', 'deactivate_reason' => 'Custom reason',
            'lead_source' => 'Custom source', 'inventory' => 'Custom property',
        ]);
        $options = $service->all();
        foreach (['status' => 'custom-status', 'type' => 'custom-type', 'visit_status' => 'custom-visit',
            'lead_source' => 'Custom source', 'inventory' => 'Custom property'] as $field => $value) {
            $this->assertContains($value, $options[$field]);
        }
        $this->assertNotContains('Calling', $options['lead_source']);
        $this->assertNotContains('ready-to-buy', $options['type']);
        DB::table('leads')->update(['lead_source' => 'Changed source']);
        $this->assertSame(['Changed source'], $service->all()['lead_source']);
        Lead::firstOrFail()->delete();
        $this->assertSame([], $service->all()['lead_source']);
    }

    public function test_unused_enum_choices_are_not_offered_as_saved_values(): void
    {
        $options = app(LeadOptionsService::class)->all();
        $this->assertContains('Budget', $options['deactivate_reason']);
        $this->assertSame([], $options['status']);
        $this->assertSame([], $options['type']);
    }
}
