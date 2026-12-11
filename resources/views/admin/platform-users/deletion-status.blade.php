@extends('layouts/contentLayoutMaster')

@section('title', 'Permanent deletion')

@section('content')
    <section id="admin-platform-user-deletion-status">
        @include('admin.partials.flash')

        <div class="card border-danger">
            <div class="card-header"><h4 class="card-title text-danger">Permanent deletion: account {{ \Illuminate\Support\Str::limit($closure->user_uid, 8, '') }}@if (! $closure->released_at) ({{ $closure->user_email }})@endif</h4>
                <p class="text-muted small mb-0 mt-50">Requested {{ $closure->created_at?->toDayDateTimeString() }} · reference {{ $closure->uid }}</p></div>
            <div class="card-body">
                @if ($closure->state->value === 'deleted')
                    <p><span class="badge badge-light-danger">Permanently deleted</span> The login and email address were released and the cleanup finished.</p>
                @else
                    <div class="alert alert-warning" role="status"><div class="alert-body">
                        <strong>Not permanently deleted yet.</strong>
                        @if ($closure->released_at)The login and email address are already released, but cleanup is not finished.@else Access is blocked, but cleanup is not finished.@endif
                        @foreach ($closure->pending_items ?? [] as $item)<div>• {{ $item }}</div>@endforeach
                    </div></div>
                    <form method="POST" action="{{ route('admin.platform-users.closure.retry', $closure->user_uid) }}">@csrf
                        <button class="btn btn-outline-danger" type="submit">Retry now</button>
                    </form>
                @endif
                <a class="btn btn-link ps-0" href="{{ route('admin.platform-users.index') }}">Back to Users</a>
            </div>
        </div>
    </section>
@endsection
