<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class LeadTimelineEvent extends Model
{
    protected $fillable = [
        'lead_id',
        'user_id',
        'user_name',
        'user_role',
        'event_type',
		'message',
        'follow_up_date',
        'call_outcome',
        'phone',
        'assigned_to_user_id',
        'assignment_context_id',
        'event_details',
    ];
	
	protected $casts = [
		'follow_up_date' => 'datetime',
		'event_details' => 'array',
	];

    public function scopeIncludingType(Builder $query, string $type): Builder
    {
        return $query->where(fn (Builder $events) => $events->where('event_type', $type)
            ->orWhereNotNull('event_details->'.$type));
    }

    public function summary(bool $includeFollowUp = true): ?string
    {
        $changes = $this->event_details;
        if (!$changes) {
            return $this->message;
        }

        if (isset($changes['FOLLOW_UP'])) {
            if ($includeFollowUp) {
                $changes['FOLLOW_UP'] = 'Follow up at '.$this->follow_up_date;
            } else {
                unset($changes['FOLLOW_UP']);
            }
        }
        if (isset($changes['COMMENT'])) {
            $changes['COMMENT'] = 'Remark: '.$changes['COMMENT'];
        }

        return implode("\n", $changes);
    }
}
