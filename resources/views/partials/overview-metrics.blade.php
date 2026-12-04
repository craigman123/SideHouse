@push('styles')
    <link rel="stylesheet" href="{{ asset('css/shared/overview-metrics.css') . '?v=' . filemtime(public_path('css/shared/overview-metrics.css')) }}">
@endpush

<section
    class="overview-metrics"
    data-overview-metrics
    data-refresh-url="{{ $overviewMetricsUrl ?? '' }}"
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
        <article class="overview-metric-card">
            <h3>Bookings today</h3>
            <p data-metric-value="today-bookings">{{ number_format($overviewMetrics['periods']['today']['bookings'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Pending payment holds today</h3>
            <p data-metric-value="today-pending">{{ number_format($overviewMetrics['periods']['today']['pending'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Bookings this week</h3>
            <p data-metric-value="week-bookings">{{ number_format($overviewMetrics['periods']['week']['bookings'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Bookings this month</h3>
            <p data-metric-value="month-bookings">{{ number_format($overviewMetrics['periods']['month']['bookings'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Bookings all time</h3>
            <p data-metric-value="total-bookings">{{ number_format($overviewMetrics['periods']['total']['bookings'] ?? 0) }}</p>
        </article>
    </div>

    <div class="overview-metrics-grid overview-metrics-grid-secondary" role="group" aria-label="Other venue activity">
        <article class="overview-metric-card">
            <h3>Cancelled this month</h3>
            <p data-metric-value="month-cancelled">{{ number_format($overviewMetrics['cancelled']['month'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Moves recorded by admin this month</h3>
            <p data-metric-value="month-moves">{{ number_format($overviewMetrics['moves_recorded']['month'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Open plays this month</h3>
            <p data-metric-value="month-open-plays">{{ number_format($overviewMetrics['open_play_counts']['month'] ?? 0) }}</p>
        </article>
        <article class="overview-metric-card">
            <h3>Busiest day this month</h3>
            <p data-metric-value="busiest-day">
                {{ ! empty($overviewMetrics['busiest_day']['date']) ? \Carbon\CarbonImmutable::parse($overviewMetrics['busiest_day']['date'], 'Asia/Manila')->format('M j') : '—' }}
            </p>
            <span data-metric-detail="busiest-day">
                @if (! empty($overviewMetrics['busiest_day']['bookings']))
                    {{ number_format($overviewMetrics['busiest_day']['bookings']) }} bookings
                @endif
            </span>
        </article>
        <article class="overview-metric-card">
            <h3>Busiest booking start hour this month</h3>
            <p data-metric-value="busiest-hour">
                {{ $overviewMetrics['busiest_hour']['hour'] ?? '—' }}
            </p>
            <span data-metric-detail="busiest-hour">
                @if (! empty($overviewMetrics['busiest_hour']['bookings']))
                    {{ number_format($overviewMetrics['busiest_hour']['bookings']) }} booking starts
                @endif
            </span>
        </article>
    </div>

    @if (($showOpenPlaySessions ?? false) === true)
        <section class="overview-metrics-sessions" aria-labelledby="overviewMetricsSessionsTitle">
            <h3 id="overviewMetricsSessionsTitle">Open play sessions</h3>
            <div class="overview-metrics-session-list" data-overview-metrics-sessions>
                @forelse ($overviewMetrics['open_play_sessions'] ?? [] as $session)
                    <article class="overview-metrics-session">
                        <div class="overview-metrics-session-copy">
                            <h4>{{ $session['title'] }}</h4>
                            <p>{{ $session['date_label'] }} · {{ $session['time'] }}</p>
                            <p>{{ $session['court'] }}</p>
                        </div>
                        <span class="overview-metrics-joining">
                            {{ number_format($session['joining_count']) }}@if ($session['max_players'] !== null) / {{ number_format($session['max_players']) }}@endif joining
                        </span>
                    </article>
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
