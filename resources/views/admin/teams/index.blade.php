@extends('layouts.admin')

@section('title', 'Team Management')
@section('page-title', 'Team Management')

@section('content')
<section class="team-directory" aria-labelledby="teamDirectoryTitle">
    @if($errors->any())
        <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <header class="team-directory-header">
        <div class="team-directory-heading">
            <span class="team-directory-icon"><i class="bi bi-people-fill" aria-hidden="true"></i></span>
            <div>
                <h1 id="teamDirectoryTitle">Teams</h1>
                <p>Manage project assignments and team leads.</p>
            </div>
        </div>
        @if($projects->isEmpty())
        <a class="btn btn-light" href="{{ route('admin.projects.index') }}">Create a project first</a>
        @else
        <button type="button" class="btn btn-light" id="addTeamButton" data-bs-toggle="modal" data-bs-target="#teamModal">
            <i class="bi bi-plus-lg me-1" aria-hidden="true"></i> Add Team
        </button>
        @endif
    </header>

    <div class="team-directory-toolbar">
        <p class="mb-0 fw-semibold">{{ number_format($teams->total()) }} {{ Str::plural('team', $teams->total()) }}{{ $search !== '' ? ' found' : '' }}</p>
        <form method="GET" action="{{ route('admin.teams.index') }}" role="search" class="team-directory-search">
            <div class="input-group">
                <span class="input-group-text"><i class="bi bi-search" aria-hidden="true"></i></span>
                <input name="search" type="search" class="form-control" value="{{ $search }}" placeholder="Team, project, or lead" aria-label="Search teams">
                <button class="btn btn-outline-primary" type="submit">Search</button>
            </div>
            @if($search !== '')
                <a class="btn btn-link" href="{{ route('admin.teams.index') }}">Clear</a>
            @endif
        </form>
    </div>

    @if($teams->isNotEmpty())
        <ul class="team-directory-grid list-unstyled">
            @foreach($teams as $team)
                <li class="team-directory-card">
                    <div class="team-card-heading">
                        <span class="team-card-icon"><i class="bi bi-people" aria-hidden="true"></i></span>
                        <h2>{{ $team->name }}</h2>
                    </div>
                    <dl class="team-card-details">
                        <div>
                            <dt><i class="bi bi-buildings" aria-hidden="true"></i> Project</dt>
                            <dd>{{ $team->projectList()->implode('name', ', ') ?: 'No project assigned' }}</dd>
                        </div>
                        <div>
                            <dt><i class="bi bi-person" aria-hidden="true"></i> Team lead</dt>
                            <dd>{{ $team->teamLead?->name ?? 'No team lead assigned' }}</dd>
                        </div>
                    </dl>
                    <div class="team-card-actions">
                        @if($team->projectList()->isNotEmpty())
                            <a class="btn btn-sm btn-outline-primary" href="{{ route('admin.teams.activity', $team) }}">Activity ({{ $team->members->count() }})</a>
                        @endif
                        <button type="button" class="btn btn-sm btn-outline-secondary js-edit-team" aria-label="Edit {{ $team->name }}"
                            data-team="{{ json_encode($team->only('id', 'name', 'team_lead_id') + ['projects' => $team->projectList()->modelKeys(), 'members' => $team->members->mapWithKeys(fn ($person) => [$person->id => $team->memberProjectIds($person->id)])]) }}" data-url="{{ route('admin.teams.update', $team) }}"
                            data-bs-toggle="modal" data-bs-target="#teamModal">
                            <i class="bi bi-pencil me-1" aria-hidden="true"></i> Edit
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-danger js-delete-team" aria-label="Delete {{ $team->name }}"
                            data-name="{{ $team->name }}" data-url="{{ route('admin.teams.destroy', $team) }}"
                            data-bs-toggle="modal" data-bs-target="#deleteTeamModal">
                            <i class="bi bi-trash3 me-1" aria-hidden="true"></i> Delete
                        </button>
                    </div>
                </li>
            @endforeach
        </ul>
    @else
        <div class="team-directory-empty">
            <span class="team-card-icon"><i class="bi bi-{{ $search !== '' ? 'search' : 'people' }}" aria-hidden="true"></i></span>
            <h2>{{ $search !== '' ? 'No teams found' : 'No teams yet' }}</h2>
            @if($search !== '')
                <p>Try a different team name, project, or team lead.</p>
            @elseif($projects->isEmpty())
                <p>Save a project in Project Management before adding your first team.</p>
            @else
                <button type="button" class="btn btn-primary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#teamModal">Add Team</button>
            @endif
        </div>
    @endif

    @if($teams->hasPages())
        <div class="team-directory-pagination">
            <span>{{ $teams->firstItem() ?? 0 }}–{{ $teams->lastItem() ?? 0 }} of {{ $teams->total() }} teams</span>
            {{ $teams->links('pagination.admin-compact') }}
        </div>
    @endif
