<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\BaseController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Models\Lead;
use App\Models\LeadResponse;
use App\Models\Target;
use App\Models\LeadTimelineEvent;
use App\Models\User;
use App\Models\SubResponse;
use Carbon\Carbon;
use App\Services\DashboardMetrics;
use App\Services\LeadEnumOptions;
use App\Services\LeadService;
use App\Http\Resources\LeadResource;
use App\Models\Notification;
use App\Services\NotificationService; 
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator; 
use Illuminate\Support\Facades\Artisan; 
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LeadController extends BaseController
{
	protected $leadService;
	protected $notificationService; 

    public function __construct(
    LeadService $leadService,
    NotificationService $notificationService
	){
		$this->leadService = $leadService;
		$this->notificationService = $notificationService;
	}
	
	/** Ids from project_id or project_ids[]; empty when the list is not filtered by project. */
	private function projectFilter(Request $request): array
	{
		$filters = $request->validate([
			'project_id' => 'nullable|integer|min:1|prohibits:project_ids',
			'project_ids' => 'sometimes|array|min:1',
			'project_ids.*' => 'required|integer|min:1|distinct',
		]);

		return $filters['project_ids'] ?? array_filter([$filters['project_id'] ?? null]);
	}

	//get leads 
    public function getLeads(Request $request): JsonResponse
	{
		$this->acceptLegacyLeadSource($request);
		$request->validate([
			'source_website' => 'nullable|string|max:255',
			'visit_status' => 'nullable|string|max:255',
		]);
		$projectIds = $this->projectFilter($request);

		try {
			$user_id = $request->user_id;
			$user = $request->user('api');

			$perPage = $request->get('per_page', 10); 

			$type = $request->get('type');	// hot, cold, warm,ready-to-buy
            	 	
			$status = $request->get('status'); // new, active, etc
			$startDate = $request->get('start_date');   
            $endDate = $request->get('end_date'); 
			$query = $this->leadService->getLeads($request)
				->when($projectIds, fn ($query) => $query->forProjects($projectIds));
			if ($request->input('attention') === 'overdue') {
				$query->forFollowUpMonitor('overdue', now());
			}

			if ($request->filled('source_website')) {
				$query->forLeadSource($request->input('source_website'));
			}
			if ($request->filled('visit_status')) {
				$query->where('visit_status', $request->input('visit_status'));
			}

			// Type filter
			if (!empty($type)) {
				$query->where('type', $type);
			}

			// Status filter 
			if (!empty($status)) {
              $query->where('status', $status);
            }
			
			if ($user && !$user->canViewAllLeads()) {
				$query->where('assigned_to', $user->id)->where('status', '!=', 'deactive');
			}
			if (!empty($startDate) && !empty($endDate)) {
				$query->whereBetween('created_at', [
					$startDate . ' 00:00:00',
					$endDate . ' 23:59:59'
				]);
			} 
		    if ($user_id) {
				$query->where('assigned_to', $user_id); 
			}
			
			if ( isset($request->is_unassigned) && $request->is_unassigned == true ) {
				$query = $query->whereNull('assigned_to');
			} 
			
			if ( isset($request->page_name)) {
				// dd($request->page_name);
				$query = $request->page_name === '__empty__'
					? $query->where(fn ($blank) => $blank->whereNull('project_name')->orWhere('project_name', ''))
					: $query->where('project_name', $request->page_name);
			} 
		

			// Count
			$totalCount = (clone $query)->count();

			//  Pagination
			$leads = $query->latest()->paginate($perPage);
			
			// dd($leads);

			return response()->json([
				'status' => true,
				'message' => $status === 'active' 
					? 'Active leads list' 
					: 'Leads list',

				'data' => [
					'leads' => LeadResource::collection($leads),
					'total_leads' => $totalCount,
					'current_page' => $leads->currentPage(),
					'last_page' => $leads->lastPage(),
					'per_page' => $leads->perPage(),
				]
			]);

		} catch (\Exception $e) {

			return response()->json([
				'status' => false,
				'message' => 'Something went wrong',
				'error' => $e->getMessage()
			], 500);
		}
	}	
	
    //	store leads from whitehat and 360
	public function storeLead(Request $request, NotificationService $notificationService ): JsonResponse
	{
		if (!config('services.erp.key') || $request->header('x-api-key') !== config('services.erp.key')) {
			return response()->json([
				'status' => false,
				'message' => 'Unauthorized'
			], 401);
		}
		\Log::info('Lead API Hit', $request->all());
		try {
			$request->validate([ 
				'source_website' => 'required|string',
				'name' => 'required|string',
				'phone' => 'nullable|string',
				'email' => 'nullable|email',
				'external_id' => 'nullable|integer',
				'project_name' => 'nullable|string|max:255',
				// Websites post the page under different names, as a name or a full link.
				'source_page_name' => 'nullable|string|max:2048',
				'source_page' => 'nullable|string|max:2048',
				'submittedVia' => 'nullable|string|max:2048',
				'meta_app_name' => 'nullable|string|max:255',
				'message' => 'nullable|string',
			]);

			$data = $request->all();

			$lead = null;
			if (!empty($data['external_id'])) {
				$lead = Lead::where('source_website', $data['source_website'])
					->where('external_id', $data['external_id'])
					->first();
			}

			if (!$lead && !empty($data['phone'])) {
				$duplicateLead = Lead::where('source_website', $data['source_website'])
					->where('phone', $data['phone'])
					->where('created_at', '>=', now()->subMonth())
					->first();

				if ($duplicateLead) {
					$notificationService->sendToRole('super-admin', [
						'title' => 'Duplicate Lead Detected From ' . ucfirst(pathinfo($data['source_website'], PATHINFO_FILENAME)),
						'message' => "Lead '{$duplicateLead->name}' already exists in the system. Please review and reassign if required.",
						'type' => 'DUPLICATE_LEAD',
						'data' => [
							'leadId' => (string) $duplicateLead->id,
							'leadName' => (string) $duplicateLead->name,
							'phone' => (string) $duplicateLead->phone,
						],
					]);

					\Log::info('DUPLICATE CHECK RESULT', [
						'external_id' => $data['external_id'] ?? null,
						'existing_id' => $duplicateLead->id,
					]);

					return response()->json([
						'status' => false,
						'message' => 'Lead already exists. Notification sent to Super Admin.',
						'lead_id' => $duplicateLead->id,
					], 409);
				}
			}

			$isNewLead = !$lead;
			if (!$lead) {
				$lead = new Lead();
				$lead->status = 'active';
				$lead->type = 'cold';
			}

			// Manual safe assignment
			$lead->external_id = $data['external_id'] ?? $lead->external_id;
			$lead->source_website = $data['source_website'];
			$message = $data['message'] ?? $lead->message;
			$lead->project_name = Lead::resolveSourcePageName(
				$message,
				$data['source_website'],
				Lead::projectNameFromPage($data['project_name'] ?? $data['source_page_name']
					?? $data['source_page'] ?? $data['submittedVia'] ?? null) ?? $lead->project_name
			);
			$lead->meta_app_name = $data['meta_app_name'] ?? $lead->meta_app_name;
			$lead->name = $data['name'] ?? $lead->name;
			$lead->phone = $data['phone'] ?? $lead->phone;
			$lead->email = $data['email'] ?? $lead->email;
			$lead->message = $message;
			if (auth()->check()) {
				$lead->created_by = auth()->id();
			}
			\Log::info('ATTEMPTING DATABASE INSERT', [
				'database' => $lead->getConnection()->getDatabaseName(),
				'external_id' => $lead->external_id,
				'source_website' => $lead->source_website,
			]);

			$lead->save();

			\Log::info('DATABASE INSERT SUCCESS', [
				'lead_id' => $lead->id,
			]);

			if ($isNewLead) {
				$notificationService->sendToRole('super-admin', [
					'title' => 'Effecient Lead Detected From ' . ucfirst(pathinfo($lead->source_website, PATHINFO_FILENAME)),
					'message' => "Lead from '{$lead->name}' with mobile No- '{$lead->phone}' has been detected in the system. Please review and follow the lead.",
					'type' => 'LEAD_REMINDER',
					'data' => [
						'leadId' => (string) $lead->id,
						'leadName' => (string) $lead->name,
						'phone' => (string) $lead->phone, 
					]
				]); 
			}
            
			return $this->sendResponse('Lead stored successfully', $lead);

		} catch (ValidationException $e) {
			return $this->sendError('Validation failed', $e->errors(), 422);
		} catch (\Exception $e) {
			\Log::error('LEAD STORE FAILED', [
				'error' => $e->getMessage(),
				'file' => $e->getFile(),
				'line' => $e->getLine(),
				'trace' => $e->getTraceAsString()
			]);

			return $this->sendError(
				'Failed to store lead',
				$e->getMessage(),
				500
			);
		}
	}
	
	//assign leads to a user
	public function assignLead(Request $request, NotificationService $notificationService)
	{
        if ($request->route('leadId') !== null) {
            $request->merge(['lead_id' => $request->route('leadId')]);
        }
        $validated = $request->validate([
            'lead_id' => 'required|exists:leads,id',
            'assigned_to' => 'required|exists:users,id',
        ]);

        $actor = $request->user('api');
        $lead = Lead::findOrFail($validated['lead_id']);
        if (! $actor->canViewAllLeads() && (string) $lead->assigned_to !== (string) $actor->id) {
            abort(404);
        }

        $oldAssignedUserId = $lead->assigned_to;
        $assignedUserId = $validated['assigned_to'];
        $lead->transferTo(User::findOrFail($assignedUserId), $actor);

        if ((string) $oldAssignedUserId !== (string) $assignedUserId) {
            try {
                $notificationService->sendLeadAssignedNotification($assignedUserId, $lead);
            } catch (\Throwable $e) {
                \Log::error('Notification error', [
                    'lead_id' => $lead->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'status' => true,
            'message' => 'Lead assigned successfully',
            'data' => new LeadResource($lead),
        ]);
	}
	
	//for update status
    public function updateLeadStatus(Request $request, $id, NotificationService $notificationService)
	{
		$this->acceptLegacyLeadSource($request);
			   
			try {
				return DB::transaction(function () use ($request, $id) {
					$user = $request->user('api');
				
					$lead = Lead::lockForUpdate()->find($id);

					if (!$lead) {
						return response()->json([
							'status' => false,
							'message' => 'Lead not found'
						], 404);
					}

					if (
						!$user->canViewAllLeads() &&
						(string) $lead->assigned_to !== (string) $user->id
					) {
						return response()->json([
							'status' => false,
							'message' => 'Lead not found'
						], 404);
					}
                
					// Booked leads keep their status.
					if (
						$lead->status === 'booked' &&
						$request->has('status') &&
						$request->status !== 'booked'
					) {
						return response()->json([
							'status' => false,
							'message' => 'Booked lead status cannot be changed.'
						], 403);
					}
				
					if (!$request->has('project_id') && $request->has('projectId')) {
						$request->merge(['project_id' => $request->input('projectId')]);
					}
					// Apps send the current project back with other edits; that is not a change.
					$projectChanged = $request->has('project_id') && $request->input('project_id') != $lead->project_id;

					// Validation
					$validator = Validator::make($request->all(), [
						'project_id' => ['sometimes', 'nullable', 'integer', ...($projectChanged ? [$user->leadProjectRule()] : [])],
						'visitStatus' => ['sometimes', 'string', app(LeadEnumOptions::class)->rule('visit_status')],
						'visitDate'   => [
							'required_if:visitStatus,scheduled,re-visit-plan',
							...($request->has('visitStatus') || $request->has('visitDate')
								? Lead::visitDateRules($request->input('visitStatus', $lead->visit_status))
								: ['nullable', 'date']),
						],

						'status' => ['sometimes', 'string', app(LeadEnumOptions::class)->rule('status')],
						'type'   => ['sometimes', 'string', app(LeadEnumOptions::class)->rule('type')],

						'note'   => 'required|nullable|string',

						'deactivate_reason' => ['sometimes', 'nullable', 'string', app(LeadEnumOptions::class)->rule('deactivate_reason')],

						'source_website' => ['sometimes', 'nullable', 'string', Rule::in([
							...app(LeadEnumOptions::class)->values('source_website'),
							$lead->source_website,
						])],
						'budget.min' => 'sometimes|nullable|numeric|min:0',
						'budget.max' => 'sometimes|nullable|numeric|gte:budget.min',

						'inventory' => ['sometimes', 'nullable', 'string', app(LeadEnumOptions::class)->rule('inventory')],
						'follow_up_date' => 'sometimes|nullable|date',
						'remarks' => 'nullable|string|required_if:status,follow_up_complete',
						'sub_response_id' => 'nullable|exists:sub_responses,id',
					
					], Lead::visitDateMessages('visitDate'));

					if ($validator->fails()) {
						return response()->json([
							'status' => false,
							'message' => 'Validation error',
							'errors' => $validator->errors()
						], 422);
					}

					if ($request->has('visitStatus')) {
						$lead->visit_status = $request->visitStatus;

						if ($request->visitStatus === 'not_scheduled') {
							$lead->visit_date = null;
						}
					}

					if ($request->has('visitDate')) {
						$lead->visit_date = $request->visitDate;
					}

					if ($request->has('status')) {
						$lead->status = $request->status;
					}

					if ($request->has('follow_up_date') || $lead->isDirty('status')) {
						$lead->follow_up_date = $request->input('follow_up_date');
					}


					if ($request->has('status') && $request->status === 'deactive') {
						$lead->deactivate_reason = $request->deactivate_reason;
					} elseif ($request->has('status')) {
						$lead->deactivate_reason = null;
					}

					if ($request->has('type')) {
						$lead->type = $request->type;
					}

					if ($projectChanged) {
						$lead->project_name = $request->filled('project_id')
							? app(\App\Services\LeadProjects::class)->nameFor($request->integer('project_id'))
							: null;
					}

					if ($request->has('source_website')) {
						$lead->source_website = $request->source_website;
					}

					if ($request->has('budget')) {
						$lead->budget_min = $request->input('budget.min');
						$lead->budget_max = $request->input('budget.max');
					}

					if ($request->has('inventory')) {
						$lead->inventory = $request->inventory;
					}

					if ($request->has('remarks')) {
						$lead->remarks = $request->remarks;
					}
					if ($request->filled('sub_response_id')) {
						$lead->sub_response_id = $request->sub_response_id;
					}

					$changes = [];

					if ($lead->isDirty('status')) {
						$changes[] = "Status changed from {$lead->getOriginal('status')} to {$lead->status}";
					}

					if ($lead->isDirty(['visit_status', 'visit_date'])) {
						$visitStatus = $lead->visit_status === null
							? 'N/A'
							: LeadEnumOptions::label('visit_status', $lead->visit_status);
						$changes[] = "Visit status updated to {$visitStatus}"
							. ($lead->visit_date ? ' on '.$lead->visit_date->format('Y-m-d H:i') : '');
					}

					if ($lead->isDirty('type')) {
						$changes[] = "Lead type changed from {$lead->getOriginal('type')} to {$lead->type}";
					}


					$followUpChanged = $lead->isDirty('follow_up_date');
					if ($followUpChanged) {
						$changes[] = $lead->follow_up_date
							? "Follow-up scheduled for {$lead->follow_up_date}"
							: 'Follow-up cleared';
					}

					if ($lead->isDirty(['budget_min', 'budget_max'])) {
						$changes[] = 'Budget updated to '.($lead->budget_min ?? 'N/A').' - '.($lead->budget_max ?? 'N/A');
					}

					foreach ([
						'project_name' => 'Project',
						'source_website' => 'Lead source',
						'inventory' => 'Inventory',
						'remarks' => 'Remarks',
						'sub_response_id' => 'Sub-response',
						'deactivate_reason' => 'Deactivation reason',
					] as $field => $label) {
						if ($lead->isDirty($field)) {
							$changes[] = $label.': '.($lead->getOriginal($field) ?? 'N/A').' to '.($lead->{$field} ?? 'N/A');
						}
					}

					$lead->updated_by = $user->id;
					$lead->save();

					$leadResponse = null;
					if ($request->filled('note')) {
						$leadResponse = LeadResponse::create([
							'lead_id' => $lead->id,
							'user_id' => $user->id,
							'note' => $request->note,
						]);

						$changes[] = "Note: {$request->note}";
					}

					if ($changes !== []) {
						LeadTimelineEvent::create([
							'lead_id' => $lead->id,
							'user_id' => $user->id,
							'user_name' => $user->name,
							'user_role' => $user->getRoleNames()->first(),
							'event_type' => 'STATUS',
							'lead_response_id' => $leadResponse?->id,
							'follow_up_date' => $followUpChanged ? $lead->follow_up_date : null,
							'message' => implode("\n", $changes),
						]);
					}

					return response()->json([
						'status' => true,
						'message' => 'Lead updated successfully',
						'data' => new LeadResource($lead)
					], 200);
				});

			} catch (\Exception $e) {
				return response()->json([
					'status' => false,
					'message' => 'Something went wrong',
					'error' => $e->getMessage()
				], 500);
			}
	}   

	public function getLeadOptions(LeadEnumOptions $enums): JsonResponse
	{
		$data = [];
		foreach (config('lead-enums') as $field => $definition) {
			$data[$field] = [
				'description' => $definition['description'],
				'options' => $field === 'status' ? $this->statusOptions($enums) : $enums->options($field),
			];
		}

		$data['lead_source'] = $data['source_website'];
        // Names come from leads, so only a signed-in user gets them.
        if ($user = auth('api')->user()) {
            $data['project_name'] = [
                'description' => 'Project Name',
                'options' => app(\App\Services\LeadProjects::class)->options($user),
            ];
        }

		return response()->json(['success' => true, 'data' => $data]);
	}

	public function getStatusList(Request $request, LeadEnumOptions $options): JsonResponse
	{
		$filters = $request->validate(['type' => 'nullable|in:follow_up']);
		$formattedStatus = $this->statusOptions($options);

		if (($filters['type'] ?? null) === 'follow_up') {
			$formattedStatus = array_values(array_filter($formattedStatus, fn (array $status) =>
				in_array($status['value'], Lead::FOLLOW_UP_STATUSES, true)
			));
		}

		return response()->json([
			'success' => true,
			'data' => [
				'status' => $formattedStatus
			]
		]);
	}

	private function statusOptions(LeadEnumOptions $enums): array
	{
		return array_values(array_filter(
			$enums->options('status'),
			fn (array $status) => strcasecmp($status['value'], 'visit') !== 0,
		));
	}
	
	private function acceptLegacyLeadSource(Request $request): void
	{
		if (!$request->has('source_website') && $request->has('lead_source')) {
			$request->merge(['source_website' => $request->input('lead_source')]);
		}
	}

	public function getLeadSourceList()
	{
		$formattedSources = app(LeadEnumOptions::class)->options('source_website');

		return response()->json([
			'success' => true,
			'data' => [
				'source_website' => $formattedSources,
				'lead_source' => $formattedSources,
			]
		]);
	}
	
	public function getDeactivateList()
	{
        $options = app(\App\Services\DeactivationReasonService::class)->values();

		$formattedOptions = array_map(function ($option) {
			return [
				'label' => $option,
				'label' => $option
			];
		}, $options);

		return response()->json([
			'success' => true,
			'data' => [
				'options' => $formattedOptions
			]
		]);
	}

	public function getSingleLead($id)
	{
		try {
			$user = auth('api')->user();

            $leadQuery = Lead::with(['leadResponses' => function ($q) use ($user) {
                $q->visibleTo($user)->latest()->take(2);
			}])->whereKey($id);

			// Restrict users without team-wide edit access to their assigned leads.
			if (!$user->canViewAllLeads()) { 
				$leadQuery = $leadQuery->where('assigned_to', $user->id);
			}

			$lead = $leadQuery->first();

			if (!$lead) {
				return response()->json([
					'status' => false,
					'message' => 'Lead not found'
				], 404);
			}

			return response()->json([
				'status' => true,
				'data' => new LeadResource($lead)
			]);

		} catch (\Exception $e) {
			return response()->json([
				'status' => false,
				'message' => 'Something went wrong',
				'error' => $e->getMessage() 
			], 500);
		}
	}
	

	public function createNewLead(Request $request)
	{
		$this->acceptLegacyLeadSource($request);
		$user = $request->user('api');
		$canChooseAssignee = $user->hasRole('super-admin', 'web');
		$validator = Validator::make($request->all(), [
			'name' => 'required|string|max:255',
			'phone' => 'nullable',
			'email' => 'nullable|email',
			'status' => ['nullable', 'string', app(LeadEnumOptions::class)->rule('status')],
			'type' => ['nullable', 'string', app(LeadEnumOptions::class)->rule('type')],

			'assigned_to' => $canChooseAssignee
				? 'sometimes|nullable|integer|exists:users,id'
				: 'exclude',
			'follow_up_date' => 'nullable|date',
			'visit_status' => ['nullable', 'string', app(LeadEnumOptions::class)->rule('visit_status')],
			'visit_date' => Lead::visitDateRules($request->input('visit_status')),
			'project_id' => ['nullable', 'integer', $user->leadProjectRule()],

			'notes' => 'nullable|string',
			'source_website' => ['sometimes', 'nullable', 'string', app(LeadEnumOptions::class)->rule('source_website')],
		], Lead::visitDateMessages('visit_date')); 

		//Validation fail
		if ($validator->fails()) {
			return response()->json([
				'status' => false,
				'message' => $validator->errors()->first(),
				'errors' => $validator->errors()
			], 422);
		}

		// Create lead
		$data = $validator->validated();
		$data['created_by'] = $user->id;
		$data['assigned_to'] = $canChooseAssignee
			? ($data['assigned_to'] ?? null)
			: $user->id;
		// Default to cold when the API does not provide a type.
		$data['type'] = $data['type'] ?? 'cold';
		if (!empty($data['project_id'])) {
			$data['project_name'] = app(\App\Services\LeadProjects::class)->nameFor((int) $data['project_id']);
		}
		unset($data['project_id']);
		$lead = new Lead($data);
		$lead->notes = $data['notes'] ?? null;
		$lead->save();
		if ($request->filled('follow_up_date')) {

			LeadTimelineEvent::create([
				'lead_id' => $lead->id,
				'user_id' => $user->id,
				'user_name' => $user->name,
				'user_role' => $user->getRoleNames()->first(),
				'event_type' => 'FOLLOW_UP',
				'follow_up_date' => $request->follow_up_date,
			]);
		}

		return response()->json([
			'status' => true,
			'message' => 'Lead created successfully',
			'data' => new LeadResource($lead)
		]);
	}
	
	public function shuffleLeads(Request $request, NotificationService $notificationService)
	{
		$validated = $request->validate([
			'lead_ids'     => 'required|array',
			'lead_ids.*'   => 'exists:leads,id',
			'assigned_to'  => 'required|exists:users,id',
		]);

		try {
			$user = $request->user('api');
			$leadIds = $validated['lead_ids'];
			$assignedUserId = $validated['assigned_to'];
            $assignedUser = User::findOrFail($assignedUserId);

			// Get leads
			$leads = Lead::whereIn('id', $leadIds)->get();

			if (
				!$user->canViewAllLeads() &&
				$leads->contains(fn (Lead $lead) => (string) $lead->assigned_to !== (string) $user->id)
			) {
				return response()->json([
					'status' => false,
					'message' => 'Lead not found'
				], 404);
			}

			$updatedLeads = [];

			foreach ($leads as $lead) {
				$oldAssignedUserId = $lead->assigned_to;
                $lead->transferTo($assignedUser, $user);
				$updatedLeads[] = $lead;

				// Send notification only if changed
				if ((string)$oldAssignedUserId !== (string)$assignedUserId) {
					try {
						$notificationService->sendLeadAssignedNotification($assignedUserId, $lead);
					} catch (\Exception $e) {
						\Log::error('Notification error', [
							'lead_id' => $lead->id,
							'error'   => $e->getMessage()
						]);
					}
				}
			}

			return response()->json([
				'status'  => true,
				'message' => 'Leads transfered successfully',
				'data'    => LeadResource::collection($updatedLeads)
			]);

		} catch (\Exception $e) {
			return response()->json([
				'status'  => false,
				'message' => 'Something went wrong',
				'error'   => $e->getMessage()
			], 500);
		}
	}
	
	public function triggerReminder()
	{
		Artisan::call('crm:lead-reminder');

		return response()->json([
			'status' => true,
			'message' => 'Reminder job executed successfully'
		]);
	}
	
	
	//team and personal target views
	public function weeklyVisitTarget(Request $request)
	{
		try {
			$user = auth()->user();
			$today = Carbon::now();

			// Base target query
			$targetQuery = Target::with('user')
				->where('status', 'active')
				->whereDate('start_day', '<=', $today)
				->whereDate('end_day', '>=', $today);

			// Users without team-wide lead access see only their own targets.
			$canViewTeam = $user->canViewAllLeads();
			if (!$canViewTeam) {
				$targetQuery->where('user_id', $user->id);
			}

			$targets = $targetQuery->get();

			if ($targets->isEmpty()) {
				return response()->json([
					'status' => false,
					'message' => 'No active target found'
				]);
			}

			$data = [];
			$totalTarget = 0;
			$totalDone = 0;

			foreach ($targets as $target) {

				$start = Carbon::parse($target->start_day)->startOfDay();
				$end   = Carbon::parse($target->end_day)->endOfDay();

				$leadQuery = Lead::whereBetween('visit_date', [$start, $end])
					->where('assigned_to', $target->user_id)
					->whereNotNull('visit_date');

				$completed = (clone $leadQuery)
					->where('visit_status', 'visited')
					->count();

				$targetValue = $target->site_visited ?? 0;

				$progress = $targetValue > 0
					? round(($completed / $targetValue) * 100, 2)
					: 0;

				$data[] = [
					'user_id' => $target->user_id,
					'user_name' => $target->user?->name,

					'target' => $targetValue,
					'completed_visits' => $completed,
					'remaining' => max(0, $targetValue - $completed),
					'progress' => $progress . '%'
				];

				$totalTarget += $targetValue;
				$totalDone += $completed;
			}

			// Team response
			if ($canViewTeam) {

				$overall = $totalTarget > 0
					? round(($totalDone / $totalTarget) * 100, 2)
					: 0;

				return response()->json([
					'status' => true,
					'scope' => 'team',
					'role' => 'super-admin',
					'summary' => [
						'total_target' => $totalTarget,
						'total_done' => $totalDone,
						'progress' => $overall . '%'
					],
					'data' => $data
				]);
			}

			// Keep the legacy response discriminator while clients migrate to scope.
			return response()->json([
				'status' => true,
				'scope' => 'self',
				'role' => 'salesperson',
				'data' => $data[0] ?? null
			]);

		} catch (\Exception $e) {
			return response()->json([
				'status' => false,
				'message' => 'Something went wrong',
				'error' => $e->getMessage()
			], 500);
		}
	}
	
	
	//team and personal target views
	public function weeklyBookingTarget(Request $request)
	{
		try {
			$user = auth()->user();
			$today = Carbon::now();

			$targetQuery = Target::with('user')
				->where('status', 'active')
				->whereDate('start_day', '<=', $today)
				->whereDate('end_day', '>=', $today);

			$canViewTeam = $user->canViewAllLeads();
			if (!$canViewTeam) {
				$targetQuery->where('user_id', $user->id);
			}

			$targets = $targetQuery->get();

			if ($targets->isEmpty()) {
				return response()->json([
					'status' => false,
					'message' => 'No active target found'
				]);
			}

			$data = [];
			$totalTarget = 0;
			$totalDone = 0;

			foreach ($targets as $target) {

				$start = Carbon::parse($target->start_day)->startOfDay();
				$end   = Carbon::parse($target->end_day)->endOfDay();

				$leadQuery = Lead::whereBetween('created_at', [$start, $end])
					->where('assigned_to', $target->user_id);

				$done = (clone $leadQuery)
					->where('status', 'booked')
					->count();

				$targetValue = $target->booking_set ?? 0;

				$progress = $targetValue > 0
					? round(($done / $targetValue) * 100, 2)
					: 0;

				$data[] = [
					'user_id' => $target->user_id,
					'user_name' => $target->user?->name,

					'target' => $targetValue,
					'bookings_done' => $done,
					'remaining' => max(0, $targetValue - $done),
					'progress' => $progress . '%'
				];

				$totalTarget += $targetValue;
				$totalDone += $done;
			}

			// Team response
			if ($canViewTeam) {

				$overall = $totalTarget > 0
					? round(($totalDone / $totalTarget) * 100, 2)
					: 0;

				return response()->json([
					'status' => true,
					'scope' => 'team',
					'role' => 'super-admin',
					'summary' => [
						'total_target' => $totalTarget,
						'total_done' => $totalDone,
						'progress' => $overall . '%'
					],
					'data' => $data
				]);
			}

			// Keep the legacy response discriminator while clients migrate to scope.
			return response()->json([
				'status' => true,
				'scope' => 'self',
				'role' => 'salesperson',
				'data' => $data[0] ?? null
			]);

		} catch (\Exception $e) {
			return response()->json([
				'status' => false,
				'message' => 'Something went wrong',
				'error' => $e->getMessage()
			], 500);
		}
	}
	
	
	public function performanceRanking(Request $request)
	{
		  
		try {
			$user_id = $request->user_id;
			$authUser = auth()->user();

			$canViewTeam = $authUser->canViewAllLeads();
			$users = $canViewTeam
				? User::whereIn('id', Lead::whereNotNull('assigned_to')
					->distinct()
					->pluck('assigned_to'))
					->get()
				: collect([$authUser]);

			if ($canViewTeam && $user_id) {
				$users = $users->where('id', $user_id);
			}

			$data = [];

			foreach ($users as $user) {

				// Total Leads
				$totalLeads = Lead::where('assigned_to', $user->id)->count();

				// Converted Leads
				$converted = Lead::where('assigned_to', $user->id)
					->where('status', 'booked')
					->count();

				// Conversion Rate
				$conversionRate = $totalLeads > 0
					? round(($converted / $totalLeads) * 100)
					: 0;

				// Follow-up score 
				$totalFollowUps = Lead::where('assigned_to', $user->id)
					->whereIn('status', ['follow_up', 'follow_up_complete'])
					->count();

				$completedFollowUps = Lead::where('assigned_to', $user->id)
					->where('status', 'follow_up_complete')
					->count();

				$followUpScore = $totalFollowUps > 0
					? round(($completedFollowUps / $totalFollowUps) * 100)
					: 0;

				// Final Performance Score 
				$performanceScore = round(($conversionRate * 0.6) + ($followUpScore * 0.4));

				$data[] = [
					'user_id' => $user->id,
					'name' => $user->name,

					'total_leads' => $totalLeads,
					'converted' => $converted,
					'conversion_rate' => $conversionRate,
					'performance_score' => $performanceScore
				];
			}

			// Ranking sort
			$data = collect($data)->sortByDesc('performance_score')->values();

			// Add rank
			$data = $data->map(function ($item, $index) {
				$item['rank'] = $index + 1;
				return $item;
			});

			//SUPER ADMIN
			if ($canViewTeam) {

				$totalLeadsAll = collect($data)->sum('total_leads');
				$totalConvertedAll = collect($data)->sum('converted');

				$avgConversion = $totalLeadsAll > 0
					? round(($totalConvertedAll / $totalLeadsAll) * 100)
					: 0;

				return response()->json([
					'status' => true,
					'scope' => 'team',
					'role' => 'super-admin',

					
					'summary' => [
						'total_leads' => $totalLeadsAll,
						'total_converted' => $totalConvertedAll,
						'avg_conversion' => $avgConversion
					],

					
					'data' => $data
				]);
			}

			return response()->json([
				'status' => true,
				'scope' => 'self',
				'role' => 'salesperson',
				'data' => $data->firstWhere('user_id', $authUser->id)
			]);

		} catch (\Exception $e) {
			return response()->json([
				'status' => false,
				'message' => $e->getMessage()
			], 500);
		}
	}


	//pipeline health
	public function pipelineHealth(\App\Services\PipelineHealthService $pipeline)
    {
        return response()->json([
            'status' => true,
            'message' => 'Pipeline health fetched successfully',
            'data' => $pipeline->getMetrics(auth()->user()),
        ]);
    }

    //dashboard card
    public function dashboardCards(DashboardMetrics $metrics): JsonResponse
    {
        $user = auth()->user();
        $summary = $metrics->forUser($user, now());
        $cards = array_column($summary['cards'], 'value', 'key');
        $cards['unassigned_leads'] ??= 0;

        // Older clients display average pending and completed follow-ups per agent.
        $agents = $user->canViewAllLeads()
            ? Lead::whereNotNull('assigned_to')->distinct()->count('assigned_to')
            : 1;
        $followUps = collect($summary['follow_up_counts'])->whereIn('status', ['follow_up', 'follow_up_complete']);
        $cards['followup_percentage'] = $agents ? round($followUps->sum('count') / $agents) : 0;

        return response()->json(['status' => true, 'data' => $cards]);
    }

    //followup leads
    public function getFollowUp(Request $request, LeadEnumOptions $options): JsonResponse
	{
		$filters = $request->validate([
			'status' => ['nullable', 'string', \Illuminate\Validation\Rule::in(Lead::FOLLOW_UP_STATUSES)],
			'assigned_to' => ['nullable', 'integer', 'min:1'],
			'user_id' => ['nullable', 'integer', 'min:1'],
			'follow_up_date' => ['nullable', 'date_format:Y-m-d'],
			'type' => ['nullable', 'string', $options->rule('type')],
			'visit_status' => ['nullable', 'string', $options->rule('visit_status')],
			'visit_date' => ['nullable', 'date_format:Y-m-d'],
			'per_page' => ['nullable', 'integer', 'min:1'],
		]);
		$projectIds = $this->projectFilter($request);

		try {

			$perPage = $filters['per_page'] ?? 10;
			$user = $request->user('api');
			$assignee = $user->canViewAllLeads()
				? ($filters['assigned_to'] ?? $filters['user_id'] ?? null)
				: $user->id;

			$query = Lead::with('assignedUser:id,name')
				->when($projectIds, fn ($query) => $query->forProjects($projectIds))
				->when($assignee !== null, fn ($query) => $query->where('assigned_to', $assignee));

			if ($request->input('attention') === 'overdue') {
				$query->forFollowUpMonitor('overdue', now());
			} else {
				$query->whereNotNull('assigned_to')->whereIn('status', Lead::FOLLOW_UP_STATUSES);
			}
			if (isset($filters['status'])) {
				$query->where('status', $filters['status']);
			}

			foreach (['type', 'visit_status'] as $field) {
				if (isset($filters[$field])) {
					$query->where($field, $filters[$field]);
				}
			}
			foreach (['follow_up_date', 'visit_date'] as $field) {
				if (isset($filters[$field])) {
					$query->whereDate($field, $filters[$field]);
				}
			}

			$leads = $query->latest()->paginate($perPage);

			return response()->json([
				'status' => true,
				'message' => 'Follow up leads list',
				'data' => [
					'leads' => $leads->getCollection()->each->append('project_id'),
					'current_page' => $leads->currentPage(),
					'last_page' => $leads->lastPage(),
					'total' => $leads->total(),
					'per_page' => $leads->perPage(),
				]
			]);

		} catch (\Exception $e) {

			return response()->json([
				'status' => false,
				'message' => 'Something went wrong',
				'error' => $e->getMessage()
			], 500);
		}
	}
	
	public function getDueFollowUpLeads(Request $request): JsonResponse
	{
		$input = $request->validate([
			'attention' => 'sometimes|required|in:overdue,upcoming|prohibits:notification_id,window_hours',
			'window_hours' => 'sometimes|in:12',
			'notification_id' => 'sometimes|required|integer|min:1',
		]);
		$projectIds = $this->projectFilter($request);
		$user = $request->user('api');
		$userId = $user->id;
		$team = $user->canViewAllLeads();
		$overdue = !isset($input['notification_id']) && !isset($input['window_hours'])
			&& ($input['attention'] ?? ($team ? 'overdue' : 'upcoming')) === 'overdue';

		if ($overdue) {
			$query = Lead::forFollowUpMonitor('overdue', now());
		} elseif (isset($input['notification_id'])) {
			$notification = Notification::where('user_id', $userId)
				->where('type', Notification::DUE_FOLLOWUP_LEADS)
				->findOrFail($input['notification_id']);
			$leadId = $notification->data['leadId'] ?? null;
			$query = $leadId
				? Lead::whereKey($leadId)
				: Lead::dueForFollowUpReminder($notification->created_at);
		} else {
			$from = now()->toImmutable();
			$query = Lead::dueForFollowUp($from, isset($input['window_hours']) ? $from->addHours(12) : $from->addMinutes(30));
		}

		$leads = $query->when($projectIds, fn ($query) => $query->forProjects($projectIds))
			->when(!$overdue || !$team, fn ($query) => $query->where('assigned_to', $userId))
			->with([
				'assignedUser', 'createdBy', 'updatedBy', 'subResponse.response',
                'leadResponses' => fn ($responses) => $responses->visibleTo($request->user())->with('user')->latest()->take(2),
			])
			->orderBy('follow_up_date')
			->orderBy('id')
			->get();

		return response()->json([
			'status' => true,
			'message' => $overdue ? 'Overdue follow-up leads' : 'Due follow-up leads',
			'data' => ['total' => $leads->count(), 'leads' => LeadResource::collection($leads)],
		]);
	}

	public function getVisitStatusOptions(): JsonResponse
	{
		try {

			$visitStatusOptions = app(LeadEnumOptions::class)->options('visit_status');

			return response()->json([
				'status' => true,
				'message' => 'Visit status options fetched successfully.',
				'data' => $visitStatusOptions,
			], 200);

		} catch (\Exception $e) {

			return response()->json([
				'status' => false,
				'message' => 'Something went wrong.',
				'error' => $e->getMessage(),
			], 500);
		}
	}
}
