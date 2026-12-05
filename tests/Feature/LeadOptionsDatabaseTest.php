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

    public function test_source_migration_backfills_manual_and_missing_sources_before_dropping_column(): void
    {
        $migration = require database_path('migrations/2026_12_05_000001_consolidate_lead_sources.php');
        $migration->down();

        DB::table('leads')->insert([
            ['name' => 'Manual import', 'source_website' => 'Manual', 'lead_source' => 'Out Door Media'],
            ['name' => 'Missing source', 'source_website' => null, 'lead_source' => 'Referral'],
            ['name' => 'Website lead', 'source_website' => 'facebook.com', 'lead_source' => 'Referral'],
            ['name' => 'No legacy source', 'source_website' => 'Manual', 'lead_source' => null],
        ]);

        $migration->up();

        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('leads', 'lead_source'));
        $this->assertDatabaseHas('leads', ['name' => 'Manual import', 'source_website' => 'Out Door Media']);
        $this->assertDatabaseHas('leads', ['name' => 'Missing source', 'source_website' => 'Referral']);
        $this->assertDatabaseHas('leads', ['name' => 'Website lead', 'source_website' => 'facebook.com']);
        $this->assertDatabaseHas('leads', ['name' => 'No legacy source', 'source_website' => 'Manual']);
    }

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
            $expected = $field === 'status'
                ? array_values(array_diff($definition['values'], ['visit']))
                : $definition['values'];
            $this->assertSame($expected, array_column($response->json("data.{$field}.options"), 'value'));
        }

        $this->getJson('/api/v1/status-list')
            ->assertOk()
            ->assertJsonPath('data.status', $response->json('data.status.options'));

        $response->assertJsonPath('data.lead_source', $response->json('data.source_website'));
        $this->getJson('/api/v1/lead-source')->assertOk()
            ->assertJsonPath('data.lead_source', $response->json('data.source_website.options'))
            ->assertJsonPath('data.source_website', $response->json('data.source_website.options'));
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
        Lead::create(['name' => 'Visible', 'assigned_to' => $user->id, 'source_website' => 'Exact CASE Source']);
        Lead::create(['name' => 'Private', 'assigned_to' => $other->id, 'source_website' => 'Private source']);
        $deleted = Lead::create(['name' => 'Deleted', 'assigned_to' => $user->id, 'source_website' => 'Deleted source']);
        $deleted->delete();
        $options = app(LeadOptionsService::class)->filtersFor($user);
        $this->assertSame(['Exact CASE Source'], $options['source_website']);
    }

    public function test_options_follow_database_values_without_static_fallbacks(): void
    {
        $service = app(LeadOptionsService::class);
        $this->assertSame([], $service->all()['source_website']);
        DB::table('leads')->insert([
            'name' => 'Database options', 'status' => 'custom-status', 'type' => 'custom-type',
            'visit_status' => 'custom-visit', 'deactivate_reason' => 'Custom reason',
            'source_website' => 'Custom source', 'inventory' => 'Custom property',
        ]);
        $options = $service->all();
        foreach (['status' => 'custom-status', 'type' => 'custom-type', 'visit_status' => 'custom-visit',
            'source_website' => 'Custom source', 'inventory' => 'Custom property'] as $field => $value) {
            $this->assertContains($value, $options[$field]);
        }
        $this->assertNotContains('Calling', $options['source_website']);
        $this->assertNotContains('ready-to-buy', $options['type']);
        DB::table('leads')->update(['source_website' => 'Changed source']);
        $this->assertSame(['Changed source'], $service->all()['source_website']);
        Lead::firstOrFail()->delete();
        $this->assertSame([], $service->all()['source_website']);
    }

    public function test_unused_enum_choices_are_not_offered_as_saved_values(): void
    {
        $options = app(LeadOptionsService::class)->all();
        $this->assertContains('Budget', $options['deactivate_reason']);
        $this->assertSame([], $options['status']);
        $this->assertSame([], $options['type']);
    }
}
