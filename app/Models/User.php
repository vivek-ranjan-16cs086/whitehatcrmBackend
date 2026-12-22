<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'project_id',
		'username',
        'email',
        'password',
		'phone',
        'alternate_phone',
        'date_of_birth',
        'address',
        'profile_pic',
		'enable',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'device_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    public function calls()
    {
        return $this->hasMany(LeadTimelineEvent::class)->where('event_type', 'CALL');
    }

    public const ONLINE_WINDOW_MINUTES = 2;

    public function isOnline(): bool
    {
        return $this->enable && $this->last_seen_at && $this->last_seen_at->gt(now()->subMinutes(self::ONLINE_WINDOW_MINUTES));
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'password' => 'hashed',
			'enable' => 'boolean',
        ];
    }

    /**
     * Get the identifier that will be stored in the subject claim of the JWT.
     *
     * @return mixed
     */
    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        return [];
    }
	
    public function devices()
    {
        return $this->hasMany(UserDevice::class);
    }

    public function project()
    {
        return $this->belongsTo(Project::class);
    }

	public function getRoleIdAttribute()
	{
		return $this->roles->first()?->id;
	}

	public function getRoleNameAttribute()
	{
		return $this->roles->first()?->name;
	}

	public function hasCrmPermission(string $permission): bool
	{
		if ($this->hasRole('super-admin', 'web')) {
			return true;
		}

		return $this->getAllPermissions()->contains(
			fn ($grantedPermission) => $grantedPermission->name === $permission
				&& $grantedPermission->guard_name === 'web'
		);
	}

    public function isSalesperson(): bool
    {
        return $this->getRoleNames()->contains(fn (string $role) =>
            in_array(strtolower(preg_replace('/[\s_-]+/', '', $role)), ['sales', 'salesperson'], true)
        );
    }

    public function visibleApiTeams(): \Illuminate\Database\Eloquent\Builder
    {
        $teams = Team::query();
        if ($this->hasRole('super-admin', 'web')) {
            return $teams;
        }

        return $teams->where(function ($query) {
            $query->where('team_lead_id', $this->id);
            if ($this->isSalesperson()) {
                $query->orWhereHas('members', fn ($members) => $members->whereKey($this->id));
            }
        });
    }

    public function memberTeams()
    {
        return $this->belongsToMany(Team::class);
    }

    public function hasTeamProjectScope(): bool
    {
        return !$this->hasRole('super-admin', 'web') && ($this->memberTeams()->exists() || $this->ledTeams()->exists());
    }

    public function leadProjectRule()
    {
        return \Illuminate\Validation\Rule::exists('projects', 'id')->when(
            $this->hasTeamProjectScope(),
            fn ($rule) => $rule->whereIn('id', $this->assignedProjectIds())
        );
    }

    public function assignedProjectIds(): array
    {
        $member = $this->memberTeams()->first();
        $led = $this->ledTeams()->with(['projects', 'project'])->get();
        $ids = $member ? $member->memberProjectIds($this->id) : ($led->isEmpty() ? array_filter([$this->project_id]) : []);
        foreach ($led as $team) {
            $ids = array_merge($ids, $team->projectList()->modelKeys());
        }
        return array_values(array_unique($ids));
    }

    public function scopeWithTeams($query)
    {
        foreach (['memberTeams', 'ledTeams'] as $relation) {
            $query->with(["$relation:id,name,team_lead_id,project_id", "$relation.projects:id,name", "$relation.project:id,name"]);
        }
        return $query->with('memberTeams.memberProjects:id,name');
    }

    public function teamSummaries(): array
    {
        return $this->memberTeams->merge($this->ledTeams)->sortBy('name')->values()
            ->map(fn (Team $team) => [
                'id' => $team->id,
                'name' => $team->name,
                'is_lead' => (int) $team->team_lead_id === (int) $this->id,
                'projects' => $team->projectList()
                    ->when($team->team_lead_id != $this->id, fn ($projects) => $projects->whereIn('id', $team->memberProjectIds($this->id)))
                    ->map->only(['id', 'name'])->values()->all(),
            ])->all();
    }

    public function ledTeams()
    {
        return $this->hasMany(Team::class, 'team_lead_id');
    }

	public function canViewAllLeads(): bool
	{
		// Global visibility also authorizes updates in legacy lead endpoints.
		return $this->hasRole('super-admin', 'web')
			|| ($this->hasCrmPermission('view_team.lead') && !$this->ledTeams()->exists());
	}
	
}
