<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class EmployeeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_change_one_membership_without_changing_leadership(): void
    {
        [$admin, $employee] = User::factory()->count(2)->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $project = Project::create(['name' => 'North', 'email' => 'north@example.com', 'phone' => '9876543210']);
        $lead = Team::create(['name' => 'Lead', 'project_id' => $project->id, 'team_lead_id' => $employee->id]);
        $east = Team::create(['name' => 'East', 'project_id' => $project->id]);
        $west = Team::create(['name' => 'West', 'project_id' => $project->id]);
        $this->actingAs($admin);
        $url = route('admin.users.team', $employee);
        $change = fn ($from, $to) => $this->patchJson($url, ['previous_id' => $from, 'team_id' => $to]);
        $change(null, $east->id)->assertOk();
        $change($east->id, $lead->id)->assertUnprocessable();
        $change($east->id, $west->id)->assertOk()->assertJsonFragment(['name' => 'West']);
        $change($east->id, null)->assertStatus(409);
        $east->members()->attach($employee);
        $change($west->id, null)->assertOk()->assertJsonCount(2, 'teams');
        $this->assertTrue($employee->memberTeams()->first()->is($east));
        $this->assertTrue($employee->ledTeams()->first()->is($lead));
        $this->patchJson(route('admin.users.team', $admin), ['previous_id' => null, 'team_id' => $east->id])->assertForbidden();
    }

    public function test_user_directories_and_api_show_each_team_once(): void
    {
        $admin = User::factory()->create(['enable' => true]);
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $project = Project::create(['name' => 'North', 'email' => 'north@example.com', 'phone' => '9876543210']);
        $east = Team::create(['name' => 'East', 'project_id' => $project->id, 'team_lead_id' => $admin->id]);
        $west = Team::create(['name' => 'West', 'project_id' => $project->id]);
        $east->members()->attach($admin);
        $west->members()->attach($admin);
        $teams = [
            ['id' => $east->id, 'name' => 'East', 'is_lead' => true],
            ['id' => $west->id, 'name' => 'West', 'is_lead' => false],
        ];
        $this->actingAs($admin)->withHeader('X-Requested-With', 'XMLHttpRequest');
        foreach (['admin.users.index', 'admin.employees.index'] as $route) {
            $this->getJson(route($route, ['start' => 0, 'length' => 10]))->assertOk()->assertJsonPath('data.0.teams', $teams);
        }
        $east->members()->detach($admin);
        $this->actingAs($admin, 'api');
        foreach (['users', 'all-users'] as $endpoint) {
            $this->getJson('/api/v1/'.$endpoint)->assertOk()->assertJsonPath('data.0.teams', $teams);
        }
        $this->getJson('/api/v1/users/'.$admin->id)->assertOk()->assertJsonPath('data.teams', $teams);
    }

    public function test_directory_filters_combine_with_search_and_match_presence(): void
    {
        $this->freezeTime();
        $admin = User::factory()->create(['last_seen_at' => null]);
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $role = Role::create(['name' => 'sales', 'guard_name' => 'web']);
        $project = Project::create(['name' => 'North', 'email' => 'north@example.com', 'phone' => '9876543210']);
        $sales = User::factory()->create(['name' => 'Anita', 'project_id' => $project->id, 'last_seen_at' => now()->subMinute()]);
        $sales->assignRole($role);
        User::factory()->create(['last_seen_at' => now()->subMinutes(2)]);
        User::factory()->create(['enable' => false, 'last_seen_at' => now()]);
        $this->actingAs($admin)->withHeader('X-Requested-With', 'XMLHttpRequest');

        foreach (['admin.users.index', 'admin.employees.index'] as $route) {
            $list = fn ($filters) => $this->getJson(route($route, $filters + ['start' => 0, 'length' => 10]))->assertOk();
            $list(['presence' => 'online'])->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.online', true);
            $list(['presence' => 'offline'])->assertJsonPath('recordsFiltered', 3);
            $list(['presence' => 'never'])->assertJsonPath('recordsFiltered', 1);
            $list(['account' => 'disabled'])->assertJsonPath('recordsFiltered', 1);
            $list(['project_id' => 0])->assertJsonPath('recordsFiltered', 3);
            $filters = ['account' => 'enabled', 'role_id' => $role->id, 'project_id' => $project->id];
            $list($filters + ['search' => ['value' => 'Anita']])->assertJsonPath('data.0.name', 'Anita');
            $list($filters + ['search' => ['value' => 'missing']])->assertJsonPath('recordsFiltered', 0);
        }
    }

    public function test_employee_directory_has_separate_navigation_and_access_control_is_last(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $this->actingAs($admin);
        $menus = $this->getJson(route('admin.sidebar.menu'))->assertOk()->json('data.menus');
        $this->assertSame('Access Control', end($menus)['label']);
        $this->assertSame(['Roles', 'Permissions'], array_column(end($menus)['children'], 'label'));
        $directory = collect($menus)->firstWhere('label', 'User Management');
        $this->assertSame(route('admin.employees.index'), $directory['url']);
        $this->get(route('admin.employees.index'))->assertOk()->assertSee('Employees')->assertSee('Mobile')->assertSee('Project')
            ->assertSee('id="employeeSearch"', false)->assertDontSee('class="search-input"', false)
            ->assertSee("dom: 'Brtip'", false)->assertSee('text-nowrap flex-shrink-0', false);
        $this->get(route('admin.users.index'))->assertOk()->assertSee('All Users')->assertDontSee('id="employeeSearch"', false);
    }

    public function test_employee_activity_shows_elapsed_time_and_presence(): void
    {
        $this->travelTo(now()->setTime(15, 0));
        $admin = User::factory()->create()->refresh();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $this->actingAs($admin)->withHeader('X-Requested-With', 'XMLHttpRequest');
        $url = route('admin.employees.index', ['start' => 0, 'length' => 20]);
        $admin->forceFill(['last_seen_at' => now()])->save();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.online', true)
            ->assertJsonPath('data.0.seen_label', 'Today · just now');
        $this->travel(20)->minutes();
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.online', false)
            ->assertJsonPath('data.0.seen_label', 'Today · 20 min ago')
            ->assertJsonPath('data.0.call_label', 'Never');
    }

    public function test_employee_details_are_saved_and_searchable(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        Role::create(['name' => 'sales', 'guard_name' => 'web']);
        $project = Project::create(['name' => 'Employee Project', 'email' => 'project@example.com', 'phone' => '9876543210']);
        $this->actingAs($admin)->withHeader('X-Requested-With', 'XMLHttpRequest');
        $this->postJson(route('admin.employees.store'), [
            'name' => 'Employee', 'username' => 'employee.one', 'email' => 'employee@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
            'role' => 'sales', 'phone' => '9876543210', 'project_id' => $project->id,
        ])->assertOk();
        $employee = User::where('username', 'employee.one')->firstOrFail();
        $this->getJson(route('admin.employees.index', ['start' => 0, 'length' => 20, 'search' => ['value' => $project->name]]))
            ->assertOk()->assertJsonPath('recordsFiltered', 1)->assertJsonPath('data.0.project', $project->name)
            ->assertJsonPath('data.0.phone', '9876543210');
        $this->putJson(route('admin.employees.update', $employee), [
            'name' => $employee->name, 'email' => $employee->email, 'role' => 'sales',
            'phone' => '1234567890', 'project_id' => null,
        ])->assertOk();
        $this->assertNull($employee->fresh()->project_id);
        $this->assertSame('1234567890', $employee->fresh()->phone);
    }

    public function test_non_admin_cannot_access_employee_management(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.employees.index'))->assertForbidden();
    }
}
