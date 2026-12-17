<?php

namespace App\Services;

use App\Models\Project;
use Illuminate\Support\Facades\Storage;

class ProjectDocuments
{
    public const RULES = [
        'brochure' => 'nullable|file|max:102400|mimes:pdf',
        'price_list' => 'nullable|file|max:102400|mimes:pdf,xls,xlsx',
    ];

    public function download(Project $project, string $document)
    {
        $path = $project->{$document.'_path'};
        $disk = Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);

        return $disk->download($path, "project-{$project->id}-{$document}.".pathinfo($path, PATHINFO_EXTENSION));
    }

    public function save(Project $project, array $data): void
    {
        $uploaded = $replaced = [];
        try {
            foreach (self::RULES as $field => $rules) {
                $file = $data[$field] ?? null;
                unset($data[$field]);
                if (!$file) {
                    continue;
                }

                $path = $file->store('project-documents', 'local');
                if (!$path) {
                    throw new \RuntimeException('Could not store project document.');
                }
                $uploaded[] = $path;
                $column = $field.'_path';
                $replaced[] = $project->$column;
                $project->$column = $path;
            }
            $project->fill($data)->saveOrFail();
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($uploaded);
            throw $error;
        }

        Storage::disk('local')->delete(array_filter($replaced));
    }
}
