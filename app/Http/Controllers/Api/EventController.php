<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Models\LeadTimelineEvent;
use App\Models\User;
use App\Models\Lead;
use App\Models\LeadResponse;
use Carbon\Carbon;

class EventController extends Controller
{
	
	//add new comment
	public function addComment(Request $request, $leadId)
	{
		$user = auth()->user();
		$this->ensureLeadAccessible($leadId, $user);

		$request->validate([
			'message' => 'required|string'
		]);

		$event = LeadTimelineEvent::create([
			'lead_id' => $leadId,
			'user_id' => $user->id,
			'user_name' => $user->name,
			'user_role' => $user->getRoleNames()->first(),
			'event_type' => 'COMMENT',
			'message' => $request->message,
		]);

		return response()->json([
			'message' => 'Comment added successfully',
			'data' => [
				'id' => $event->id,
				'title' => $event->message,
				'user_name' => $event->user_name,
				'user_role' => $event->user_role,
				'type' => 'Remark',
				'created_at' => $event->created_at->format('d-M-Y H:i:s'),
			]
		]);
	}
	
	//get comments
	public function getComments($leadId)
	{
		$user = auth()->user();
		$this->ensureLeadAccessible($leadId, $user);
        $events = LeadTimelineEvent::visibleTo($user, $leadId)
			->where('event_type', '!=', 'CALL')
			->where(fn ($query) => $query->where('event_type', 'COMMENT')->orWhereNotNull('lead_response_id'))
            ->with(['leadResponse' => fn ($query) => $query->visibleTo($user)])
			->latest()
			->get();

		return response()->json([
			'status' => true,
			'data' => $events->map(function ($event) {
				$comment = $this->timelineTransform($event);
				if ($event->leadResponse) {
					$comment['title'] = $event->leadResponse->note;
					$comment['type'] = 'Remark';
				}

				return $comment;
			})
		]);
	} 
	 
	public function getTimeline($leadId)
	{
		$user = auth()->user();
        $this->ensureLeadAccessible($leadId, $user);
        $events = LeadTimelineEvent::visibleTo($user, $leadId)->latest()->orderByDesc('id')->get();

        if (!$user->hasRole('super-admin', 'web')) {
            foreach ($events->where('event_type', 'TRANSFER') as $assignment) {
                $assignment->message = 'Lead assigned to '.$user->name;
                $assignment->user_name = 'System';
                $assignment->user_role = null;
            }
        }

		return response()->json([
			'data' => $events->map(fn($event) => $this->timelineTransform($event))
		]);
	}
	 
	private function timelineTransform($event)
	{
		switch ($event->event_type) {
			case 'COMMENT':
				$type = 'Remark';
				$title = $event->message;
				break;

			case 'FOLLOW_UP':
				$type = 'Followup';
				$title = 'Follow up at ' . $event->follow_up_date;
				break;

			case 'CALL':
				$type = 'Call';
				$title = $event->call_outcome;
				break;

			case 'TRANSFER':
				$type = 'Transfer';
				$title = $event->message;
				break;
				
			case 'STATUS':
				$type = 'Status';
				$title = $event->displayMessage();
				break;

			case 'VISIT':
				$type = 'Visit';
				$title = $event->displayMessage();
				break;

			case 'TYPE':
				$type = 'Type';
				$title = $event->displayMessage();
				break;

			case 'PROJECT':
				$type = 'Project';
				$title = $event->message;
				break;	

			default:
				$type = 'Other';
				$title = $event->message;
		}

		return [
			'id' => $event->id, 
			'title' => $title,
			'type' => $type,
			'user_name' => $event->user_name,
			'user_role' => $event->user_role,
			'created_at' => $event->created_at->format('d-M-Y H:i:s'),
		];
	}
	
    // get follow up
    public function getFollowUps1($leadId)
	{
		$this->ensureLeadAccessible($leadId, auth()->user());
        $event = LeadTimelineEvent::visibleTo(auth()->user(), $leadId)
			->where(function ($query) {
				$query->where('event_type', 'FOLLOW_UP')
					->orWhere(function ($statusUpdate) {
						$statusUpdate->where('event_type', 'STATUS')->whereNotNull('follow_up_date');
					});
			})
			->latest()
			->orderByDesc('id')
			->first();

		if (!$event) {
			return response()->json(['data' => null]);
		}

		return response()->json([
			'data' => [
				'lead_id' => $event->lead_id,
				'user_id' => $event->user_id,
				'user_name' => $event->user_name,
				'user_role' => $event->user_role,
				'event_type' => 'FOLLOW_UP',
				'follow_up_date' => $event->follow_up_date?->format('d M Y, h:i A'),
			]
		]);
	}
	
