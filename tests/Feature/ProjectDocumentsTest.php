<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ProjectDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_api_project_documents_follow_sales_assignment(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $base = '/api/v1/projects';
        $data = [
            'name' => 'Vista', 'enable' => 1, 'phone' => '9876543210', 'email' => 'vista@example.com',
            'inventory' => app(\App\Services\LeadEnumOptions::class)->values('inventory')[0],
            'min_price' => 100, 'max_price' => 200,
        ];
        $created = $this->actingAs($admin, 'api')->post($base, $data + [
            'brochure' => UploadedFile::fake()->create('vista.pdf'),
            'price_list' => UploadedFile::fake()->create('prices.xlsx'),
        ])->assertOk()->assertJsonMissingPath('data.brochure_path');
        $project = Project::sole();
        $old = $project->price_list_path;
        $this->post("$base/$project->id", [
            '_method' => 'PATCH', 'price_list' => UploadedFile::fake()->create('new.pdf'),
        ])->assertOk();
        $disk->assertMissing($old);
        $this->patchJson("$base/$project->id", ['brochure' => 'invalid'])->assertUnprocessable();
        $other = Project::create(array_replace($data, ['name' => 'Other', 'email' => 'other@example.com']));
        $this->getJson($base)->assertJsonCount(2, 'data');
        $sales = User::factory()->create(['project_id' => $project->id]);
        $sales->assignRole(Role::findOrCreate('sales', 'web'));
        $url = $created->json('data.brochure_url');
        $this->actingAs($sales, 'api')->getJson("$base?project_id=$other->id")
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.brochure_url', $url);
        $this->get($url)->assertDownload();
        $this->get($created->json('data.price_list_url'))->assertDownload();
        $this->getJson("$base/$other->id")->assertNotFound();
        $sales->update(['project_id' => $other->id]);
        $this->getJson($url)->assertNotFound();

        foreach (['Sales Person', 'sales_person', 'Salesperson', 'sales-person'] as $role) {
            $sales->syncRoles(Role::findOrCreate($role, 'web'));
            $this->getJson("$base?project_id=$project->id")->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $other->id);
            $this->getJson("$base/$project->id")->assertNotFound();
            $this->getJson($url)->assertNotFound();
        }

        $sales->update(['project_id' => null]);
        $this->getJson($base)->assertOk()->assertJsonPath('data', []);
    }

    public function test_admin_can_manage_project_documents(): void
    {
        $disk = Storage::fake('local');
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super-admin', 'web'));
        $this->actingAs($admin)->get(route('admin.projects.index'))->assertOk()
            ->assertSee('name="brochure"', false)->assertSee('name="price_list"', false);

        $data = ['name' => 'Vista', 'enable' => 1, 'phone' => '9876543210', 'email' => 'vista@example.com'];
        $this->postJson(route('admin.projects.store'), $data + [
            'brochure' => UploadedFile::fake()->create('bad.txt'),
            'price_list' => UploadedFile::fake()->create('large.pdf', 102401),
        ])->assertJsonValidationErrors(['brochure', 'price_list']);

        $this->post(route('admin.projects.store'), $data + [
            'brochure' => UploadedFile::fake()->create('vista.pdf', 102400),
            'price_list' => UploadedFile::fake()->create('prices.xlsx', 102400),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $project = Project::sole();
        $old = $project->brochure_path;
        $prices = $project->price_list_path;
        $disk->assertExists([$old, $prices]);
        $url = route('admin.projects.document', [$project, 'price_list']);
        $this->get($url)->assertDownload();
        $this->actingAs(User::factory()->create())->get($url)->assertForbidden();

        $this->actingAs($admin)->post(route('admin.projects.update', $project), $data + [
            '_method' => 'PUT',
            'brochure' => UploadedFile::fake()->create('new.pdf'),
        ])->assertSessionHasNoErrors()->assertRedirect();
        $project->refresh();
        $this->assertSame($prices, $project->price_list_path);
        $disk->assertMissing($old);
        $disk->assertExists([$project->brochure_path, $prices]);
        $this->get(route('admin.projects.destroy', $project))->assertOk();
        $disk->assertMissing([$project->brochure_path, $prices]);
    }
}
