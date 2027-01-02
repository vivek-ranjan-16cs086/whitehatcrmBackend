<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminManualLeadSourceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_create_a_lead_with_a_supported_source(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();

        $this->actingAs($user)
            ->post(route('lead-managment.store'), [
                'name' => 'Facebook lead',
                'phone' => '1234567890',
                'source_website' => 'facebook.com',
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('leads', [
            'name' => 'Facebook lead',
            'source_website' => 'facebook.com',
        ]);
    }

    public function test_admin_cannot_create_a_lead_with_an_unsupported_source(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();

        $this->actingAs($user)
            ->post(route('lead-managment.store'), [
                'name' => 'Invalid source lead',
                'phone' => '1234567890',
                'source_website' => 'unknown.example',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('source_website');

        $this->assertDatabaseMissing('leads', [
            'name' => 'Invalid source lead',
        ]);
    }

    public function test_admin_can_create_leads_from_whitehat_and_360propguide(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();

        foreach ([
            ['Whitehat lead', 'whitehat.realty'],
            ['360PropGuide lead', '360propguide.com'],
        ] as [$name, $source]) {
            $this->actingAs($user)
                ->post(route('lead-managment.store'), [
                    'name' => $name,
                    'phone' => '1234567890',
                    'source_website' => $source,
                ])
                ->assertOk()
                ->assertJsonPath('status', true);

            $this->assertDatabaseHas('leads', [
                'name' => $name,
                'source_website' => $source,
            ]);
        }
    }

    public function test_admin_can_update_workflow_while_original_submission_details_are_preserved(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();
        $project = Project::create([
            'name' => 'Updated Project',
            'email' => 'project@example.com',
            'phone' => '1112223333',
        ]);
        $lead = Lead::create([
            'name' => 'Lead before edit',
            'phone' => '1234567890',
            'source_website' => 'facebook.com',
            'status' => 'follow_up',
            'type' => 'warm',
            'assigned_to' => $user->id,
        ]);

        $this->actingAs($user)
            ->postJson(route('lead-managment.update'), [
                'id' => $lead->id,
                'name' => 'Lead after edit',
                'phone' => '0987654321',
                'email' => 'updated@example.com',
                'message' => 'Updated message',
                'source_website' => 'whitehat.realty',
                'source_page_name' => 'Whitehat Campaign Page',
                'status' => 'follow_up',
                'type' => 'warm',
                'assigned_to' => $user->id,
                'follow_up_date' => '2026-11-15',
                'project_id' => $project->id,
                'notes' => 'Updated note',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('leads', [
            'id' => $lead->id,
            'name' => 'Lead before edit',
            'phone' => '1234567890',
            'email' => null,
            'message' => null,
            'source_website' => 'whitehat.realty',
            'source_page_name' => null,
            'status' => 'follow_up',
            'type' => 'warm',
            'project_id' => $project->id,
            'notes' => 'Updated note',
        ]);
    }

    public function test_add_lead_form_lists_the_supported_sources(): void
    {
        $user = $this->userWithCreateLeadPermission();

        $this->actingAs($user)
            ->get(route('lead-management.index'))
            ->assertOk()
            ->assertSee('Facebook')
            ->assertSee('Whitehat Realty')
            ->assertSee('360PropGuide')
            ->assertSee('lead-page-badge')
            ->assertSee('leads-management-page')
            ->assertSee('id="viewLeadModal"', false)
            ->assertSee('id="edit_source_website"', false)
            ->assertSee('name="source_page_name"', false)
            ->assertSee('name="budget_max"', false)
            ->assertSee('download', false)
            ->assertSee('name="_token"', false);
    }

    public function test_notification_target_loads_the_requested_lead_for_the_eye_details_action(): void
    {
        $user = $this->userWithCreateLeadPermission();
        $lead = Lead::create([
            'name' => 'Notification target lead',
            'assigned_to' => $user->id,
            'phone' => '1234567890',
            'status' => 'closed',
        ]);

        $this->actingAs($user)
            ->getJson(route('lead-management.ajax-list', [
                'draw' => 1,
                'start' => 0,
                'length' => 20,
                'view' => 'active',
                'date_from' => '2026-10-30',
                'source' => 'facebook.com',
                'open_lead_id' => $lead->id,
            ]))
            ->assertOk()
            ->assertJsonPath('data.0.lead_id', $lead->id)
            ->assertJsonPath('data.0.edit_data.name', 'Notification target lead')
            ->assertJsonPath('data.0.action', fn ($action) => str_contains($action, 'viewBtn'));
    }

    public function test_admin_can_import_csv_leads_for_the_selected_source(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();
        $csv = UploadedFile::fake()->createWithContent(
            'leads.csv',
            "name,phone,email,message,status,type,follow_up_date,notes\n"
                ."Imported lead,0123456789,lead@example.com,Interested,active,warm,2026-11-15,Call tomorrow\n"
                ."No follow-up,0123456790,,,active,cold,,\n"
                ."Whitespace follow-up,0123456791,,,active,cold,\"   \",\n"
        );

        $this->actingAs($user)
            ->post(route('lead-managment.import'), [
                'source_website' => 'facebook.com',
                'file' => $csv,
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('leads', [
            'name' => 'Imported lead',
            'phone' => '0123456789',
            'source_website' => 'facebook.com',
            'message' => 'Interested',
            'type' => 'warm',
            'follow_up_date' => '2026-11-15 00:00:00',
            'notes' => 'Call tomorrow',
        ]);
        $this->assertDatabaseHas('leads', ['phone' => '0123456790', 'follow_up_date' => null]);
        $this->assertDatabaseHas('leads', ['phone' => '0123456791', 'follow_up_date' => null]);
    }

    public function test_import_accepts_partial_rows_and_skips_rows_without_lead_data(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();
        $csv = UploadedFile::fake()->createWithContent(
            'leads.csv',
            "phone,status,notes,extra\n"
                ."0123456792,,,\n"
                .",deactive,,\n"
                .",,Call next week,\n"
                .",,,\n"
                .",,\"   \",\n"
                .",,,Ignore this column\n"
        );

        $this->actingAs($user)
            ->post(route('lead-managment.import'), ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseCount('leads', 3);
        $this->assertDatabaseHas('leads', ['name' => 'Unnamed lead', 'phone' => '0123456792']);
        $this->assertDatabaseHas('leads', ['status' => 'deactive', 'deactivate_reason' => null]);
        $this->assertDatabaseHas('leads', ['notes' => 'Call next week']);
    }

    public function test_import_can_save_the_source_page_name(): void
    {
        $this->mock(NotificationService::class);
        $user = $this->userWithCreateLeadPermission();
        $csv = UploadedFile::fake()->createWithContent(
            'leads.csv',
            "name,phone,email,message,status,type,follow_up_date,notes,source_page_name\n"
                ."Facebook form lead,0987654321,full@example.com,Interested,active,warm,2026-11-15,Call next week,Forest Walk Diwali 2026\n"
        );

        $this->actingAs($user)
            ->post(route('lead-managment.import'), [
                'source_website' => 'facebook.com',
                'file' => $csv,
            ])
            ->assertOk()
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('leads', [
            'name' => 'Facebook form lead',
            'source_page_name' => 'Forest Walk Diwali 2026',
            'source_website' => 'facebook.com',
            'message' => 'Interested',
        ]);
    }

    public function test_create_and_import_use_the_same_source_field(): void
    {
        $user = $this->userWithCreateLeadPermission();
        $this->actingAs($user)->postJson(route('lead-managment.store'), [
            'name' => 'Inbound referral',
            'phone' => '5550012345',
            'source_website' => 'Referral',
        ])->assertOk();
        $this->assertDatabaseHas('leads', ['name' => 'Inbound referral', 'source_website' => 'Referral']);

        $csv = UploadedFile::fake()->createWithContent('leads.csv',
            "name,source_website,status,type,visit_status,inventory,deactivate_reason,visit_date\n"
            ."Default source,,active,ready-to-buy,re-visit-plan,Studio Apartment,,2026-11-20 10:00\n"
            ."Row source,WHATSAPP,deactive,cold,cancelled,Villa,Budget,\n"
        );
        $this->postJson(route('lead-managment.import'), ['source_website' => 'Calling', 'file' => $csv])->assertOk();
        $this->assertDatabaseHas('leads', [
            'name' => 'Default source', 'source_website' => 'Calling', 'type' => 'ready-to-buy',
            'visit_status' => 're-visit-plan', 'inventory' => 'Studio Apartment',
        ]);
        $this->assertDatabaseHas('leads', [
            'name' => 'Row source', 'source_website' => 'WHATSAPP', 'status' => 'deactive', 'deactivate_reason' => 'Budget',
        ]);
    }

    public function test_import_reports_row_errors_and_continues_importing_valid_rows(): void
    {
        $user = $this->userWithCreateLeadPermission();
        $csv = UploadedFile::fake()->createWithContent('leads.csv',
            "name,inventory\nValid lead,Plots\n\nInvalid lead,Penthouse\nAnother valid lead,Villa\n"
        );
        $this->actingAs($user)->postJson(route('lead-managment.import'), ['file' => $csv])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('added', 2)
            ->assertJsonPath('error_count', 1)
            ->assertJsonPath('errors.0.row', 4);
        $this->assertDatabaseHas('leads', ['name' => 'Valid lead']);
        $this->assertDatabaseHas('leads', ['name' => 'Another valid lead']);
        $this->assertDatabaseMissing('leads', ['name' => 'Invalid lead']);
    }

    public function test_import_skips_duplicates_and_sends_one_summary_to_super_admins(): void
    {
        $notifications = $this->mock(NotificationService::class);
        $notifications->shouldReceive('sendToRole')->once()->withArgs(
            fn ($role, $payload) => $role === 'super-admin'
                && $payload['type'] === 'DUPLICATE_LEAD'
                && $payload['data']['added'] === '2'
                && $payload['data']['skipped_duplicates'] === '2',
        );
        $user = $this->userWithCreateLeadPermission();
        $existingLead = \App\Models\Lead::create([
            'name' => 'Existing lead',
            'phone' => '+91 (95607) 83356',
        ]);
        $csv = UploadedFile::fake()->createWithContent(
            'leads.csv',
            "name,phone\nNew lead,9876543210\nDuplicate existing lead,9560783356\n"
                ."Duplicate uploaded lead,0091-98765-43210\nAnother new lead,+1 9876543210\n"
        );

        $this->actingAs($user)
            ->post(route('lead-managment.import'), [
                'source_website' => 'whitehat.realty',
                'file' => $csv,
            ])
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('added', 2)
            ->assertJsonPath('skipped_duplicates', 2)
            ->assertJsonPath('error_count', 0)
            ->assertJsonPath('warnings.0.row', 3)
            ->assertJsonPath('warnings.0.lead_url', route('lead-management.index', ['open_lead' => $existingLead->id]))
            ->assertJsonPath('warnings.1.row', 4);

        $this->assertDatabaseCount('leads', 3);
        $this->assertDatabaseHas('leads', ['name' => 'Existing lead', 'phone' => '+91 (95607) 83356']);
        $this->assertDatabaseHas('leads', ['name' => 'New lead', 'phone' => '9876543210']);
        $this->assertDatabaseHas('leads', ['name' => 'Another new lead', 'phone' => '+1 9876543210']);
    }

    public function test_csv_template_has_the_import_headers(): void
    {
        $user = $this->userWithCreateLeadPermission();

        $response = $this->actingAs($user)
            ->get(route('lead-managment.import-template'));

        $response->assertOk()
            ->assertDownload('lead-import-template.csv')
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');

        $this->assertStringStartsWith(
            implode(',', \App\Imports\AdminLeadsImport::HEADINGS),
            file_get_contents(resource_path('templates/lead-import-template.csv'))
        );
    }

    public function test_excel_template_offers_api_choices_and_can_be_imported(): void
    {
        $admin = $this->userWithCreateLeadPermission();
        $role = Role::findOrCreate('super-admin', 'web');
        $role->givePermissionTo($admin->getAllPermissions());
        $admin->syncRoles($role);
        $salesperson = User::factory()->create(['name' => 'Alex Sales']);
        $otherSalesperson = User::factory()->create(['name' => 'Alex Sales']);
        $this->actingAs($admin);
        $response = $this->get(route('lead-managment.import-template', ['format' => 'xlsx']))
            ->assertOk()
            ->assertDownload('lead-import-template.xlsx');
        $download = UploadedFile::fake()->createWithContent('template.xlsx', $response->streamedContent());
        $workbook = IOFactory::createReader('Xlsx')->load($download->getRealPath());
        $leads = $workbook->getSheet(0);
        $headers = $leads->toArray()[0];
        $options = app(\App\Services\LeadEnumOptions::class);

        foreach (array_keys(config('lead-enums')) as $field) {
            $headerIndex = array_search(Str::headline($field), $headers, true);
            $this->assertNotFalse($headerIndex);
            $column = Coordinate::stringFromColumnIndex($headerIndex + 1);
            $validation = $leads->getDataValidation($column.'2');
            $this->assertSame('list', $validation->getType());
            $this->assertTrue($validation->getShowDropDown());
            $range = $workbook->getNamedRange($validation->getFormula1());
            [, $address] = explode('!', $range->getRange(), 2);
            $this->assertSame(
                array_column($options->options($field), 'label'),
                array_column($range->getWorksheet()->rangeToArray(str_replace('$', '', $address)), 0),
            );
        }

        $this->assertSame('Assigned To', $leads->getCell('N1')->getValue());
        $assignmentValidation = $leads->getDataValidation('N2');
        $this->assertSame('list', $assignmentValidation->getType());
        $this->assertTrue($assignmentValidation->getShowDropDown());
        $assignmentRange = $workbook->getNamedRange($assignmentValidation->getFormula1());
        [, $assignmentAddress] = explode('!', $assignmentRange->getRange(), 2);
        $assignees = array_column($assignmentRange->getWorksheet()->rangeToArray(str_replace('$', '', $assignmentAddress)), 0);
        $selection = "Alex Sales (#{$salesperson->id})";
        $this->assertContains($selection, $assignees);
        $this->assertContains("Alex Sales (#{$otherSalesperson->id})", $assignees);

        $this->assertSame('yyyy-mm-dd hh:mm', $leads->getStyle('G2')->getNumberFormat()->getFormatCode());
        $this->assertSame('date', $leads->getDataValidation('G2')->getType());
        $leads->fromArray(['Workbook lead', 9876543210, null, null, 'Follow Up', 'Cold'], null, 'A2');
        $leads->setCellValue('G2', Date::PHPToExcel(new \DateTimeImmutable('2026-11-26 16:45:00')));
        $leads->setCellValue('J2', 'Out Door Media');
        $leads->setCellValue('K2', 'Visit Done');
        $leads->setCellValue('N2', $selection);
        $leads->fromArray(['Duplicate workbook lead', '+91 98765-43210'], null, 'A3');
        $upload = UploadedFile::fake()->create('leads.xlsx');
        (new Xlsx($workbook))->save($upload->getRealPath());

        $this->postJson(route('lead-managment.import'), ['file' => $upload])->assertOk()
            ->assertJsonPath('added', 1)->assertJsonPath('skipped_duplicates', 1);
        $this->assertDatabaseCount('leads', 1);
        $this->assertDatabaseHas('leads', [
            'name' => 'Workbook lead', 'phone' => '9876543210', 'status' => 'follow_up',
            'type' => 'cold', 'source_website' => 'Out Door Media', 'visit_status' => 'visited',
            'follow_up_date' => '2026-11-26 16:45:00',
            'assigned_to' => $salesperson->id,
        ]);
        $this->getJson(route('lead-management.ajax-list'))
            ->assertOk()
            ->assertJsonPath('data.0.source_website', 'Out Door Media');
    }

    private function userWithCreateLeadPermission(): User
    {
        $permissions = [
            Permission::create([
                'name' => 'create.lead',
                'guard_name' => 'web',
            ]),
            Permission::create([
                'name' => 'view.lead',
                'guard_name' => 'web',
            ]),
            Permission::create([
                'name' => 'edit.lead',
                'guard_name' => 'web',
            ]),
        ];

        $role = Role::create([
            'name' => 'lead-creator',
            'guard_name' => 'web',
        ]);
        $role->givePermissionTo($permissions);

        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }
}
