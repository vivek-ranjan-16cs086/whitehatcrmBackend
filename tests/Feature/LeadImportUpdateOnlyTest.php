<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LeadImportUpdateOnlyTest extends TestCase
{
    use RefreshDatabase;

    public function test_website_query_download_only_fills_blank_project_names(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $named = Lead::create(['name' => 'Ravi Singh', 'email' => 'b@example.com', 'project_name' => 'Kept']);
        $blank = Lead::create(['name' => 'Utkarsh', 'email' => 'A@Example.com', 'phone' => '1111111111']);
        $newer = Lead::create(['name' => 'Ravi Singh', 'email' => 'b@example.com']);
        $otherEmail = Lead::create(['name' => 'Utkarsh', 'email' => 'other@example.com', 'phone' => '8650273693']);

        $file = UploadedFile::fake()->createWithContent('queries.csv', "No.,Name,Email,Mobile,Source page,Received\n"
            ."1,Utkarsh,a@example.com,8650273693,Smartworld Suites,2026-12-31\n"
            ."2,Ravi Singh,b@example.com,7309212131,anantara-world,2026-12-31\n"
            ."3,Unknown Buyer,c@example.com,9999922216,ivory-county,2026-12-29\n"
            ."4,David Brown,d@example.com,919876549619,,2026-12-31\n");

        $this->actingAs($admin)->postJson(route('lead-managment.import'), ['file' => $file])
            ->assertOk()
            ->assertJson(['added' => 0, 'updated' => 2, 'skipped_duplicates' => 0, 'error_count' => 0]);

        $this->assertSame('Smartworld Suites', $blank->fresh()->project_name);
        $this->assertSame('Kept', $named->fresh()->project_name);
        $this->assertSame('anantara-world', $newer->fresh()->project_name);
        $this->assertNull($otherEmail->fresh()->project_name);
        $this->assertDatabaseCount('leads', 4);
    }

    public function test_360propguide_download_takes_the_name_from_project_links(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::create(['name' => 'super-admin', 'guard_name' => 'web']));
        $project = Lead::create(['name' => 'Arun', 'email' => 'arun@example.com']);
        $landing = Lead::create(['name' => 'Manish', 'email' => 'manish@example.com']);

        $file = UploadedFile::fake()->createWithContent('queries.csv', "SI No.,Name,Email,Mobile No.,submittedVia\n"
            ."1,Arun,arun@example.com,9599741114,https://www.360propguide.com/projects/crc-joyous/?utm=ad\n"
            ."2,Manish,manish@example.com,9891193457,https://www.360propguide.com/ready-to-move-flats\n"
            ."3,Nobody,nobody@example.com,9000000000,https://www.360propguide.com/projects/unknown\n");

        $this->actingAs($admin)->postJson(route('lead-managment.import'), ['file' => $file])
            ->assertOk()->assertJson(['added' => 0, 'updated' => 1]);

        $this->assertSame('crc-joyous', $project->fresh()->project_name);
        $this->assertNull($landing->fresh()->project_name);
        $this->assertDatabaseCount('leads', 2);
    }
}
