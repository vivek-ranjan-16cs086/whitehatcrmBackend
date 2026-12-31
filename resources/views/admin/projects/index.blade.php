@extends('layouts.admin')

@section('title', 'Projects')
@section('page-title', 'Project Management')
@section('page-subtitle', 'Manage all your projects')

@section('content')
<div class="fade-in">

    {{-- ── Page Header ── --}}
    <div class="d-flex align-items-center justify-content-between mb-4">
        <div>
            <h5 class="mb-0 fw-semibold">All Projects</h5>
            <small class="text-muted">View, add, edit or delete projects</small>
        </div>
        <div class="d-flex gap-2">
           
            <button class="btn btn-primary" id="btnAddProject">
                <i data-lucide="plus" class="me-2"></i> Add Project
            </button>
        </div>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    {{-- ── Project names received on leads ── --}}
    <div class="card mb-4">
        <div class="card-body">
            <h6 class="fw-semibold mb-1">Lead project names ({{ $leadProjects->count() }})</h6>
            <p class="small text-muted">Taken from your leads. Create a project record to add contacts and documents.</p>
            <div class="table-responsive">
                <table class="table" id="leadProjectsTable">
                    <thead>
                        <tr>
                            <th>Project Name</th>
                            <th>Leads</th>
                            <th>Project Record</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($leadProjects as $leadProject)
                            <tr>
                                <td class="fw-semibold">{{ $leadProject['name'] }}</td>
                                <td>{{ $leadProject['leads_count'] }}</td>
                                <td>
                                    @if ($leadProject['project_id'])
                                        <span class="badge bg-success">Added</span>
                                    @else
                                        <button type="button" class="btn btn-sm btn-outline-primary btn-create-from-lead" data-name="{{ $leadProject['name'] }}">Create project</button>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    <h6 class="fw-semibold">Project records</h6>

    {{-- ── Projects Table ── --}}
    <div class="card" id="projectsCard">
        <div class="card-body p-0 mt-3">
            <div class="table-responsive">
               <table class="table" id="projectsTable">
					<thead>
						<tr>
							<th>S.No.</th>
							<th>Project Name</th>
							<th>Email</th>
							<th>Phone</th>
							<th>Address</th>
							<th>Status</th>
							<th>Created Date</th> 
							<th>Actions</th>
						</tr>
					</thead>
				</table>
            </div>
        </div>
        
    </div>

</div>

<div class="modal fade" id="projectModal" tabindex="-1" aria-labelledby="projectModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="projectModalLabel">
                    <i data-lucide="folder-plus" class="me-2"></i><span id="projectModalTitle">Add New Project</span>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form id="projectForm" action="" method="POST" enctype="multipart/form-data">
                @csrf
                <input type="hidden" name="_method" id="formMethod" value="POST" disabled>
                <input type="hidden" id="project_id" name="project_id">
                <div class="modal-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="name">Project Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="name" name="name"
                                   placeholder="Enter project name" required>
                            <div class="invalid-feedback">Project name is required.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="email">Email <span class="text-danger">*</span></label>
                            <input type="email" class="form-control" id="email" name="email"
                                   placeholder="Enter email" required>
                            <div class="invalid-feedback">A valid email is required.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="phone">Phone <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="phone" name="phone"
                                   placeholder="Enter phone number" required>
                            <div class="invalid-feedback">Phone number is required.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold" for="enable">Status</label>
                            <select class="form-select" id="enable" name="enable">
                                <option value="1">Active</option>
                                <option value="0">Inactive</option>
                            </select>
                        </div>
						<div class="col-md-6">
							<label class="form-label fw-semibold" for="inventory">Inventory Type</label>
							<select class="form-select" id="inventory" name="inventory">
								<option value="">Select Type</option>
								@foreach($inventoryOptions as $option)
									<option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
								@endforeach
							</select>
						</div>
                        <div class="col-12">
                            <label class="form-label fw-semibold" for="address">Address</label>
                            <textarea class="form-control" id="address" name="address" rows="3"
                                      placeholder="Enter project address"></textarea>
                        </div>
                        @foreach (['brochure' => ['Brochure', '.pdf'], 'price_list' => ['Price list', '.pdf,.xls,.xlsx']] as $field => [$label, $types])
                            <div class="col-md-6">
                                <label class="form-label fw-semibold" for="{{ $field }}">{{ $label }}</label>
                                <input class="form-control" type="file" name="{{ $field }}" id="{{ $field }}"
                                       accept="{{ $types }}" aria-describedby="{{ $field }}-help">
                                <div class="form-text" id="{{ $field }}-help">
                                    {{ $field === 'brochure' ? 'PDF' : 'PDF or Excel' }} up to 100 MB
                                </div>
                                <a class="project-document small" data-field="{{ $field }}" hidden>Download current {{ strtolower($label) }}</a>
                            </div>
                        @endforeach
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" id="btnSaveProject">
                        Save Project
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
$(document).ready(function () {
    loadAjaxList();
    $('#leadProjectsTable').DataTable({ pageLength: 10, order: [[1, 'desc']] });
});

