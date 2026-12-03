@extends('layouts.app')

@section('title', 'Overview | Side House')
@section('page-title', 'Overview')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin/system-integrity.css') . '?v=' . filemtime(public_path('css/admin/system-integrity.css')) }}">
@endpush

@section('content')
    @php
        $securityChecks = $systemIntegrity['security'];
        $healthChecks = $systemIntegrity['system_health'];
        $securityHasOutstandingChecks = collect($securityChecks)->contains(
            fn ($check) => in_array($check['status'], ['problem', 'unavailable'], true)
        );
        $healthHasOutstandingChecks = collect($healthChecks)->contains(
            fn ($check) => in_array($check['status'], ['problem', 'unavailable'], true)
        );
        $summaryState = $systemIntegrity['summary']['state'];
        $summaryLabel = match ($summaryState) {
            'critical' => 'Critical',
            'warnings' => 'Warnings',
            default => 'All good',
        };
        $trend = $systemIntegrity['traffic']['trend'];
        $maxTrend = max(1, (int) collect($trend)->max('count'));
        $trendPoints = collect($trend)->values()->map(function ($point, $index) use ($trend, $maxTrend) {
            $x = count($trend) > 1 ? round($index * 600 / (count($trend) - 1), 1) : 0;
            $y = round(76 - ((int) $point['count'] / $maxTrend * 68), 1);
            return $x.','.$y;
        })->implode(' ');
    @endphp

    <div class="system-integrity-page">
        <section class="system-integrity-summary system-integrity-summary--{{ $summaryState }}" aria-label="System status summary">
            <div class="system-integrity-summary-state">
                <span class="system-integrity-status-mark" aria-hidden="true"></span>
                <div>
                    <span class="system-integrity-eyebrow">System status</span>
                    <h2>{{ $summaryLabel }}</h2>
                </div>
                <x-card-icon name="gauge" aria-hidden="true" />
            </div>
            <div class="system-integrity-summary-counts">
                <div><strong>{{ number_format($systemIntegrity['summary']['critical_count']) }}</strong><span>Critical</span></div>
                <div><strong>{{ number_format($systemIntegrity['summary']['warning_count']) }}</strong><span>Warnings</span></div>
            </div>
            <div class="system-integrity-summary-actions">
                <p>Updated at <time datetime="{{ $systemIntegrity['updated_at'] }}">{{ \Illuminate\Support\Carbon::parse($systemIntegrity['updated_at'])->format('M j, Y g:i:s A') }}</time></p>
                <a class="system-integrity-refresh has-card-icon" href="{{ role_route('admin.dashboard', ['refresh' => 1]) }}" aria-label="Refresh" title="Refresh">
                    <x-card-icon name="refresh" aria-hidden="true" />
                </a>
            </div>
        </section>

        <section class="system-integrity-kpis" aria-label="Key metrics">
            <article class="system-integrity-kpi has-card-icon">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Requests / min</span>
                    <x-card-icon name="trending-up" aria-hidden="true" />
                </div>
                <strong>{{ $systemIntegrity['traffic']['available'] ? number_format($systemIntegrity['traffic']['requests_per_minute'], 2) : 'Unavailable' }}</strong>
                <span>15-minute average</span>
            </article>
            <article class="system-integrity-kpi has-card-icon">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Error rate</span>
                    <x-card-icon name="alert" aria-hidden="true" />
                </div>
                <strong>{{ $systemIntegrity['traffic']['available'] ? number_format($systemIntegrity['traffic']['error_rate'], 1).'%' : 'Unavailable' }}</strong>
                <span>4xx + 5xx in the last 15 minutes</span>
            </article>
            <article class="system-integrity-kpi has-card-icon">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Users online</span>
                    <x-card-icon name="people" aria-hidden="true" />
                </div>
                <strong>{{ $systemIntegrity['users_online']['available'] ? number_format($systemIntegrity['users_online']['total']) : 'Unavailable' }}</strong>
                <span>Active in the last 5 minutes</span>
                @if ($systemIntegrity['users_online']['available'])
                    <small class="system-integrity-kpi-breakdown">
                        Customers {{ number_format($systemIntegrity['users_online']['roles']['customer']) }}
                        · Staff {{ number_format($systemIntegrity['users_online']['roles']['staff']) }}
                        · Admins {{ number_format($systemIntegrity['users_online']['roles']['admin']) }}
                        · Owners {{ number_format($systemIntegrity['users_online']['roles']['owner']) }}
                    </small>
                @else
                    <small class="system-integrity-kpi-unavailable">Couldn't check users online.</small>
                @endif
            </article>
            <article class="system-integrity-kpi has-card-icon">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Mean response · 5 min</span>
                    <x-card-icon name="clock" aria-hidden="true" />
                </div>
                <strong>{{ $systemIntegrity['metrics']['average_response_time_ms'] !== null ? number_format($systemIntegrity['metrics']['average_response_time_ms'], 1).' ms' : 'Unavailable' }}</strong>
                <span>Arithmetic mean of recent application requests</span>
            </article>
        </section>

        <section class="system-integrity-panel system-integrity-traffic" aria-labelledby="traffic-heading">
            <div class="system-integrity-panel-heading">
                <div class="system-integrity-panel-title">
                    <div>
                        <span class="system-integrity-eyebrow">Live overview</span>
                        <h2 id="traffic-heading">Traffic</h2>
                    </div>
                    <x-card-icon name="bar-chart" aria-hidden="true" />
                </div>
                @if ($systemIntegrity['traffic']['available'] && $systemIntegrity['traffic']['counting_since'])
                    <p>Counting since <time datetime="{{ $systemIntegrity['traffic']['counting_since'] }}">{{ \Illuminate\Support\Carbon::parse($systemIntegrity['traffic']['counting_since'])->format('M j, g:i A') }}</time></p>
                @elseif ($systemIntegrity['traffic']['available'])
                    <p>Counting since first eligible request</p>
                @endif
            </div>

            @if (! $systemIntegrity['traffic']['available'])
                <p class="system-integrity-unavailable" role="status">Traffic stats unavailable.</p>
            @else
                @if (! $systemIntegrity['traffic']['has_data'])
                    <p class="system-integrity-empty">No traffic data yet. Counts begin with the next eligible request.</p>
                @endif

                <div class="system-integrity-traffic-total">
                    <strong>{{ number_format($systemIntegrity['traffic']['total_15m']) }}</strong>
                    <span>requests in the last 15 minutes</span>
                </div>

                <div class="system-integrity-method-grid">
                    @foreach ($systemIntegrity['traffic']['methods'] as $method => $stats)
                        <article class="system-integrity-method has-card-icon">
                            <div class="system-integrity-method-heading">
                                <span>{{ $method }}</span>
                                <x-card-icon name="bar-chart" class="icon-chip--compact" aria-hidden="true" />
                            </div>
                            <strong>{{ number_format($stats['per_minute'], 2) }}<small>/min</small></strong>
                            <span>{{ number_format($stats['share'], 1) }}% of traffic</span>
                        </article>
                    @endforeach
                </div>

                <div class="system-integrity-traffic-bottom">
                    <div class="system-integrity-status-shares has-card-icon">
                        <div class="system-integrity-subheading">
                            <h3>Status share</h3>
                            <x-card-icon name="pie" class="icon-chip--compact" aria-hidden="true" />
                        </div>
                        @foreach ($systemIntegrity['traffic']['status_classes'] as $class => $stats)
                            <div class="system-integrity-status-share"><span>{{ $class }}</span><strong>{{ number_format($stats['share'], 1) }}%</strong></div>
                        @endforeach
                    </div>
                    <div class="system-integrity-sparkline">
                        <div class="system-integrity-sparkline-heading">
                            <div class="system-integrity-subheading">
                                <h3>Requests per minute</h3>
                                <x-card-icon name="trending-up" class="icon-chip--compact" aria-hidden="true" />
                            </div>
                            <span>Last 60 minutes</span>
                        </div>
                        @if ($systemIntegrity['traffic']['has_data'])
                            <svg viewBox="0 0 600 84" role="img" aria-label="Request volume over the last 60 minutes">
                                <line x1="0" y1="78" x2="600" y2="78"></line>
                                <polyline points="{{ $trendPoints }}"></polyline>
                            </svg>
                            <div class="system-integrity-sparkline-labels"><span>60 min ago</span><span>Now</span></div>
                        @else
                            <p class="system-integrity-empty">Trend will appear when requests are recorded.</p>
                        @endif
                    </div>
                </div>
            @endif
        </section>

        <section class="system-integrity-panel system-integrity-metrics" aria-labelledby="runtime-heading">
            <div class="system-integrity-panel-heading">
                <div><span class="system-integrity-eyebrow">Runtime</span><h2 id="runtime-heading">Server metrics</h2></div>
                <p>Read-only snapshot</p>
            </div>
            <div class="system-integrity-metric-grid">
                <div><span>Database connections</span><strong>{{ $systemIntegrity['metrics']['active_connections'] !== null ? number_format($systemIntegrity['metrics']['active_connections']) : 'Unavailable' }}</strong></div>
                <div><span>Queries / min</span><strong>{{ $systemIntegrity['metrics']['queries_per_minute'] !== null ? number_format($systemIntegrity['metrics']['queries_per_minute']) : 'Unavailable' }}</strong></div>
                <div><span>PHP memory</span><strong>{{ $systemIntegrity['metrics']['php_memory_bytes'] !== null ? number_format($systemIntegrity['metrics']['php_memory_bytes'] / 1048576, 1).' MB' : 'Unavailable' }}</strong></div>
                <div><span>Server load</span><strong>{{ $systemIntegrity['metrics']['server_load'] !== null ? number_format($systemIntegrity['metrics']['server_load'], 2) : 'Unavailable' }}</strong></div>
            </div>
        </section>

        <div class="system-integrity-check-sections">
            <section class="system-integrity-panel system-integrity-section" aria-labelledby="security-heading">
                <div class="system-integrity-panel-heading">
                    <div><span class="system-integrity-eyebrow">Access and accounts</span><h2 id="security-heading">Security</h2></div>
                    <x-card-icon name="shield" aria-hidden="true" />
                </div>
                <div class="system-integrity-checks">
                    @foreach ($securityChecks as $check)
                        @if ($check['status'] === 'problem')
                            <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                                <div class="system-integrity-check-heading"><h3>{{ $check['name'] }}</h3><span class="system-integrity-severity"><x-card-icon name="alert" class="icon-chip--compact" aria-hidden="true" />{{ ucfirst($check['severity']) }}</span></div>
                                <p>{{ $check['message'] }}</p>
                                <dl class="system-integrity-details"><div><dt>Count</dt><dd>{{ number_format($check['count']) }}</dd></div><div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div></dl>
                                @if (! empty($check['roles']))
                                    <p class="system-integrity-role-counts">By role:
                                        @foreach ($check['roles'] as $role => $count)<span>{{ ucfirst($role) }} {{ number_format($count) }}{{ ! $loop->last ? ',' : '' }}</span>@endforeach
                                    </p>
                                @endif
                            </article>
                        @elseif ($check['status'] === 'unavailable')
                            <p class="system-integrity-unavailable" role="status">Couldn't check {{ $check['name'] }}.</p>
                        @endif
                    @endforeach
                </div>
                @unless ($securityHasOutstandingChecks)
                    <p class="system-integrity-all-good" role="status">All good</p>
                @endunless
            </section>

            <section class="system-integrity-panel system-integrity-section" aria-labelledby="health-heading">
                <div class="system-integrity-panel-heading">
                    <div><span class="system-integrity-eyebrow">Queue and payments</span><h2 id="health-heading">System health</h2></div>
                    <x-card-icon name="database" aria-hidden="true" />
                </div>
                <div class="system-integrity-checks">
                    @foreach ($healthChecks as $check)
                        @if ($check['status'] === 'problem')
                            <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                                <div class="system-integrity-check-heading"><h3>{{ $check['name'] }}</h3><span class="system-integrity-severity"><x-card-icon name="alert" class="icon-chip--compact" aria-hidden="true" />{{ ucfirst($check['severity']) }}</span></div>
                                <p>{{ $check['message'] }}</p>
                                <dl class="system-integrity-details"><div><dt>Count</dt><dd>{{ number_format($check['count']) }}</dd></div><div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div></dl>
                                @if (! empty($check['payments']))
                                    <div class="system-integrity-identifiers"><h4>Payment and booking IDs</h4><ul>
                                        @foreach ($check['payments'] as $payment)<li>Payment: {{ $payment['payment_id'] ?: 'Unavailable' }}; bookings: {{ $payment['booking_ids'] ? implode(', ', $payment['booking_ids']) : 'None linked' }}</li>@endforeach
                                    </ul>@if ($check['more_payments'])<p>Showing up to five examples.</p>@endif</div>
                                @endif
                            </article>
                        @elseif ($check['status'] === 'unavailable')
                            <p class="system-integrity-unavailable" role="status">Couldn't check {{ $check['name'] }}.</p>
                        @endif
                    @endforeach
                </div>
                @unless ($healthHasOutstandingChecks)
                    <p class="system-integrity-all-good" role="status">All good</p>
                @endunless
            </section>
        </div>

        <section class="system-integrity-panel system-integrity-errors" aria-labelledby="errors-heading">
            <div class="system-integrity-panel-heading">
                <div><span class="system-integrity-eyebrow">Responses and events</span><h2 id="errors-heading">Errors and recent fails</h2></div>
                <x-card-icon name="alert" aria-hidden="true" />
            </div>
            <div class="system-integrity-error-counts">
                @if ($systemIntegrity['errors']['available'])
                    <div><span>4xx · 15 min</span><strong>{{ number_format($systemIntegrity['errors']['4xx_15m']) }}</strong></div>
                    <div><span>5xx · 15 min</span><strong>{{ number_format($systemIntegrity['errors']['5xx_15m']) }}</strong></div>
                    <div class="system-integrity-not-available"><span>4xx · 24 hr</span><strong>Unavailable</strong></div>
                    <div class="system-integrity-not-available"><span>5xx · 24 hr</span><strong>Unavailable</strong></div>
                @else
                    <p class="system-integrity-unavailable" role="status">Response error counts unavailable.</p>
                @endif
            </div>
            @if (! $systemIntegrity['errors']['available'])
                <p class="system-integrity-retention-note">Traffic stats require a shared cache store. The recorder retains counters for about two hours, so 24-hour totals are not available.</p>
            @else
                <p class="system-integrity-retention-note">24-hour response totals are unavailable because traffic counters expire after about two hours.</p>
            @endif
            @if ($systemIntegrity['recent_fails']['available'])
                @if ($systemIntegrity['recent_fails']['items'])
                    <ul class="system-integrity-event-list">
                        @foreach ($systemIntegrity['recent_fails']['items'] as $event)
                            <li class="system-integrity-event system-integrity-event--{{ $event['severity'] }}">
                                <span class="system-integrity-event-dot" aria-hidden="true"></span>
                                <div><strong>{{ $event['type'] }}</strong><p>{{ $event['note'] }}</p></div>
                                <time datetime="{{ \Illuminate\Support\Carbon::createFromTimestamp($event['timestamp'])->toIso8601String() }}">{{ $event['relative_time'] }}</time>
                            </li>
                        @endforeach
                    </ul>
                @else
                    <p class="system-integrity-empty">No recent failures recorded.</p>
                @endif
            @else
                <p class="system-integrity-unavailable" role="status">Couldn't check recent fails.</p>
            @endif
        </section>

        <section class="system-integrity-panel system-integrity-warnings" aria-labelledby="warnings-heading">
            <div class="system-integrity-panel-heading">
                <div><span class="system-integrity-eyebrow">Non-critical notices</span><h2 id="warnings-heading">Warnings</h2></div>
                <x-card-icon name="hourglass" aria-hidden="true" />
            </div>
            @if ($systemIntegrity['warnings'])
                <ul class="system-integrity-warning-list">
                    @foreach ($systemIntegrity['warnings'] as $warning)
                        <li><span class="system-integrity-warning-icon" aria-hidden="true">!</span><div><strong>{{ $warning['type'] }}</strong><p>{{ $warning['note'] }}</p></div></li>
                    @endforeach
                </ul>
            @else
                <p class="system-integrity-empty">No warnings.</p>
            @endif
        </section>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const refreshLink = document.querySelector('.system-integrity-refresh');
            if (!refreshLink) return;

            refreshLink.addEventListener('click', (event) => {
                if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                refreshLink.classList.add('is-loading');
            });
        })();
    </script>
@endpush
