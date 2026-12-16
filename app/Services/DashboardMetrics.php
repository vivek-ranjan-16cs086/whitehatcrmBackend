<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Target;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class DashboardMetrics
{
    public function forUser(User $user, CarbonInterface $now): array
    {
        $team = $user->canViewAllLeads();
        $leadCounts = Lead::query()
            ->when(!$team, fn ($query) => $query->where('assigned_to', $user->id))
            ->selectRaw('status, COUNT(*) as total, COUNT(assigned_to) as assigned')
            ->groupBy('status')
            ->get();
        $statusCounts = $leadCounts->pluck('total', 'status');
        $assignedStatusCounts = $leadCounts->pluck('assigned', 'status');
        $followUpCounts = array_map(fn (string $status) => [
            'status' => $status,
            'count' => (int) $assignedStatusCounts->get($status, 0),
        ], Lead::FOLLOW_UP_STATUSES);
        if (!$team) {
            $statusCounts = $statusCounts->except(['', 'deactive']);
        }
        $total = (int) $statusCounts->sum();
        $assigned = (int) $leadCounts->sum('assigned');
        $booked = (int) $statusCounts->get('booked', 0);
        $assignedBooked = (int) ($leadCounts->firstWhere('status', 'booked')?->assigned ?? 0);
        $active = (int) $statusCounts->get('active', 0);
        $conversion = $assigned > 0
            ? (int) round($assignedBooked / $assigned * 100)
            : 0;
        [$visits, $bookings] = $this->weeklyAchievements($user, $team, $now->toDateString());

        $cards = [
            ['key' => 'total_leads', 'label' => 'Total Leads', 'value' => $total],
            ...($team ? [['key' => 'unassigned_leads', 'label' => 'Unassigned Leads', 'value' => $total - $assigned]] : []),
            ...(!$team ? [['key' => 'booked_leads', 'label' => 'Booked Leads', 'value' => $booked]] : []),
            ['key' => 'active_leads', 'label' => 'Active Leads', 'value' => $active],
            ['key' => 'followups', 'label' => 'Pending Follow-ups', 'value' => (int) $statusCounts->get('follow_up', 0)],
            ['key' => 'expired_leads', 'label' => 'Expired Follow-ups', 'value' => (int) $statusCounts->get('follow_up_expired', 0)],
            ...($team ? [['key' => 'booked_leads', 'label' => 'Booked Leads', 'value' => $booked]] : []),
            ['key' => 'performance_percentage', 'label' => 'Performance & Ranking', 'value' => $conversion],
            ['key' => 'weekly_visit_target', 'label' => 'Weekly Target (Visit)', 'value' => $visits],
            ['key' => 'weekly_booking_target', 'label' => 'Weekly Target (Booking)', 'value' => $bookings],
        ];

        return [
            'cards' => $cards,
            'distribution' => $statusCounts->map(fn ($count, $status) => [
                'status' => $status ?: 'unspecified', 'count' => (int) $count,
            ])->values(),
            'follow_up_counts' => $followUpCounts,
        ];
    }

    private function weeklyAchievements(User $user, bool $team, string $today): array
    {
        $targets = Target::query()
            ->where('status', 'active')
            ->whereDate('start_day', '<=', $today)
            ->whereDate('end_day', '>=', $today)
            ->when(!$team, fn ($query) => $query->where('user_id', $user->id))
            ->get(['user_id', 'project_id', 'start_day', 'end_day']);

        $visits = 0;
        $bookings = 0;
        foreach ($targets->unique(fn (Target $target) => [$target->user_id, $target->project_id, $target->start_day, $target->end_day]) as $target) {
            $start = Carbon::parse($target->start_day)->startOfDay();
            $end = Carbon::parse($target->end_day)->endOfDay();
            $leads = Lead::where('assigned_to', $target->user_id)->where('project_id', $target->project_id);

            $visits += (clone $leads)->where('visit_status', 'visited')
                ->whereBetween('visit_date', [$start->toDateString(), $end->toDateString()])->count();
            $bookings += $leads->where('status', 'booked')->whereBetween('created_at', [$start, $end])->count();
        }

        return [$visits, $bookings];
    }
}
