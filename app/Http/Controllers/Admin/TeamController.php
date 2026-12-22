<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\TeamActivity;
use App\Services\TeamWriter;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;

class TeamController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasRole('super-admin', 'web')) {
            $teams = $request->user()->ledTeams()->with(['project', 'projects'])->withCount('members')->orderBy('name')->get();
            abort_if($teams->isEmpty(), 403);

            return view('admin.teams.mine', compact('teams'));
        }
        $search = trim((string) $request->query('search', ''));
        $teams = Team::with(['project:id,name', 'projects:id,name', 'memberProjects:id,name', 'teamLead:id,name', 'members:id,name'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhereHas('project', fn ($q) => $q->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('projects', fn ($q) => $q->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('teamLead', fn ($q) => $q->where('name', 'like', "%{$search}%"));
                });
            })->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('admin.teams.index', [
            'teams' => $teams, 'search' => $search,
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'users' => User::with(['roles', 'memberTeams:id,name'])->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function activity(Request $request, Team $team, TeamActivity $activity)
    {
        return view('admin.teams.activity', $activity->activity($request, $team));
    }

    public function store(Request $request)
    {
        app(TeamWriter::class)->save($request, new Team());
        return redirect()->route('admin.teams.index')->with('success', 'Team created successfully.');
    }

    public function update(Request $request, Team $team)
    {
        app(TeamWriter::class)->save($request, $team);
        return redirect()->route('admin.teams.index')->with('success', 'Team updated successfully.');
    }

    public function destroy(Team $team)
    {
        $team->delete();
        return redirect()->route('admin.teams.index')->with('success', 'Team deleted successfully.');
    }
}
