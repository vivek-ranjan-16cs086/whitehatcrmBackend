<?php

namespace App\Http\Controllers\Api;

use App\Models\Project;
use App\Services\LeadEnumOptions;
use App\Services\ProjectDocuments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ProjectController extends BaseController
{
    public function __construct(private ProjectDocuments $documents) {}

    private function visibleProjects(): Builder
    {
        $user = auth('api')->user();
        $query = Project::visibleToApiUser($user);
        if (!$user->hasRole('super-admin', 'web')) {
            $query->select('id', 'name', 'enable', 'brochure_path', 'price_list_path');
        }

        return $query;
    }

    private function projectData(Project $project): array
    {
        $data = $project->toArray();
        foreach (array_keys(ProjectDocuments::RULES) as $field) {
            $data[$field.'_url'] = $project->{$field.'_path'}
                ? route('api.projects.document', [$project, $field])
                : null;
        }

        return $data;
    }

    public function download($id, string $document)
    {
        return $this->documents->download($this->visibleProjects()->findOrFail($id), $document);
    }

    public function getProjects(Request $request)
    {
        $filters = $request->validate([
            'search' => 'nullable|string|max:255',
            'sort_by' => 'nullable|in:name,created_at,leads_count',
            'sort_order' => 'nullable|in:asc,desc',
        ]);
        $user = auth('api')->user();
        $search = trim((string) ($filters['search'] ?? ''));
        $sortBy = $filters['sort_by'] ?? null;
        $sortOrder = $filters['sort_order'] ?? ($sortBy === 'name' ? 'asc' : 'desc');

        $query = $this->visibleProjects();
        if ($search !== '') {
            // Others never receive contact details, so they cannot search them either.
            $columns = $user->hasRole('super-admin', 'web') ? ['name', 'email', 'phone', 'address'] : ['name'];
            $query->where(function (Builder $matches) use ($columns, $search) {
                foreach ($columns as $column) {
                    $matches->orWhere($column, 'like', '%'.$search.'%');
                }
            });
        }
        // Project records have no lead count, so they keep the newest-first order for that sort.
        $sortBy === 'name' || $sortBy === 'created_at'
            ? $query->orderBy($sortBy, $sortOrder)->orderBy('id', $sortOrder)
            : $query->latest();

        $leadProjects = collect(app(\App\Services\LeadProjects::class)->forUser($user));
        if ($search !== '') {
            $leadProjects = $leadProjects->filter(fn (array $row) => mb_stripos($row['name'], $search) !== false
                || mb_stripos($row['page_key'], $search) !== false);
        }
        // Lead names have no creation date, so they stay alphabetical for that sort.
        if ($sortBy === 'name' || $sortBy === 'leads_count') {
            $leadProjects = $leadProjects->sortBy($sortBy, SORT_NATURAL | SORT_FLAG_CASE, $sortOrder === 'desc');
        }

        return response()->json([
            'status' => true,
            'data' => $query->get()->map(fn (Project $project) => $this->projectData($project)),
            'lead_projects' => $leadProjects->values(),
        ]);
    }

     // store projects
    public function storeProject(Request $request)
    {
        $request->validate([
            'name' => 'required',
            'email' => 'required|email',
            'phone' => 'required',
			'inventory' => ['required', 'string', app(LeadEnumOptions::class)->rule('inventory')],
			'min_price' => 'required',
			'max_price' => 'required',
            ...ProjectDocuments::RULES,
        ]);

        $project = new Project();
        $this->documents->save($project, $request->all());

        return response()->json([
            'status' => true,
            'message' => 'Project created',
            'data' => $this->projectData($project)
        ]);
    }
    
     // show single project by id
    public function showProject($id)
    {
        $project = $this->visibleProjects()->find($id);

        if (!$project) {
            return response()->json([
                'status' => false,
                'message' => 'Project not found'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $this->projectData($project)
        ]);
    }

     // update project details
    public function updateProject(Request $request, $id)
    {
        $project = Project::find($id);

        if (!$project) {
            return response()->json([
                'status' => false,
                'message' => 'Project not found'
            ], 404);
        }

        $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'email' => 'sometimes|required|email|max:255',
            'phone' => 'sometimes|required|string|max:20',
            ...ProjectDocuments::RULES,
        ]);
        $this->documents->save($project, $request->all());

        return response()->json([
            'status' => true,
            'message' => 'Project updated',
            'data' => $this->projectData($project)
        ]);
    }

    // Delete project
    public function destroyProject($id)
    {
        $project = Project::find($id);

        if (!$project) {
            return response()->json([
                'status' => false,
                'message' => 'Project not found'
            ], 404);
        }

        $project->delete();

        return response()->json([
            'status' => true,
            'message' => 'Project deleted'
        ]);
    }

    //inventory api
	public function getInventoryList()
	{
		$formattedOptions = app(LeadEnumOptions::class)->options('inventory');

		return response()->json([
			'success' => true,
			'data' => [
				'options' => $formattedOptions
			]
		]);
	}
	
	public function changeStatus($id)
	{
		$project = Project::find($id);

		if (!$project) {
			return response()->json([
				'status' => false,
				'message' => 'Project not found'
			], 404);
		}

		$project->enable = $project->enable == 1 ? 0 : 1;
		$project->save();

		return response()->json([
			'status' => true,
			'message' => $project->enable ? 'Project activated successfully' : 'Project deactivated successfully',
			'data' => [
				'id' => $project->id,
				'enable' => $project->enable
			]
		]);
	}
}
