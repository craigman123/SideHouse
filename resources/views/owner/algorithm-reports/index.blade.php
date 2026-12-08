@extends('owner.layouts.app')

@section('title', 'Algorithm Reports | Owner | Side House')
@section('page-title', 'Algorithm Reports')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin/algorithm-reports.css') . '?v=' . filemtime(public_path('css/admin/algorithm-reports.css')) }}">
@endpush

@section('content')
    <section id="algorithmReportsPage" class="algorithm-reports-page" data-algorithm-reports-url="{{ $dataUrl }}" aria-busy="false">
        <header class="algorithm-reports-header">
            <div>
                <h2>Booking <span>patterns</span></h2>
                <p>Explore read-only booking trends. Paid bookings use their booking date; booked hours and occupancy use each active slot's own local date and time.</p>
            </div>
            <label class="algorithm-reports-period">
                <span>Reporting period</span>
                <select id="algorithmReportsRange" aria-label="Reporting period">
                    <option value="this_month">This month</option>
                    <option value="last_month">Last month</option>
                    <option value="last_3_months">Last 3 months</option>
                </select>
            </label>
        </header>

        <p id="algorithmReportsLoading" class="algorithm-reports-message" role="status" hidden>Loading report data...</p>
        <p id="algorithmReportsError" class="algorithm-reports-error" role="alert" hidden>Report data could not be loaded. Please try again.</p>

        <section class="algorithm-report-panel" aria-labelledby="algorithmCalendarTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmCalendarTitle">Booking calendar</h3>
                    <p>Daily paid booking counts. Select a day for its totals or a week row for that week's breakdown.</p>
                </div>
                <div class="algorithm-month-navigation" aria-label="Calendar month">
                    <button id="algorithmPreviousMonth" type="button" aria-label="Previous month">&lsaquo;</button>
                    <h4 id="algorithmCalendarMonth" aria-live="polite"></h4>
                    <button id="algorithmNextMonth" type="button" aria-label="Next month">&rsaquo;</button>
                </div>
            </header>

            <div class="algorithm-calendar-legend" aria-label="Booking activity levels: Less activity, no bookings, then four increasing levels, More activity">
                <span>Less</span>
                <span class="algorithm-heat-key" data-level="0" aria-hidden="true"></span>
                <span class="algorithm-heat-key" data-level="1" aria-hidden="true"></span>
                <span class="algorithm-heat-key" data-level="2" aria-hidden="true"></span>
                <span class="algorithm-heat-key" data-level="3" aria-hidden="true"></span>
                <span class="algorithm-heat-key" data-level="4" aria-hidden="true"></span>
                <span>More</span>
            </div>

            <div id="algorithmCalendarGrid" class="algorithm-calendar-grid" role="grid" aria-label="Booking activity calendar"></div>
            <div id="algorithmCalendarDetails" class="algorithm-calendar-details" role="status" aria-live="polite">
                Select a day or week to see its booking counts and booked hours.
            </div>
        </section>

        <div class="algorithm-report-secondary-grid">
            <section class="algorithm-report-panel" aria-labelledby="algorithmWeekdayTitle">
                <header class="algorithm-report-panel-header">
                    <div>
                        <h3 id="algorithmWeekdayTitle">Weekday average</h3>
                        <p>Average paid bookings per calendar day in the selected reporting period.</p>
                    </div>
                </header>
                <p id="algorithmWeekdayMessage" class="algorithm-reports-message" role="status" hidden></p>
                <p id="algorithmBusiestWeekday" class="algorithm-busiest-weekday" hidden></p>
                <div id="algorithmWeekdayGrid" class="algorithm-weekday-grid"></div>
            </section>

            <section class="algorithm-report-panel" aria-labelledby="algorithmPeakHoursTitle">
                <header class="algorithm-report-panel-header">
                    <div>
                        <h3 id="algorithmPeakHoursTitle">Peak hours</h3>
                        <p>Booked hours by weekday and hour. Empty cells are available time with no bookings; unavailable hours are labeled.</p>
                    </div>
                </header>
                <div class="algorithm-calendar-legend algorithm-peak-legend" aria-label="Booked hours levels: Less, no bookings, then four increasing levels, More">
                    <span>Less</span>
                    <span class="algorithm-heat-key" data-level="0" aria-hidden="true"></span>
                    <span class="algorithm-heat-key" data-level="1" aria-hidden="true"></span>
                    <span class="algorithm-heat-key" data-level="2" aria-hidden="true"></span>
                    <span class="algorithm-heat-key" data-level="3" aria-hidden="true"></span>
                    <span class="algorithm-heat-key" data-level="4" aria-hidden="true"></span>
                    <span>More</span>
                </div>
                <div class="algorithm-peak-scroll" tabindex="0" aria-label="Peak hours grid, scroll horizontally to view all hours">
                    <div id="algorithmPeakHoursGrid" class="algorithm-peak-grid" role="grid" aria-label="Booked hours by weekday and hour"></div>
                </div>
            </section>
        </div>
    </section>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin/algorithm-reports.js') . '?v=' . filemtime(public_path('js/admin/algorithm-reports.js')) }}" defer></script>
@endpush
