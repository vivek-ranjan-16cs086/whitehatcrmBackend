<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class LeadResponse extends Model
{
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->hasRole('super-admin', 'web')) {
            return $query;
        }

        // Event IDs disambiguate responses and transfers recorded in the same second.
        return $query->where('lead_responses.user_id', $user->id)
            ->whereNotExists(function ($transfers) {
                $transfers->selectRaw('1')->from('lead_timeline_events as transfers')
                    ->whereColumn('transfers.lead_id', 'lead_responses.lead_id')
                    ->where('transfers.event_type', 'TRANSFER')
                    ->whereColumn('transfers.created_at', '>=', 'lead_responses.created_at')
                    ->whereNotExists(function ($events) {
                        $events->selectRaw('1')->from('lead_timeline_events as activity')
                            ->whereColumn('activity.lead_id', 'lead_responses.lead_id')
                            ->whereColumn('activity.lead_response_id', 'lead_responses.id')
                            ->whereColumn('activity.id', '>', 'transfers.id');
                    });
            });
    }

	use HasFactory;
	
	 protected $fillable = [
        'lead_id',
        'user_id',
		'call_recording',
		'note'
    ];
    public function user()
	{
		return $this->belongsTo(User::class);
	}

    public function streamRecording()
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        $path = $this->call_recording;
        abort_unless($path && str_starts_with($path, 'call_recordings/')
            && !str_contains($path, '..') && $disk->exists($path), 404);

        return $disk->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

	public function lead()
	{
		return $this->belongsTo(Lead::class);
	}
}
