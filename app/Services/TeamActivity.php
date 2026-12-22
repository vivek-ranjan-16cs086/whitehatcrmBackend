<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadResponse;
use App\Models\LeadTimelineEvent;
use App\Models\Team;
use Illuminate\Http\Request;

class TeamActivity
{
    private function authorizeTeam(Request $request, Team $team): void
    {
        abort_unless($request->user()->hasRole('super-admin', 'web')
            || $request->user()->ledTeams()->whereKey($team->id)->exists(), 404);
        abort_if($team->projectList()->isEmpty(), 404);
    }

    public function recording(Request $request, Team $team, LeadResponse $response)
    {
        $this->authorizeTeam($request, $team);
        abort_unless($response->user_id && $team->members()->whereDoesntHave('roles', fn ($q) => $q->where('name', 'super-admin'))->whereKey($response->user_id)->exists()
            && $response->lead()->whereIn('project_id', $team->memberProjectIds($response->user_id))->exists(), 404);

        return $response->streamRecording();
    }

    public function activity(Request $request, Team $team)
    {
        $this->authorizeTeam($request, $team);

        $filters = $request->validate([
            'member' => 'nullable|integer',
            'project_id' => 'nullable|integer',
            'tab' => 'nullable|in:timeline,calls,responses,assignments,leads,follow-ups',
            'page' => 'sometimes|integer|min:1|max:1000000',
            'lead_id' => 'nullable|integer|min:1',
        ]);
        $tab = $filters['tab'] ?? 'timeline';
        $members = $team->members()->whereDoesntHave('roles', fn ($q) => $q->where('name', 'super-admin'))->orderBy('name')->get(['users.id', 'name']);
        $ids = $members->modelKeys();
        if (isset($filters['member'])) {
            abort_unless(in_array((int) $filters['member'], $ids, true), 404);
            $ids = [(int) $filters['member']];
        }

        $leads = Lead::whereIn('project_id', $team->projectList()->modelKeys());
        if (isset($filters['project_id'])) {
            $leads->where('project_id', $filters['project_id']);
        }
        if ($team->projects->isNotEmpty()) {
            $actor = match ($tab) {
                'leads' => 'leads.assigned_to',
                'responses' => (new LeadResponse)->qualifyColumn('user_id'),
                'assignments' => (new LeadTimelineEvent)->qualifyColumn('assigned_to_user_id'),
                default => (new LeadTimelineEvent)->qualifyColumn('user_id'),
            };
            $leads->whereExists(fn ($q) => $q->selectRaw('1')->from('team_member_projects as mp')
                ->where('mp.team_id', $team->id)->whereColumn('mp.project_id', 'leads.project_id')
                ->whereColumn('mp.user_id', $actor));
        }
        if (isset($filters['lead_id'])) {
            $leads->whereKey($filters['lead_id']);
        }
        if ($tab === 'leads') {
            $query = $leads->whereIn('assigned_to', $ids);
        } else {
            $query = match ($tab) {
                'responses' => LeadResponse::whereIn('user_id', $ids),
                'assignments' => LeadTimelineEvent::whereIn('assigned_to_user_id', $ids)->where('event_type', 'TRANSFER'),
                'follow-ups' => LeadTimelineEvent::whereIn('user_id', $ids)
                    ->where(fn ($q) => $q->where('event_type', 'FOLLOW_UP')
                        ->orWhere(fn ($status) => $status->where('event_type', 'STATUS')->whereNotNull('follow_up_date'))),
                'calls' => LeadTimelineEvent::whereIn('user_id', $ids)->where('event_type', 'CALL'),
                default => LeadTimelineEvent::whereIn('user_id', $ids),
            };
            $query->whereIn('lead_id', $leads->select('id'))->with('lead:id,name,project_id');
        }
        $rows = $query->latest()->orderByDesc('id')->paginate(25)->withQueryString();
        $names = $members->pluck('name', 'id');

        return compact('team', 'members', 'names', 'rows', 'tab');
    }
}
