<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Target;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class TargetManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_target_with_blank_counts_can_be_listed_updated_and_deleted(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $this->actingAs($admin)->get(route('admin.targets.index'))->assertOk()->assertSee('targetError');
        $employee = User::factory()->create(['name' => 'Sam']);
        $project = Project::create(['name' => 'Vista', 'email' => 'vista@example.com', 'phone' => '1234567890']);
        $data = [
            'user_id' => $employee->id, 'project_id' => $project->id,
            'booking_set' => 5, 'booking_done' => '',
            'site_visited' => 10, 'site_visited_done' => '',
            'start_day' => '2026-12-01', 'end_day' => '2026-12-31', 'status' => 'pending',
        ];
        $this->postJson(route('admin.targets.store'), $data)->assertOk()->assertJsonPath('status', true);
        $target = Target::sole();
        $this->assertSame('pending', $target->status);
        $this->getJson(route('admin.targets.ajaxList', [
            'draw' => 1, 'length' => 20, 'start' => 0, 'status' => 'pending',
        ]))->assertOk()->assertJsonPath('aaData.0.user', 'Sam')
            ->assertJsonPath('aaData.0.booking_done', 0)->assertJsonPath('aaData.0.site_visited_done', 0);

        $url = route('admin.targets.update', $target);
        $this->putJson($url, ['end_day' => '2026-11-01'] + $data)->assertJsonValidationErrors('end_day');
        $this->postJson($url, ['_method' => 'PUT', 'status' => 'completed', 'booking_done' => 5] + $data)->assertOk();
        $this->assertDatabaseHas('targets', ['id' => $target->id, 'status' => 'completed', 'booking_done' => 5]);
        $this->deleteJson(route('admin.targets.destroy', $target))->assertOk();
        $this->assertModelMissing($target);
    }
}
