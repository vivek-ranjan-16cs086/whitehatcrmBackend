<?php

namespace App\Models;

use App\Traits\HasModelPermissions;
use App\Traits\ScopedToOwner;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Query\Expression;

class Lead extends Model
{
    public const FOLLOW_UP_STATUSES = ['follow_up', 'follow_up_expired', 'follow_up_complete'];

    /** A visit in one of these states needs a time, is reminded, and lapses if left unchanged. */
    public const SCHEDULED_VISIT_STATUSES = ['scheduled', 're-visit-plan'];

    public const VISIT_TIME_MESSAGE = 'Visit date and time are required for a scheduled visit.';

    use HasModelPermissions;
    use HasFactory;
    use SoftDeletes;

    protected $hidden = ['visit_reminded_at'];

    protected static function booted(): void
    {
        // A rescheduled, updated or transferred visit needs a fresh reminder.
        static::saving(function (Lead $lead) {
            // Only when there is a stamp to clear, so saving still works if code is deployed before the migration.
            if ($lead->visit_reminded_at !== null && $lead->isDirty(['visit_status', 'visit_date', 'assigned_to'])) {
                $lead->visit_reminded_at = null;
            }
        });

        // Every way of saving a lead (app, website, import, ads) passes here. A project problem must not lose the lead.
        static::saved(function (Lead $lead) {
            if ($lead->isDirty('project_name')) {
                rescue(fn () => app(\App\Services\LeadProjects::class)->addMissing($lead->page_name));
            }
        });
    }

    /** Stored as application (IST) wall time, whatever offset the client sent. */
    public function setVisitDateAttribute($value): void
    {
        $this->attributes['visit_date'] = blank($value) ? null
            : $this->fromDateTime(Carbon::parse($value)->setTimezone(config('app.timezone')));
    }

    public static function visitDateRules(?string $visitStatus): array
    {
        return in_array($visitStatus, self::SCHEDULED_VISIT_STATUSES, true)
            ? ['required', 'date', 'regex:/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/']
            : ['nullable', 'date'];
    }

    public static function visitDateMessages(string $field): array
    {
        return [
            "$field.required" => self::VISIT_TIME_MESSAGE,
            "$field.required_if" => self::VISIT_TIME_MESSAGE,
            "$field.regex" => self::VISIT_TIME_MESSAGE,
        ];
    }

    /** Whether submitted values differ from the saved visit, so untouched legacy rows stay editable. */
    public function visitDiffersFrom(?string $status, ?string $date): bool
    {
        $time = blank($date) || strtotime($date) === false ? $date : date('Y-m-d H:i', strtotime($date));

        return (string) $status !== (string) $this->visit_status
            || (string) $time !== (string) $this->visit_date?->format('Y-m-d H:i');
    }

    public function scopeWithScheduledVisit(Builder $query): Builder
    {
        return $query->whereIn('visit_status', self::SCHEDULED_VISIT_STATUSES)
            ->whereNotNull('assigned_to')
            ->where(fn (Builder $open) => $open->whereNull('status')->orWhereNotIn('status', ['booked', 'deactive']));
    }

    /** Leads hold a project name, so project ids are matched through it. */
    public function scopeForProjects(Builder $query, array $projectIds): Builder
    {
        return $query->whereIn('leads.project_name', app(\App\Services\LeadProjects::class)->storedNames($projectIds));
    }

    public function getProjectIdAttribute(): ?int
    {
        return app(\App\Services\LeadProjects::class)->idFor($this->page_name);
    }

    public function transferTo(?User $recipient, User $actor): void
    {
        $previous = $this->getRawOriginal('assigned_to');
        if ((string) $previous === (string) $recipient?->id) {
            return;
        }

        $this->getConnection()->transaction(function () use ($recipient, $actor, $previous) {
            $from = User::find($previous)?->name ?? 'Unassigned';
            $to = $recipient?->name ?? 'Unassigned';
            $this->assigned_to = $recipient?->id;
            $this->updated_by = $actor->id;
            if ($recipient) {
                $this->status = 'active';
                $this->deactivate_reason = null;
                // Keep scheduling changes entered alongside a first assignment.
                if ($previous || !$this->isDirty('follow_up_date')) {
                    $this->follow_up_date = null;
                }
                if ($previous || !$this->isDirty(['visit_status', 'visit_date'])) {
                    $this->visit_status = 'not_scheduled';
                    $this->visit_date = null;
                }
                $this->sub_response_id = null;
            }
            $this->save();
            $this->unsetRelation('assignedUser');
            LeadTimelineEvent::create([
                'lead_id' => $this->id, 'user_id' => $actor->id, 'user_name' => $actor->name,
                'user_role' => $actor->getRoleNames()->first(), 'event_type' => 'TRANSFER',
                'message' => $previous ? "Lead transferred from {$from} to {$to}" : "Lead assigned to {$to}",
                'assigned_to_user_id' => $recipient?->id,
            ]);
        });
    }