</section>

<div class="modal fade team-directory-modal" id="teamModal" tabindex="-1" aria-labelledby="teamModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <form method="POST" action="{{ route('admin.teams.store') }}" class="modal-content" id="teamForm">
            @csrf
            <input type="hidden" name="_method" id="teamMethod" value="POST">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="teamModalTitle">Add Team</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="team-basics">
                    <div>
                        <label for="teamName" class="form-label">Team name</label>
                        <input id="teamName" name="name" class="form-control" placeholder="Enter team name" maxlength="255" required>
                    </div>
                    <div>
                        <label for="teamLead" class="form-label">Team lead</label>
                        <select id="teamLead" name="team_lead_id" class="form-select" required>
                            <option value="">Select team lead</option>
                            @foreach($users as $user)
                                <option value="{{ $user->id }}">{{ $user->name }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <section aria-labelledby="projectHeading">
                    <div class="assignment-heading">
                        <h3 id="projectHeading">Projects <span id="projectCount"></span></h3>
                        <input type="search" class="form-control form-control-sm" id="projectSearch" placeholder="Find a project" aria-label="Find a project">
                    </div>
                    <div id="teamProject">
                        @foreach($projects as $project)
                            <label><input type="checkbox" name="project_ids[]" value="{{ $project->id }}"><span>{{ $project->name }}</span></label>
                        @endforeach
                    </div>
                    <small id="projectError" class="text-danger" hidden>Select at least one project.</small>
                </section>
                <section aria-labelledby="peopleHeading">
                    <div class="assignment-heading">
                        <h3 id="peopleHeading">Salespeople <span id="peopleCount"></span></h3>
                        <input type="search" class="form-control form-control-sm" id="personSearch" placeholder="Find by name or email" aria-label="Find by name or email">
                    </div>
                    <input type="hidden" name="sync_members" value="1">
                    <div class="team-roster">
                        @foreach($users as $person)
                            @unless($person->hasRole('super-admin', 'web'))
                                <div class="team-person">
                                    <label>
                                        <input type="checkbox" name="members[]" data-current-team="{{ $person->memberTeams->first()?->id }}" value="{{ $person->id }}">
                                        <span>{{ $person->name }}<small>{{ $person->email }}</small></span>
                                        <small class="team-status" data-team-name="{{ $person->memberTeams->first()?->name }}"></small>
                                    </label>
                                    <div class="member-projects"></div>
                                </div>
                            @endunless
                        @endforeach
                    </div>
                </section>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Team</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade team-directory-modal" id="deleteTeamModal" tabindex="-1" aria-labelledby="deleteTeamTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="deleteTeamForm">
            @csrf
            @method('DELETE')
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="deleteTeamTitle">Delete Team</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">Delete <strong id="deleteTeamName"></strong>?</div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger" id="confirmDeleteTeam" disabled>Delete Team</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script>
    const teamForm = document.getElementById('teamForm');
    const teamStoreUrl = @json(route('admin.teams.store'));
    const teamName = document.getElementById('teamName');
    const teamModal = document.getElementById('teamModal');

    const projectPicker = document.getElementById('teamProject');
    const people = teamForm.querySelectorAll('[name="members[]"]');

    const projectInputs = [...projectPicker.querySelectorAll('input')];
    function filterRows(search, container, rows) {
        const term = search.value.toLowerCase().trim();
        for (const row of rows) {
            row.hidden = !row.querySelector('span').textContent.toLowerCase().includes(term);
        }
        container.classList.toggle('no-results', !rows.some(row => !row.hidden));
        container.scrollTop = 0;
    }
    const projectSearch = document.getElementById('projectSearch');
    const personSearch = document.getElementById('personSearch');
    const roster = teamForm.querySelector('.team-roster');
    projectSearch.oninput = () => filterRows(projectSearch, projectPicker, [...projectPicker.children]);
    personSearch.oninput = () => filterRows(personSearch, roster, [...roster.children]);

    function updateAssignments() {
        const options = projectInputs.filter(input => input.checked);
        document.getElementById('projectCount').textContent = options.length;
        document.getElementById('projectError').hidden = true;
        for (const person of people) {
            const box = person.closest('label').nextElementSibling;
            person.disabled = (person.dataset.currentTeam && person.dataset.currentTeam !== teamForm.dataset.teamId)
                || person.value === document.getElementById('teamLead').value;
            if (person.disabled) person.checked = false;
            const status = person.closest('label').querySelector('.team-status');
            status.textContent = person.disabled ? (person.value === document.getElementById('teamLead').value ? 'Team lead' : status.dataset.teamName) : '';
            box.replaceChildren();
            if (!person.checked) continue;
            for (const option of options) {
                const label = document.createElement('label');
                label.className = 'me-3 mb-1';
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.name = 'member_projects[' + person.value + '][]';
                input.value = option.value;
                if (options.length === 1) person.projects.add(option.value);
                input.checked = person.projects.has(option.value);
                input.onchange = () => {
                    if (input.checked) person.projects.add(input.value);
                    else person.projects.delete(input.value);
                };
                label.append(input, ' ' + option.nextElementSibling.textContent);
                box.append(label);
            }
        }
        document.getElementById('peopleCount').textContent = [...people].filter(input => input.checked).length;
    }
    teamForm.addEventListener('change', event => {
        if (event.target.matches('#teamProject input, #teamLead, [name="members[]"]')) updateAssignments();
    });
    teamForm.addEventListener('submit', event => {
        if (!projectInputs.some(input => input.checked)) {
            event.preventDefault();
            document.getElementById('projectError').hidden = false;
            projectSearch.focus();
            return;
        }
        for (const person of people) {
            if (person.checked && !person.closest('label').nextElementSibling.querySelector('input:checked')) {
                event.preventDefault();
                personSearch.value = '';
                personSearch.oninput();
                person.focus();
                alert('Choose at least one project for ' + person.closest('label').textContent.trim());
                return;
            }
        }
    });

    teamModal.addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        const team = button?.dataset.team ? JSON.parse(button.dataset.team) : null;

        teamForm.reset();
        teamForm.dataset.teamId = team?.id ?? '';
        projectSearch.oninput();
        personSearch.oninput();
        for (const option of projectInputs) option.checked = team?.projects.includes(Number(option.value)) ?? false;
        teamForm.querySelectorAll('[name="members[]"]').forEach(input => {
            input.checked = Boolean(team?.members[input.value]);
            input.projects = new Set((team?.members[input.value] ?? []).map(String));
        });
        teamForm.action = team ? button.dataset.url : teamStoreUrl;
        document.getElementById('teamMethod').value = team ? 'PUT' : 'POST';
        document.getElementById('teamModalTitle').textContent = team ? 'Edit Team' : 'Add Team';
        if (team) {
            teamName.value = team.name;
            document.getElementById('teamLead').value = team.team_lead_id ?? '';
        }
        updateAssignments();
    });
    teamModal.addEventListener('shown.bs.modal', () => teamName.focus());

    document.getElementById('deleteTeamModal').addEventListener('show.bs.modal', function (event) {
        const button = event.relatedTarget;
        const form = document.getElementById('deleteTeamForm');
        form.action = button?.dataset.url ?? '';
        document.getElementById('deleteTeamName').textContent = button?.dataset.name ?? '';
        document.getElementById('confirmDeleteTeam').disabled = !button?.dataset.url;
    });
</script>
@endpush
