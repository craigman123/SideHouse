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
    @endphp

    <div class="system-integrity-page">
        <div class="system-integrity-toolbar">
            <p>Updated at <time datetime="{{ $systemIntegrity['updated_at'] }}">{{ \Illuminate\Support\Carbon::parse($systemIntegrity['updated_at'])->format('M j, Y g:i:s A') }}</time></p>
            <a class="system-integrity-refresh" href="{{ role_route('admin.dashboard', ['refresh' => 1]) }}">Refresh</a>
        </div>

        <section class="system-integrity-section" aria-labelledby="security-heading">
            <h2 id="security-heading">Security</h2>
            <div class="system-integrity-checks">
                @foreach ($securityChecks as $check)
                    @if ($check['status'] === 'problem')
                        <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                            <div class="system-integrity-check-heading">
                                <h3>{{ $check['name'] }}</h3>
                                <span class="system-integrity-severity">{{ ucfirst($check['severity']) }}</span>
                            </div>
                            <p>{{ $check['message'] }}</p>
                            <dl class="system-integrity-details">
                                <div><dt>Count</dt><dd>{{ number_format($check['count']) }}</dd></div>
                                <div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div>
                            </dl>
                            @if (! empty($check['roles']))
                                <p class="system-integrity-role-counts">
                                    By role:
                                    @foreach ($check['roles'] as $role => $count)
                                        <span>{{ ucfirst($role) }} {{ number_format($count) }}{{ ! $loop->last ? ',' : '' }}</span>
                                    @endforeach
                                </p>
                            @endif
                        </article>
                    @elseif ($check['status'] === 'unavailable')
                        <p class="system-integrity-unavailable" role="status">Couldn't check {{ $check['name'] }}.</p>
                    @endif

                    @if ($check['name'] === 'Privileged MFA' && ! empty($check['temporary_disables']))
                        <aside class="system-integrity-note" role="note">
                            <strong>Temporary authorized MFA disables (not enabled):</strong>
                            @foreach ($check['temporary_disables'] as $role => $disable)
                                <span>{{ ucfirst($role) }} {{ number_format($disable['count']) }}; latest expiry {{ \Illuminate\Support\Carbon::parse($disable['latest_until'])->format('M j, Y g:i A') }}{{ ! $loop->last ? '; ' : '' }}</span>
                            @endforeach
                        </aside>
                    @endif
                @endforeach
            </div>
            @unless ($securityHasOutstandingChecks)
                <p class="system-integrity-all-good" role="status">All good</p>
            @endunless
        </section>

        <section class="system-integrity-section" aria-labelledby="health-heading">
            <h2 id="health-heading">System health</h2>
            <div class="system-integrity-checks">
                @foreach ($healthChecks as $check)
                    @if ($check['status'] === 'problem')
                        <article class="system-integrity-check system-integrity-check--{{ $check['severity'] }}">
                            <div class="system-integrity-check-heading">
                                <h3>{{ $check['name'] }}</h3>
                                <span class="system-integrity-severity">{{ ucfirst($check['severity']) }}</span>
                            </div>
                            <p>{{ $check['message'] }}</p>
                            <dl class="system-integrity-details">
                                <div><dt>Count</dt><dd>{{ number_format($check['count']) }}</dd></div>
                                <div><dt>Window</dt><dd>{{ $check['window'] }}</dd></div>
                            </dl>
                            @if (! empty($check['payments']))
                                <div class="system-integrity-identifiers">
                                    <h4>Payment and booking IDs</h4>
                                    <ul>
                                        @foreach ($check['payments'] as $payment)
                                            <li>
                                                Payment: {{ $payment['payment_id'] ?: 'Unavailable' }};
                                                bookings: {{ $payment['booking_ids'] ? implode(', ', $payment['booking_ids']) : 'None linked' }}
                                            </li>
                                        @endforeach
                                    </ul>
                                    @if ($check['more_payments'])
                                        <p>Showing up to five examples.</p>
                                    @endif
                                </div>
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
@endsection
