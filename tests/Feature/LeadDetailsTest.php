<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\LeadResponse;
use App\Models\LeadTimelineEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeadDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_returning_owner_only_sees_current_assignment_activity(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $owner = User::factory()->create();
        $owner->givePermissionTo(Permission::findOrCreate('view.lead', 'web'));
        $lead = Lead::create(['name' => 'Buyer', 'assigned_to' => $owner->id, 'status' => 'follow_up',
            'follow_up_date' => now()->addDay(), 'visit_date' => now()->addWeek(), 'visit_status' => 'visited']);
        $this->freezeTime();
        foreach (['old', 'current'] as $note) {
            $response = LeadResponse::create(['lead_id' => $lead->id, 'user_id' => $owner->id, 'note' => $note]);
            LeadTimelineEvent::create(['lead_id' => $lead->id, 'user_id' => $owner->id,
                'lead_response_id' => $response->id, 'event_type' => 'CALL', 'message' => $note]);
            if ($note === 'old') {
                $lead->transferTo($admin, $admin);
                $lead->transferTo($owner, $admin);
            }
        }
        $this->assertDatabaseHas('leads', ['id' => $lead->id, 'status' => 'active',
            'follow_up_date' => null, 'visit_date' => null, 'visit_status' => 'not_scheduled']);
        $url = route('lead-management.details', $lead);
        $this->actingAs($owner)->getJson($url)->assertOk()->assertJsonPath('sections.timeline.total', 2)
            ->assertJsonPath('sections.responses.total', 1)->assertJsonPath('sections.calls.total', 1)
            ->assertJsonFragment(['message' => 'current'])->assertJsonMissing(['message' => 'old']);
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonPath('sections.timeline.total', 4)
            ->assertJsonPath('sections.responses.total', 2)->assertJsonFragment(['message' => 'old']);
    }

    public function test_admin_edit_records_transfers_and_preserves_owner_when_omitted(): void
    {
        $this->mock(\App\Services\NotificationService::class)->shouldIgnoreMissing();
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $owner = User::factory()->create();
        $lead = Lead::create(['name' => 'Owned lead', 'assigned_to' => $admin->id]);
        $this->actingAs($admin)->postJson(route('lead-managment.update'), [
            'id' => $lead->id, 'name' => 'Owned lead', 'assigned_to' => $owner->id, 'source_website' => 'facebook.com',
        ])->assertOk()->assertJsonPath('success', true);
        $this->assertDatabaseHas('lead_timeline_events', [
            'lead_id' => $lead->id, 'event_type' => 'TRANSFER', 'assigned_to_user_id' => $owner->id,
        ]);
        $this->postJson(route('lead-managment.update'), ['id' => $lead->id, 'name' => 'Renamed lead', 'source_website' => 'facebook.com'])
            ->assertOk()->assertJsonPath('success', true);
        $this->assertSame($owner->id, $lead->fresh()->assigned_to);
        $this->assertSame(1, LeadTimelineEvent::where('lead_id', $lead->id)->count());
    }

    public function test_admin_gets_full_details_responses_and_paginated_history(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $owner = User::factory()->create();
        $lead = Lead::create(['name' => 'Detailed lead', 'assigned_to' => $owner->id, 'phone' => '9876543210',
            'status' => 'follow_up', 'follow_up_date' => '2026-12-12 14:30:00', 'message' => str_repeat('Full message ', 100)]);
        LeadResponse::create(['lead_id' => $lead->id, 'user_id' => $owner->id, 'note' => 'Response note']);
        for ($i = 0; $i < 27; $i++) {
            LeadTimelineEvent::create(['lead_id' => $lead->id, 'user_id' => $owner->id, 'event_type' => $i === 0 ? 'TRANSFER' : 'COMMENT', 'message' => 'Event '.$i, 'assigned_to_user_id' => $owner->id]);
        }
        $response = $this->actingAs($admin)->getJson(route('lead-management.details', $lead))
            ->assertOk()->assertJsonPath('current_owner', $owner->name)
            ->assertJsonFragment(['label' => 'Message', 'value' => str_repeat('Full message ', 100)])
            ->assertJsonPath('sections.responses.items.0.message', 'Response note')
            ->assertJsonPath('sections.timeline.total', 27)->assertJsonCount(25, 'sections.timeline.items')
            ->assertJsonPath('sections.timeline.has_more', true)->assertJsonPath('sections.ownership.total', 1);
        $fields = $response->json('fields');
        $this->assertSame(['Name', 'Phone', 'Status', 'Current owner', 'Follow Up Date'], array_slice(array_column($fields, 'label'), 0, 5));
        $populatedCount = count(array_filter($fields, fn ($field) => $field['value'] !== null));
        $this->assertLessThan(count($fields), $populatedCount);
        $this->assertSame(array_fill(0, count($fields) - $populatedCount, null), array_slice(array_column($fields, 'value'), $populatedCount));
        $this->getJson(route('lead-management.details', [$lead, 'section' => 'timeline', 'page' => 2]))
            ->assertOk()->assertJsonCount(2, 'items')->assertJsonPath('has_more', false);
    }

    public function test_assignee_sees_own_private_activity_and_outsider_cannot_open_lead(): void
    {
        $viewer = User::factory()->create();
        $viewer->givePermissionTo(Permission::create(['name' => 'view.lead', 'guard_name' => 'web']));
        $other = User::factory()->create();
        $lead = Lead::create(['name' => 'Private lead', 'assigned_to' => $viewer->id]);
        foreach ([$viewer, $other] as $user) {
            LeadTimelineEvent::create(['lead_id' => $lead->id, 'user_id' => $user->id, 'event_type' => 'COMMENT', 'message' => 'Private '.$user->id]);
            LeadResponse::create(['lead_id' => $lead->id, 'user_id' => $user->id, 'note' => 'Note '.$user->id]);
        }
        $this->actingAs($viewer)->getJson(route('lead-management.details', $lead))
            ->assertOk()->assertJsonPath('sections.timeline.total', 1)->assertJsonPath('sections.responses.total', 1)
            ->assertJsonMissing(['message' => 'Private '.$other->id]);
        $lead->update(['assigned_to' => $other->id]);
        $this->getJson(route('lead-management.details', $lead))->assertNotFound();
    }

    public function test_timeline_displays_enum_labels_in_existing_and_combined_entries(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $lead = Lead::create(['name' => 'Buyer']);
        $legacy = 'Status changed from active to follow_up';
        $combined = "Status changed from follow_up_expired to follow_up\nVisit status updated to Visit Done\nLead type changed from warm to ready-to-buy\nNote: follow_up";

        foreach ([$legacy, $combined] as $message) {
            LeadTimelineEvent::create(['lead_id' => $lead->id, 'event_type' => 'STATUS', 'message' => $message]);
        }

        $expected = "Status changed from Follow Up Expired to Follow Up\nVisit status updated to Visit Done\nLead type changed from Warm to Ready To Buy\nNote: follow_up";
        $this->actingAs($admin)->getJson(route('lead-management.details', [$lead, 'section' => 'timeline']))
            ->assertOk()
            ->assertJsonPath('items.0.message', $expected)
            ->assertJsonPath('items.1.message', 'Status changed from Active to Follow Up');
        $this->actingAs($admin, 'api')->getJson('/api/v1/timeline/'.$lead->id)
            ->assertOk()
            ->assertJsonFragment(['title' => $expected]);
        $this->assertDatabaseHas('lead_timeline_events', ['message' => $combined]);
    }

    public function test_call_logs_show_linked_details_and_respect_activity_visibility(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $owner = User::factory()->create();
        $owner->givePermissionTo(Permission::create(['name' => 'view.lead', 'guard_name' => 'web']));
        $lead = Lead::create(['name' => 'Buyer', 'assigned_to' => $owner->id]);

        $this->actingAs($admin, 'api')->postJson("/api/v1/leads/{$lead->id}/calls", [
            'call_outcome' => 'answered', 'note' => 'Asked for pricing',
        ])->assertOk();
        $call = LeadTimelineEvent::where('event_type', 'CALL')->sole();
        $response = $call->leadResponse;
        $this->assertNotNull($response);
        $response->update(['call_recording' => 'call_recordings/example.mp3']);
        $this->actingAs($admin, 'web')->getJson(route('lead-management.details', [$lead, 'section' => 'calls']))
            ->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.call_outcome', 'answered')
            ->assertJsonPath('items.0.user_name', $admin->name)
            ->assertJsonPath('items.0.message', 'Asked for pricing')
            ->assertJsonPath('items.0.recording_url', route('lead-management.recording', [$lead, $response]));
        $this->actingAs($owner, 'web')->getJson(route('lead-management.details', $lead))
            ->assertOk()->assertJsonPath('sections.calls.total', 0);
    }

    public function test_recording_cannot_be_requested_from_a_different_lead(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $lead = Lead::create(['name' => 'One']);
        $other = Lead::create(['name' => 'Two']);
        $response = LeadResponse::create(['lead_id' => $other->id, 'user_id' => $admin->id, 'note' => 'Call', 'call_recording' => 'call_recordings/test.mp3']);
        $this->actingAs($admin)->get(route('lead-management.recording', [$lead, $response]))->assertNotFound();
    }
}
