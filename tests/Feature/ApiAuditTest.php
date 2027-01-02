<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\Target;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ApiAuditTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $admin = User::factory()->create();

        return $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
    }

    private function seller(): User
    {
        $seller = User::factory()->create();
        foreach (['view.lead', 'edit.lead', 'create.lead'] as $name) {
            $seller->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }

        return $seller;
    }

    public function test_password_reset_requires_the_emailed_code(): void
    {
        $user = User::factory()->create();
        $token = $this->postJson('/api/v1/forgot-password', ['email' => $user->email])->assertOk()->json('data.reset_token');
        $reset = ['email' => $user->email, 'reset_token' => $token, 'password' => 'new-password', 'password_confirmation' => 'new-password'];

        $this->postJson('/api/v1/reset-password', $reset)->assertStatus(400);
        $this->assertTrue(Hash::check('password', $user->fresh()->password));

        $otp = (string) DB::table('password_reset_tokens')->where('email', $user->email)->value('otp');
        $this->postJson('/api/v1/verify-otp', ['email' => $user->email, 'otp' => '1'])->assertStatus(400);
        $this->travel(16)->minutes();
        $this->postJson('/api/v1/verify-otp', ['email' => $user->email, 'otp' => $otp])->assertStatus(400);
        $this->travelBack();
        $this->postJson('/api/v1/verify-otp', ['email' => $user->email, 'otp' => $otp])->assertOk();
        $this->postJson('/api/v1/reset-password', $reset)->assertOk();
        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    public function test_only_admins_change_account_status(): void
    {
        $admin = $this->admin();
        $seller = $this->seller();
        $this->actingAs($seller, 'api')->putJson("/api/v1/users/$admin->id/change-status", ['enable' => 0])->assertForbidden();
        $this->actingAs($admin, 'api')->putJson("/api/v1/users/$seller->id/change-status", ['enable' => 0])->assertOk();
        $this->assertFalse($seller->fresh()->enable);
    }

    public function test_targets_are_validated_and_deleted_by_their_owner(): void
    {
        $seller = $this->seller();
        $project = Project::create(['name' => 'East', 'email' => 'e@example.test', 'phone' => '1']);
        [$own, $other] = collect([$seller, $this->seller()])->map(fn ($user) => Target::create([
            'user_id' => $user->id, 'project_id' => $project->id, 'booking_set' => 2, 'site_visited' => 3,
            'start_day' => '2027-01-04', 'end_day' => '2027-01-10',
        ]));
        $this->actingAs($seller, 'api');

        $this->postJson("/api/v1/targets/$own->id", ['status' => 'bad', 'end_day' => '2027-01-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['status', 'end_day']);
        $this->postJson("/api/v1/targets/$own->id", ['booking_done' => 1, 'site_visited_done' => null, 'status' => 'completed'])->assertOk();
        $this->assertDatabaseHas('targets', ['id' => $own->id, 'booking_done' => 1, 'site_visited_done' => 0, 'status' => 'completed']);
        $this->deleteJson("/api/v1/targets/$other->id")->assertNotFound();
        $this->deleteJson("/api/v1/targets/$own->id")->assertOk();
        $this->assertModelMissing($own);
        $this->assertModelExists($other);
    }

    public function test_invalid_input_is_reported_instead_of_failing(): void
    {
        config(['services.erp.key' => 'key']);
        $this->actingAs($this->admin(), 'api');
        $this->postJson('/api/v1/users', [])->assertUnprocessable()->assertJsonPath('errors.email.0', 'The email field is required.');
        $this->postJson('/api/v1/users/999', ['name' => 'X'])->assertNotFound();
        $this->postJson('/api/v1/shuffle-leads', [])->assertUnprocessable();
        $this->postJson('/api/v1/leads/store', [], ['x-api-key' => 'key'])->assertUnprocessable();
        config(['services.erp.key' => null]);
        $this->postJson('/api/v1/leads/store', ['name' => 'X', 'source_website' => 'x.test'])->assertUnauthorized();
    }

    public function test_created_leads_keep_notes_and_recordings_must_be_media(): void
    {
        Storage::fake('public');
        $this->actingAs($this->seller(), 'api');
        $id = $this->postJson('/api/v1/create-lead', ['name' => 'Buyer', 'notes' => 'Call after six'])->assertOk()->json('data.id');
        $this->assertDatabaseHas('leads', ['id' => $id, 'notes' => 'Call after six']);

        $url = "/api/v1/leads/$id/calls";
        $script = UploadedFile::fake()->createWithContent('call.php', '<?php echo 1;');
        $this->postJson($url, ['call_outcome' => 'answered', 'call_recording' => $script])->assertUnprocessable();
        $audio = UploadedFile::fake()->createWithContent('call.mp3', "ID3\x03\x00\x00\x00\x00\x00\x00".str_repeat("\xFF\xFB\x90\x00".str_repeat("\x00", 413), 4));
        $this->postJson($url, ['call_outcome' => 'answered', 'call_recording' => $audio])->assertOk();
        $this->assertCount(1, Storage::disk('public')->allFiles('call_recordings'));
    }

    public function test_import_saves_projects_and_adds_nothing_when_a_row_is_a_duplicate(): void
    {
        $this->actingAs($this->seller(), 'api');
        $upload = fn (string $rows) => $this->post('/api/v1/leads/import', [
            'file' => UploadedFile::fake()->createWithContent('leads.csv', "name,phone,project_name\n".$rows),
        ]);
        $upload("One,9876543210,East\n")->assertOk();
        $this->assertDatabaseHas('leads', ['name' => 'One', 'project_name' => 'East']);
        $upload("Two,9876543211,East\nAgain,9876543210,East\n")->assertUnprocessable();
        $this->assertSame(1, Lead::count());
    }

    public function test_old_edit_links_open_the_lists(): void
    {
        $this->actingAs($this->admin());
        $project = Project::create(['name' => 'East', 'email' => 'e@example.test', 'phone' => '1']);
        $this->get(route('admin.projects.edit', $project))->assertRedirect(route('admin.projects.index'));
        $this->getJson(route('admin.projects.ajax'))->assertOk()->assertJsonCount(1, 'aaData');
        $this->getJson(route('admin.targets.ajaxList'))->assertOk();
    }
}
