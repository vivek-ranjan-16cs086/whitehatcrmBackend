<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Notification;
use App\Models\User;
use App\Services\FirebaseNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DueFollowUpReminderTest extends TestCase
{
    use RefreshDatabase;

    public function test_late_scheduler_sends_once_before_expiring_a_recent_follow_up(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $lead = $this->lead($user, 0, 'follow_up');
        $this->lead($user, 0, 'follow_up')->update(['follow_up_date' => now()->subMinutes(6)]);
        $this->mock(FirebaseNotificationService::class)->shouldReceive('sendToUser')->once();
        $this->travel(90)->seconds();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->assertSame((string) $lead->id, Notification::sole()->data['leadId']);
        $this->assertSame('follow_up_expired', $lead->fresh()->status);
    }

    public function test_reminder_is_sent_once_per_assignee_and_scheduled_time(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(18, 11));
        $salesperson = User::factory()->create();
        $lead = $this->lead($salesperson, 0, 'follow_up');
        $lead->update(['follow_up_date' => now()->addMinutes(30)]);
        $this->lead($salesperson, 2);
        $this->lead($salesperson, -1);
        $this->lead($salesperson, 0, 'follow_up_complete')->update(['follow_up_date' => now()->addMinutes(30)]);
        $disabled = User::factory()->create(['enable' => false]);
        $this->lead($disabled, 0)->update(['follow_up_date' => now()->addMinutes(30)]);

        $this->mock(FirebaseNotificationService::class)
            ->shouldReceive('sendToUser')
            ->twice()
            ->withArgs(fn ($user, $title, $message, $data) => $user->is($salesperson)
                && $data['type'] === Notification::DUE_FOLLOWUP_LEADS
                && $data['notification_id'] === (string) Notification::latest('id')->value('id')
                && $data['leadId'] === (string) $lead->id
                && count(json_decode($data['leads'], true)) === 1);

        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
        $this->travel(1799)->seconds();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 0);
        $this->travel(1)->second();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $notification = Notification::sole();
        $this->assertSame(now()->toIso8601String(), $notification->data['follow_up_date']);
        $notification->delete();
        $this->travel(10)->seconds();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();

        $this->assertDatabaseCount('notifications', 1);
        $lead->update(['follow_up_date' => now()->addMinutes(30)]);
        $this->travel(1815)->seconds();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->assertDatabaseCount('notifications', 2);
    }

    public function test_command_expires_only_past_pending_follow_ups_and_records_the_original_due_time(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(18, 11));
        $user = User::factory()->create();
        $past = $this->lead($user, -1, 'follow_up');
        $now = $this->lead($user, 0, 'follow_up');
        $future = $this->lead($user, 1, 'follow_up');
        $complete = $this->lead($user, -1, 'follow_up_complete');

        $this->artisan('crm:due-followup-reminder')->assertSuccessful();
        $this->artisan('crm:due-followup-reminder')->assertSuccessful();

        $this->assertSame('follow_up_expired', $past->fresh()->status);
        $this->assertSame('follow_up', $now->fresh()->status);
        $this->assertSame('follow_up', $future->fresh()->status);
        $this->assertSame('follow_up_complete', $complete->fresh()->status);
        $this->assertDatabaseCount('lead_timeline_events', 1);
        $this->assertDatabaseHas('lead_timeline_events', [
            'lead_id' => $past->id,
            'event_type' => 'FOLLOW_UP_EXPIRED',
            'follow_up_date' => $past->follow_up_date->toDateTimeString(),
        ]);
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_api_returns_all_of_the_callers_due_leads_in_a_rolling_window(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(13, 0));
        $user = User::factory()->create();
        $user->givePermissionTo(Permission::create(['name' => 'view.lead', 'guard_name' => 'web']));
        $first = $this->lead($user, 0);
        $this->lead($user, 0)->update(['follow_up_date' => now()->addMinutes(15)]);
        $this->lead($user, 0)->update(['follow_up_date' => now()->addMinutes(29)]);
        $this->lead($user, -1);
        $this->lead($user, 0)->update(['follow_up_date' => now()->addMinutes(30)]);
        $this->lead($user, 0, 'deactive')->update(['follow_up_date' => now()->addMinutes(10)]);
        $this->lead(User::factory()->create(), 0)->update(['follow_up_date' => now()->addMinutes(10)]);

        $this->getJson('/api/v1/due_followup_leads')->assertUnauthorized();
        $this->actingAs($user, 'api')
            ->getJson('/api/v1/due_followup_leads')
            ->assertOk()
            ->assertJsonCount(3, 'data.leads')
            ->assertJsonPath('data.leads.0.id', $first->id);
    }

    public function test_api_returns_the_lead_from_the_callers_notification(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 24)->setTime(13, 0));
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->givePermissionTo(Permission::create(['name' => 'view.lead', 'guard_name' => 'web']));

        $notification = Notification::create([
            'user_id' => $user->id,
            'title' => 'Upcoming Lead Follow-up',
            'message' => 'Follow-up reminder',
            'type' => Notification::DUE_FOLLOWUP_LEADS,
        ]);
        $otherNotification = $notification->replicate();
        $otherNotification->user_id = $other->id;
        $otherNotification->save();
        $this->lead($user, 0);
        $inside = $this->lead($user, 0);
        $inside->update([
            'follow_up_date' => now()->addMinutes(5),
            'phone' => '9876543210',
            'email' => 'lead@example.com',
        ]);
        $inside->leadResponses()->create(['user_id' => $user->id, 'note' => 'Call after lunch']);
        $notification->update(['data' => ['leadId' => (string) $inside->id]]);
        $end = $this->lead($user, 0);
        $end->update(['follow_up_date' => now()->addMinutes(30)]);
        $this->lead($user, 0)->update(['follow_up_date' => now()->addMinutes(31)]);
        $this->lead($user, 0, 'follow_up_complete')->update(['follow_up_date' => now()->addMinutes(10)]);
        $this->lead($other, 0)->update(['follow_up_date' => now()->addMinutes(10)]);

        $this->travel(10)->minutes();
        $url = '/api/v1/due_followup_leads?notification_id=';
        $this->actingAs($user, 'api')->getJson($url.$notification->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.leads')
            ->assertJsonPath('data.leads.0.id', $inside->id)
            ->assertJsonPath('data.leads.0.phone', '9876543210')
            ->assertJsonPath('data.leads.0.email', 'lead@example.com')
            ->assertJsonPath('data.leads.0.assigned_to.name', $user->name)
            ->assertJsonPath('data.leads.0.notes.0.note', 'Call after lunch');
        $this->getJson($url.$otherNotification->id)->assertNotFound();
        $this->getJson($url.'invalid')->assertUnprocessable();
    }

    private function lead(User $user, int $hours, string $status = 'active'): Lead
    {
        return Lead::create([
            'name' => 'Follow-up lead',
            'assigned_to' => $user->id,
            'status' => $status,
            'follow_up_date' => now()->addHours($hours),
        ]);
    }
}
