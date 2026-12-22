<?php

namespace App\Http\Controllers\Api;

use App\Models\Team;
use App\Services\TeamActivity;
use App\Services\TeamWriter;
use Illuminate\Http\Request;

class TeamController extends BaseController
{
    public function store(Request $request, TeamWriter $writer)
    {
        abort_unless($request->user()->hasRole('super-admin', 'web'), 403);
        $team = new Team();
        $writer->save($request, $team);

        return $this->sendResponse('Team created.', $team->load('projects:id,name'), 201);
    }

    public function update(Request $request, Team $team, TeamWriter $writer)
    {
        abort_unless($request->user()->hasRole('super-admin', 'web'), 403);
        $writer->save($request, $team);

        return $this->sendResponse('Team updated.', $team->load('projects:id,name'));
    }

    public function destroy(Request $request, Team $team)
    {
        abort_unless($request->user()->hasRole('super-admin', 'web'), 403);
        $team->delete();

        return $this->sendResponse('Team deleted.');
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $admin = $user->hasRole('super-admin', 'web');
        $teams = $user->visibleApiTeams()
            ->with(['project:id,name,enable',
                'projects:id,name,enable', 'memberProjects:id,name',
                'teamLead:id,name', 'members' => fn ($members) => $members
                ->whereDoesntHave('roles', fn ($q) => $q->where('name', 'super-admin'))
                ->select('users.id', 'users.name')->orderBy('name')])
            ->orderBy('name')->get();
        if (!$admin && $teams->isEmpty()) {
            return $this->sendError('Team access required.', null, 403);
        }

        return $this->sendResponse('Teams retrieved.', [
            'read_only' => !$admin,
            'teams' => $teams->map(function ($team) use ($user, $admin) {
                $manager = $admin || $team->team_lead_id == $user->id;
                $assigned = $manager ? [] : $team->memberProjectIds($user->id);
                $projects = $team->projectList()
                    ->filter(fn ($p) => $manager || ($p->enable && in_array($p->id, $assigned)))
                    ->map->only(['id', 'name'])->values();
                return [
                'id' => $team->id,
                'name' => $team->name,
                'project' => $projects->firstWhere('id', $team->project_id) ?? $projects->first(),
                'projects' => $projects,
                'team_lead' => $team->teamLead?->only('id', 'name'),
                'members' => $team->members->map(fn ($member) => $member->only('id', 'name') +
                    ($admin || $team->team_lead_id == $user->id || $member->id == $user->id
                        ? ['project_ids' => $team->memberProjectIds($member->id)] : [])),
                ];
            }),
        ]);
    }

    public function activity(Request $request, Team $team, TeamActivity $activity)
    {
        ['tab' => $tab, 'rows' => $rows, 'names' => $names] = $activity->activity($request, $team);
        $items = $rows->getCollection()->map(function ($row) use ($tab, $team, $names) {
            $member = match ($tab) {
                'leads' => $row->assigned_to,
                'assignments' => $row->assigned_to_user_id,
                default => $row->user_id,
            };
            $lead = $tab === 'leads' ? $row : $row->lead;
            return [
                'id' => $row->id,
                'member_id' => (int) $member,
                'member_name' => $names[$member] ?? null,
                'lead_id' => $lead?->id,
                'lead_name' => $lead?->name,
                'project_id' => $lead?->project_id,
                'created_at' => $row->created_at,
            ] + match ($tab) {
                'leads' => $row->only('status', 'type', 'visit_status', 'visit_date', 'follow_up_date'),
                'responses' => [
                    'note' => $row->note,
                    'recording_url' => $row->call_recording ? route('api.teams.recording', [$team, $row]) : null,
                ],
                default => ['message' => $row->displayMessage()]
                    + $row->only('event_type', 'call_outcome', 'phone', 'follow_up_date', 'lead_response_id'),
            };
        });

        return $this->sendResponse('Team activity retrieved.', [
            'team_id' => $team->id, 'tab' => $tab, 'items' => $items,
            'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(),
            'per_page' => $rows->perPage(), 'total' => $rows->total(),
        ]);
    }
}
