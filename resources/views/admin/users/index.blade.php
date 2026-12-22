@extends('layouts.admin')

@php
    $employeeManagement = $employeeManagement ?? false;
    $userRoute = $employeeManagement ? 'admin.employees' : 'admin.users';
@endphp
@section('title', $employeeManagement ? 'User Management' : 'Users')
@section('page-title', $employeeManagement ? 'User Management' : 'Users')
@section('page-subtitle', $employeeManagement ? 'Manage employees and project assignments' : 'Manage system user accounts')

@section('content')

<div class="users-page">
    <div class="card users-card">

        <div class="card-header d-flex justify-content-between align-items-center">
            <h6 class="mb-0 fw-bold">
                <i class="bi bi-people-fill me-2 text-primary"></i>
                {{ $employeeManagement ? 'Employees' : 'All Users' }}
            </h6>

            <div class="d-flex flex-wrap justify-content-end align-items-center gap-2 employee-toolbar">
            @if($employeeManagement)
                <input id="employeeSearch" type="search" class="form-control form-control-sm" placeholder="Search employees" aria-label="Search employees">
                <button type="button" class="btn btn-outline-secondary btn-sm" title="Refresh employees" aria-label="Refresh employees" onclick="$('#users-table').DataTable().ajax.reload(null, false)"><i class="bi bi-arrow-clockwise"></i></button>
            @endif
            <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-toggle="collapse"
                    data-bs-target="#userFilters" aria-controls="userFilters" aria-expanded="false">
                <i class="bi bi-funnel me-1" aria-hidden="true"></i>Filters
                <span id="activeFilterCount" class="badge bg-primary"></span>
            </button>
            <button type="button"
                    class="btn btn-primary btn-sm text-nowrap flex-shrink-0"
                    onclick="openUserModal()">
                <i class="bi bi-plus-lg me-1"></i>
                {{ $employeeManagement ? 'Add Employee' : 'New User' }}
            </button>
            </div>
        </div>

        <div class="card-body">
            <div id="userFilters" class="collapse">
            <div class="row g-2 mb-3 align-items-end">
                <div class="col-6 col-lg">
                    <label class="form-label small mb-1" for="presenceFilter">Presence</label>
                    <select class="form-select form-select-sm" id="presenceFilter" name="presence">
                        <option value="">All users</option>
                        <option value="online">Online</option>
                        <option value="offline">Offline</option>
                        <option value="never">Never seen</option>
                    </select>
                </div>
                <div class="col-6 col-lg">
                    <label class="form-label small mb-1" for="accountFilter">Account status</label>
                    <select class="form-select form-select-sm" id="accountFilter" name="account">
                        <option value="">All accounts</option>
                        <option value="enabled">Enabled</option>
                        <option value="disabled">Disabled</option>
                    </select>
                </div>
                <div class="col-6 col-lg">
                    <label class="form-label small mb-1" for="roleFilter">Role</label>
                    <select class="form-select form-select-sm" id="roleFilter" name="role_id">
                        <option value="">All roles</option>
                        @foreach($roles as $role)
                            <option value="{{ $role->id }}">{{ $role->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-lg">
                    <label class="form-label small mb-1" for="projectFilter">Project</label>
                    <select class="form-select form-select-sm" id="projectFilter" name="project_id">
                        <option value="">All projects</option>
                        <option value="0">Unassigned</option>
                        @foreach($projects as $project)
                            <option value="{{ $project->id }}">{{ $project->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-auto">
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="resetUserFilters">Reset filters</button>
                </div>
            </div>

            </div>

            <table id="users-table" class="table table-striped">

                <thead>
                    <tr>
                        @if($employeeManagement)
                        <th>Image</th><th>Name</th><th>Username</th><th>Project</th><th>Email</th><th>Mobile</th><th>Roles</th>
                        @else
                        <th>S.No</th>
                        <th>User</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Created</th>
                        @endif
                        <th>Teams</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>
                </tbody>

            </table>

        </div>
    </div>
</div>


{{-- =========================================================
     USER MODAL
========================================================= --}}

<div class="modal fade"
     id="userModal"
     tabindex="-1"
     aria-labelledby="userModalLabel"
     aria-hidden="true">

    <div class="modal-dialog modal-lg">

        <div class="modal-content">

            {{-- Header --}}
            <div class="modal-header">

                <h5 class="modal-title fw-bold" id="userModalLabel">

                    <i class="bi bi-person-plus-fill me-2 text-primary"></i>

                    <span id="modalTitle">
                        New User
                    </span>

                </h5>

                <button type="button"
                        class="btn-close"
                        data-bs-dismiss="modal"
                        aria-label="Close">
                </button>

            </div>


            {{-- Form --}}
            <form id="userForm" novalidate>

                @csrf

                <div class="modal-body p-4">

                    {{-- =================================================
                         NAME + USERNAME
                    ================================================== --}}
                    <div class="row g-3 mb-3">

                        {{-- Full Name --}}
                        <div class="col-sm-6">

                            <label class="form-label fw-semibold">
                                Full Name
                            </label>

                            <input
                                type="text"
                                name="name"
                                id="name"
                                class="form-control"
                                placeholder="John Doe"
                                autocomplete="name"
                                required
                            >

                        </div>


                        {{-- Username --}}
                        <div class="col-sm-6">

                            <label class="form-label fw-semibold">
                                Username
                            </label>

                            <div class="input-group">

                                <input
                                    type="text"
                                    name="username"
                                    id="username"
                                    class="form-control"
                                    placeholder="john.doe"
                                    autocomplete="off"
                                    required
                                >

                                <span class="input-group-text"
                                      id="usernameStatus">

                                    <i class="bi bi-person"></i>

                                </span>

                            </div>

                            <div id="usernameMessage"
                                 class="form-text">
                            </div>

                        </div>

                    </div>


                    {{-- =================================================
                         EMAIL
                    ================================================== --}}
                    <div class="mb-3">

                        <label class="form-label fw-semibold">
                            Email Address
                        </label>

                        <input
                            type="email"
                            name="email"
                            id="email"
                            class="form-control"
                            placeholder="user@example.com"
                            autocomplete="email"
                            required
                        >

                    </div>


                    @if($employeeManagement)
                    <div class="row g-3 mb-3">
                        <div class="col-sm-6">
                            <label for="phone" class="form-label fw-semibold">Mobile</label>
                            <input type="tel" name="phone" id="phone" maxlength="30" class="form-control">
                        </div>
                        <div class="col-sm-6">
                            <label for="project_id" class="form-label fw-semibold">Project</label>
                            <select name="project_id" id="project_id" class="form-select">
                                <option value="">No project assigned</option>
                                @foreach($projects as $project)
                                    <option value="{{ $project->id }}">{{ $project->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    @endif
                    {{-- =================================================
                         PASSWORD
                    ================================================== --}}
                    <div class="row g-3 mb-3"
                         id="passwordFields">

                        <div class="col-sm-6">

                            <label class="form-label fw-semibold"
                                   id="passwordLabel">

                                Password

                            </label>

                            <input
                                type="password"
                                name="password"
                                id="password"
                                class="form-control"
                                placeholder="Min 8 characters"
                                required
                            >

                            <div class="form-text"
                                 id="passwordHelp"
                                 style="display:none;">

                                (leave blank to keep current)

                            </div>

                        </div>


                        <div class="col-sm-6">

                            <label class="form-label fw-semibold"
                                   id="confirmPasswordLabel">

                                Confirm Password

                            </label>

                            <input
                                type="password"
                                name="password_confirmation"
                                id="password_confirmation"
                                class="form-control"
                                placeholder="Repeat password"
                                required
                            >

                        </div>

                    </div>


                    {{-- =================================================
                         ROLE
                    ================================================== --}}
                    <div class="mb-4">

                        <label class="form-label fw-semibold">
                            Role
                        </label>

                        <select
                            name="role"
                            id="role"
                            class="form-select"
                            required
                        >

                            <option value="">
                                — Select a role —
                            </option>

                            @foreach($roles as $role)
                                <option value="{{ $role->name }}">
                                    {{ $role->name }}
                                </option>
                            @endforeach

                        </select>

                    </div>

                </div>


                {{-- Footer --}}
                <div class="modal-footer">

                    <button
                        type="button"
                        class="btn btn-light"
                        data-bs-dismiss="modal">

                        Cancel

                    </button>

                    <button
                        type="submit"
                        class="btn btn-primary"
                        id="submitBtn">

                        <i class="bi bi-check-lg me-1"></i>

                        <span id="submitBtnText">
                            Create User
                        </span>

                    </button>

                </div>

            </form>

        </div>

    </div>

</div>

@endsection


@push('scripts')

<script>

    // =========================================================
    // GLOBAL VARIABLES
    // =========================================================

    let isEditMode = false;
    let editUserId = null;

    let usernameManuallyChanged = false;
    let usernameAvailable = false;
    let usernameCheckTimer = null;


    // =========================================================
    // DOCUMENT READY
    // =========================================================

    function userActivity(row) {
        const status = row.online ? 'Online' : 'Offline';
        return `<small class="d-block text-muted">
            <span class="employee-presence is-${status.toLowerCase()}">${status}</span>
            · Last seen <span title="${row.seen || 'Never'}">${row.seen_label}</span><br>
            Last call <span title="${row.last_call || 'Never'}">${row.call_label}</span> · Attempts ${row.attempts}
        </small>`;
    }

    $(document).ready(function () {

        loadAjaxList();
        $('#userFilters select').on('change', function () {
            $('#users-table').DataTable().ajax.reload();
        });
        $('#resetUserFilters').on('click', function () {
            $('#userFilters select, #employeeSearch').val('');
            $('#users-table').DataTable().search('').draw();
        });
        function refreshActivity() {
            if (document.hidden || teamChangePending || document.activeElement?.matches('.team-picker') || !$.fn.dataTable.isDataTable('#users-table')) return;
            const table = $('#users-table').DataTable();
            const request = table.settings()[0].jqXHR;
            if (!request || request.readyState === 4) table.ajax.reload(null, false);
        }
        setInterval(refreshActivity, 30000);
        document.addEventListener('visibilitychange', refreshActivity);
        $('#employeeSearch').on('input', function () {
            $('#users-table').DataTable().search(this.value).draw();
        });

    });

    $(document).on('click', '.js-edit-user', function () {

        const user = JSON.parse(this.dataset.user);

        openUserModal(
            user.id,
            user.name,
            user.username,
            user.email,
            user.role
        );
        $('#phone').val(user.phone || '');
        $('#project_id').val(user.project_id || '').prop('disabled', user.team_projects);
        if (user.team_projects) $('#project_id').closest('.col-sm-6').hide();

    });


    // =========================================================
    // OPEN USER MODAL
    // =========================================================

    function openUserModal(
        userId = null,
        name = '',
        username = '',
        email = '',
        role = ''
    ) {

        resetForm();
        $('#project_id').prop('disabled', false).closest('.col-sm-6').show();

        isEditMode = userId !== null;
        editUserId = userId;

        // =====================================================
        // EDIT MODE
        // =====================================================

        if (isEditMode) {

            $('#name').val(name);

            const savedUsername = typeof username === 'string' ? username.trim() : '';
            const suggestedUsername = (email.split('@')[0] || name || ('user.' + userId))
                .toLowerCase().replace(/\s+/g, '.').replace(/[^a-z0-9._-]/g, '');
            $('#username').val(savedUsername || (suggestedUsername.length >= 3 ? suggestedUsername : 'user.' + userId));

            $('#email').val(email);

            $('#role').val(role);

            // Existing username belongs to this user
            usernameManuallyChanged = true;

            $('#modalTitle').text('Edit User');

            $('#submitBtnText').text('Update User');

            $('#passwordFields').show();

            $('#password').prop('required', false);

            $('#password_confirmation').prop('required', false);

            $('#passwordLabel').text('New Password');

            $('#confirmPasswordLabel').text('Confirm New Password');

            $('#password').attr(
                'placeholder',
                'Leave blank to keep current'
            );

            $('#password_confirmation').attr(
                'placeholder',
                'Repeat new password'
            );

            $('#passwordHelp').show();

            // Check existing username
            if (savedUsername) {
                usernameAvailable = true;
                $('#username').addClass('is-valid');
                $('#usernameMessage').text('Current username').removeClass('text-danger text-warning').addClass('text-success');
            } else {
                checkUsernameAvailability();
            }

        }


        // =====================================================
        // CREATE MODE
        // =====================================================

        else {

            $('#modalTitle').text('New User');

            $('#submitBtnText').text('Create User');

            $('#passwordFields').show();

            $('#password').prop('required', true);

            $('#password_confirmation').prop('required', true);

            $('#passwordLabel').text('Password');

            $('#confirmPasswordLabel').text('Confirm Password');

            $('#password').attr(
                'placeholder',
                'Min 8 characters'
            );

            $('#password_confirmation').attr(
                'placeholder',
                'Repeat password'
            );

            $('#passwordHelp').hide();

        }


        $('#userModal').modal('show');

    }


    // =========================================================
    // RESET FORM
    // =========================================================

    function resetForm() {

        $('#userForm')[0].reset();

        $('#submitBtn').prop('disabled', false);

        isEditMode = false;
        editUserId = null;

        usernameManuallyChanged = false;
        usernameAvailable = false;

        clearTimeout(usernameCheckTimer);


        // Reset username UI

        $('#username')
            .removeClass('is-valid is-invalid');

        $('#usernameStatus').html(
            '<i class="bi bi-person"></i>'
        );

        $('#usernameMessage')
            .removeClass(
                'text-success text-danger text-warning'
            )
            .text('');


        // Reset modal

        $('#modalTitle').text('New User');

        $('#submitBtnText').text('Create User');

        $('#passwordFields').show();

        $('#password').prop('required', true);

        $('#password_confirmation').prop('required', true);

        $('#passwordLabel').text('Password');

        $('#confirmPasswordLabel').text('Confirm Password');

        $('#password').attr(
            'placeholder',
            'Min 8 characters'
        );

        $('#password_confirmation').attr(
            'placeholder',
            'Repeat password'
        );

        $('#passwordHelp').hide();

    }


    // =========================================================
    // GENERATE USERNAME FROM NAME
    // =========================================================

    $('#name').on('input', function () {

        // If user has manually changed username,
        // don't overwrite it.
        if (usernameManuallyChanged) {
            return;
        }

        const name = $(this).val();

        let username = name
            .toLowerCase()
            .trim()
            .replace(/[^a-z0-9\s]/g, '')
            .replace(/\s+/g, '.');

        $('#username').val(username);

        checkUsernameAvailability();

    });


    // =========================================================
    // USERNAME MANUAL INPUT
    // =========================================================

    $('#username').on('input', function () {

        usernameManuallyChanged = true;

        let username = $(this).val()
            .toLowerCase()
            .replace(/\s+/g, '.')
            .replace(/[^a-z0-9._-]/g, '');

        $(this).val(username);

        checkUsernameAvailability();

    });


    // =========================================================
    // CHECK USERNAME AVAILABILITY
    // =========================================================

    function checkUsernameAvailability() {

        clearTimeout(usernameCheckTimer);

        const username = $('#username').val().trim();
        const checkedUserId = editUserId;

        usernameAvailable = false;


        // Empty username

        if (!username) {

            $('#username')
                .removeClass('is-valid is-invalid');

            $('#usernameStatus').html(
                '<i class="bi bi-person"></i>'
            );

            $('#usernameMessage')
                .removeClass(
                    'text-success text-danger text-warning'
                )
                .text('');

            return;
        }


        // Minimum length

        if (username.length < 3) {

            $('#username')
                .removeClass('is-valid')
                .addClass('is-invalid');

            $('#usernameStatus').html(
                '<i class="bi bi-exclamation-circle text-warning"></i>'
            );

            $('#usernameMessage')
                .removeClass('text-success text-danger')
                .addClass('text-warning')
                .text('Username must be at least 3 characters.');

            return;
        }


        // Show checking state

        $('#usernameStatus').html(
            '<span class="spinner-border spinner-border-sm"></span>'
        );

        $('#usernameMessage')
            .removeClass('text-success text-danger')
            .addClass('text-muted')
            .text('Checking username...');


        // Wait 400ms before AJAX request

        usernameCheckTimer = setTimeout(function () {

            $.ajax({

                url: '{{ route("admin.users.checkUsername") }}',

                type: 'GET',

                data: {
                    username: username,
                    user_id: checkedUserId
                },


                success: function (response) {
                    if ($('#username').val().trim() !== username || editUserId !== checkedUserId) return;

                    if (response.available) {

                        usernameAvailable = true;

                        $('#username')
                            .removeClass('is-invalid')
                            .addClass('is-valid');

                        $('#usernameStatus').html(
                            '<i class="bi bi-check-circle-fill text-success"></i>'
                        );

                        $('#usernameMessage')
                            .removeClass(
                                'text-danger text-warning text-muted'
                            )
                            .addClass('text-success')
                            .text('Username is available.');

                    }

                    else {

                        usernameAvailable = false;

                        $('#username')
                            .removeClass('is-valid')
                            .addClass('is-invalid');

                        $('#usernameStatus').html(
                            '<i class="bi bi-x-circle-fill text-danger"></i>'
                        );

                        $('#usernameMessage')
                            .removeClass(
                                'text-success text-warning text-muted'
                            )
                            .addClass('text-danger')
                            .text('Username is already taken.');

                    }

                },


                error: function () {
                    if ($('#username').val().trim() !== username || editUserId !== checkedUserId) return;
                    usernameAvailable = false;

                    $('#usernameStatus').html(
                        '<i class="bi bi-exclamation-circle text-danger"></i>'
                    );

                    $('#usernameMessage')
                        .removeClass(
                            'text-success text-warning'
                        )
                        .addClass('text-danger')
                        .text('Unable to check username.');

                }

            });

        }, 400);

    }


    // =========================================================
    // FORM SUBMISSION
    // =========================================================

    $('#userForm').on('submit', function(e) {

        e.preventDefault();


        const username = $('#username').val().trim();


        // Username required

        if (!username) {

            $('#username')
                .addClass('is-invalid');

            $('#usernameMessage')
                .removeClass('text-success')
                .addClass('text-danger')
                .text('Username is required.');

            return;
        }


        // Username availability

        if (!usernameAvailable) {

            $('#username')
                .addClass('is-invalid');

            $('#usernameMessage')
                .removeClass('text-success')
                .addClass('text-danger')
                .text('Please enter an available username.');

            return;
        }
//added

const password = $('#password').val();
const confirmation = $('#password_confirmation').val();

if (password !== confirmation) {
    Swal.fire({
        icon: 'warning',
        title: 'Passwords do not match',
        text: 'Please enter the same password in both fields.'
    });
    return;
}

if (!isEditMode && password.length < 8) {
    Swal.fire({
        icon: 'warning',
        title: 'Invalid password',
        text: 'Password must contain at least 8 characters.'
    });
    return;
}


//...

        $('#submitBtn').prop('disabled', true);


        const formData = new FormData(this);


        const url = isEditMode

            ? `{{ url($employeeManagement ? 'admin/employees' : 'admin/users') }}/${editUserId}`

            : '{{ route($userRoute . ".store") }}';


        const method = 'POST';


        if (isEditMode) {

            formData.append('_method', 'PUT');

        }


        $.ajax({

            url: url,

            type: method,

            data: formData,

            processData: false,

            contentType: false,

            headers: {

                'X-CSRF-TOKEN':
                    $('meta[name="csrf-token"]').attr('content')

            },


            success: function(response) {

                $('#userModal').modal('hide');

                loadAjaxList();


                Swal.fire({

                    icon: 'success',

                    title: 'Success!',

                    text: isEditMode
                        ? 'User updated successfully!'
                        : 'User created successfully!',

                    timer: 2000,

                    showConfirmButton: false

                });

            },


           //added
		   
error: function(xhr) {

    if (xhr.status === 422) {
        const errors = xhr.responseJSON?.errors || {};
        displayValidationErrors(errors);
    } else {
        Swal.fire({
            icon: 'error',
            title: 'Error!',
            text: 'Something went wrong. Please try again.'
        });
    }
},

complete: function() {
    $('#submitBtn').prop('disabled', false);
}


        });

    });


    // =========================================================
    // SERVER VALIDATION ERRORS
    // =========================================================

    function displayValidationErrors(errors) {

        $('.is-invalid')
            .removeClass('is-invalid');

        $('.invalid-feedback')
            .remove();


        Object.keys(errors).forEach(field => {

            const element = $(`#${field}`);

            element.addClass('is-invalid');

            element.after(
                `<div class="invalid-feedback">
                    ${errors[field][0]}
                </div>`
            );

        });

    }


    // =========================================================
    // USERS DATATABLE
    // =========================================================

    const teamOptions = @json($teamOptions);
    let teamChangePending = false;

    function renderTeams(teams, type, row) {
        const names = teams.map(team => team.name + (team.is_lead ? ' (Lead)' : '')).join(', ') || 'Unassigned';
        if (type !== 'display') return names;
        if (!row.team_url) return $.fn.dataTable.render.text().display(names);

        const cell = document.createElement('div');
        cell.className = 'd-grid gap-1';
        cell.style.minWidth = '135px';
        const memberships = teams.filter(team => !team.is_lead);
        for (const team of teams.filter(team => team.is_lead)) {
            const lead = document.createElement('small');
            lead.textContent = team.name + ' (Lead)';
            cell.append(lead);
        }
        for (const current of memberships.length ? memberships : [null]) {
            const select = document.createElement('select');
            select.className = 'form-select form-select-sm team-picker';
            select.setAttribute('aria-label', 'Team membership for ' + row.name);
            select.dataset.previous = current?.id ?? '';
            select.add(new Option('Unassigned', '', !current, !current));
            for (const option of teamOptions) {
                const selected = option.id === current?.id;
                if (!selected && teams.some(team => team.id === option.id)) continue;
                select.add(new Option(option.label, option.id, selected, selected));
            }
            if (current && !teamOptions.some(option => option.id === current.id)) {
                select.add(new Option(current.name, current.id, true, true));
            }
            cell.append(select);
            if (current) {
                const edit = document.createElement('button');
                edit.type = 'button';
                edit.className = 'btn btn-link btn-sm p-0 team-project-edit';
                edit.textContent = 'Edit projects';
                cell.append(edit);
            }
        }
        return cell.outerHTML;
    }

    $(document).on('click', '#users-table .team-project-edit', function () {
        changeTeam.call(this.previousElementSibling, true);
    });
    $(document).on('change', '#users-table .team-picker', function () {
        changeTeam.call(this, false);
    });

    async function changeTeam(editProjects) {
        const table = $('#users-table').DataTable();
        const row = table.row(this.closest('tr')).data();
        const previous = this.dataset.previous;
        const next = this.value;
        const to = this.selectedOptions[0].textContent;
        this.value = previous;
        if (teamChangePending || (!editProjects && previous === next)) return;
        teamChangePending = true;
        this.disabled = true;
        try {
            const content = document.createElement('div');
            content.textContent = editProjects ? `Projects for ${row.name} in ${to}` :
                `Change ${row.name}'s team from ${this.selectedOptions[0].textContent} to ${to}?`;
            const projects = teamOptions.find(team => team.id == next)?.projects || [];
            const assigned = row.teams.find(team => team.id == next)?.projects || [];
            if (next && !projects.length) {
                await Swal.fire('No projects available', 'Assign projects in Team Management first.', 'warning');
                return;
            }
            for (const project of projects) {
                const label = document.createElement('label');
                label.className = 'd-block text-start mt-2';
                const input = document.createElement('input');
                input.type = 'checkbox';
                input.value = project.id;
                input.checked = projects.length === 1 || assigned.some(item => item.id === project.id);
                label.append(input, ' ' + project.name);
                content.append(label);
            }
            const result = await Swal.fire({
                title: editProjects ? 'Edit projects' : 'Change team?',
                html: content,
                preConfirm: () => {
                    const ids = Array.from(content.querySelectorAll('input:checked'), input => input.value);
                    if (next && !ids.length) {
                        Swal.showValidationMessage('Select at least one project.');
                        return false;
                    }
                    return ids;
                },
                icon: 'question',
                showCancelButton: true,
                confirmButtonText: 'Confirm change',
                focusCancel: true
            });
            if (!result.isConfirmed) return;
            await $.ajax({
                url: row.team_url, method: 'PATCH', dataType: 'json',
                headers: {'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')},
                data: {previous_id: previous, team_id: next, project_ids: result.value}
            });
            table.ajax.reload(null, false);
            Swal.fire({icon: 'success', title: 'Team updated', timer: 1300, showConfirmButton: false});
        } catch (error) {
            table.ajax.reload(null, false);
            Swal.fire('Team update failed', error.responseJSON?.message || 'Please try again.', 'error');
        } finally {
            this.disabled = false;
            teamChangePending = false;
        }
    }

    function loadAjaxList() {

        $("#users-table").DataTable({

            processing: true,

            serverSide: true,

            destroy: true,


            ajax: {

                url: '{{ route($userRoute . ".index") }}',

                type: 'GET',
                data: function (params) {
                    let count = 0;
                    $('#userFilters select').each(function () {
                        if (!this.value) return;
                        params[this.name] = this.value;
                        count++;
                    });
                    $('#activeFilterCount').text(count || '');
                }

            },


            columns: [
                @if($employeeManagement)
                {data: 'image', orderable: false, searchable: false, render: function(data, type, row) {
                    if (type !== 'display') return data || '';
                    const avatar = document.createElement(data ? 'img' : 'span');
                    avatar.className = 'avatar-circle';
                    if (data) { avatar.src = data; avatar.alt = row.name || 'Employee'; avatar.style.objectFit = 'cover'; }
                    else avatar.textContent = (row.name || '?').charAt(0).toUpperCase();
                    return avatar.outerHTML;
                }},
                {data: 'name', render: (data, type, row) => $.fn.dataTable.render.text().display(data) + userActivity(row)},
                {data: 'username', defaultContent: '', render: $.fn.dataTable.render.text()},
                {data: 'project', defaultContent: '-', orderable: false, render: $.fn.dataTable.render.text()},
                {data: 'email', render: $.fn.dataTable.render.text()},
                {data: 'phone', defaultContent: '-', render: $.fn.dataTable.render.text()},
                {data: 'role', orderable: false, render: $.fn.dataTable.render.text()},
                @else

                {
                    data: 'serialNo',
                    orderable: false,
                    searchable: false
                },


                {
                    data: 'name',

                    render: function(data, type, row) {

                        return `
                            <div class="d-flex align-items-center gap-2">

                                <div class="avatar-circle">
                                   
									
									${(data ?? '').charAt(0).toUpperCase()}
                                </div>

                                <div>

                                    
									<div class="fw-semibold">
    ${data ?? ''}
</div>

                                    <small class="text-muted">
                                        @${row.username ?? ''}
                                        ${userActivity(row)}
                                    </small>

                                </div>

                            </div>
                        `;

                    }

                },


                {
                    data: 'email',
                    orderable: true
                },


                {
                    data: 'role',

                    orderable: false,

                    render: function(data) {

                        var roleClass =
                            'role-' +
                            data
                                .replace(/[\s_]/g, '-')
                                .toLowerCase();

                        return `
                            <span class="role-badge
                                         ${roleClass}
                                         role-default">
                                ${data}
                            </span>
                        `;

                    }

                },


                {
                    data: 'created_at',
                    orderable: true
                },


                @endif
                {
                    data: 'teams',
                    orderable: false,
                    searchable: false,
                    render: renderTeams
                },
                {
                    data: 'action',
                    orderable: false,
                    searchable: false
                }
            ],


            pageLength: 20,

            lengthMenu: [10, 15, 25, 50],

            order: [[{{ $employeeManagement ? 1 : 4 }}, '{{ $employeeManagement ? 'asc' : 'desc' }}']],


            dom: '{{ $employeeManagement ? "Brtip" : "Bfrtip" }}',


            buttons: [

                'pageLength',
                'copy',
                'excel',
                'csv',
                'pdf',
                'print',
                'colvis'

            ],


            language: {

                processing:
                    '<div class="d-flex justify-content-center">' +
                    '<div class="spinner-border"></div>' +
                    '</div>'

            }

        });

    }

</script>

@endpush
