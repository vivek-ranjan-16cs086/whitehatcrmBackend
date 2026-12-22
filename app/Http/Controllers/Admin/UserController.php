<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Team;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Role;
use App\Services\UserService;

class UserController extends Controller
{
	protected $userService;

    public function __construct(UserService $userService)
    {
        $this->userService = $userService;
		$this->middleware('auth');
    }
	

    private function activityTime(?CarbonInterface $time): string
    {
        if (!$time) {
            return 'Never';
        }
        if (!$time->isToday()) {
            return $time->isYesterday() ? 'Yesterday · '.$time->format('H:i') : $time->format('d M Y H:i');
        }
        $minutes = max(0, (int) $time->diffInMinutes(now()));
        $elapsed = match (true) {
            $minutes < 1 => 'just now',
            $minutes < 60 => $minutes.' min ago',
            default => intdiv($minutes, 60).' hr ago',
        };
        return 'Today · '.$elapsed;
    }

    public function index(Request $request)
	{
		if ($request->ajax()) {

			$draw = $request->draw;
			$start = $request->start;
			$length = $request->length;

			$columnIndex = $request->order[0]['column'] ?? 0;
			$columnSortOrder = $request->order[0]['dir'] ?? 'desc';
			$columnSortOrder = in_array($columnSortOrder, ['asc', 'desc'], true)
				? $columnSortOrder
				: 'desc';

            $request->validate([
                'presence' => 'nullable|in:online,offline,never',
                'account' => 'nullable|in:enabled,disabled',
                'role_id' => 'nullable|integer',
                'project_id' => 'nullable|integer|min:0',
            ]);
			$query = $this->userService->getUsers($request);
            $cutoff = now()->subMinutes(User::ONLINE_WINDOW_MINUTES);
            if ($request->presence === 'online') {
                $query->where('enable', true)->where('last_seen_at', '>', $cutoff);
            } elseif ($request->presence === 'offline') {
                $query->where(fn ($q) => $q->where('enable', false)
                    ->orWhereNull('last_seen_at')->orWhere('last_seen_at', '<=', $cutoff));
            } elseif ($request->presence === 'never') {
                $query->whereNull('last_seen_at');
            }
            if ($request->filled('account')) {
                $query->where('enable', $request->account === 'enabled');
            }
            if ($request->filled('project_id')) {
                $projectId = $request->integer('project_id');
                $query->where(function ($q) use ($projectId) {
                    $q->where(fn ($legacy) => $legacy->doesntHave('memberTeams')->doesntHave('ledTeams')
                        ->where('project_id', $projectId ?: null));
                    if ($projectId) {
                        $q->orWhereIn('users.id', DB::table('team_member_projects')->select('user_id')->where('project_id', $projectId))
                            ->orWhereHas('ledTeams.projects', fn ($projects) => $projects->whereKey($projectId));
                    }
                });
            }
			
			$totalRecords = \App\Models\User::count();
			$totalFiltered = $query->count();

			// COLUMN MAP
			$columns = $request->routeIs('admin.employees.*')
                ? ['id', 'name', 'username', null, 'email', 'phone', null, null]
                : ['id', 'name', 'email', 'role', 'created_at'];

			if (isset($columns[$columnIndex]) && in_array($columns[$columnIndex], ['id', 'name', 'username', 'phone', 'email', 'created_at'], true)) {
				$query->reorder()->orderBy($columns[$columnIndex], $columnSortOrder);
			} else {
				$query->reorder()->latest();
			}

			// PAGINATION
			$records = $query->withCount('calls')->withMax('calls', 'created_at')->skip($start)->take($length ?: 10)->get();

			$data = [];
			$sno = $start + 1;

			foreach ($records as $user) {

				$roleName = $user->roles->first()?->name ?? 'None';
				$id = base64_encode($user->id);
                $teams = $user->teamSummaries();

				$data[] = [
					'serialNo' => $sno++,
					'id'	   => $id,
					'name'	   => $user->name,
					'username' => $user->username,
					'email'    => $user->email,
                    'phone' => $user->phone,
                    'online' => $user->isOnline(),
                    'seen' => $user->last_seen_at?->format('d M Y H:i'),
                    'seen_label' => $this->activityTime($user->last_seen_at),
                    'last_call' => $user->calls_max_created_at,
                    'call_label' => $this->activityTime($user->calls_max_created_at ? Carbon::parse($user->calls_max_created_at) : null),
                    'attempts' => $user->calls_count,
                    'project' => $teams ? collect($teams)->pluck('projects')->flatten(1)->unique('id')->implode('name', ', ') : $user->project?->name,
                    'teams' => $teams,
                    'team_url' => $user->hasRole('super-admin', 'web') ? null : route('admin.users.team', $user),
                    'image' => $user->profile_pic ? \Illuminate\Support\Facades\Storage::disk('public')->url($user->profile_pic) : null,
					'role'     => $roleName,
					'created_at' => date('d M Y', strtotime($user->created_at)),
					'action'   => view('admin.users.partials.actions', compact('user'))->render(),
				];
			}
			
			$perPage = $length ?: 10;
			$currentPage = ($start / $perPage) + 1;
			$lastPage = ceil($totalFiltered / $perPage);
			return response()->json([
				"draw" => intval($draw),
				"recordsTotal" => $totalRecords,
				"recordsFiltered" => $totalFiltered,
				"data" => $data,
				"current_page" => $currentPage,
				"last_page" => $lastPage,
			]);
		}

		$roles = Role::orderBy('name')->get();

		$employeeManagement = $request->routeIs('admin.employees.*');
        $projects = \App\Models\Project::orderBy('name')->get(['id', 'name']);
        $teamOptions = Team::with(['projects:id,name', 'project:id,name'])->orderBy('name')->get()->map(fn ($team) => [
            'id' => $team->id,
            'label' => $team->name,
            'projects' => $team->projectList()->map->only(['id', 'name'])->values(),
        ]);
        return view('admin.users.index', compact('roles', 'employeeManagement', 'projects', 'teamOptions'));
	}