    public static function additionalPermissions(): array
    {
        return ['view_team'];
    }

    public function scopeMatchingImportedPhone(Builder $query, string $phone): Builder
    {
        $separators = [' ', '-', '(', ')', '.'];
        $number = str_replace($separators, '', $phone);

        if (! preg_match('/^\+?[0-9]+$/D', $number)) {
            return $query->where('leads.phone', $phone);
        }

        $variants = [$number];
        if (preg_match('/^(?:\+91|0091|91|0)?([6-9][0-9]{9})$/D', $number, $matches)) {
            $mobile = $matches[1];
            $variants = [$mobile, '+91'.$mobile, '91'.$mobile, '0091'.$mobile, '0'.$mobile];
        }

        $phoneColumn = 'leads.phone';
        foreach ($separators as $separator) {
            $phoneColumn = "REPLACE({$phoneColumn}, '{$separator}', '')";
        }

        return $query->whereIn(new Expression($phoneColumn), $variants);
    }

    public function scopeForLeadSource(Builder $query, string $source): Builder
    {
        $source = strtolower(trim($source));
        $website = match ($source) {
            'whitehat', 'whitehat realty' => 'whitehat.realty',
            'facebook' => 'facebook.com',
            '360propguide', '360propguide website' => '360propguide.com',
            default => $source,
        };

        return $query->where(fn (Builder $match) => $match
            ->whereRaw('LOWER(leads.source_website) = ?', [$website])
            ->orWhereRaw('LOWER(leads.source_website) = ?', [$source]));
    }

    protected $fillable = [

        /*
        |--------------------------------------------------------------------------
        | Basic Lead Information
        |--------------------------------------------------------------------------
        */

        'name',
        'phone',
        'email',
        'message',
        'source_website',
        'external_id',

        'status',
        'type',

        /*
        |--------------------------------------------------------------------------
        | Assignment / CRM
        |--------------------------------------------------------------------------
        */

        'assigned_to',
        'follow_up_date',

        'visit_status',
        'visit_date',

        'sub_response_id',


        /*
        |--------------------------------------------------------------------------
        | Property Requirements
        |--------------------------------------------------------------------------
        */

        'inventory',

        'budget_min',
        'budget_max',

        'remarks',

        /*
        |--------------------------------------------------------------------------
        | Source Page
        |--------------------------------------------------------------------------
        */

        'source_page_id',
        'project_name',
        'meta_app_name',

        /*
        |--------------------------------------------------------------------------
        | Source Form
        |--------------------------------------------------------------------------
        */

        'source_form_id',
        'source_form_name',

        /*
        |--------------------------------------------------------------------------
        | Campaign
        |--------------------------------------------------------------------------
        */

        'campaign_id',
        'campaign_name',

        /*
        |--------------------------------------------------------------------------
        | Ad Set
        |--------------------------------------------------------------------------
        */

        'adset_id',
        'adset_name',

        /*
        |--------------------------------------------------------------------------
        | Ad
        |--------------------------------------------------------------------------
        */

        'ad_id',
        'ad_name',

        /*
        |--------------------------------------------------------------------------
        | Buyer Qualification
        |--------------------------------------------------------------------------
        */

        'purchase_timeline',
        'site_visit_preference',
        'funding_method',

        /*
        |--------------------------------------------------------------------------
        | Original Source Submission Time
        |--------------------------------------------------------------------------
        */

        'source_submitted_at',
    ];


    protected $casts = [
        'follow_up_date' => 'datetime',
        'visit_date' => 'datetime',
        'visit_reminded_at' => 'datetime',
        'source_submitted_at' => 'datetime',

        'budget_min' => 'decimal:2',
        'budget_max' => 'decimal:2',
    ];


