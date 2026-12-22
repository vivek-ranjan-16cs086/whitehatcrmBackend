<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Team extends Model
{
    protected $fillable = ['name', 'project_id', 'team_lead_id'];

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

    public function projects()
    {
        return $this->belongsToMany(Project::class);
    }

    public function memberProjects()
    {
        return $this->belongsToMany(Project::class, 'team_member_projects')->withPivot('user_id');
    }

    public function projectList()
    {
        return $this->projects->isEmpty() && $this->project
            ? $this->project->newCollection([$this->project]) : $this->projects;
    }

    public function memberProjectIds(int $userId): array
    {
        if ($this->projects->isEmpty() && $this->project_id) {
            return [$this->project_id];
        }
        return $this->memberProjects->where('pivot.user_id', $userId)->pluck('id')->all();
    }

    public function members()
    {
        return $this->belongsToMany(User::class);
    }

    public function teamLead()
    {
        return $this->belongsTo(User::class, 'team_lead_id');
    }
}
