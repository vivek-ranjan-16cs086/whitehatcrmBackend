<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Str;

/** Leads store only a project name; this links those names to project records. */
class LeadProjects
{
    /** The record whose name matches, ignoring case, spaces and hyphens. */
    public function idFor(?string $name, ?User $user): ?int
    {
        if (! $name || ! $user) {
            return null;
        }

        // Looked up once per request, however many leads are serialised.
        $attributes = request()->attributes;
        $key = 'lead-project-ids.'.$user->id;
        if (! $attributes->has($key)) {
            $attributes->set($key, Project::visibleToApiUser($user)->orderByDesc('id')->get(['id', 'name'])
                ->mapWithKeys(fn (Project $project) => [Str::slug($project->name) => $project->id])
                ->all());
        }

        return $attributes->get($key)[Str::slug($name)] ?? null;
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
            ->map(function ($rows, $pageKey) use ($user) {
                $name = $rows->first()->page_name;

                return [
                    'name' => $name,
                    'page_key' => (string) $pageKey,
                    'project_id' => $this->idFor($name, $user),
                    'leads_count' => (int) $rows->sum('total'),
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }
}
