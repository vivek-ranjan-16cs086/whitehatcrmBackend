<?php
namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Services\LeadService;
use App\Services\LeadEnumOptions;
use App\Support\LeadImportTemplate;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use App\Models\Lead;
use App\Models\User;
use App\Models\Project;
use App\Models\SubResponse;
use Illuminate\Database\Eloquent\Builder;
use App\Imports\AdminLeadsImport;
use Illuminate\Validation\ValidationException; 
use App\Services\NotificationService;   
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Maatwebsite\Excel\Facades\Excel;

class LeadController extends Controller
{
	private const EDITABLE_LEAD_FIELDS = [
		'name',
		'phone',
		'email',
		'message',
		'external_id',
		'status',
		'type',
		'source_website',
		'assigned_to',
		'follow_up_date',
		'notes',
		'visit_status',
		'visit_date',
		'sub_response_id',
		'project_id',
		'deactivate_reason',
		'inventory',
		'budget_min',
		'budget_max',
		'remarks',
		'source_page_id',
		'source_page_name',
		'source_form_id',
		'source_form_name',
		'campaign_id',
		'campaign_name',
		'adset_id',
		'adset_name',
		'ad_id',
		'ad_name',
		'purchase_timeline',
		'site_visit_preference',
		'funding_method',
		'source_submitted_at',
	];

    private const FORM_LEAD_FIELDS = [
        'name', 'phone', 'email', 'message', 'status', 'type', 'source_website',
        'source_page_name', 'assigned_to', 'project_id', 'visit_status', 'visit_date',
        'follow_up_date', 'inventory', 'budget_min', 'budget_max', 'notes', 'deactivate_reason',
    ];

    private const READ_ONLY_LEAD_FIELDS = [
        'name', 'phone', 'email', 'message', 'external_id', 'project_id',
        'source_page_id', 'source_page_name', 'meta_app_name', 'source_form_id', 'source_form_name',
        'campaign_id', 'campaign_name', 'adset_id', 'adset_name', 'ad_id', 'ad_name', 'source_submitted_at',
    ];

    public function assignees(Request $request)
    {
        $query = $this->assignableUsers($request->user())->with('roles');
        if ($request->filled('q')) {
            $query->where('name', 'like', '%' . $request->string('q') . '%');
        }
        $users = $query->paginate(20, ['id', 'name']);
        return response()->json([
            'results' => $users->map(fn ($user) => ['id' => $user->id, 'text' => $user->name.($user->roles->isNotEmpty() ? ' - '.$user->roles->pluck('name')->join(', ') : '')]),
            'pagination' => ['more' => $users->hasMorePages()],
        ]);
    }

    private function assignableUsers(User $user): Builder
    {
        $query = User::query()->orderBy('name')->orderBy('id');

        if (! $user->hasRole('super-admin', 'web')) {
            $query->whereKey($user->id);
        }

        return $query;
    }

    private function importAssignees(User $user): array
    {
        return $this->assignableUsers($user)->get(['id', 'name'])->mapWithKeys(
            fn (User $assignee) => [$assignee->id => "{$assignee->name} (#{$assignee->id})"],
        )->all();
    }

	protected $leadService;
	protected $notificationService;

    public function __construct(
    LeadService $leadService,
    NotificationService $notificationService
	){
		$this->leadService = $leadService;
		$this->notificationService = $notificationService;
	}
	

	//added
	
public function index(Request $request, LeadEnumOptions $enums)
{
    $titles = [
        'total' => 'Total Leads',
        'active' => 'Active Leads',
        'follow-ups' => 'Follow Ups',
        'expired-follow-ups' => 'Expired Follow Ups',
        'booked' => 'Booked Leads',
    ];

    $view = $request->query('view', 'total');

    abort_unless(array_key_exists($view, $titles), 404);

    $leadOptions = [];
    foreach (array_keys(config('lead-enums')) as $field) {
        $leadOptions[$field] = $enums->options($field);
    }
    return view('admin.lead-management.index', [
        'headerFilters' => app(\App\Services\LeadHeaderFilterService::class)->forUser($request->user()),
        'isSuperAdmin' => $request->user()->hasRole('super-admin', 'web'),
        'currentUser' => $request->user(),
        'assignmentUsers' => $request->user()->hasRole('super-admin', 'web')
            ? User::with('roles')->where('enable', true)->orderBy('name')->orderBy('id')->get(['id', 'name'])->map(fn ($user) => [
                'id' => $user->id,
                'text' => $user->name.($user->roles->isNotEmpty() ? ' - '.$user->roles->pluck('name')->join(', ') : ''),
            ])->values()->all()
            : [],
        'selectedView' => $view,
        'pageTitle' => $titles[$view],
        'leadOptions' => $leadOptions,
        'filterUsers' => User::query()->when(!$request->user()->hasRole('super-admin', 'web') && !$request->user()->canViewAllLeads(), fn ($q) => $q->whereKey($request->user()->id))->orderBy('name')->get(['id', 'name']),
        'leadFilterColumns' => Schema::getColumnListing('leads'),
        'advancedFilterFields' => array_values(array_intersect(
            array_keys(array_filter(\App\Support\LeadFormFields::FIELDS, fn ($field) => in_array($field[1], ['text', 'tel', 'email', 'textarea'], true))),
            Schema::getColumnListing('leads')
        )),
		'projects' => Project::query()->orderBy('name')->get(['id', 'name']),
		'subResponses' => SubResponse::query()->orderBy('name')->get(['id', 'name']),
    ]);
}
//...
	
