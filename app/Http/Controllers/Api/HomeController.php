<?php

namespace App\Http\Controllers\Api;

use App\Models\Lead;
use App\Models\Notification;
use App\Http\Resources\LeadResource;
use App\Services\DashboardMetrics;
use App\Services\PipelineHealthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class HomeController extends BaseController
{
    public function __invoke(Request $request, PipelineHealthService $pipeline, DashboardMetrics $metrics): JsonResponse
    {
        $user = $request->user('api');
        $team = $user->canViewAllLeads();
        $now = now()->toImmutable();
        $focus = $team ? $pipeline->getMetrics($user) : null;
        $expiredFollowUps = Lead::forFollowUpMonitor('overdue', $now)
            ->when(! $team, fn ($query) => $query->where('assigned_to', $user->id))
            ->with([
                'assignedUser',
                'project',
                'createdBy',
                'updatedBy',
                'subResponse.response',
                'leadResponses' => fn ($responses) => $responses
                    ->visibleTo($user)
                    ->with('user')
                    ->latest()
                    ->take(2),
            ])
            ->orderBy('follow_up_date')
            ->orderBy('id')
            ->get();
        $activeLeads = Lead::where('assigned_to', $user->id)
            ->where('status', 'active')
            ->with([
                'assignedUser',
                'project',
                'createdBy',
                'updatedBy',
                'subResponse.response',
                'leadResponses' => fn ($responses) => $responses
                    ->visibleTo($user)
                    ->with('user')
                    ->latest()
                    ->take(2),
            ])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $this->sendResponse('Home data retrieved successfully', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'roles' => $user->getRoleNames()->values(),
                'profile_picture_url' => $user->profile_pic ? Storage::disk('public')->url($user->profile_pic) : null,
            ],
            'scope' => $team ? 'team' : 'self',
            'date' => $now->toDateString(),
            'unread_notifications' => Notification::where('user_id', $user->id)->where('is_read', false)->count(),
            ...$metrics->forUser($user, $now),
            'decision_focus' => $focus,
            'expired_followups' => LeadResource::collection($expiredFollowUps),
            'active_leads' => LeadResource::collection($activeLeads),
            'next_best_actions' => [
                'overdue_followups' => [
                    'count' => $focus['breakdown']['overdue_followups']
                        ?? Lead::forFollowUpMonitor('overdue', $now)->where('assigned_to', $user->id)->count(),
                    'scope' => $team ? 'team' : 'self',
                ],
                'due_followups' => [
                    'count' => Lead::dueForFollowUp($now, $now->addHours(12))->where('assigned_to', $user->id)->count(),
                    'scope' => 'self',
                    'window_hours' => 12,
                ],
            ],
        ]);
    }
}
