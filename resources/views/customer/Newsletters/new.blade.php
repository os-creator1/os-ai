@extends('layouts/contentLayoutMaster')

@section('title', 'New newsletter')

@section('content')
    <h4 class="mb-1">New newsletter</h4>
    <p class="text-muted">Choose how to start. You can change your mind later without losing your words.</p>

    <form method="POST" action="{{ $basePath }}" class="row g-3" data-role="nl-new-form">
        @csrf
        <div class="col-12 col-lg-6">
            <label class="form-label" for="nl-name">Newsletter name <span class="text-muted">(only you see this)</span></label>
            <input class="form-control" id="nl-name" name="name" maxlength="160" placeholder="e.g. December update">
        </div>
        <div class="col-12">
            <div class="row g-3">
                <div class="col-12 col-md-6 col-xl-4">
                    <button class="card h-100 w-100 text-start p-3 border" name="mode" value="simple" data-role="start-simple" type="submit">
                        <strong>Simple email</strong>
                        <span class="text-muted small">A personal-looking note: subject, preview text and a message with links.</span>
                    </button>
                </div>
                <div class="col-12 col-md-6 col-xl-4">
                    <button class="card h-100 w-100 text-start p-3 border" name="mode" value="designed" data-role="start-designed" type="submit">
                        <strong>Designed email</strong>
                        <span class="text-muted small">A visual block editor: images, buttons, columns and your brand colours.</span>
                    </button>
                </div>
            </div>
        </div>
    </form>

    @if ($designs->isNotEmpty())
        <h5 class="mt-4">Start from a saved design</h5>
        <p class="text-muted small">Your newsletter gets its own copy. Changing the design later never changes it.</p>
        <div class="row g-3">
            @foreach ($designs as $design)
                <div class="col-12 col-md-6 col-xl-4">
                    <form method="POST" action="{{ $basePath }}">@csrf
                        <input type="hidden" name="design_uid" value="{{ $design->uid }}">
                        <input type="hidden" name="name" value="{{ $design->name }}">
                        <button class="card w-100 text-start p-3 border" type="submit" data-role="start-design">
                            <strong>{{ $design->name }}</strong>
                            <span class="text-muted small">{{ ucfirst($design->mode) }} email</span>
                        </button>
                    </form>
                </div>
            @endforeach
        </div>
    @endif

    @if ($previous->isNotEmpty())
        <h5 class="mt-4">Duplicate a previous issue</h5>
        @foreach ($previous as $p)
            <form method="POST" action="{{ $basePath }}/{{ $p->uid }}/duplicate" class="d-inline">@csrf
                <button class="btn btn-sm btn-outline-secondary mb-1" type="submit">{{ $p->name }}</button>
            </form>
        @endforeach
    @endif
@endsection