	public function ajaxList1(Request $request)
    {
        $draw   = $request->draw;
        $start  = $request->start;
        $length = $request->length;

        $columnIndex     = $request->order[0]['column'] ?? 0;
        $columnName      = $request->columns[$columnIndex]['data'] ?? 'created_at';
        $columnSortOrder = $request->order[0]['dir'] ?? 'desc';

        $sortableColumns = [
            'name' => 'name',
            'phone' => 'phone',
            'email' => 'email',
            'message' => 'message',
            'source_website' => 'source_website',
            'source_page_name' => 'source_page_name',
            'meta_app_name' => 'meta_app_name',
            'status' => 'status',
            'type' => 'type',
            'assigned_to' => 'assigned_to',
            'follow_up_date' => 'follow_up_date',
            'created_at' => 'created_at',
        ];

        $columnName = $sortableColumns[$columnName] ?? 'created_at';
        $columnSortOrder = in_array($columnSortOrder, ['asc', 'desc'], true)
            ? $columnSortOrder
            : 'desc';

        $query = $this->leadService->getLeads($request)->with('assignedUser');
		//added
		
		$viewFilters = [
			'total' => null,
			'active' => 'active',
			'follow-ups' => 'follow_up',
			'expired-follow-ups' => 'follow_up_expired',
			'booked' => 'booked',
		];

		$view = $request->query('view', 'total');

		if (!array_key_exists($view, $viewFilters)) {
			return response()->json([
				'message' => 'Invalid lead view',
			], 422);
		}

		if ($viewFilters[$view] !== null) {
			$query->where('status', $viewFilters[$view]);
		}

		

        $totalRecords = Lead::count();
        $totalRecordswithFilter = (clone $query)->count();

        // if ($columnName === 'assigned_to') {
            // $query->orderBy(
                // User::select('name')->whereColumn('users.id', 'leads.assigned_to'),
                // $columnSortOrder
            // );
        // } else {
            // $query->orderBy($columnName, $columnSortOrder);
        // }
		$query->orderBy('id', 'desc');

		

        $records = $query
            ->skip($start)
            ->take($length)
            ->get();
		
        $data_arr = [];
        $sno = $start + 1;

        foreach ($records as $row) {
            $assignedUserId   = $row->assignedUser?->id ?? '';
            $assignedUserName = $row->assignedUser?->name ?? '';

            $action = $this->deleteButton($request->user(), $row);

            $statusBadge = match ($row->status) {
                'new'       => "<span class='badge bg-success'>New</span>",
                'contacted' => "<span class='badge bg-primary'>Contacted</span>",
                'closed'    => "<span class='badge bg-dark'>Closed</span>",
                default     => "<span class='badge bg-secondary'>" . e(ucfirst($row->status)) . "</span>",
            };
			
			$typeBadge = match ($row->type) {
				'hot'  => "<span class='badge bg-danger'>Hot</span>",
				'warm' => "<span class='badge bg-warning text-dark'>Warm</span>",
				'cold' => "<span class='badge bg-primary'>Cold</span>",
				default => "<span class='badge bg-secondary'>" . e(ucfirst($row->type)) . "</span>",
			};

            $data_arr[] = [
                "id"             => $sno++,
                "name"           => e($row->name),
                "phone"          => e($row->phone),
                "email"          => e($row->email),
                "message"        => e(\Str::limit($row->message, 50)),
                "source_website" => e($row->source_website ?? '-'),
                "source_page_name" => e($row->source_page_name ?? '-'),
                "meta_app_name" => e($row->meta_app_name ?? '-'),
                "status"         => $statusBadge,
				"type"          =>  $typeBadge,
                "assigned_to"    => e($assignedUserName ?: 'Unassigned'),
                "follow_up_date" => $row->follow_up_date
                    ? date('d M Y', strtotime($row->follow_up_date))
                    : '-',
                "created_at"     => $row->created_at
                    ? date('d M Y H:i', strtotime($row->created_at))
                    : '-',
                "action"         => $action,
            ];
        }

        return response()->json([
            "draw"                 => intval($draw),
            "iTotalRecords"        => $totalRecords,
            "iTotalDisplayRecords" => $totalRecordswithFilter,
            "aaData"               => $data_arr
        ]);
    }
	
	
	public function ajaxList(Request $request)
	{
		$draw = (int) $request->input('draw', 0);
		$start = max(0, (int) $request->input('start', 0));
		$length = (int) $request->input('length', 10);

		// DataTables sorting parameters
		$columnIndex = $request->input('order.0.column');

		$columnName = $columnIndex !== null
			? $request->input("columns.$columnIndex.data")
			: null;

		$columnSortOrder = $request->input('order.0.dir', 'desc');

		// Allowed sortable columns
		$sortableColumns = [
			'name' => 'name',
			'phone' => 'phone',
			'email' => 'email',
			'message' => 'message',
			'source_website' => 'source_website',
			'source_page_name' => 'source_page_name',
			'meta_app_name' => 'meta_app_name',
			'status' => 'status',
			'type' => 'type',
			'assigned_to' => 'assigned_to',
			'follow_up_date' => 'follow_up_date',
			'created_at' => 'created_at',
            'project' => 'project_id',
            'inventory' => 'inventory',
            'visit_date' => 'visit_date',
            'visit_status' => 'visit_status',
		];

		$columnSortOrder = in_array(
			$columnSortOrder,
			['asc', 'desc'],
			true
		) ? $columnSortOrder : 'desc';

		// Base query
		$query = $this->leadService
			->getLeads($request)
			->with(['assignedUser', 'project']);

		$request->validate([
		    'open_lead_id' => 'nullable|integer|min:1',
		    'date_from' => 'nullable|date_format:Y-m-d',
		    'date_to' => 'nullable|date_format:Y-m-d|after_or_equal:date_from',
		    'source' => 'nullable|string|max:255',
            'header_filters' => 'sometimes|array',
            'header_filters.*' => 'nullable|string|max:255',
		    'attention' => 'nullable|in:unassigned,overdue,no-follow-up,stale',
            'filter_status' => 'nullable|string|max:50',
            'filter_project' => 'nullable|integer|min:1',
            'filter_inventory' => 'nullable|string|max:255',
            'filter_visit' => 'nullable|string|max:255',
            'filters' => 'nullable|array|max:60',
            'filters.*' => 'nullable|string|max:255',
		]);

		$user = $request->user();
		$canViewTeam = $user->hasRole('super-admin', 'web')
			|| $user->canViewAllLeads();
		$attention = $request->input('attention');

		if (!$canViewTeam) {
			$query->where('leads.assigned_to', $user->id);
		}

		$openLeadId = $request->input('open_lead_id');

		// View filters
		$viewFilters = [
			'total' => null,
			'active' => 'active',
			'follow-ups' => 'follow_up',
			'expired-follow-ups' => 'follow_up_expired',
			'booked' => 'booked',
		];

		$view = $request->query('view', 'total');

		if (!array_key_exists($view, $viewFilters)) {
			return response()->json([
				'message' => 'Invalid lead view',
			], 422);
		}

		if ($openLeadId !== null) {
			$query->where('leads.id', $openLeadId);
		} elseif ($attention === 'unassigned') {
			$query->whereNull('leads.assigned_to');
		} elseif ($attention !== null) {
			$query->forFollowUpMonitor($attention, now());
		} elseif ($viewFilters[$view] !== null) {
			$query->where('leads.status', $viewFilters[$view]);
		}

		if ($openLeadId === null) {
			// Date Range and Source filters
			if ($request->filled('date_from')) {
				$query->whereDate(
					'leads.created_at',
					'>=',
					$request->input('date_from')
				);
			}

			if ($request->filled('date_to')) {
				$query->whereDate(
					'leads.created_at',
					'<=',
					$request->input('date_to')
				);
			}

			if ($request->filled('source')) {
				$query->where(
					'leads.source_website',
					$request->input('source')
				);
			}
		}
        if ($openLeadId === null) {
            foreach ($request->input('header_filters', []) as $field => $value) {
                if (!in_array($field, \App\Services\LeadHeaderFilterService::FIELDS, true) || $value === null || $value === '') continue;
                if ($value === '__empty__') {
                    $query->where(function ($empty) use ($field) {
                        $empty->whereNull('leads.'.$field);
                        if (!in_array($field, ['assigned_to', 'project_id', 'visit_date'], true)) $empty->orWhere('leads.'.$field, '');
                    });
                } elseif ($field === 'source_website') {
                    $query->forLeadSource($value);
                } elseif ($field === 'visit_date') {
                    validator(['visit_date' => $value], ['visit_date' => 'date_format:Y-m-d'])->validate();
                    $query->whereDate('leads.visit_date', $value);
                } else {
                    if (in_array($field, ['assigned_to', 'project_id'], true)) validator(['id' => $value], ['id' => 'integer|min:1'])->validate();
                    $query->where('leads.'.$field, $value);
                }
            }
            $available = array_flip(Schema::getColumnListing('leads'));
            foreach ($request->input('filters', []) as $field => $value) {
                if ($value === null || $value === '') continue;
                if (in_array($field, ['assigned_to', 'project_id'], true)) {
                    if ($field === 'assigned_to' && $value === 'unassigned') $query->whereNull('leads.assigned_to');
                    else { validator([$field => $value], [$field => 'integer|min:1'])->validate(); $query->where('leads.'.$field, $value); }
                } elseif (preg_match('/^(follow_up_date|visit_date)_(from|to)$/', $field, $matches) && isset($available[$matches[1]])) {
                    validator([$field => $value], [$field => 'date_format:Y-m-d'])->validate();
                    $query->whereDate('leads.'.$matches[1], $matches[2] === 'from' ? '>=' : '<=', $value);
                } elseif (in_array($field, ['budget_min', 'budget_max'], true) && isset($available[$field])) {
                    validator([$field => $value], [$field => 'numeric|min:0'])->validate();
                    $query->where('leads.'.$field, $field === 'budget_min' ? '>=' : '<=', $value);
                } elseif (in_array($field, ['status', 'type', 'visit_status', 'inventory', 'deactivate_reason', 'source_website'], true) && isset($available[$field])) {
                    $query->where('leads.'.$field, $value);
                } elseif (in_array($field, self::FORM_LEAD_FIELDS, true) && isset($available[$field])) {
                    $query->where('leads.'.$field, 'like', '%'.$value.'%');
                }
            }
            foreach (['filter_status' => 'status', 'filter_project' => 'project_id'] as $key => $column) {
                if ($request->filled($key)) $query->where('leads.'.$column, $request->input($key));
            }
            foreach (['filter_inventory' => 'inventory', 'filter_visit' => 'visit_status'] as $key => $column) {
                if ($request->filled($key)) $query->where('leads.'.$column, $request->input($key));
            }
        }

//...
		// Record counts
		$totalRecordsQuery = Lead::query();
		if (!$canViewTeam) {
			$totalRecordsQuery->where('leads.assigned_to', $user->id);
		}
		$totalRecords = $totalRecordsQuery->count();

		$totalRecordswithFilter = (clone $query)->count();

		// Sorting
		// Default: ID DESC
		$query->reorder('leads.id', 'desc');

		// Apply DataTables column sorting
		if ($columnName && isset($sortableColumns[$columnName])) {

			// Clear default ordering
			$query->reorder();

			if ($columnName === 'assigned_to') {

				// Sort by assigned user's name
				$query->orderBy(
					User::select('name')
						->whereColumn(
							'users.id',
							'leads.assigned_to'
						)
						->limit(1),
					$columnSortOrder
				);

			} elseif ($columnName === 'project') {
                $query->orderBy(Project::select('name')->whereColumn('projects.id', 'leads.project_id')->limit(1), $columnSortOrder);
            } else {

				$query->orderBy(
					'leads.' . $sortableColumns[$columnName],
					$columnSortOrder
				);
			}

			// Secondary sorting
			$query->orderBy('leads.id', 'desc');
		}

		// Pagination
		if ($length !== -1) {
			$query->skip($start)->take(max(0, $length));
		}

		$records = $query->get();

		$data_arr = [];
		$sno = $start + 1;

		foreach ($records as $row) {

			$assignedUserId = $row->assignedUser?->id ?? '';
			$assignedUserName = $row->assignedUser?->name ?? '';

			// Action buttons
			$action = "
				<button
					type='button'
					class='btn btn-xs btn-secondary viewBtn rounded-circle text-light m-1'
					data-id='{$row->id}'
					title='View lead'
					aria-label='View lead details for " . e($row->name) . "'
				>
					<i class='bi-eye'></i>
				</button>

			".$this->deleteButton($user, $row);

			// Status badge
			$statusBadge = match ($row->status) {
				'new' => "<span class='badge bg-success'>New</span>",
				'contacted' => "<span class='badge bg-primary'>Contacted</span>",
				'closed' => "<span class='badge bg-dark'>Closed</span>",
				default => "<span class='badge bg-secondary'>"
					. e(ucfirst($row->status ?? 'Unknown'))
					. "</span>",
			};

			// Lead type badge
			$typeBadge = match ($row->type) {
				'hot' => "<span class='badge bg-danger'>Hot</span>",
				'warm' => "<span class='badge bg-warning text-dark'>Warm</span>",
				'cold' => "<span class='badge bg-primary'>Cold</span>",
				default => "<span class='badge bg-secondary'>"
					. e(ucfirst($row->type ?? 'Unknown'))
					. "</span>",
			};

			$data_arr[] = [
				'lead_id' => $row->id,
				'id' => $sno++,
				'name' => e($row->name),
				'arrived_at_ist' => $row->created_at ? $row->created_at->copy()->timezone('Asia/Kolkata')->format('d M Y, h:i A').' IST' : null,
				'phone' => e($row->phone),
				'email' => e($row->email),
				'message' => e(\Str::limit($row->message, 50)),
				'source_website' => e($row->source_website ?? '-'),
				'source_page_name' => $row->pageName,
				'meta_app_name' => e($row->meta_app_name ?? '-'),
                'project' => e($row->project?->name ?? '-'),
                'inventory' => e($row->inventory ?: '-'),
                'visit_date' => $row->visit_date?->format('d M Y') ?? '-',
                'visit_status' => e($row->visit_status ? LeadEnumOptions::label('visit_status', $row->visit_status) : '-'),
				'status' => $statusBadge,
				'type' => $typeBadge,
				'assigned_to' => e($assignedUserName ?: 'Unassigned'),
				'follow_up_date' => $row->follow_up_date
					? $row->follow_up_date->format('d M Y, h:i A')
					: '-',
				'created_at' => $row->created_at
					? date('d M Y H:i', strtotime($row->created_at))
					: '-',
				'edit_data' => array_intersect_key(
					$row->getAttributes(),
					array_flip(self::EDITABLE_LEAD_FIELDS)
				),
				'assigned_user_name' => $assignedUserName,
				'action' => $action,
			];
		}

		// DataTables response
		return response()->json([
			'draw' => $draw,
			'recordsTotal' => $totalRecords,
			'recordsFiltered' => $totalRecordswithFilter,
			'data' => $data_arr,

			// Legacy DataTables compatibility
			'iTotalRecords' => $totalRecords,
			'iTotalDisplayRecords' => $totalRecordswithFilter,
			'aaData' => $data_arr,
		]);
	}


	
	public function updateDetails1(Request $request, NotificationService $notificationService)
	{
		try { 
			$validated = $request->validate([ 
				'id'             => 'required|integer|exists:leads,id',
				'name'           => 'required|string|max:255',
				'phone'          => 'nullable|string|max:20',
				'email'          => 'nullable|email|max:255',
				'message'        => 'nullable|string',
				'source_website' => 'required|string|max:255',
				'status'         => 'nullable|string|max:50',
				'type'           => 'nullable|string|max:50',
				'assigned_to'    => 'nullable',
				'follow_up_date' => 'nullable|date',
				'notes'          => 'nullable|string',
			]);

			$lead = Lead::find($validated['id']);

			if (!$lead) {
				return response()->json([
					'success' => false,
					'message' => 'Lead not found.'
				], 404);
			}

			$oldAssignedUserId = $lead->assigned_to;
            $assignedUserId = $validated['assigned_to'] ?? null;
			if ($assignedUserId && !is_numeric($assignedUserId)) {
				$assignedUserId = base64_decode($assignedUserId);
			}
			if (!$request->user()->hasRole('super-admin', 'web')) {
				$assignedUserId = $request->user()->id;
			}


			$lead->name = $validated['name'];
			$lead->phone = $validated['phone'] ?? null;
			$lead->email = $validated['email'] ?? null;
			$lead->message = $validated['message'] ?? null;
			$lead->source_website = $validated['source_website'];
			$lead->status = $validated['status'] ?? $lead->status ?? 'new';
			$lead->type = $validated['type'] ?? $lead->type ?? 'hot';
			$lead->assigned_to = $assignedUserId;
			$lead->follow_up_date = $validated['follow_up_date'] ?? null;
			$lead->notes = $validated['notes'] ?? null;

			$lead->save();

			
			// Send assignment notification.
			if (!empty($assignedUserId) && (string)$oldAssignedUserId !== (string)$assignedUserId) {
				try {
					$notificationService->sendLeadAssignedNotification($assignedUserId, $lead);
				} catch (\Exception $e) {
					\Log::error('Notification error', [
						'error' => $e->getMessage()
					]);
				}
			}

			return response()->json([
				'success' => true,
				'message' => 'Lead updated successfully.',
				'data'    => $lead
			], 200);

		} catch (ValidationException $e) {
			return response()->json([
				'success' => false,
				'message' => 'Validation failed.',
				'errors'  => $e->errors()
			], 422);

		} catch (\Exception $e) {
			return response()->json([
				'success' => false,
				'message' => 'Something went wrong while updating the lead.',
				'error'   => $e->getMessage()
			], 500);
		}
	}
	
