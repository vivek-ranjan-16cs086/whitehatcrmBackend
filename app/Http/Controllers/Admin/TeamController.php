<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\TeamActivity;
use Illuminate\Support\Facades\DB;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;

class TeamController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasRole('super-admin', 'web')) {
            $teams = $request->user()->ledTeams()->with('project')->withCount('members')->orderBy('name')->get();
            abort_if($teams->isEmpty(), 403);

            return view('admin.teams.mine', compact('teams'));
        }
        $search = trim((string) $request->query('search', ''));
        $teams = Team::with(['project:id,name', 'teamLead:id,name', 'members:id,name'])
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhereHas('project', fn ($q) => $q->where('name', 'like', "%{$search}%"))
                        ->orWhereHas('teamLead', fn ($q) => $q->where('name', 'like', "%{$search}%"));
                });
            })->orderBy('name')->orderBy('id')->paginate(20)->withQueryString();

        return view('admin.teams.index', [
            'teams' => $teams, 'search' => $search,
            'projects' => Project::orderBy('name')->get(['id', 'name']),
            'users' => User::with('roles')->orderBy('name')->get(['id', 'name', 'email']),
        ]);
    }

    public function activity(Request $request, Team $team, TeamActivity $activity)
    {
        return view('admin.teams.activity', $activity->activity($request, $team));
    }

    private function saveTeam(Request $request, Team $team): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'project_id' => 'required|integer|exists:projects,id',
            'team_lead_id' => 'required|integer|exists:users,id',
            'members' => 'array',
            'members.*' => 'integer|distinct|different:team_lead_id|exists:users,id',
        ]);
        $ids = $data['members'] ?? [];
        unset($data['members']);
        if (User::whereKey($ids)->role('super-admin')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Select salespeople only.']);
        }
        DB::transaction(function () use ($team, $data, $ids, $request) {
            $team->fill($data)->save();
            if ($request->has('members') || $request->boolean('sync_members')) {
                $team->members()->sync($ids);
            }
        });
    }

    public function store(Request $request)
    {
        $this->saveTeam($request, new Team());
        return redirect()->route('admin.teams.index')->with('success', 'Team created successfully.');
    }

    public function update(Request $request, Team $team)
    {
        $this->saveTeam($request, $team);
        return redirect()->route('admin.teams.index')->with('success', 'Team updated successfully.');
    }

    public function destroy(Team $team)
    {
        $team->delete();
        return redirect()->route('admin.teams.index')->with('success', 'Team deleted successfully.');
    }
}