// Delegated, so buttons on later table pages work too.
let createdFromLead = false;
$(document).on('click', '.btn-create-from-lead', function () {
    $('#btnAddProject').trigger('click');
    $('#name').val(this.dataset.name);
    createdFromLead = true;
});
$(document).on('hidden.bs.modal', '#projectModal', function () {
    createdFromLead = false;
});
function loadAjaxList() {

    $('#projectsTable').DataTable({
        processing: true,
        serverSide: true,
        destroy: true,

        ajax: {
            url: "{{ route('admin.projects.ajax') }}",
            type: "GET"
        },

        columns: [
            { data: 'id', orderable: false, searchable: false },

            {
                data: 'name',
                render: function (data) {
                    return `
                        <div class="d-flex align-items-center gap-2">
                            <div class="avatar-circle">
                                ${data ? data.charAt(0).toUpperCase() : 'P'}
                            </div>
                            <span class="fw-semibold">${data ?? '-'}</span>
                        </div>
                    `;
                }
            },

            { data: 'email', orderable: true },

            { data: 'phone', orderable: true },

            {
                data: 'address',
                render: function (data) {
                    return data ? data.substring(0, 30) + '...' : '-';
                }
            },

            { data: 'enable', orderable: true, searchable: false },

            { data: 'created_at', orderable: true },

            { data: 'action', orderable: false, searchable: false }
        ],

        pageLength: 20,
        lengthMenu: [10, 25, 50, 100],

        order: [[6, 'desc']], 

        dom: 'Bfrtip',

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
            processing: `
                <div class="d-flex justify-content-center py-3">
                    <div class="spinner-border text-primary"></div>
                </div>
            `,
            search: "_INPUT_",
            searchPlaceholder: "Search projects..."
        }
    });
}

</script>
<script>
$(function () {

    $(document).on('click', '.btn-edit-project', function () {
        const id      = $(this).data('id');
        const name    = $(this).data('name');
        const email   = $(this).data('email');
        const phone   = $(this).data('phone');
        const address = $(this).data('address');
        const enable  = $(this).data('enable');
		const inventory = $(this).data('inventory');

        $('#projectForm')[0].reset();
        $('#projectModalTitle').text('Edit Project');
        $('#formMethod').val('PUT').prop('disabled', false);
        const button = this;
        $('.project-document').each(function () {
            const url = button.dataset[this.dataset.field];
            $(this).attr('href', url || null).prop('hidden', !url);
        });
        $('#project_id').val(id);
        
        $('#name').val(name);
        $('#email').val(email);
        $('#phone').val(phone);
        $('#address').val(address);
		const inventorySelect = $('#inventory');
		inventorySelect.find('option[data-current-project-value]').remove();
		if (inventory && !inventorySelect.find('option').toArray().some(option => option.value === String(inventory))) {
			const option = new Option(inventory, inventory);
			option.dataset.currentProjectValue = '';
			inventorySelect.append(option);
		}
		inventorySelect.val(inventory);
        //$('#enable').val(enable);
        $('#enable').val(enable == 1 ? '1' : '0');
        $('#projectForm').attr('action', '{{ url("projects") }}/' + id);
        $('#projectModal').modal('show');
    });

   
    $('#btnAddProject').on('click', function() {
        $('#inventory option[data-current-project-value]').remove();
        $('#projectForm')[0].reset();
        $('#projectModalTitle').text('Add New Project');
        $('#formMethod').val('POST').prop('disabled', true);
        $('.project-document').removeAttr('href').prop('hidden', true);
        $('#project_id').val('');
        $('#projectForm').attr('action', '{{ route("admin.projects.store") }}');
        $('#projectModal').modal('show');
    });

    
    $('#projectForm').on('submit', function(e) {
        e.preventDefault();
        let form = $(this);
        let url = form.attr('action');
        let btn = $('#btnSaveProject');
        
        btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status" aria-hidden="true"></span> Saving...');
        
        $.ajax({
            url: url,
            type: 'POST', // POST handles 
            data: new FormData(this),
            processData: false,
            contentType: false,
            success: function(res) {
                btn.prop('disabled', false).text('Save Project');
                if(res.status) {
                    // Reload so the lead name shows its new record.
                    if (createdFromLead) return window.location.reload();
                    $('#projectModal').modal('hide');
                    Swal.fire({
                        title: 'Success!',
                        text: res.message,
                        icon: 'success',
                        timer: 1500,
                        showConfirmButton: false
                    });
                    $('#projectsTable').DataTable().ajax.reload(null, false);
                }
            },
            error: function(xhr) {
                btn.prop('disabled', false).text('Save Project');
                const errors = xhr.status === 422 && xhr.responseJSON?.errors;
                let errorMsg = 'An error occurred. Please try again.';
                if(errors) {
                    errorMsg = Object.values(errors).map(err => err[0]).join(' ');
                } else if (xhr.status >= 500) {
                    errorMsg = 'Could not save the project. Ask an administrator to check the database migrations and server logs.';
                }
                Swal.fire({
                    title: 'Error!',
                    text: errorMsg,
                    icon: 'error'
                });
            }
        });
    });

    lucide.createIcons();
});
</script>
@endpush