	public function getFollowUps($leadId)
	{
		$this->ensureLeadAccessible($leadId, auth()->user());
        $event = LeadTimelineEvent::visibleTo(auth()->user(), $leadId)
			->where(function ($query) {
				$query->where('event_type', 'FOLLOW_UP')
					->orWhere(function ($statusUpdate) {
						$statusUpdate->where('event_type', 'STATUS')->whereNotNull('follow_up_date');
					});
			})
			->latest()
			->orderByDesc('id')
			->first();

		if (!$event) {
			return response()->json(['data' => null]);
		}

		$followUpDate = null;

		if (!empty($event->follow_up_date)) {
			try {
				$followUpDate = Carbon::parse($event->follow_up_date)
					->format('d M Y, h:i A');
			} catch (\Exception $e) {
				$followUpDate = null;
			}
		}

		return response()->json([
			'data' => [
				'lead_id' => $event->lead_id,
				'user_id' => $event->user_id,
				'user_name' => $event->user_name,
				'user_role' => $event->user_role,
				'event_type' => 'FOLLOW_UP',
				'follow_up_date' => $followUpDate,
			]
		]);
	}

	public function getCalls($leadId)
	{
		$user = auth()->user();
		$this->ensureLeadAccessible($leadId, $user);
        $events = LeadTimelineEvent::visibleTo($user, $leadId)
            ->where('event_type', 'CALL')
			->latest()
			->get();

        $data = $events->map(function ($event) use ($user) {
            $leadResponse = LeadResponse::visibleTo($user)->where('lead_id', $event->lead_id)
                ->where('user_id', $event->user_id)
                ->when($event->lead_response_id, fn ($q, $id) => $q->whereKey($id),
                    fn ($q) => $q->where('created_at', $event->created_at))
                ->first();

			return [
				'lead_id'        => $event->lead_id,
				'user_id'        => $event->user_id,
				'user_name'      => $event->user_name,
				'user_role'      => $event->user_role,
				'event_type'     => $event->event_type,
				'call_outcome'   => $event->call_outcome,
				
				'message'        => $leadResponse?->note,
				'call_recording' => $leadResponse?->call_recording
					? asset('storage/' . $leadResponse->call_recording)
					: null,
				'created_at'     => $leadResponse
					? $leadResponse->created_at->format('d M Y, h:i A')
					: $event->created_at->format('d M Y, h:i A'), 
			];
		});

		return response()->json([
			'success' => true,
			'data'    => $data
		]);
	}

	public function getCallStats(Request $request): JsonResponse
	{
		$filters = $request->validate([
			'user_id' => ['required', 'integer', 'min:1'],
			'lead_id' => ['sometimes', 'required', 'integer', 'min:1'],
			'from' => ['required_with:to', 'date_format:Y-m-d'],
			'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'],
		]);

		$userId = (int) $filters['user_id'];
		User::findOrFail($userId);
		$leadId = isset($filters['lead_id']) ? (int) $filters['lead_id'] : null;

		$today = today()->toDateString();
		$from = $filters['from'] ?? $today;
		$to = $filters['to'] ?? $today;

		$totalCalls = LeadTimelineEvent::where('event_type', 'CALL')
			->where('user_id', $userId)
			->when($leadId !== null, fn ($query) => $query->where('lead_id', $leadId))
			->where('created_at', '>=', Carbon::parse($from)->startOfDay())
			->where('created_at', '<', Carbon::parse($to)->startOfDay()->addDay())
			->count();

		return response()->json([
			'success' => true,
			'data' => [
				'user_id' => $userId,
				'lead_id' => $leadId,
				'from' => $from,
				'to' => $to,
				'total_calls' => $totalCalls,
			],
		]);
	}

	private function ensureLeadAccessible($leadId, User $user): void
	{
		$query = Lead::whereKey($leadId);

		if (!$user->canViewAllLeads()) {
			$query->where('assigned_to', $user->id);
		}

		abort_unless($query->exists(), 404);
	}
		
	public function addCall(Request $request, $leadId)
	{
		$user = auth()->user();
		$this->ensureLeadAccessible($leadId, $user);

		$request->validate([
			'call_outcome' => 'required|string',
			'note' => 'nullable|string',
			// Recordings are served publicly, so only media may be stored.
			'call_recording' => 'nullable|file|max:102400|mimetypes:audio/*,video/*,application/ogg,application/octet-stream',
		]);

		// file upload
		$recordingPath = null;

		if ($request->hasFile('call_recording')) {
			$recordingPath = $request->file('call_recording')
				->store('call_recordings', 'public');
		}

		[$event, $response] = DB::transaction(function () use ($leadId, $user, $request, $recordingPath) {
			$event = LeadTimelineEvent::create([
				'lead_id' => $leadId,
				'user_id' => $user->id,
				'user_name' => $user->name,
				'user_role' => $user->getRoleNames()->first(),
				'event_type' => 'CALL',
				'call_outcome' => $request->call_outcome,
			]);

			$response = LeadResponse::create([
				'lead_id' => $leadId,
				'user_id' => $user->id,
				'call_recording' => $recordingPath,
				'note' => $request->note ?? '',
			]);
			$event->leadResponse()->associate($response)->save();

			return [$event, $response];
		});

		return response()->json([
			'success' => true,
			'data' => [
				'lead_id' => $event->lead_id,
				'call_outcome' => $event->call_outcome,
				'message' => $response->note,
				'call_recording' => $recordingPath
					? asset('storage/' . $recordingPath)
					: null,
			]
		]);
	}

}
