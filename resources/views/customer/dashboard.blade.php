{{--
    Customer Experience Slice 4 — the customer home (user.home).

    Renders one App\Library\Dashboard\DashboardSnapshot, chosen by the
    resolved CustomerContext frame: Business Home, Agency Account Home, the
    Account-frame chooser, or the zero-Business state. Everything here was
    assembled by the presenters before this view ran — no query, no Auth
    lookup, no model call happens in these templates. No page stylesheet and
    no chart: detailed analysis lives in Results.
--}}
@extends('layouts/contentLayoutMaster')

@section('title', __('locale.menu.Dashboard'))

@section('content')
    {{-- The shared title bar (panels.breadcrumb) is switched off on this page
         so its <h2> never precedes the page's own <h1>. The View-as-client
         banner is rendered by the layout master (every page, every branch),
         so it is not repeated here. --}}
    <div class="customer-dashboard @if($dashboard->kind === \App\Library\Dashboard\DashboardSnapshot::KIND_BUSINESS && $dashboard->has(\App\Library\Dashboard\DashboardSnapshot::BAND_COMMAND)) customer-dashboard--hv2 @endif" data-role="dashboard" data-kind="{{ $dashboard->kind }}">
        <div class="mb-2" data-role="dashboard-header">
            <h1 class="text-page-title mb-0" id="dashboard-title">
                <span class="d-block text-caption text-uppercase text-muted" data-role="dashboard-frame">{{ $dashboard->frameLabel }}</span>
                <span data-role="dashboard-heading">{{ $dashboard->heading }}</span>
            </h1>
        </div>

        @if($dashboard->kind === \App\Library\Dashboard\DashboardSnapshot::KIND_BUSINESS && config('guided_setup.enabled'))
            @include('customer.guided-setup._home-resume')
        @endif

        @switch($dashboard->kind)
            @case(\App\Library\Dashboard\DashboardSnapshot::KIND_BUSINESS)
                @include('customer.dashboard.business-home', ['dashboard' => $dashboard])
                @break
            @case(\App\Library\Dashboard\DashboardSnapshot::KIND_AGENCY)
                @include('customer.dashboard.agency-home', ['dashboard' => $dashboard])
                @break
            @case(\App\Library\Dashboard\DashboardSnapshot::KIND_CHOOSER)
                @include('customer.dashboard.chooser', ['dashboard' => $dashboard])
                @break
            @default
                @include('layouts.partials.empty-state', $dashboard->emptyState)
        @endswitch
    </div>
@endsection

@php $homeChart = $dashboard->kind === \App\Library\Dashboard\DashboardSnapshot::KIND_BUSINESS
    && $dashboard->has(\App\Library\Dashboard\DashboardSnapshot::BAND_HEADLINES)
    && ($dashboard->band(\App\Library\Dashboard\DashboardSnapshot::BAND_HEADLINES)['seriesUrl'] ?? null) !== null; @endphp

@if($homeChart)
    @section('vendor-style')
        <link rel="stylesheet" href="{{ asset(mix('vendors/css/charts/apexcharts.css')) }}">
    @endsection

    @section('vendor-script')
        <script src="{{ asset(mix('vendors/js/charts/apexcharts.min.js')) }}"></script>
    @endsection

    @section('page-script')
        <script>
            (function () {
                // Unified Business Home §2.5 (H-3) — the new-contacts chart.
                // The page ships without a series: the browser asks B5's own
                // series endpoint for the SAME range the tiles above show,
                // and charts only a genuine payload. Colours and grid come
                // from the shared token namespace, exactly as Results does.
                //
                // Mounted again whenever the Business performance band is
                // updated in place (a new range), from the series URL that
                // band now carries — never from the one the page loaded with.
                if (typeof ApexCharts === 'undefined' || !window.PlatformTheme) { return; }

                var theme = window.PlatformTheme;
                var palette = theme.chartPalette();
                var LABEL_SPACING_PX = 110;
                var current = null;

                function mountChart(root) {
                    var mount = root.querySelector('[data-role="chart-new-contacts"]');

                    if (current) {
                        current.destroy();
                        current = null;
                    }

                    if (!mount) { return; }

                    function unavailable() {
                        mount.innerHTML = '<p class="text-caption mb-0">Chart data is unavailable right now.</p>';
                    }

                    fetch(mount.dataset.seriesUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                        .then(function (response) { return response.ok ? response.json() : Promise.reject(response.status); })
                        .then(function (payload) {
                            var chart = payload && payload.charts ? payload.charts.new_contacts : null;

                            if (!chart || !chart.series || !chart.series.new_contacts) { return Promise.reject('shape'); }

                            // The band may have been swapped again while this
                            // request was out; never draw into a detached mount.
                            if (!document.body.contains(mount)) { return; }

                            // No contact in the whole period: say so instead of drawing a flat line that looks like a result.
                            var hasActivity = chart.series.new_contacts.some(function (n) { return Number(n) > 0; });
                            if (!hasActivity) {
                                mount.style.minHeight = '0';
                                mount.innerHTML = '<div class="home-chart-empty" data-role="chart-empty"><strong>No activity to chart yet</strong><span>The trend chart appears once something happens in this period.</span></div>';
                                return;
                            }

                            var fitting = Math.max(2, Math.floor(mount.clientWidth / LABEL_SPACING_PX));
                            mount.innerHTML = '';

                            current = new ApexCharts(mount, {
                                chart: { type: 'area', height: 220, toolbar: { show: false }, zoom: { enabled: false }, fontFamily: 'inherit' },
                                colors: [palette[0]],
                                series: [{ name: 'New contacts', data: chart.series.new_contacts }],
                                grid: { borderColor: theme.chartGrid() },
                                xaxis: {
                                    type: 'category',
                                    categories: chart.labels,
                                    tickAmount: chart.labels.length > fitting ? fitting : undefined,
                                    labels: { style: { colors: theme.chartAxis() }, rotate: 0, rotateAlways: false, hideOverlappingLabels: true, trim: false },
                                    tooltip: { enabled: false }
                                },
                                yaxis: { labels: { style: { colors: theme.chartAxis() } }, min: 0, forceNiceScale: true },
                                tooltip: {
                                    theme: 'dark',
                                    style: { fontSize: '12px' },
                                    x: { formatter: function (value, opts) { return chart.tooltips[opts.dataPointIndex] || value; } }
                                },
                                dataLabels: { enabled: false },
                                stroke: { curve: 'straight', width: 2 },
                                fill: { opacity: 0.2 },
                                legend: { show: false }
                            });
                            current.render();
                        })
                        .catch(unavailable);
                }

                mountChart(document);

                document.addEventListener('async-region:updated', function (event) {
                    if (event.detail && event.detail.name === 'business-performance') {
                        mountChart(event.target);
                    }
                });
            })();
        </script>
    @endsection
@endif
