@extends('layouts/contentLayoutMaster')

{{-- Newsletters list. Same card list, filters and status badges as the Automations workflow list. --}}
@section('title', 'Newsletters')

@section('page-style')
    <link rel="stylesheet" href="{{ asset(mix('css/base/pages/automations-workflow-builder.css')) }}">
    <style>
        .nl-index__filters { display: inline-flex; flex-wrap: wrap; gap: .25rem; padding: .25rem; background: rgba(var(--bs-body-color-rgb, 75, 75, 75), .06); border-radius: .5rem; }
        .nl-index__filter { padding: .25rem .75rem; border-radius: .375rem; font-size: .8125rem; color: inherit; text-decoration: none; white-space: nowrap; }
        .nl-index__filter.is-active { background: var(--bs-card-bg, #fff); box-shadow: 0 1px 2px rgba(0,0,0,.08); font-weight: 600; }
        .nl-card { display: grid; grid-template-columns: minmax(0, 1.4fr) minmax(0, 1.2fr) 10rem 12rem auto; align-items: center; gap: 1rem; padding: .875rem 1rem; background: var(--bs-card-bg, #fff); border: 1px solid var(--bs-border-color, #ebe9f1); border-radius: .625rem; margin-bottom: .75rem; }
        .nl-card a.nl-name { font-weight: 600; color: var(--bs-heading-color, #2f2b3d); text-decoration: none; overflow-wrap: anywhere; }
        .nl-meta-label { display: block; font-size: .6875rem; letter-spacing: .04em; text-transform: uppercase; color: var(--bs-secondary-color, #6e6b7b); }
        .nl-meta-value { display: block; font-size: .8125rem; overflow-wrap: anywhere; }
        @media (max-width: 991.98px) { .nl-card { grid-template-columns: 1fr 1fr; } .nl-card > :first-child { grid-column: 1 / -1; } }
    </style>
@endsection

@section('content')
    @php
        $statusLabel = ['draft' => ['Draft', 'neutral'], 'scheduled' => ['Scheduled', 'warning'], 'sending' => ['Sending', 'warning'], 'sent' => ['Sent', 'success'], 'failed' => ['Failed', 'danger']];
        $filterUrl = fn (?string $s) => $basePath . '?' . http_build_query(array_filter(['status' => $s, 'q' => $searchTerm ?: null]));
    @endphp

    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-0">Newsletters</h4>
            <p class="text-muted mb-0">Write, design, test and send email to your contact lists. <strong class="text-body">{{ $counts['total'] ?? 0 }} total</strong></p>
        </div>
        <x-button variant="primary" size="sm" icon="plus" href="{{ $basePath }}/new" data-role="nl-new">New newsletter</x-button>
    </div>

    @if (($counts['total'] ?? 0) === 0)
        <x-card>
            <x-empty-state icon="mail" title="No newsletters yet" description="Create a draft, design it, send yourself a test, then send or schedule it.">
                <x-slot:action>
                    <x-button variant="primary" size="sm" icon="plus" href="{{ $basePath }}/new">New newsletter</x-button>
                </x-slot:action>
            </x-empty-state>
        </x-card>
    @else
        <div class="d-flex flex-wrap gap-2 justify-content-between mb-3">
            <nav class="nl-index__filters" aria-label="Filter newsletters">
                <a href="{{ $filterUrl(null) }}" class="nl-index__filter @if (! $activeFilter) is-active @endif">All {{ $counts['total'] }}</a>
                @foreach ($statusLabel as $key => [$label])
                    <a href="{{ $filterUrl($key) }}" class="nl-index__filter @if ($activeFilter === $key) is-active @endif" data-filter="{{ $key }}">{{ $label }} {{ $counts[$key] ?? 0 }}</a>
                @endforeach
            </nav>
            <form method="GET" action="{{ $basePath }}" role="search">
                @if ($activeFilter)<input type="hidden" name="status" value="{{ $activeFilter }}">@endif
                <input type="search" name="q" value="{{ $searchTerm }}" class="form-control form-control-sm" placeholder="Search newsletters" aria-label="Search newsletters">
            </form>
        </div>

        @foreach ($newsletters as $n)
            @php
                [$label, $variant] = $statusLabel[$n->status] ?? [ucfirst($n->status), 'neutral'];
                $when = $n->status === 'sent' ? $n->sent_at : $n->scheduled_at;
                $audience = $n->contact_group_id ? ($lists[$n->contact_group_id]['name'] ?? '—') : 'No list chosen';
            @endphp
            <div class="nl-card" data-role="nl-row" data-uid="{{ $n->uid }}">
                <div>
                    <a class="nl-name" href="{{ $basePath }}/{{ $n->uid }}">{{ $n->name }}</a>
                    <div class="mt-50"><x-badge variant="{{ $variant }}">{{ $label }}</x-badge></div>
                </div>
                <div><span class="nl-meta-label">Subject</span><span class="nl-meta-value">{{ $n->subject !== '' ? $n->subject : '—' }}</span></div>
                <div><span class="nl-meta-label">Audience</span><span class="nl-meta-value">{{ $audience }}</span></div>
                <div>
                    <span class="nl-meta-label">{{ $n->status === 'sent' ? 'Sent' : 'Scheduled' }}</span>
                    <span class="nl-meta-value">{{ $when ? $when->copy()->setTimezone($timezone)->format('M j, Y, g:i A') : '—' }}</span>
                </div>
                <div class="d-flex gap-1">
                    <a href="{{ $basePath }}/{{ $n->uid }}" class="btn btn-sm btn-outline-primary">Open</a>
                    <form method="POST" action="{{ $basePath }}/{{ $n->uid }}/duplicate">@csrf
                        <button class="btn btn-sm btn-outline-secondary" data-role="nl-duplicate" type="submit">Duplicate</button>
                    </form>
                </div>
            </div>
        @endforeach

        {{ $newsletters->links() }}
    @endif
@endsection
