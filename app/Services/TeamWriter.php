<?php

namespace App\Services;

use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TeamWriter
{
    public function save(Request $request, Team $team): void
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'project_id' => 'required|integer|exists:projects,id',
            'team_lead_id' => 'required|integer|exists:users,id',
            'members' => 'array',
            'members.*' => 'integer|distinct|different:team_lead_id|exists:users,id',
        ]);
        $ids = $data['members'] ?? [];
        unset($data['members']);
        if (User::whereKey($ids)->role('super-admin', 'web')->exists()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['members' => 'Select salespeople only.']);
        }
        DB::transaction(function () use ($team, $data, $ids, $request) {
            $team->fill($data)->save();
            if ($request->has('members') || $request->boolean('sync_members')) {
                $team->members()->sync($ids);
            }
        });
    }
}