    private function deleteButton(User $user, Lead $lead): string
    {
        if (! $user->hasCrmPermission('delete.lead')
            || (! $user->canViewAllLeads() && (string) $lead->assigned_to !== (string) $user->id)) {
            return '';
        }

        $url = e(route('lead-management.destroy', $lead));
        $name = e($lead->name);

        return "<button type='button' class='btn btn-xs btn-danger deleteLeadBtn' data-id='{$lead->id}'
                    data-url='{$url}' data-name='{$name}' title='Delete lead' aria-label='Delete lead {$name}'>
                    <i class='bi-trash' aria-hidden='true'></i>
                </button>";
    }

    public function destroy(Request $request, Lead $lead)
    {
        DB::transaction(function () use ($request, $lead) {
            $lockedLead = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            $user = $request->user();
            abort_if(! $user->canViewAllLeads() && (string) $lockedLead->assigned_to !== (string) $user->id, 404);
            $lockedLead->delete();
        });

        return response()->json(['status' => true, 'message' => 'Lead deleted successfully.']);
    }

    public function updateField(Request $request, LeadEnumOptions $enums)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:leads,id',
            'field' => ['required', Rule::in(['status', 'type', 'inventory', 'project_id', 'visit_status', 'visit_date'])],
        ]);
        $lead = Lead::findOrFail($data['id']);
        abort_if(!$request->user()->canViewAllLeads() && (string) $lead->assigned_to !== (string) $request->user()->id, 404);
        $field = $data['field'];
        $valueRules = match ($field) {
            'project_id' => ['present', 'nullable', 'integer', 'exists:projects,id'],
            'visit_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            default => ['present', 'nullable', 'string', $enums->rule($field)],
        };
        $validated = $request->validate(['value' => $valueRules]);
        $value = $validated['value'];
        $reason = null;
        if ($field === 'status' && $value === 'deactive') {
            $reasonData = $request->validate([
                'deactivate_reason' => ['required', 'string', $enums->rule('deactivate_reason')],
            ]);
            $reason = $reasonData['deactivate_reason'];
        }
        DB::transaction(function () use ($request, $lead, $field, $value, $reason) {
            $lockedLead = Lead::whereKey($lead->id)->lockForUpdate()->firstOrFail();
            abort_if(!$request->user()->canViewAllLeads() && (string) $lockedLead->assigned_to !== (string) $request->user()->id, 404);
            $oldValue = $lockedLead->getRawOriginal($field);
            if ((string) $oldValue === (string) $value && ($field !== 'status' || $lockedLead->deactivate_reason === $reason)) {
                return;
            }
            $lockedLead->setAttribute($field, $value);
            if ($field === 'status') $lockedLead->deactivate_reason = $reason;
            $lockedLead->save();
            $label = \App\Support\LeadFormFields::FIELDS[$field][0];
            $oldLabel = $field === 'project_id' ? Project::find($oldValue)?->name : $oldValue;
            $newLabel = $field === 'project_id' ? Project::find($value)?->name : $value;
            if ($field === 'visit_status') {
                $oldLabel = $oldValue === null ? null : LeadEnumOptions::label($field, $oldValue);
                $newLabel = $value === null ? null : LeadEnumOptions::label($field, $value);
            }
            \App\Models\LeadTimelineEvent::create([
                'lead_id' => $lockedLead->id, 'user_id' => $request->user()->id,
                'user_name' => $request->user()->name, 'user_role' => $request->user()->getRoleNames()->first(),
                'event_type' => $field === 'status' ? 'STATUS' : 'UPDATE',
                'message' => $label.' changed from '.($oldLabel ?: 'None').' to '.($newLabel ?: 'None')
                    .($reason ? '. Reason: '.$reason : ''),
            ]);
        });
        return response()->json(['success' => true, 'message' => 'Lead updated successfully.']);
    }

    public function bulkTransfer(Request $request)
    {
        $data = $request->validate([
            'lead_ids' => 'required|array|min:1',
            'lead_ids.*' => 'required|integer|min:1|distinct',
            'assigned_to' => 'required|integer|min:1',
        ]);
        $actor = $request->user();
        [$recipient, $changed] = DB::transaction(function () use ($data, $actor) {
            $recipient = User::where('enable', true)->lockForUpdate()->find($data['assigned_to']);
            if (!$recipient) {
                throw ValidationException::withMessages(['assigned_to' => 'Choose an enabled user.']);
            }
            $leads = Lead::with('assignedUser:id,name')->whereKey($data['lead_ids'])
                ->orderBy('id')->lockForUpdate()->get();
            if ($leads->count() !== count($data['lead_ids'])) {
                throw ValidationException::withMessages(['lead_ids' => 'Some selected leads are no longer available. Refresh and select again.']);
            }
            $changed = 0;
            foreach ($leads as $lead) {
                if ((int) $lead->assigned_to === $recipient->id) {
                    continue;
                }
                $this->transferOwnership($lead, $recipient, $actor);
                $changed++;
            }
            return [$recipient, $changed];
        }, 3);

        if ($changed) {
            try {
                $this->notificationService->sendBulkAssignmentNotification($recipient, $changed);
            } catch (\Throwable $error) {
                report($error);
            }
        }
        return response()->json(['success' => true, 'transferred' => $changed,
            'unchanged' => count($data['lead_ids']) - $changed]);
    }

    private function transferOwnership(Lead $lead, ?User $recipient, User $actor): void
    {
        $previousName = $lead->assignedUser?->name ?? 'Unassigned';
        $nextName = $recipient?->name ?? 'Unassigned';
        $lead->assigned_to = $recipient?->id;
        $lead->save();
        \App\Models\LeadTimelineEvent::create([
            'lead_id' => $lead->id,
            'user_id' => $actor->id,
            'user_name' => $actor->name,
            'user_role' => $actor->getRoleNames()->first(),
            'event_type' => 'TRANSFER',
            'message' => "Lead transferred from {$previousName} to {$nextName}",
            'assigned_to_user_id' => $recipient?->id,
        ]);
    }

    public function assign(Request $request, NotificationService $notificationService)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:leads,id',
            'assigned_to' => 'present|nullable|integer|exists:users,id',
        ]);
        [$lead, $changed] = DB::transaction(function () use ($request, $data) {
            $lead = Lead::whereKey($data['id'])->lockForUpdate()->firstOrFail();
            $previousId = $lead->assigned_to;
            $nextId = $data['assigned_to'];
            if ((string) $previousId === (string) $nextId) {
                return [$lead, false];
            }
            $this->transferOwnership($lead, $nextId ? User::findOrFail($nextId) : null, $request->user());
            $lead->unsetRelation('assignedUser');
            return [$lead, true];
        });
        if ($changed && $lead->assigned_to) {
            try {
                $notificationService->sendLeadAssignedNotification($lead->assigned_to, $lead);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        return response()->json(['success' => true, 'message' => 'Lead assignment updated.', 'data' => $lead]);
    }

	public function updateDetails(Request $request, NotificationService $notificationService, LeadEnumOptions $enums)
    {
        try { 
			$validatedId = $request->validate([
				'id' => 'required|integer|exists:leads,id',
			]);
			$lead = Lead::findOrFail($validatedId['id']);

            $user = $request->user();
            if (
                !$user->canViewAllLeads() &&
                (string) $lead->assigned_to !== (string) $user->id
            ) {
                return response()->json([
                    'success' => false,
                    'message' => 'Lead not found.'
                ], 404);
            }

			$availableColumns = array_flip(Schema::getColumnListing('leads'));
			$fieldRules = [
				'name' => 'required|string|max:255',
				'phone' => 'nullable|string|max:20',
				'email' => 'nullable|email|max:255',
				'message' => 'nullable|string',
				'external_id' => 'nullable|integer',
				'status' => 'nullable|string|max:255',
				'type' => 'nullable|string|max:255',
				'assigned_to' => $request->user()->hasRole('super-admin', 'web')
					? 'nullable|integer|exists:users,id'
					: 'nullable',
				'follow_up_date' => 'nullable|date',
				'notes' => 'nullable|string',
				'visit_status' => 'nullable|string|max:255',
				'visit_date' => 'nullable|date',
				'sub_response_id' => 'nullable|integer|exists:sub_responses,id',
				'project_id' => 'nullable|integer|exists:projects,id',
				'deactivate_reason' => 'nullable|string|max:255',
				'inventory' => 'nullable|string|max:255',
				'budget_min' => 'nullable|numeric|min:0',
				'budget_max' => 'nullable|numeric|min:0|gte:budget_min',
				'remarks' => 'nullable|string',
				'source_page_id' => 'nullable|string|max:255',
				'source_page_name' => 'nullable|string|max:255',
				'source_form_id' => 'nullable|string|max:255',
				'source_form_name' => 'nullable|string|max:255',
				'campaign_id' => 'nullable|string|max:255',
				'campaign_name' => 'nullable|string|max:255',
				'adset_id' => 'nullable|string|max:255',
				'adset_name' => 'nullable|string|max:255',
				'ad_id' => 'nullable|string|max:255',
				'ad_name' => 'nullable|string|max:255',
				'purchase_timeline' => 'nullable|string|max:255',
				'site_visit_preference' => 'nullable|string|max:255',
				'funding_method' => 'nullable|string|max:255',
				'source_submitted_at' => 'nullable|date',
			];
			$fieldRules = array_diff_key($fieldRules, array_flip(self::READ_ONLY_LEAD_FIELDS));
            foreach (['status', 'type', 'visit_status', 'source_website', 'inventory'] as $field) {
                $fieldRules[$field] = ['nullable', 'string', Rule::in([...$enums->values($field), $lead->getRawOriginal($field)])];
            }
            $isDeactive = ($request->input('status') ?? $lead->status) === 'deactive';
            $fieldRules['deactivate_reason'] = [$isDeactive ? 'required' : 'nullable', 'string', $enums->rule('deactivate_reason')];
            $rules = array_intersect_key($fieldRules, $availableColumns);
			$validated = $request->validate([
				'id' => 'required|integer|exists:leads,id',
				...$rules,
			]);

            $oldStatus = $lead->status;
            $oldAssignedUserId = $lead->assigned_to;

            $assignedUserId = array_key_exists('assigned_to', $validated) ? $validated['assigned_to'] : $oldAssignedUserId;
			if (!$user->hasRole('super-admin', 'web')) {
				$assignedUserId = $user->id;
			}

			foreach (self::EDITABLE_LEAD_FIELDS as $field) {
				if (array_key_exists($field, $validated) && isset($availableColumns[$field])) {
					$lead->setAttribute(
						$field,
						$field === 'assigned_to' ? $assignedUserId : $validated[$field]
					);
				}
			}

            if (!$isDeactive) $lead->deactivate_reason = null;
            $lead->assigned_to = $assignedUserId;

            DB::transaction(function () use ($lead, $oldAssignedUserId, $assignedUserId, $user) {
                $lead->save();
                if ((string) $oldAssignedUserId !== (string) $assignedUserId) {
                    $oldName = User::find($oldAssignedUserId)?->name ?? 'Unassigned';
                    $newName = User::find($assignedUserId)?->name ?? 'Unassigned';
                    \App\Models\LeadTimelineEvent::create([
                        'lead_id' => $lead->id, 'user_id' => $user->id, 'user_name' => $user->name,
                        'user_role' => $user->getRoleNames()->first(), 'event_type' => 'TRANSFER',
                        'message' => "Lead transferred from {$oldName} to {$newName}",
                        'assigned_to_user_id' => $assignedUserId,
                    ]);
                }
            });

            
            // ASSIGNMENT NOTIFICATION
            if (!empty($assignedUserId) && (string)$oldAssignedUserId !== (string)$assignedUserId) {
                try {
                    $notificationService->sendLeadAssignedNotification($assignedUserId, $lead);
                } catch (\Exception $e) {
                    \Log::error('Assignment Notification Error', [
                        'error' => $e->getMessage()
                    ]);
                }
            }

           //admin notification
            if (!$user->hasCrmPermission('edit.lead') && $oldStatus !== $lead->status) {
				try {
					$notificationService->sendLeadStatusUpdateNotification($lead, $oldStatus);
				} catch (\Exception $e) {
					\Log::error('Super Admin Notification Error', [
						'error' => $e->getMessage()
					]);
				}
			}

            return response()->json([
                'success' => true,
                'message' => 'Lead updated successfully.',
                'data'    => $lead
            ], 200);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors'  => $e->errors()
            ], 422);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong while updating the lead.',
                'error'   => $e->getMessage()
            ], 500);
        }
    }
	
	public function store(Request $request, NotificationService $notificationService, LeadEnumOptions $enums)
	{
		try { 
            $validated = $request->validate([
				'name'           => 'required|string|max:255',
				'phone'          => 'required|string|max:20',
				'email'          => 'nullable|email|max:255',
				'message'        => 'nullable|string',
                'source_page_name' => 'nullable|string|max:255',
				'source_website' => ['required', 'string', $enums->rule('source_website')],
				'status' => ['nullable', 'string', $enums->rule('status')],
				'type' => ['nullable', 'string', $enums->rule('type')],
				'assigned_to' => $request->user()->hasRole('super-admin', 'web')
					? 'nullable|integer|exists:users,id'
					: 'nullable',
				'follow_up_date' => 'nullable|date',
				'notes' => 'nullable|string',
                'deactivate_reason' => ['required_if:status,deactive', 'nullable', 'string', $enums->rule('deactivate_reason')],
                'visit_status' => ['nullable', 'string', $enums->rule('visit_status')],
                'visit_date' => 'nullable|date',
                'inventory' => ['nullable', 'string', $enums->rule('inventory')],
                'project_id' => 'nullable|integer|exists:projects,id',
                'budget_min' => 'nullable|numeric|min:0',
                'budget_max' => 'nullable|numeric|min:0|gte:budget_min',
			]);

			$assignedUserId = $validated['assigned_to'] ?? null;
			if ($assignedUserId && !is_numeric($assignedUserId)) {
				$assignedUserId = base64_decode($assignedUserId);
			}
			if (!$request->user()->hasRole('super-admin', 'web')) {
				$assignedUserId = $request->user()->id;
			}

			$lead = new Lead();
			$lead->name = $validated['name'];
			$lead->phone = $validated['phone'];
			$lead->email = $validated['email'] ?? null;
			$lead->message = $validated['message'] ?? null;
            $lead->source_page_name = $validated['source_page_name'] ?? null;
			$lead->source_website = $validated['source_website'];
			$lead->status = $validated['status'] ?? 'active';
            $lead->deactivate_reason = $lead->status === 'deactive' ? ($validated['deactivate_reason'] ?? null) : null;
			// $lead->type = $validated['type'] ?? 'hot';
			//added
			
$lead->type = !empty($validated['type']) ? $validated['type'] : 'cold';

			$lead->assigned_to = $assignedUserId;
			$lead->follow_up_date = $validated['follow_up_date'] ?? null;
			$lead->notes = $validated['notes'] ?? null;

            $lead->project_id = $validated['project_id'] ?? null;
            $lead->fill(collect($validated)->only(['visit_status', 'visit_date', 'inventory', 'budget_min', 'budget_max'])->all());
            $lead->save();

			// Send assignment notification.
			if (!empty($assignedUserId)) {
				try {
					$notificationService->sendLeadAssignedNotification($assignedUserId, $lead);
				} catch (\Exception $e) {
					\Log::error('Notification error', [
						'error' => $e->getMessage()
					]);
				}
			}

			return response()->json([
				'status' => true,
				'message' => 'Lead created successfully',
				'data'    => $lead
			], 200);

		} catch (ValidationException $e) {
			return response()->json([
				'status' => false,
				'message' => 'Validation failed.',
				'errors'  => $e->errors()
			], 422);

		} catch (\Exception $e) {
			return response()->json([
				'status' => false,
				'message' => 'Something went wrong while creating the lead.',
				'error'   => $e->getMessage()
			], 500);
		}
	}

	public function import(Request $request, LeadEnumOptions $enums, NotificationService $notificationService)
	{
		$validated = $request->validate([
			'file' => 'required|file|mimes:csv,txt,xlsx|max:10240',
			'source_website' => ['nullable', 'string', $enums->rule('source_website')],
		]);

		try {
			$file = $request->file('file');
			$sourceWebsite = $validated['source_website'] ?? 'Manual';
			$import = new AdminLeadsImport(
				$enums,
				$sourceWebsite,
				strtolower($file->getClientOriginalExtension()) === 'xlsx',
				$this->importAssignees($request->user()),
			);
			DB::transaction(fn () => Excel::import($import, $file));

			$warnings = [];
			foreach ($import->duplicateLeads as $row => $duplicateLead) {
				$warnings[] = [
					'row' => $row,
					'message' => "A lead with phone number {$duplicateLead->phone} already exists.",
					'lead_url' => route('lead-management.index', ['open_lead' => $duplicateLead->id]),
				];
			}

			$skippedDuplicates = count($warnings);
			if ($skippedDuplicates > 0) {
				try {
					$notificationService->sendToRole('super-admin', [
						'title' => 'Duplicate leads skipped during import',
						'message' => "The {$sourceWebsite} import added {$import->addedCount} and skipped {$skippedDuplicates} duplicate lead rows.",
						'type' => 'DUPLICATE_LEAD',
						'data' => [
							'added' => (string) $import->addedCount,
							'skipped_duplicates' => (string) $skippedDuplicates,
						],
					]);
				} catch (\Throwable $e) {
					report($e);
				}
			}

			$errors = [];
			foreach ($import->rowErrors as $row => $messages) {
				$errors[] = ['row' => $row, 'message' => implode(' ', $messages)];
			}

			return response()->json([
				'status' => true,
				'message' => 'File processed successfully.',
				'added' => $import->addedCount,
				'skipped_duplicates' => $skippedDuplicates,
				'error_count' => count($errors),
				'errors' => $errors,
				'warnings' => $warnings,
			]);
		} catch (ValidationException $e) {
			return response()->json([
				'status' => false,
				'message' => $e->errors()['file'][0] ?? 'The uploaded file contains invalid data.',
				'errors' => $e->errors(),
			], 422);
		} catch (\Throwable $e) {
			\Log::error('Admin lead import failed', [
				'error' => $e->getMessage(),
				'user_id' => $request->user()?->id,
			]);

			return response()->json([
				'status' => false,
				'message' => 'Could not import the file. No leads were imported.',
			], 500);
		}
	}

	public function downloadImportTemplate(Request $request, LeadImportTemplate $template, LeadEnumOptions $enums)
	{
        if ($request->query('format') === 'xlsx') {
            $assignees = $this->importAssignees($request->user());
            return response()->streamDownload(function () use ($template, $enums, $assignees): void {
                $workbook = $template->workbook($enums, $assignees);
                (new Xlsx($workbook))->save('php://output');
            }, 'lead-import-template.xlsx', [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        }

		return response()->download(resource_path('templates/lead-import-template.csv'), 'lead-import-template.csv', [
			'Content-Type' => 'text/csv; charset=UTF-8',
		]);
	}
	
	
}
