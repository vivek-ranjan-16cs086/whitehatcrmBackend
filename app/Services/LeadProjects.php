<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Str;

/** Leads store only a project name; this links those names to project records. */
class LeadProjects
{
    private const IDS = 'lead-project-ids';

    /**
     * The record whose name matches, ignoring case, spaces and hyphens. Not limited to the user's assigned
     * projects: they already see the name on their lead, and opening the project itself is still restricted.
     */
    public function idFor(?string $name): ?int
    {
        if (! $name) {
            return null;
        }

        // Looked up once per request, however many leads are serialised.
        $attributes = request()->attributes;
        if (! $attributes->has(self::IDS)) {
            $attributes->set(self::IDS, Project::orderByDesc('id')->get(['id', 'name'])
                ->mapWithKeys(fn (Project $project) => [$this->key($project->name) => $project->id])
                ->all());
        }

        return $attributes->get(self::IDS)[$this->key($name)] ?? null;
    }

    private function key(string $name): string
    {
        return Str::slug($name) ?: $name;
    }

    /** Adds a record for a name that has none. Contact details stay blank until the project is edited. */
    public function addMissing(?string $name): void
    {
        $name = Str::limit(trim((string) $name), 255, '');
        if ($name === '') {
            return;
        }

        if (! Project::pluck('name')->contains(fn (string $known) => $this->key($known) === $this->key($name))) {
            Project::create(['name' => $name, 'email' => '', 'phone' => '', 'enable' => true]);
            request()->attributes->remove(self::IDS);
        }
    }

    /** The same choices as the website's Project Name filter. */
    public function options(User $user): array
    {
        $names = app(LeadHeaderFilterService::class)->forUser($user)['project_name'];

        // The website capitalises these with CSS.
        return array_map(fn (array $option) => [
            'label' => $option['value'] === '__empty__' ? $option['label'] : ucwords($option['label'], " -"),
            'value' => $option['value'],
        ], $names);
    }

    /** Project names found on the leads this user can see. */
    public function forUser(User $user): array
    {
        return Lead::query()
            ->when(! $user->canViewAllLeads(), fn ($query) => $query->where('assigned_to', $user->id))
            ->whereNotNull('project_name')
            ->where('project_name', '!=', '')
            ->selectRaw('project_name, source_website, COUNT(*) as total')
            ->groupBy('project_name', 'source_website')
            ->get()
            ->groupBy('project_name')
            ->map(function ($rows, $pageKey) {
                $name = $rows->first()->page_name;

                return [
                    'name' => $name,
                    'page_key' => (string) $pageKey,
                    'project_id' => $this->idFor($name),
                    'leads_count' => (int) $rows->sum('total'),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