    public function changeTeam(Request $request, User $user)
    {
        abort_if($user->hasRole('super-admin', 'web'), 403);
        $data = $request->validate([
            'previous_id' => 'present|nullable|integer|min:1',
            'team_id' => 'present|nullable|integer|min:1|exists:teams,id',
            'project_ids' => 'sometimes|array|min:1',
            'project_ids.*' => 'integer|distinct|min:1',
        ]);

        DB::transaction(function () use ($user, $data) {
            $user = User::lockForUpdate()->findOrFail($user->id);
            $previous = $data['previous_id'];
            $next = $data['team_id'];
            $current = $user->memberTeams()->pluck('teams.id');
            abort_if($previous ? !$current->contains($previous) : $current->isNotEmpty(), 409, 'Team membership changed. Please try again.');
            if ($next) {
                $team = Team::lockForUpdate()->findOrFail($next);
                abort_if($team->team_lead_id == $user->id, 422, 'This user already leads that team.');
                $allowed = $team->projectList()->modelKeys();
                $selected = $data['project_ids'] ?? (count($allowed) === 1 ? $allowed : []);
                abort_if(!$selected || array_diff($selected, $allowed), 422, 'Choose projects from the selected team.');
                if ($team->projects->isEmpty()) {
                    $team->projects()->sync($allowed);
                }
            }
            if ($previous) {
                $user->memberTeams()->detach($previous);
            }
            if ($next) {
                $user->memberTeams()->attach($next);
                $team->memberProjects()->attach($selected, ['user_id' => $user->id]);
            }
        });

        return response()->json(['teams' => $user->load(['memberTeams', 'ledTeams'])->teamSummaries()]);
    }

	public function create()
    {
        return redirect()->route('admin.users.index');
    }

