@push('styles')
    <link rel="stylesheet" href="{{ asset('css/shared/overview-metrics.css') . '?v=' . filemtime(public_path('css/shared/overview-metrics.css')) }}">
@endpush

@php
    $metricToday = \Carbon\CarbonImmutable::parse($overviewMetrics['as_of'], 'Asia/Manila');
    $metricTodayDate = $metricToday->toDateString();
    $metricMonthStart = $metricToday->startOfMonth()->toDateString();
    $metricBookingsRoute = $overviewMetricsBookingsRoute ?? null;
    $metricBookingsUrl = fn (array $query = []) => $metricBookingsRoute
        ? route($metricBookingsRoute, $query)
        : null;
    $busiestDate = $overviewMetrics['busiest_day']['date'] ?? null;
    $primaryMetricCards = [
        [
            'key' => 'today-bookings',
            'title' => 'Bookings today',
            'icon' => 'calendar-check',
            'accent' => 'today',
            'value' => number_format($overviewMetrics['periods']['today']['bookings'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'board', 'date' => $metricTodayDate]),
            'aria_label' => 'Bookings today, view in Bookings',
        ],
        [
            'key' => 'today-pending',
            'title' => 'Pending payment holds today',
            'icon' => 'hourglass',
            'accent' => 'pending',
            'value' => number_format($overviewMetrics['periods']['today']['pending'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'list', 'status' => 'pending', 'date' => $metricTodayDate]),
            'aria_label' => 'Pending payment holds today, view in Bookings',
        ],
        [
            'key' => 'week-bookings',
            'title' => 'Bookings this week',
            'icon' => 'calendar',
            'accent' => 'week',
            'value' => number_format($overviewMetrics['periods']['week']['bookings'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'list']),
            'aria_label' => 'Bookings this week, view the bookings list',
        ],
        [
            'key' => 'month-bookings',
            'title' => 'Bookings this month',
            'icon' => 'calendar',
            'accent' => 'month',
            'value' => number_format($overviewMetrics['periods']['month']['bookings'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'month', 'date' => $metricMonthStart]),
            'aria_label' => 'Bookings this month, view in Bookings',
        ],
        [
            'key' => 'total-bookings',
            'title' => 'Bookings all time',
            'icon' => 'bar-chart',
            'accent' => 'total',
            'value' => number_format($overviewMetrics['periods']['total']['bookings'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'list']),
            'aria_label' => 'Bookings all time, view the bookings list',
        ],
    ];
    $secondaryMetricCards = [
        [
            'key' => 'month-cancelled',
            'title' => 'Cancelled this month',
            'icon' => 'calendar-x',
            'accent' => 'cancelled',
            'value' => number_format($overviewMetrics['cancelled']['month'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'list', 'status' => 'cancelled']),
            'aria_label' => 'Cancelled this month, view cancelled bookings',
        ],
        [
            'key' => 'month-moves',
            'title' => 'Moves recorded by admin this month',
            'icon' => 'refresh',
            'accent' => 'moves',
            'value' => number_format($overviewMetrics['moves_recorded']['month'] ?? 0),
            'detail' => '',
            'url' => $overviewMetricsActivityUrl ?? null,
            'aria_label' => 'Moves recorded by admin this month, view Activity Log',
        ],
        [
            'key' => 'month-open-plays',
            'title' => 'Open plays this month',
            'icon' => 'padel',
            'accent' => 'open-play',
            'value' => number_format($overviewMetrics['open_play_counts']['month'] ?? 0),
            'detail' => '',
            'url' => $metricBookingsUrl(['view' => 'month', 'date' => $metricMonthStart]),
            'aria_label' => 'Open plays this month, view the month in Bookings',
        ],
        [
            'key' => 'busiest-day',
            'title' => 'Busiest day this month',
            'icon' => 'calendar',
            'accent' => 'busiest-day',
            'value' => $busiestDate
                ? \Carbon\CarbonImmutable::parse($busiestDate, 'Asia/Manila')->format('M j')
                : '—',
            'detail' => ! empty($overviewMetrics['busiest_day']['bookings'])
                ? number_format($overviewMetrics['busiest_day']['bookings']).' bookings'
                : '',
            'url' => $metricBookingsUrl([
                'view' => 'board',
                'date' => $busiestDate ?: $metricTodayDate,
            ]),
            'aria_label' => 'Busiest day this month, view in Bookings',
        ],
        [
            'key' => 'busiest-hour',
            'title' => 'Busiest booking start hour this month',
            'icon' => 'clock',
            'accent' => 'busiest-hour',
            'value' => $overviewMetrics['busiest_hour']['hour'] ?? '—',
            'detail' => ! empty($overviewMetrics['busiest_hour']['bookings'])
                ? number_format($overviewMetrics['busiest_hour']['bookings']).' booking starts'
                : '',
            'url' => $metricBookingsUrl(['view' => 'month', 'date' => $metricMonthStart]),
            'aria_label' => 'Busiest booking start hour this month, view the month in Bookings',
        ],
    ];
