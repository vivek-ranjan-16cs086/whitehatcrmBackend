<?php

namespace App\Models;

use App\Services\LeadEnumOptions;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeadTimelineEvent extends Model
{
    public function scopeVisibleTo($query, User $user, int $leadId)
    {
        $query->where('lead_id', $leadId);
        if ($user->hasRole('super-admin', 'web')) {
            return $query;
        }

        $latest = self::where('lead_id', $leadId)->where('event_type', 'TRANSFER')->max('id');
        return $query->where(function ($events) use ($user, $latest) {
            $events->where(function ($own) use ($user, $latest) {
                $own->where('user_id', $user->id)->where('id', '>', $latest ?? 0);
            });
            if ($latest) {
                $events->orWhere(fn ($assignment) => $assignment->whereKey($latest)
                    ->where('assigned_to_user_id', $user->id));
            }
        });
    }

    protected $fillable = [
        'lead_id',
        'lead_response_id',
        'user_id',
        'user_name',
        'user_role',
        'event_type',
		'message',
        'follow_up_date',
        'call_outcome',
        'phone',
        'assigned_to_user_id',
        'assignment_context_id'
    ];
	
	protected $casts = [
		'follow_up_date' => 'datetime',
	];

    public function lead()
    {
        return $this->belongsTo(Lead::class);
    }

    public function leadResponse()
    {
        return $this->belongsTo(LeadResponse::class);
    }

    public function displayMessage(): ?string
    {
        if ($this->message === null || ! in_array($this->event_type, ['STATUS', 'TYPE', 'VISIT'], true)) {
            return $this->message;
        }

        $patterns = [
            '/^Status changed from ([\w-]+) to ([\w-]+)$/' => 'status',
            '/^Visit status updated to ([\w-]+(?: [\w-]+)*?)(?= on |$)/' => 'visit_status',
            '/^Lead type (?:changed from ([\w-]+) to|updated to) ([\w-]+)$/' => 'type',
        ];

        $lines = explode("\n", $this->message);
        $lineIndex = 0;
        foreach ($patterns as $pattern => $field) {
            if (! isset($lines[$lineIndex]) || ! preg_match($pattern, $lines[$lineIndex], $matches, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL)) {
                continue;
            }

            foreach (array_reverse(array_slice($matches, 1)) as [$value, $offset]) {
                if ($value !== null) {
                    $lines[$lineIndex] = substr_replace($lines[$lineIndex], LeadEnumOptions::label($field, $value), $offset, strlen($value));
                }
            }
            $lineIndex++;
        }

        return implode("\n", $lines);
    }
}
