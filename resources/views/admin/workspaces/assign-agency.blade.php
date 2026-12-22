@extends('layouts/contentLayoutMaster')

@section('title', 'Assign agency')

@section('content')
    <div class="row justify-content-center">
        <div class="col-12 col-lg-9">
            <a href="{{ route('admin.workspaces.show', $workspace) }}">← Back to {{ $workspace->name }}</a>
            <h2 class="my-2">Assign an existing client</h2>
            <x-card title="{{ $workspace->name }}">
                <p>{{ $workspace->owner?->email }} · {{ $workspace->uid }}</p>
                @if ($problem || $errors->any())
                    <x-alert variant="danger" role="alert">{{ $problem ?: $errors->first() }}</x-alert>
                @endif
                @if ($review)
                    <p class="mb-1">Managing agency <strong>{{ $agency->name }}</strong> · {{ $agency->owner?->email }} · {{ $agency->uid }}</p>
                    <a href="{{ route('admin.workspaces.agency.review', $workspace) }}">Choose another agency</a>
                @elseif ($agencies->isEmpty())
                    <p>No other active agency workspace is available.</p>
                @else
                    <form method="get" action="{{ route('admin.workspaces.agency.review', $workspace) }}">
                        <label for="agency" class="form-label">Managing agency</label>
                        <select id="agency" class="form-select mb-2" name="agency" required>
                            <option value="">Choose an agency</option>
                            @foreach ($agencies as $option)
                                <option value="{{ $option->uid }}" @selected($agency?->is($option))>{{ $option->name }} · {{ $option->owner?->email }} · {{ $option->uid }}</option>
                            @endforeach
                        </select>
                        <button class="btn btn-outline-primary" type="submit">Review assignment</button>
                    </form>
                @endif
            </x-card>

            @if ($review)
                <x-card title="Review access">
                    <p><strong>{{ $agency->name }}</strong> will manage the entire <strong>{{ $workspace->name }}</strong> workspace,
                        including future businesses. Agency admins and staff can access client data and act on the client's behalf.</p>
                    <ul>
                        @foreach ($businesses as $business)
                            <li>{{ $business->name }} · {{ $business->status->value }} · {{ $business->uid }}</li>
                        @endforeach
                    </ul>
                    <p>Ownership, subscriptions and payer settings stay the same. Agency branding may apply.
                        If the agency loses account access, the client can also lose access.</p>
                    <form method="post" action="{{ route('admin.workspaces.agency.assign', $workspace) }}">
                        @csrf
                        <input type="hidden" name="review" value="{{ $review }}">
                        <div class="form-check mb-2">
                            <input class="form-check-input" id="confirmed" type="checkbox" name="confirmed" value="1" required>
                            <label class="form-check-label" for="confirmed">I have permission to grant {{ $agency->name }} access to this entire workspace.</label>
                        </div>
                        <button type="submit" class="btn btn-primary">Assign to {{ $agency->name }}</button>
                        <a class="btn btn-link" href="{{ route('admin.workspaces.show', $workspace) }}">Cancel</a>
                    </form>
                </x-card>
            @endif
        </div>
    </div>
@endsection