    public function scopeForFollowUpMonitor(Builder $query, string $filter, CarbonInterface $now): Builder
    {
        $statuses = match ($filter) {
            'stale' => ['active'],
            'overdue' => ['follow_up_expired'],
            default => ['new', 'active', 'follow_up'],
        };

        $query->whereIn('leads.status', $statuses);

        return match ($filter) {
            'overdue' => $query,
            'no-follow-up' => $query->whereNull('leads.follow_up_date'),
            'stale' => $query->where('leads.created_at', '<=', $now->copy()->subDays(7)),
        };
    }

    public function scopeDueForFollowUp(Builder $query, CarbonInterface $from, CarbonInterface $until): Builder
    {
        return $this->pendingAssignedFollowUps($query)
            ->where('follow_up_date', '>=', $from)
            ->where('follow_up_date', '<', $until);
    }

    public function scopeDueForFollowUpReminder(Builder $query, CarbonInterface $now): Builder
    {
        return $this->pendingAssignedFollowUps($query)
            ->where('follow_up_date', '>=', $now->copy()->subMinutes(5))
            ->where('follow_up_date', '<=', $now);
    }

    private function pendingAssignedFollowUps(Builder $query): Builder
    {
        return $query->whereNotNull('assigned_to')
            ->whereNotIn('status', ['booked', 'deactive', 'follow_up_complete', 'follow_up_expired']);
    }

    public function assignedTo()
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }


    public function assignedUser()
    {
        return $this->belongsTo(
            \App\Models\User::class,
            'assigned_to'
        );
    }


    public function leadResponses()
    {
        return $this->hasMany(
            LeadResponse::class,
            'lead_id'
        );
    }




    public function createdBy()
    {
        return $this->belongsTo(
            User::class,
            'created_by'
        );
    }


    public function updatedBy()
    {
        return $this->belongsTo(
            User::class,
            'updated_by'
        );
    }


    public function subResponse()
    {
        return $this->belongsTo(SubResponse::class);
    }
	//added
	
  
	
	public function getPageKeyAttribute(): ?string
	{
		return $this->attributes['project_name'] ?? null;
	}

	public function getPageNameAttribute(): ?string
	{
		$pageKey = trim($this->attributes['project_name'] ?? '');

		if ($pageKey === '') {
			return null;
		}

		// FE_GNW is the short form of Future Estate
		if (stripos($pageKey, 'FE_GNW_') !== false) {
			return 'Future Estate';
		}

		if (self::isFacebookSourceWebsite($this->source_website)) {
			return $pageKey;
		}

		// Format remaining page names
		$pageName = str_replace(['_', '-'], ' ', $pageKey);

		if ($pageName === $pageKey) {
			return $pageKey;
		}

		return ucwords(strtolower($pageName));
	}

    /** A link names a project only as /projects/{name}; anything else is already a name. */
    public static function projectNameFromPage(?string $page): ?string
    {
        $page = trim((string) $page);
        if (preg_match('#^https?://#i', $page)) {
            $path = (string) parse_url($page, PHP_URL_PATH);
            $page = preg_match('#^/projects/([^/]+)/?$#i', $path, $link) ? rawurldecode($link[1]) : '';
        }

        return $page === '' ? null : mb_substr($page, 0, 255);
    }

	public static function resolveSourcePageName(
		?string $message,
		?string $sourceWebsite,
		?string $fallback = null
	): ?string {
		if (!self::isFacebookSourceWebsite($sourceWebsite) || !$message) {
			return $fallback;
		}

		if (!preg_match('/(?:^|\|)\s*Form\s*:\s*([^|\r\n]+)/i', $message, $matches)) {
			return $fallback;
		}

		$formName = trim($matches[1]);

		return $formName !== '' ? $formName : $fallback;
	}

	public static function isFacebookSourceWebsite(?string $sourceWebsite): bool
	{
		if (!$sourceWebsite) {
			return false;
		}

		$sourceWebsite = trim($sourceWebsite);
		$host = parse_url($sourceWebsite, PHP_URL_HOST);

		if (!$host) {
			$host = parse_url('https://' . ltrim($sourceWebsite, '/'), PHP_URL_HOST);
		}

		$host = strtolower(rtrim((string) $host, '.'));

		return $host === 'facebook.com' || str_ends_with($host, '.facebook.com');
	}



}
