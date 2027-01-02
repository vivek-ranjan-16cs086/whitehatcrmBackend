<?php

namespace App\Imports;

use App\Models\Lead;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
class LeadsImport implements ToCollection, WithHeadingRow, SkipsEmptyRows
{
    public function collection(Collection $rows)
	{
		foreach ($rows as $index => $row) {

			$name = trim((string)($row['name'] ?? ''));
			$phone = trim((string)($row['phone'] ?? ''));

			if ($name === '' && $phone === '') {
				continue;
			}

			// Duplicate sirf phone hone par check karo
			if ($phone !== '') {
				$exists = Lead::matchingImportedPhone($phone)->exists();

				if ($exists) {
					throw new \App\Exceptions\DuplicateLeadException("Duplicate lead found at row " . ($index + 2));
				}
			}

			Lead::create([
				'name'        => $name ?: null,
				'phone'       => $phone ?: null,
				'email'       => trim((string)($row['email'] ?? '')),
				'status'      => strtolower(trim((string)($row['status'] ?? 'active'))),
				'type'        => strtolower(trim((string)($row['type'] ?? 'hot'))),
				'source_website' => $row['source_website'] ?? $row['source'] ?? $row['lead_source'] ?? null,
				'project_name' => trim((string)($row['project_name'] ?? '')) ?: null,
				'message'     => $row['message'] ?? null,
				'inventory'   => $row['inventory'] ?? null,
				'budget_min'  => $row['budget_min'] ?? null,
				'budget_max'  => $row['budget_max'] ?? null,
				'remarks'     => $row['remarks'] ?? null, 
			]);
		}
	}
}
