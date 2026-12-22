@extends('layouts.admin')
@section('title', 'Team activity')
@section('page-title', 'Team activity')
@section('content')
<a href="{{ route('admin.teams.index') }}">Back to teams</a>
<div class="card mt-3 p-3">
    <h2 class="h5">{{ $team->name }} · {{ $team->projectList()->implode('name', ', ') }}</h2>
    <form method="get" class="d-flex gap-2 align-items-center flex-wrap my-3">
        <input type="hidden" name="tab" value="{{ $tab }}">
        <select class="form-select w-auto" name="project_id" aria-label="Project">
            <option value="">All projects</option>
            @foreach($team->projectList() as $project)
                <option value="{{ $project->id }}" @selected(request('project_id') == $project->id)>{{ $project->name }}</option>
            @endforeach
        </select>
        <label for="member">Salesperson</label>
        <select class="form-select w-auto" id="member" name="member">
            <option value="">All salespeople</option>
            @foreach($members as $member)
                <option value="{{ $member->id }}" @selected(request('member') == $member->id)>{{ $member->name }}</option>
            @endforeach
        </select>
        <button class="btn btn-primary">Filter</button>
    </form>
    <nav class="nav nav-tabs">
        @foreach(['timeline', 'calls', 'responses', 'assignments', 'leads'] as $key)
            <a class="nav-link @if($key === $tab) active @endif" href="{{ route('admin.teams.activity', [$team, 'tab' => $key, 'member' => request('member'), 'project_id' => request('project_id')]) }}">{{ ucfirst($key) }}</a>
        @endforeach
    </nav>
    <div class="table-responsive">
        <table class="table align-middle">
            <thead><tr><th>Created</th><th>Salesperson</th><th>Lead</th><th>Details</th></tr></thead>
            <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>{{ $row->created_at?->format('d M Y H:i') }}</td>
                    <td>{{ $names[match ($tab) {
                        'leads' => $row->assigned_to,
                        'assignments' => $row->assigned_to_user_id,
                        default => $row->user_id,
                    }] ?? 'Former member' }}</td>
                    <td>{{ $tab === 'leads' ? $row->name : $row->lead?->name }}</td>
                    <td class="text-break">
                        @if($tab === 'leads')
                            {{ $row->status }} · {{ $row->type }} · {{ $row->visit_status }} {{ $row->visit_date }}
                        @elseif($tab === 'responses')
                            {{ $row->note }}
                            @if($row->call_recording)
                                <audio controls preload="none" src="{{ route('admin.teams.recording', [$team, $row]) }}"></audio>
                            @endif
                        @else
                            <strong>{{ $row->event_type }}</strong> {{ $row->call_outcome }} {{ $row->phone }}
                            <div>{{ $row->displayMessage() }}</div>
                        @endif
                        @if($row->follow_up_date)
                            <div>Follow-up {{ $row->follow_up_date->format('d M Y H:i') }}</div>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center py-4">{{ $members->isEmpty() ? 'No salespeople assigned.' : 'No records found.' }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    {{ $rows->links() }}
</div>
@endsection
