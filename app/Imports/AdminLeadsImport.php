<?php

namespace App\Imports;

use App\Models\Lead;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use App\Services\LeadEnumOptions;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class AdminLeadsImport extends DefaultValueBinder implements ToCollection, WithCustomValueBinder, WithHeadingRow, WithMultipleSheets
{
    public int $addedCount = 0;
    public int $updatedCount = 0;

    /** @var array<int, Lead> */
    public array $duplicateLeads = [];

    /** @var array<int, list<string>> */
    public array $rowErrors = [];

    public const HEADINGS = [
        'name',
        'phone',
        'email',
        'message',
        'status',
        'type',
        'follow_up_date',
        'notes',
        'project_name',
        'source_website',
        'visit_status',
        'inventory',
        'deactivate_reason',
        'assigned_to',
    ];

    public function __construct(
        private readonly LeadEnumOptions $enums,
        private readonly string $sourceWebsite,
        private readonly bool $excelDates = false,
        private readonly array $assignees = [],
        public bool $updateOnly = false,
    ) {}

    public function sheets(): array
    {
        return [0 => $this];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        $cell->setValueExplicit($value, DataType::TYPE_STRING);

        return true;
    }

    public function collection(Collection $rows): void
    {
        $enumRules = [];
        $enumValues = [];
        foreach (array_keys(config('lead-enums')) as $field) {
            $options = $this->enums->options($field);
            $values = array_column($options, 'value');
            $enumRules[$field] = ['nullable', 'string', Rule::in($values)];
            $enumValues[$field] = array_combine($values, $values) + array_column($options, 'value', 'label');
        }
        $assigneeIds = array_flip($this->assignees);
        $headings = array_flip(self::HEADINGS);

        // A website query download must never create leads, whether or not the box was ticked.
        // whitehat.realty heads its page column "Source page", 360propguide "submittedVia".
        $this->updateOnly = $this->updateOnly
            || array_intersect_key($rows->first()?->toArray() ?? [], ['source_page' => 0, 'submittedvia' => 0]) !== [];

        foreach ($rows as $index => $row) {
            $values = $row->toArray();
            // The user-facing template/export label is Project Name; keep the database field internally.
            // Accept source headings from previous templates and lead exports.
            foreach (['source', 'lead_source'] as $legacyHeading) {
                if (trim((string) ($values['source_website'] ?? '')) === '') {
                    $values['source_website'] = $values[$legacyHeading] ?? null;
                }
            }

            // Query downloads from the website use their own headings.
            foreach (['phone' => 'mobile', 'project_name' => 'source_page'] as $field => $heading) {
                if (trim((string) ($values[$field] ?? '')) === '') {
                    $values[$field] = $values[$heading] ?? null;
                }
            }
            // Only project links name a project: /projects/crc-joyous gives crc-joyous.
            $path = (string) parse_url(trim((string) ($values['submittedvia'] ?? '')), PHP_URL_PATH);
            if (trim((string) ($values['project_name'] ?? '')) === '' && preg_match('#^/projects/([^/]+)/?$#i', $path, $link)) {
                $values['project_name'] = rawurldecode($link[1]);
            }

            $data = array_filter(
                array_intersect_key($values, $headings),
                fn ($value) => trim((string) $value) !== '',
            );
            $rowNumber = $index + 2;

            if ($data === []) {
                continue;
            }

            if ($this->updateOnly) {
                $this->fillProjectName($data);

                continue;
            }

            $phone = trim((string) ($data['phone'] ?? ''));
            if ($phone !== '') {
                $duplicateQuery = Lead::matchingImportedPhone($phone);
                $name = trim((string) ($data['name'] ?? ''));
                if ($name !== '') {
                    $duplicateQuery->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)]);
                }
                $duplicate = $duplicateQuery->orderBy('id')->first();
                if ($duplicate) {
                    $projectName = trim((string) ($data['project_name'] ?? ''));
                    if (trim((string) $duplicate->project_name) === '' && $projectName !== '') {
                        $duplicate->project_name = $projectName;
                        $duplicate->save();
                        $this->updatedCount++;
                    } else {
                        $this->duplicateLeads[$rowNumber] = $duplicate;
                    }

                    continue;
                }
            }

            foreach ($enumValues as $field => $acceptedValues) {
                $value = trim((string) ($data[$field] ?? ''));
                if ($value === '') {
                    unset($data[$field]);
                } else {
                    $data[$field] = $acceptedValues[$value] ?? $value;
                }
            }

            $followUpDate = trim((string) ($data['follow_up_date'] ?? ''));
            if ($followUpDate === '') {
                $data['follow_up_date'] = null;
            } elseif ($this->excelDates && is_numeric($followUpDate) && $followUpDate >= 1 && $followUpDate <= 2958465) {
                $data['follow_up_date'] = Date::excelToDateTimeObject((float) $followUpDate)->format('Y-m-d H:i:s');
            }

            $assignee = trim((string) ($data['assigned_to'] ?? ''));
            $data['assigned_to'] = $assignee === '' ? null : ($assigneeIds[$assignee] ?? $assignee);

            $validator = Validator::make($data, [
                'name' => 'nullable|string|max:255',
                'phone' => 'nullable|string|max:20',
                'email' => 'nullable|email|max:255',
                'message' => 'nullable|string',
                ...$enumRules,
                'source_website' => 'nullable|string|max:255',
                'follow_up_date' => 'nullable|date',
                'notes' => 'nullable|string',
                'project_name' => 'nullable|string|max:255',
                'assigned_to' => ['nullable', 'integer', Rule::in(array_keys($this->assignees))],
            ]);

            if ($validator->fails()) {
                $this->rowErrors[$rowNumber] = $validator->errors()->all();

                continue;
            }

            $leadData = $validator->validated();
            $leadData['name'] ??= 'Unnamed lead';
            $leadData['phone'] = $phone !== '' ? $phone : null;
            $leadData['source_website'] ??= $this->sourceWebsite;
            $leadData['status'] = $leadData['status'] ?? 'active';
            $leadData['type'] = $leadData['type'] ?? 'hot';

            $lead = new Lead($leadData);
            $lead->notes = $leadData['notes'] ?? null;
            $lead->deactivate_reason = $leadData['deactivate_reason'] ?? null;
            $lead->save();
            $this->addedCount++;
        }
    }

    /** Matches on name and email together; only blank project names are written. */
    private function fillProjectName(array $data): void
    {
        $name = mb_strtolower(trim((string) ($data['name'] ?? '')));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')));
        $projectName = mb_substr(trim((string) ($data['project_name'] ?? '')), 0, 255);
        if ($name === '' || $email === '' || in_array($projectName, ['', '-'], true)) {
            return;
        }

        $leads = Lead::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$name])
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->where(fn ($blank) => $blank->whereNull('project_name')->orWhere('project_name', ''))
            ->get();

        foreach ($leads as $lead) {
            $lead->project_name = $projectName;
            $lead->save();
            $this->updatedCount++;
        }
    }
}
