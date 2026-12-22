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
        $query = Project::query();
        if (!$user->hasRole('super-admin', 'web')) {
            $query->where('enable', true)
                ->select('id', 'name', 'enable', 'brochure_path', 'price_list_path');
            if ($user->isSalesperson() || $user->memberTeams()->exists() || $user->ledTeams()->exists()) {
                $query->whereKey($user->assignedProjectIds());
            }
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

    public function getProjects()
    {
        return response()->json([
            'status' => true,
            'data' => $this->visibleProjects()->latest()->get()
                ->map(fn (Project $project) => $this->projectData($project)),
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

        $request->validate(ProjectDocuments::RULES);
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
