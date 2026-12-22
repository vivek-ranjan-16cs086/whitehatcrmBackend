@extends('layouts.admin')
@section('title', 'My teams')
@section('page-title', 'My teams')
@section('content')
<div class="list-group">
    @foreach($teams as $team)
        <div class="list-group-item d-flex align-items-center justify-content-between flex-wrap gap-2 p-3">
            <div>
                <strong>{{ $team->name }}</strong>
                <div class="text-muted">{{ $team->projectList()->implode('name', ', ') ?: 'No project' }} · {{ $team->members_count }} salespeople</div>
            </div>
            @if($team->projectList()->isNotEmpty())
                <a href="{{ route('admin.teams.activity', $team) }}" class="btn btn-outline-primary">View activity</a>
            @endif
        </div>
    @endforeach
</div>
@endsection
