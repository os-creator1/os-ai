@extends('layouts/contentLayoutMaster')

{{-- Shared frame of the Agency SEO screens: theme styles, page header, flash, pause state and the small behaviours. --}}

@section('title', trim($__env->yieldContent('seo-title')) ?: 'Client SEO')

@section('content')
@include('customer.agency.seo._styles')
<section class="mgseo" data-page="agency-seo-@yield('seo-page')">
    <div class="ph">
        <div>
            <h1>@yield('seo-title')</h1>
            <div class="mut">@yield('seo-sub')</div>
        </div>
        @yield('seo-actions')
        @if($seoSettings->paused_at)
            <span class="pill r"><span class="dot" style="background:#C2463B"></span>Automation paused</span>
        @elseif(! $seoSettings->automation_enabled)
            <span class="pill a">Automation off</span>
        @else
            <span class="pill g"><span class="dot" style="background:#1F8A55"></span>Automation on</span>
        @endif
    </div>

    <nav class="tabs" aria-label="Client SEO">
        @foreach(['index' => 'Overview', 'approvals' => 'Approvals', 'clients' => 'Clients', 'gbp' => 'Google profiles', 'rankings' => 'Rank tracking', 'keywords' => 'Keywords',
            'content' => 'Content', 'reviews' => 'Reviews', 'reports' => 'Reports', 'activity' => 'Activity', 'presets' => 'Presets', 'automation' => 'Automation'] as $screen => $label)
            @php $on = request()->routeIs('customer.workspaces.agency.seo.'.$screen) || ($screen === 'clients' && request()->routeIs('customer.workspaces.agency.seo.client'))
                || ($screen === 'gbp' && request()->routeIs('customer.workspaces.agency.seo.gbp.client')); @endphp
            <a @class(['on' => $on]) @if($on) aria-current="page" @endif href="{{ route('customer.workspaces.agency.seo.'.$screen, [$agencyWorkspace->uid]) }}">{{ $label }}</a>
        @endforeach
    </nav>

    @if(session('message'))
        <div class="banner {{ ['success' => 'g', 'error' => 'r', 'warning' => 'a'][session('status')] ?? 'b' }}" role="status"><span>{{ session('message') }}</span></div>
    @endif
    @if($errors->any())
        <div class="banner r" role="alert"><span>{{ $errors->first() }}</span></div>
    @endif
    @if($seoSettings->paused_at)
        <div class="banner r">
            <span><b>Everything is paused.</b> Nothing is published, sent or bought until you resume.</span>
            <form method="POST" action="{{ route('customer.workspaces.agency.seo.pause', [$agencyWorkspace->uid]) }}">@csrf<input type="hidden" name="pause" value="0"><button class="btn s">Resume</button></form>
        </div>
    @endif

    @yield('seo')
</section>
@include('customer.agency.seo._script')
@endsection
