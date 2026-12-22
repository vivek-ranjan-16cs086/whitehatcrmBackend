<?php

namespace App\Services;

use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamWriter
{
    public function save(Request $request, Team $team): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'project_id' => 'required_without:project_ids|integer|exists:projects,id',
            'project_ids' => 'sometimes|array|min:1',
            'project_ids.*' => 'integer|distinct|exists:projects,id',
            'member_projects' => 'sometimes|array',
            'member_projects.*' => 'array|min:1',
            'member_projects.*.*' => 'integer|min:1',
            'team_lead_id' => 'required|integer|exists:users,id',
            'members' => 'array',
            'members.*' => 'integer|distinct|different:team_lead_id|exists:users,id',
        ]);
        $ids = $data['members'] ?? ($request->boolean('sync_members') ? [] : $team->members()->pluck('users.id')->all());
        $projects = array_map('intval', $data['project_ids'] ?? [$data['project_id']]);
        if (!isset($data['project_ids']) && $team->exists && $team->projects()->count() > 1) {
            if ($team->project_id != $data['project_id']) {
                throw \Illuminate\Validation\ValidationException::withMessages(['project_ids' => 'Select all projects for this team.']);
            }
            $projects = $team->projects()->pluck('projects.id')->all();
        }
        if (in_array($data['team_lead_id'], $ids) || array_diff(array_keys($data['member_projects'] ?? []), $ids)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Check the team lead and selected salespeople.']);
        }
        $assignments = [];
        if (DB::table('team_user')->whereIn('user_id', $ids)->where('team_id', '!=', $team->id ?? 0)->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Move existing team members through User Management first.']);
        }
        foreach ($ids as $id) {
            $selected = $data['member_projects'][$id] ?? (count($projects) === 1 ? $projects : $team->memberProjectIds($id));
            if (!$selected || array_diff($selected, $projects)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['member_projects' => 'Select projects from this team for each salesperson.']);
            }
            $assignments[$id] = array_unique(array_map('intval', $selected));
        }
        if (User::whereKey($ids)->role('super-admin', 'web')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Select salespeople only.']);
        }
        DB::transaction(function () use ($team, $data, $ids, $projects, $assignments) {
            $team->fill(['name' => $data['name'], 'team_lead_id' => $data['team_lead_id'], 'project_id' => $projects[0]])->save();
            $team->projects()->sync($projects);
            $team->members()->sync($ids);
            DB::table('team_member_projects')->where('team_id', $team->id)->delete();
            $rows = [];
            foreach ($assignments as $userId => $selected) {
                foreach ($selected as $projectId) {
                    $rows[] = ['team_id' => $team->id, 'user_id' => $userId, 'project_id' => $projectId];
                }
            }
            DB::table('team_member_projects')->insert($rows);
            $team->unsetRelations();
        });
    }
}
