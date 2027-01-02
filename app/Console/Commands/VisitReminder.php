<?php

namespace App\Console\Commands;

use App\Models\Lead;
use App\Models\LeadTimelineEvent;
use App\Services\NotificationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class VisitReminder extends Command
{
    protected $signature = 'crm:visit-reminder';

    protected $description = 'Remind assignees when site visits are due and cancel the ones left unchanged';

    public function handle(NotificationService $notifications): int
    {
        $now = now()->toImmutable();

        // The five-minute window covers a delayed scheduler without reminding about old visits.
        Lead::withScheduledVisit()
            ->whereNull('visit_reminded_at')
            ->whereBetween('visit_date', [$now->subMinutes(5), $now])
            ->select('id')
            ->eachById(fn (Lead $lead) => $notifications->sendDueVisitNotification($lead->id, $now));

        // Only reminded visits lapse, so the assignee always gets the full ten minutes.
        $lapsed = Lead::withScheduledVisit()->where('visit_reminded_at', '<=', $now->subMinutes(10));

        (clone $lapsed)->select('id')->eachById(function (Lead $candidate) use ($lapsed) {
            DB::transaction(function () use ($lapsed, $candidate) {
                $lead = (clone $lapsed)->whereKey($candidate->id)->lockForUpdate()->first();
                if (!$lead) {
                    return;
                }

                $lead->update(['visit_status' => 'cancelled']);
                LeadTimelineEvent::create([
                    'lead_id' => $lead->id,
                    'user_id' => $lead->assigned_to,
                    'user_name' => 'System',
                    'event_type' => 'STATUS',
                    'message' => 'Visit status updated to cancelled on '.$lead->visit_date->format('Y-m-d H:i')
                        ."\nCancelled automatically: not updated within 10 minutes of the visit reminder.",
                ]);
            });
        });

        return self::SUCCESS;
    }
}