@endphp

<section
    class="overview-metrics"
    data-overview-metrics
    data-refresh-url="{{ $overviewMetricsUrl ?? '' }}"
    data-bookings-url="{{ $metricBookingsRoute ? route($metricBookingsRoute) : '' }}"
    data-show-open-play-sessions="{{ ($showOpenPlaySessions ?? false) ? 'true' : 'false' }}"
    aria-labelledby="overviewMetricsTitle"
>
    <header class="overview-metrics-header">
        <div>
            <h2 id="overviewMetricsTitle">Booking activity</h2>
            <p data-overview-metrics-updated role="status" aria-live="polite">
                As of {{ \Carbon\CarbonImmutable::parse($overviewMetrics['as_of'], 'Asia/Manila')->format('M j, g:i A') }} Manila time
            </p>
        </div>
    </header>

    <div class="overview-metrics-grid" role="group" aria-label="Booking totals">
        @foreach ($primaryMetricCards as $card)
            @include('partials.overview-metric-card', ['card' => $card])
        @endforeach
    </div>

    <div class="overview-metrics-grid overview-metrics-grid-secondary" role="group" aria-label="Other venue activity">
        @foreach ($secondaryMetricCards as $card)
            @include('partials.overview-metric-card', ['card' => $card])
        @endforeach
    </div>

    @if (($showOpenPlaySessions ?? false) === true)
        <section class="overview-metrics-sessions" aria-labelledby="overviewMetricsSessionsTitle">
            <h3 id="overviewMetricsSessionsTitle">Open play sessions</h3>
            <div class="overview-metrics-session-list" data-overview-metrics-sessions>
                @forelse ($overviewMetrics['open_play_sessions'] ?? [] as $session)
                    <a
                        class="overview-metrics-session overview-metrics-session--link has-card-icon"
                        data-accent="joining"
                        href="{{ route($metricBookingsRoute, ['view' => 'week', 'date' => $session['date']]) }}"
                        aria-label="View {{ $session['title'] }} on {{ $session['date_label'] }} in Bookings, {{ number_format($session['joining_count']) }}{{ $session['max_players'] !== null ? ' of '.number_format($session['max_players']) : '' }} joining"
                    >
                        <x-card-icon name="padel" />
                        <div class="overview-metrics-session-copy">
                            <h4>{{ $session['title'] }}</h4>
                            <p>{{ $session['date_label'] }} · {{ $session['time'] }}</p>
                            <p>{{ $session['court'] }}</p>
                        </div>
                        <span class="overview-metrics-joining">
                            {{ number_format($session['joining_count']) }}@if ($session['max_players'] !== null) / {{ number_format($session['max_players']) }}@endif joining
                        </span>
                    </a>
                @empty
                    <p class="overview-metrics-empty">No open play sessions.</p>
                @endforelse
            </div>
        </section>
    @endif

    <p class="overview-metrics-error" data-overview-metrics-error role="alert" hidden>
        Overview metrics could not refresh.
        @if (! empty($overviewMetricsUrl))
        <button type="button" class="btn-secondary" data-overview-metrics-retry>Retry</button>
        @endif
    </p>

    <script type="application/json" data-overview-metrics-payload>{!! json_encode($overviewMetrics, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!}</script>
</section>

@push('scripts')
    <script src="{{ asset('js/shared/overview-metrics.js') . '?v=' . filemtime(public_path('js/shared/overview-metrics.js')) }}" defer></script>
@endpush