    public function store(Request $request)
    {
        if (is_string($request->input('username'))) {
            $request->merge(['username' => strtolower(trim($request->input('username')))]);
        }
        $request->validate([
            'name'                  => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'project_id' => 'nullable|exists:projects,id',
            'username' => ['required', 'string', 'min:3', 'max:255', 'regex:/^[a-z0-9._-]+$/', Rule::unique('users', 'username')],
            'email'                 => 'required|email|unique:users,email',
            'password'              => 'required|min:8|confirmed',
            'role'                  => 'required|exists:roles,name',
        ]);

        $user = User::create([
            'name'     => $request->name,
            ...($request->routeIs('admin.employees.*') ? $request->only('phone', 'project_id') : []),
            'username' => $request->username,
            'email'    => $request->email,
            'password' => Hash::make($request->password),
        ]);

        $user->syncRoles($request->role);
		
        if ($request->ajax()) {
            return response()->json([
                'status' => true,
                'message' => "User {$user->name} created successfully.",
                'user' => $user
            ]);
        }

        return redirect()->route($request->routeIs('admin.employees.*') ? 'admin.employees.index' : 'admin.users.index')
            ->with('success', "User {$user->name} created successfully.");
    }

	
	public function edit(User $user)
    {
        return redirect()->route('admin.users.index');
    }

    public function show(User $user)
    {
        //return redirect()->route('admin.users.edit', $user);
		return redirect()->route('admin.users.index');
    }

    public function update(Request $request, User $user)
    {
        if ($request->has('username') && is_string($request->input('username'))) {
            $request->merge(['username' => strtolower(trim($request->input('username')))]);
        }
        $request->validate([
            'name'     => 'required|string|max:255',
            'phone' => 'nullable|string|max:30',
            'project_id' => 'nullable|exists:projects,id',
            'username' => ['sometimes', 'required', 'string', 'max:255',
                ...($request->input('username') === $user->username ? [] : ['min:3', 'regex:/^[a-z0-9._-]+$/']),
                Rule::unique('users', 'username')->ignore($user)],
            'email'    => ['required', 'email', Rule::unique('users', 'email')->ignore($user)],
            'password' => 'nullable|min:8|confirmed',
            'role'     => 'required|exists:roles,name',
        ]);

        $user->update([
            'name'  => $request->name,
            ...($request->routeIs('admin.employees.*') ? $request->only('phone', 'project_id') : []),
            'email' => $request->email,
            ...($request->has('username') ? ['username' => $request->username] : []),
        ]);

        if ($request->filled('password')) {
            $user->update(['password' => Hash::make($request->password)]);
        }

        $user->syncRoles([$request->role]);
		if ($request->ajax()) {
            return response()->json([
                'status' => true,
                'message' => "User {$user->name} updated successfully.",
                'user' => $user
            ]);
        }

        return redirect()->route($request->routeIs('admin.employees.*') ? 'admin.employees.index' : 'admin.users.index')
            ->with('success', "User {$user->name} updated successfully.");
    }

    public function destroy(User $user)
	{
		// Super admin check
		if ($user->hasRole('super-admin')) {

			if (request()->ajax()) {
				return response()->json([
					'status' => false,
					'message' => 'Cannot delete the Super Admin user.'
				]);
			}

			return redirect()->route('admin.users.index')
				->with('error', 'Cannot delete the Super Admin user.');
		}

		$user->delete();

		//  AJAX response
		if (request()->ajax()) {
			return response()->json([
				'status' => true,
				'message' => 'User deleted successfully.'
			]);
		}

		// Normal response
		return redirect()->route('admin.users.index')
			->with('success', 'User deleted successfully.');
	}
	
	public function checkUsername(Request $request)
    {
        $username = strtolower(trim($request->username));
    
        $query = User::where('username', $username);
    
        if ($request->filled('user_id')) {
            $query->where('id', '!=', $request->user_id);
        }
    
        return response()->json([
            'available' => !$query->exists()
        ]);
    }
}
