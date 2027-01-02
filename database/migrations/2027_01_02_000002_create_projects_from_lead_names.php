<?php

use App\Models\Lead;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Same matching as LeadProjects: case, spaces and hyphens do not make a new project.
        $slug = fn (string $name) => Str::slug($name) ?: $name;
        $known = DB::table('projects')->pluck('name')->mapWithKeys(fn (string $name) => [$slug($name) => true])->all();

        $names = Lead::query()
            ->whereNotNull('project_name')
            ->where('project_name', '!=', '')
            ->selectRaw('project_name, source_website, COUNT(*) as total')
            ->groupBy('project_name', 'source_website')
            ->orderByDesc('total')
            ->get()
            ->map(fn (Lead $lead) => $lead->page_name);

        $rows = [];
        foreach ($names as $name) {
            $name = Str::limit(trim((string) $name), 255, '');
            if ($name === '' || isset($known[$slug($name)])) {
                continue;
            }
            $known[$slug($name)] = true;
            // Leads carry no contact details; they are filled in when the project is edited.
            $rows[] = ['name' => $name, 'email' => '', 'phone' => '', 'enable' => true,
                'created_at' => now(), 'updated_at' => now()];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('projects')->insert($chunk);
        }
    }

    public function down(): void
    {
        // The records may since have been edited or used by targets and teams, so they stay.
    }
};
