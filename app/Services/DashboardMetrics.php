<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\Target;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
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
        [$visits, $visitTarget] = $this->weeklyVisits($user, $team);
        [$bookings, $bookingTarget] = $this->monthlyBookings($user, $team, $now);

        $cards = [
            ['key' => 'total_leads', 'label' => 'Total Leads', 'value' => $total],
            ...($team ? [['key' => 'unassigned_leads', 'label' => 'Unassigned Leads', 'value' => $total - $assigned]] : []),
            ...(!$team ? [['key' => 'booked_leads', 'label' => 'Booked Leads', 'value' => $booked]] : []),
            ['key' => 'active_leads', 'label' => 'Active Leads', 'value' => $active],
            ['key' => 'followups', 'label' => 'Follow ups', 'value' => (int) $statusCounts->get('follow_up', 0)],
            ['key' => 'expired_leads', 'label' => 'Expired Follow-ups', 'value' => (int) $statusCounts->get('follow_up_expired', 0)],
            ...($team ? [['key' => 'booked_leads', 'label' => 'Booked Leads', 'value' => $booked]] : []),
            ['key' => 'performance_percentage', 'label' => 'Performance & Ranking', 'value' => $conversion],
            ['key' => 'weekly_visit_target', 'label' => 'Weekly Target (Visit)', 'value' => $visits,
                'target' => $visitTarget, 'display' => "$visits/$visitTarget"],
            ['key' => 'monthly_booking_target', 'label' => 'Monthly Target (Booking)', 'value' => $bookings,
                'target' => $bookingTarget, 'display' => "$bookings/$bookingTarget"],
        ];

        return [
            'cards' => $cards,
            'distribution' => $statusCounts->map(fn ($count, $status) => [
                'status' => $status ?: 'unspecified', 'count' => (int) $count,
            ])->values(),
            'follow_up_counts' => $followUpCounts,
        ];
    }

    /** Visits done against visits required, over every target still marked active. */
    private function weeklyVisits(User $user, bool $team): array
    {
        $targets = $this->activeTargets($user, $team);

        $done = 0;
        // Targets for several projects share a period; count each user's visits once.
        foreach ($targets->unique(fn (Target $target) => [$target->user_id, $target->start_day, $target->end_day]) as $target) {
            $done += Lead::where('assigned_to', $target->user_id)
                ->where('visit_status', 'visited')
                ->whereDate('visit_date', '>=', $target->start_day)
                ->whereDate('visit_date', '<=', $target->end_day)
                ->count();
        }

        return [$done, (int) $targets->sum('site_visited')];
    }

    /** Bookings of the last 30 days against the bookings required by the active targets. */
    private function monthlyBookings(User $user, bool $team, CarbonInterface $now): array
    {
        $targets = $this->activeTargets($user, $team);

        $done = Lead::whereIn('assigned_to', $team ? $targets->pluck('user_id')->unique()->all() : [$user->id])
            ->where('status', 'booked')
            ->whereBetween('created_at', [Carbon::parse($now)->subDays(30), $now])
            ->count();

        return [$done, (int) $targets->sum('booking_set')];
    }

    private function activeTargets(User $user, bool $team): Collection
    {
        return Target::query()
            ->where('status', 'active')
            ->when(!$team, fn ($query) => $query->where('user_id', $user->id))
            ->get(['user_id', 'start_day', 'end_day', 'site_visited', 'booking_set']);
    }
}
