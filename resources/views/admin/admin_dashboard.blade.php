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
        $reportsUrl = role_route('admin.reports.index');
        $customersUrl = role_route('admin.customers.index');
        $activityLogsUrl = route('activity_logs.index');
        $userAccessUrl = role_route('admin.user-access.page');
        $checkLinks = [
            'Privileged MFA' => ['url' => $userAccessUrl, 'label' => 'Open user access'],
            'Failed login attempts' => [
                'url' => route('activity_logs.index', ['action' => 'user.login_failed']),
                'label' => 'Open Activity Logs filtered to failed logins',
            ],
            'Locked privileged accounts' => ['url' => $userAccessUrl, 'label' => 'Open user access'],
            'Expired pending QR bookings' => ['url' => route('bookings.index'), 'label' => 'Open Bookings'],
        ];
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
                <div><strong data-count-up>{{ number_format($systemIntegrity['summary']['critical_count']) }}</strong><span>Critical</span></div>
                <div><strong data-count-up>{{ number_format($systemIntegrity['summary']['warning_count']) }}</strong><span>Warnings</span></div>
            </div>
            <div class="system-integrity-summary-actions">
                <p>Updated at <time datetime="{{ $systemIntegrity['updated_at'] }}">{{ \Illuminate\Support\Carbon::parse($systemIntegrity['updated_at'])->format('M j, Y g:i:s A') }}</time></p>
                <a class="system-integrity-refresh has-card-icon" href="{{ role_route('admin.dashboard', ['refresh' => 1]) }}" aria-label="Refresh" title="Refresh">
                    <x-card-icon name="refresh" aria-hidden="true" />
                </a>
            </div>
        </section>

        <section class="system-integrity-kpis" aria-label="Key metrics">
            <a class="system-integrity-kpi system-integrity-link-card has-card-icon" href="{{ $reportsUrl }}" aria-label="Open Reports: Requests per minute">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Requests / min</span>
                    <x-card-icon name="trending-up" aria-hidden="true" />
                </div>
                <strong @if ($systemIntegrity['traffic']['available']) data-count-up @endif>{{ $systemIntegrity['traffic']['available'] ? number_format($systemIntegrity['traffic']['requests_per_minute'], 2) : 'Unavailable' }}</strong>
                <span>15-minute average</span>
            </a>
            <a class="system-integrity-kpi system-integrity-link-card has-card-icon" href="{{ $reportsUrl }}" aria-label="Open Reports: Error rate">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Error rate</span>
                    <x-card-icon name="alert" aria-hidden="true" />
                </div>
                <strong @if ($systemIntegrity['traffic']['available']) data-count-up @endif>{{ $systemIntegrity['traffic']['available'] ? number_format($systemIntegrity['traffic']['error_rate'], 1).'%' : 'Unavailable' }}</strong>
                <span>4xx + 5xx in the last 15 minutes</span>
            </a>
            <a class="system-integrity-kpi system-integrity-link-card has-card-icon" href="{{ $customersUrl }}" aria-label="Open Customers: users online">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Users online</span>
                    <x-card-icon name="people" aria-hidden="true" />
                </div>
                <strong @if ($systemIntegrity['users_online']['available']) data-count-up @endif>{{ $systemIntegrity['users_online']['available'] ? number_format($systemIntegrity['users_online']['total']) : 'Unavailable' }}</strong>
                <span>Active in the last 5 minutes</span>
                @if ($systemIntegrity['users_online']['available'])
                    <small class="system-integrity-kpi-breakdown">
                        Customers <span data-count-up>{{ number_format($systemIntegrity['users_online']['roles']['customer']) }}</span>
                        · Staff <span data-count-up>{{ number_format($systemIntegrity['users_online']['roles']['staff']) }}</span>
                        · Admins <span data-count-up>{{ number_format($systemIntegrity['users_online']['roles']['admin']) }}</span>
                        · Owners <span data-count-up>{{ number_format($systemIntegrity['users_online']['roles']['owner']) }}</span>
                    </small>
                @else
                    <small class="system-integrity-kpi-unavailable">Couldn't check users online.</small>
                @endif
            </a>
            <a class="system-integrity-kpi system-integrity-link-card has-card-icon" href="{{ $reportsUrl }}" aria-label="Open Reports: Mean response time">
                <div class="system-integrity-kpi-heading">
                    <span class="system-integrity-eyebrow">Mean response · 5 min</span>
                    <x-card-icon name="clock" aria-hidden="true" />
                </div>
                <strong @if ($systemIntegrity['metrics']['average_response_time_ms'] !== null) data-count-up @endif>{{ $systemIntegrity['metrics']['average_response_time_ms'] !== null ? number_format($systemIntegrity['metrics']['average_response_time_ms'], 1).' ms' : 'Unavailable' }}</strong>
                <span>Arithmetic mean of recent application requests</span>
            </a>
        </section>

        <section class="system-integrity-panel system-integrity-traffic" aria-labelledby="traffic-heading">
            <div class="system-integrity-panel-heading">
                <div class="system-integrity-panel-title">
                    <div>
                        <span class="system-integrity-eyebrow">Live overview</span>
                        <h2 id="traffic-heading"><a class="system-integrity-heading-link" href="{{ $reportsUrl }}" aria-label="Open Reports: Traffic panel">Traffic</a></h2>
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
                    <strong data-count-up>{{ number_format($systemIntegrity['traffic']['total_15m']) }}</strong>
                    <span>requests in the last 15 minutes</span>
                </div>

                <div class="system-integrity-method-grid">
                    @foreach ($systemIntegrity['traffic']['methods'] as $method => $stats)
                        <a class="system-integrity-method system-integrity-link-card has-card-icon" href="{{ $reportsUrl }}" aria-label="Open Reports: {{ $method }} traffic">
                            <div class="system-integrity-method-heading">
                                <span>{{ $method }}</span>
                                <x-card-icon name="bar-chart" class="icon-chip--compact" aria-hidden="true" />
                            </div>
                            <strong><span data-count-up>{{ number_format($stats['per_minute'], 2) }}</span><small>/min</small></strong>
                            <span><span data-count-up>{{ number_format($stats['share'], 1) }}%</span> of traffic</span>
                        </a>
                    @endforeach
                </div>

                <div class="system-integrity-traffic-bottom">
                    <a class="system-integrity-status-shares system-integrity-link-card has-card-icon" href="{{ $reportsUrl }}" aria-label="Open Reports: Status share">
                        <div class="system-integrity-subheading">
                            <h3>Status share</h3>
                            <x-card-icon name="pie" class="icon-chip--compact" aria-hidden="true" />
                        </div>
                        @foreach ($systemIntegrity['traffic']['status_classes'] as $class => $stats)
                            <div class="system-integrity-status-share"><span>{{ $class }}</span><strong data-count-up>{{ number_format($stats['share'], 1) }}%</strong></div>
                        @endforeach
                    </a>
                    <a class="system-integrity-sparkline system-integrity-link-card" href="{{ $reportsUrl }}" aria-label="Open Reports: Requests per minute trend">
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
                                <polyline points="{{ $trendPoints }}" data-motion-line></polyline>
                            </svg>
                            <div class="system-integrity-sparkline-labels"><span>60 min ago</span><span>Now</span></div>
                        @else
                            <p class="system-integrity-empty">Trend will appear when requests are recorded.</p>
                        @endif
                    </a>
                </div>
            @endif
        </section>

        <section class="system-integrity-panel system-integrity-metrics" aria-labelledby="runtime-heading">
            <div class="system-integrity-panel-heading">
                <div><span class="system-integrity-eyebrow">Runtime</span><h2 id="runtime-heading">Server metrics</h2></div>
                <p>Read-only snapshot</p>
            </div>
            <div class="system-integrity-metric-grid">
                <div><span>Database connections</span><strong @if ($systemIntegrity['metrics']['active_connections'] !== null) data-count-up @endif>{{ $systemIntegrity['metrics']['active_connections'] !== null ? number_format($systemIntegrity['metrics']['active_connections']) : 'Unavailable' }}</strong></div>
                <div><span>Queries / min</span><strong @if ($systemIntegrity['metrics']['queries_per_minute'] !== null) data-count-up @endif>{{ $systemIntegrity['metrics']['queries_per_minute'] !== null ? number_format($systemIntegrity['metrics']['queries_per_minute']) : 'Unavailable' }}</strong></div>
                <div><span>PHP memory</span><strong @if ($systemIntegrity['metrics']['php_memory_bytes'] !== null) data-count-up @endif>{{ $systemIntegrity['metrics']['php_memory_bytes'] !== null ? number_format($systemIntegrity['metrics']['php_memory_bytes'] / 1048576, 1).' MB' : 'Unavailable' }}</strong></div>
                <div><span>Server load</span><strong @if ($systemIntegrity['metrics']['server_load'] !== null) data-count-up @endif>{{ $systemIntegrity['metrics']['server_load'] !== null ? number_format($systemIntegrity['metrics']['server_load'], 2) : 'Unavailable' }}</strong></div>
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
                            @php
                                $checkLink = $checkLinks[$check['name']] ?? null;
                            @endphp
                            @if ($checkLink)
                                <a class="system-integrity-check system-integrity-check--{{ $check['severity'] }} system-integrity-link-card" href="{{ $checkLink['url'] }}" aria-label="{{ $checkLink['label'] }}">
                            @else
                                <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                            @endif
                                <div class="system-integrity-check-heading"><h3>{{ $check['name'] }}</h3><span class="system-integrity-severity"><x-card-icon name="alert" class="icon-chip--compact" aria-hidden="true" />{{ ucfirst($check['severity']) }}</span></div>
                                <p>{{ $check['message'] }}</p>
                                <dl class="system-integrity-details"><div><dt>Count</dt><dd data-count-up>{{ number_format($check['count']) }}</dd></div><div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div></dl>
                                @if (! empty($check['roles']))
                                    <p class="system-integrity-role-counts">By role:
                                        @foreach ($check['roles'] as $role => $count)<span>{{ ucfirst($role) }} <span data-count-up>{{ number_format($count) }}</span>{{ ! $loop->last ? ',' : '' }}</span>@endforeach
                                    </p>
                                @endif
                            @if ($checkLink)
                                </a>
                            @else
                                </article>
                            @endif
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
                            @php
                                $checkLink = $checkLinks[$check['name']] ?? null;
                            @endphp
                            @if ($checkLink)
                                <a class="system-integrity-check system-integrity-check--{{ $check['severity'] }} system-integrity-link-card" href="{{ $checkLink['url'] }}" aria-label="{{ $checkLink['label'] }}">
                            @else
                                <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                            @endif
                                <div class="system-integrity-check-heading"><h3>{{ $check['name'] }}</h3><span class="system-integrity-severity"><x-card-icon name="alert" class="icon-chip--compact" aria-hidden="true" />{{ ucfirst($check['severity']) }}</span></div>
                                <p>{{ $check['message'] }}</p>
                                <dl class="system-integrity-details"><div><dt>Count</dt><dd data-count-up>{{ number_format($check['count']) }}</dd></div><div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div></dl>
                                @if (! empty($check['payments']))
                                    <div class="system-integrity-identifiers"><h4>Payment and booking IDs</h4><ul>
                                        @foreach ($check['payments'] as $payment)<li>Payment: {{ $payment['payment_id'] ?: 'Unavailable' }}; bookings: {{ $payment['booking_ids'] ? implode(', ', $payment['booking_ids']) : 'None linked' }}</li>@endforeach
                                    </ul>@if ($check['more_payments'])<p>Showing up to five examples.</p>@endif</div>
                                @endif
                            @if ($checkLink)
                                </a>
                            @else
                                </article>
                            @endif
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
                <div><span class="system-integrity-eyebrow">Responses and events</span><h2 id="errors-heading"><a class="system-integrity-heading-link" href="{{ $activityLogsUrl }}" aria-label="Open Activity Logs">Errors, recent fails and warnings</a></h2></div>
                <x-card-icon name="alert" aria-hidden="true" />
            </div>
            <div class="system-integrity-error-counts">
                <a class="system-integrity-link-card" href="{{ $activityLogsUrl }}" aria-label="Open Activity Logs: 4xx responses in the last 15 minutes"><div class="{{ $systemIntegrity['errors']['available'] ? '' : 'system-integrity-not-available' }}"><span>4xx · 15 min</span><strong @if ($systemIntegrity['errors']['available']) data-count-up @endif>{{ $systemIntegrity['errors']['available'] ? number_format($systemIntegrity['errors']['4xx_15m']) : 'Unavailable' }}</strong></div></a>
                <a class="system-integrity-link-card" href="{{ $activityLogsUrl }}" aria-label="Open Activity Logs: 5xx responses in the last 15 minutes"><div class="{{ $systemIntegrity['errors']['available'] ? '' : 'system-integrity-not-available' }}"><span>5xx · 15 min</span><strong @if ($systemIntegrity['errors']['available']) data-count-up @endif>{{ $systemIntegrity['errors']['available'] ? number_format($systemIntegrity['errors']['5xx_15m']) : 'Unavailable' }}</strong></div></a>
                <a class="system-integrity-link-card" href="{{ $activityLogsUrl }}" aria-label="Open Activity Logs: 4xx responses in the last 24 hours"><div class="{{ $systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available'] ? '' : 'system-integrity-not-available' }}"><span>4xx · 24 hr</span><strong @if ($systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available']) data-count-up @endif>{{ $systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available'] ? number_format($systemIntegrity['errors']['4xx_24h']) : 'Unavailable' }}</strong></div></a>
                <a class="system-integrity-link-card" href="{{ $activityLogsUrl }}" aria-label="Open Activity Logs: 5xx responses in the last 24 hours"><div class="{{ $systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available'] ? '' : 'system-integrity-not-available' }}"><span>5xx · 24 hr</span><strong @if ($systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available']) data-count-up @endif>{{ $systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available'] ? number_format($systemIntegrity['errors']['5xx_24h']) : 'Unavailable' }}</strong></div></a>
            </div>
            @if ($systemIntegrity['errors']['available'] && $systemIntegrity['errors']['24h_available'] && $systemIntegrity['errors']['24h_since'])
                <p class="system-integrity-retention-note">Hourly response totals since {{ \Illuminate\Support\Carbon::parse($systemIntegrity['errors']['24h_since'])->format('M j, Y g:i A') }} ({{ $systemIntegrity['traffic']['errors_24h']['hours'] }} recorded hour{{ $systemIntegrity['traffic']['errors_24h']['hours'] === 1 ? '' : 's' }}).</p>
            @elseif (! $systemIntegrity['errors']['24h_available'])
                <p class="system-integrity-retention-note">24-hour totals are unavailable until the traffic recorder has started.</p>
            @endif
            @if ($systemIntegrity['recent_fails']['available'])
                @if ($systemIntegrity['recent_fails']['items'])
                    <div class="system-integrity-event-scroll" aria-label="Recent fails and warnings">
                        <ul class="system-integrity-event-list">
                            @foreach ($systemIntegrity['recent_fails']['items'] as $event)
                                @php
                                    $eventLogQuery = array_filter([
                                        'focus' => $event['activity_log_id'],
                                        'action' => $event['activity_log_action'],
                                    ], fn ($value) => $value !== null);
                                    $eventLogUrl = $event['activity_log_id']
                                        ? route('activity_logs.index', $eventLogQuery).'#activity-log-'.$event['activity_log_id']
                                        : null;
                                @endphp
                                <li class="system-integrity-event system-integrity-event--{{ $event['severity'] }}">
                                    @if ($eventLogUrl)
                                        <a class="system-integrity-event-link" href="{{ $eventLogUrl }}" aria-label="Open this entry in Activity Logs">
                                    @else
                                        <div class="system-integrity-event-content">
                                    @endif
                                        <span class="system-integrity-event-severity"><x-card-icon name="alert" class="icon-chip--compact" aria-hidden="true" />{{ ucfirst($event['severity']) }}</span>
                                        <div><strong>{{ $event['type'] }}</strong><p>{{ $event['note'] }}</p></div>
                                        <time datetime="{{ \Illuminate\Support\Carbon::createFromTimestamp($event['timestamp'])->toIso8601String() }}">{{ $event['relative_time'] }}</time>
                                    @if ($eventLogUrl)
                                        </a>
                                    @else
                                        </div>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @else
                    <p class="system-integrity-empty">No recent fails or warnings.</p>
                @endif
            @else
                <p class="system-integrity-unavailable" role="status">Couldn't check recent fails.</p>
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
