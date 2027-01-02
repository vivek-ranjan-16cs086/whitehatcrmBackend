<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\BaseController;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;
use Exception;
use Spatie\Permission\Models\Role;
use App\Models\Project;
use App\Models\User;
use App\Models\Target;
use Carbon\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;

class TargetController extends BaseController
{
	
    public function __construct()
    {
        
    }
	
	//get target 
	public function getTargets(Request $request)
    {
		$user = $request->user('api');
		
        $query = Target::with([
            'user:id,name',
            'project:id,name'
        ]);

		if (!$user->canViewAllLeads()) {
			$query->where('user_id', $user->id);
		}
    
        if ($request->filled('start_day')) {
            $query->whereDate('start_day', '>=', $request->start_day);
        }
    
        if ($request->filled('end_day')) {
            $query->whereDate('end_day', '<=', $request->end_day);
        }
		
		if ($user->canViewAllLeads() && $request->filled('user_id')) {
			$query->where('user_id', (int) $request->user_id);
		}
    
        $targets = $query->latest()->get();
    
        return response()->json([
            'status' => true,
            'data' => $targets
        ]);
    }
    
	//create target
	public function createTarget(Request $request)
	{
		$validator = Validator::make($request->all(), [
			'project_id' => 'required|exists:projects,id',
			'booking_set' => 'required|integer',
			'booking_done' => 'nullable|integer',
			'site_visited' => 'required|integer',
			'site_visited_done' => 'nullable|integer',
			'start_day' => 'required|date',
			'end_day' => 'required|date|after_or_equal:start_day',
		]);

		// Validation fail
		if ($validator->fails()) {
			return response()->json([
				'status' => false,
				'message' => 'Validation error',
				'errors' => $validator->errors()
			], 422);
		}

		$startDay = Carbon::parse($request->start_day);
		$endDay = Carbon::parse($request->end_day);

		// Check start day is Monday
		if (!$startDay->isMonday()) {
			return response()->json([
				'status' => false,
				'message' => 'Start day must be Monday'
			], 422);
		}

		// Check end day is Sunday
		if (
			!$endDay->isSunday() ||
			$startDay->diffInDays($endDay) != 6
		) {
			return response()->json([
				'status' => false,
				'message' => 'End day must be Sunday of the same week'
			], 422);
		}

		// Check if target already exists for same user & week
		$alreadyExists = Target::where('user_id', auth()->id())->where('project_id', $request->project_id)
			->whereDate('start_day', $startDay->toDateString())
			->whereDate('end_day', $endDay->toDateString())
			->exists();

		if ($alreadyExists) {
			return response()->json([
				'status' => false,
				'message' => 'Target already exists for this week'
			], 422);
		}

		// Get validated data
		$data = $validator->validated();
		$data['user_id'] = auth()->id();

		// Create target
		$target = Target::create($data);

		return response()->json([
			'status' => true,
			'message' => 'Target created successfully',
			'data' => $target
		]);
	}
		
	// SHOW SINGLE TARGET
    public function show($id)
    {
		$user = auth('api')->user();
        $query = Target::with(['user:id,name', 'project:id,name']);

		if (!$user->canViewAllLeads()) {
			$query->where('user_id', $user->id);
		}

		$target = $query->find($id);

        if (!$target) {
            return response()->json([
                'status' => false,
                'message' => 'Target not found'
            ], 404);
        }

        return response()->json([
            'status' => true,
            'data' => $target
        ]);
    }
	
	// UPDATE TARGET
    public function update(Request $request, $id)
    {
		$user = auth('api')->user();
		$query = Target::query();

		if (!$user->canViewAllLeads()) {
			$query->where('user_id', $user->id);
		}

        $target = $query->find($id);

        if (!$target) {
            return response()->json([
                'status' => false,
                'message' => 'Target not found'
            ], 404);
        }

		$updates = $request->validate([
			'user_id' => 'sometimes|required|integer|exists:users,id',
			'project_id' => 'sometimes|required|integer|exists:projects,id',
			'booking_set' => 'sometimes|required|integer|min:0',
			'booking_done' => 'sometimes|nullable|integer|min:0',
			'site_visited' => 'sometimes|required|integer|min:0',
			'site_visited_done' => 'sometimes|nullable|integer|min:0',
			'start_day' => 'sometimes|required|date',
			'end_day' => ['sometimes', 'required', 'date', 'after_or_equal:'.($request->filled('start_day') ? 'start_day' : $target->start_day)],
			'status' => 'sometimes|required|in:active,completed,pending',
		]);
		foreach (['booking_done', 'site_visited_done'] as $field) {
			if (array_key_exists($field, $updates)) {
				$updates[$field] ??= 0;
			}
		}
		if (!$user->canViewAllLeads()) {
			unset($updates['user_id']);
		}

        $target->update($updates);

        return response()->json([
            'status' => true,
            'message' => 'Target updated successfully',
            'data' => $target
        ]);
    }

    // DELETE TARGET
    public function destroy($id)
    {
		$user = auth('api')->user();
		$target = Target::when(!$user->canViewAllLeads(), fn ($query) => $query->where('user_id', $user->id))->find($id);

        if (!$target) {
            return response()->json([
                'status' => false,
                'message' => 'Target not found'
            ], 404);
        }

        $target->delete();

        return response()->json([
            'status' => true,
            'message' => 'Target deleted successfully'
        ]);
    }
}