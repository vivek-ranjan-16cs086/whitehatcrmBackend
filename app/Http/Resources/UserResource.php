<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
		
        $this->resource->loadMissing(['project:id,name', 'memberTeams.projects:id,name',
            'memberTeams.project:id,name', 'memberTeams.memberProjects:id,name',
            'ledTeams.projects:id,name', 'ledTeams.project:id,name']);
        $teams = $this->resource->teamSummaries();
        $projects = collect($teams)->pluck('projects')->flatten(1)->unique('id')->sortBy('name')->values();
        if (!$teams && $this->project) {
            $projects->push($this->project->only('id', 'name'));
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
			'phone' => $this->phone,
			'alternate_phone' => $this->alternate_phone,
			'date_of_birth' => $this->date_of_birth,
			'address' => $this->address,
			'profile_pic' => $this->profile_pic,
            'project_name' => $projects->first()['name'] ?? null,
            'teams' => $teams,
            'projects' => $projects->all(),
            'created_at' => $this->created_at,
            'role_id' => $this->role_id,       
            'role_name' => $this->role_name,
            'status' => $this->enable, 
			'last_seen_at' =>$this->last_seen_at,
			'is_online' => $this->isOnline(),
            'call_attempts' => $this->whenCounted('calls'),
            'last_call_at' => $this->whenHas('calls_max_created_at', fn ($date) => $date ? \Carbon\Carbon::parse($date)->toIso8601String() : null),

        ];
    }
}
