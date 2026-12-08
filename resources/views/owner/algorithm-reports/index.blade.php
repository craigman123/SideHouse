@extends('owner.layouts.app')

@section('title', 'Algorithm Reports | Owner | Side House')
@section('page-title', 'Algorithm Reports')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/admin/algorithm-reports.css') . '?v=' . filemtime(public_path('css/admin/algorithm-reports.css')) }}">
@endpush

@section('content')
    <section id="algorithmReportsPage" class="algorithm-reports-page" data-algorithm-reports-url="{{ $dataUrl }}" data-algorithm-reports-export-url="{{ $exportUrl }}" aria-busy="false">
        <header class="algorithm-reports-header">
            <div>
                <h2>Booking <span>patterns</span></h2>
                <p>Explore read-only booking trends. Paid booking counts use bookings.date; booked hours, peak hours and occupancy use active booking_slots and each slot's own Asia/Manila date and time.</p>
            </div>
            <div class="algorithm-report-actions">
                <label class="algorithm-reports-period">
                    <span>Reporting period</span>
                    <select id="algorithmReportsRange" aria-label="Reporting period">
                        <option value="this_month">This month</option>
                        <option value="last_month">Last month</option>
                        <option value="last_3_months">Last 3 months</option>
                    </select>
                </label>
                <button id="algorithmExportCsv" class="algorithm-report-button" type="button">Export CSV</button>
            </div>
        </header>

        <p id="algorithmReportsLoading" class="algorithm-reports-message" role="status" hidden>Loading report data...</p>
        <p id="algorithmReportsError" class="algorithm-reports-error" role="alert" hidden>Report data could not be loaded. Please try again.</p>
        <p id="algorithmExportStatus" class="algorithm-reports-message" role="status" aria-live="polite" hidden></p>

        <section class="algorithm-report-panel" aria-labelledby="algorithmSummaryTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmSummaryTitle">Period summary</h3>
                    <p id="algorithmSummaryPeriod">Current and previous reporting periods.</p>
                </div>
            </header>
            <div id="algorithmSummaryGrid" class="algorithm-summary-grid"></div>
        </section>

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

            <div id="algorithmCalendarGrid" class="algorithm-calendar-grid" role="grid" aria-label="Booking activity calendar" data-card-view="off"></div>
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
                <div class="algorithm-peak-scroll" tabindex="0" aria-label="Peak hours grid, scroll horizontally to view all hours" data-card-view="off">
                    <div id="algorithmPeakHoursGrid" class="algorithm-peak-grid" role="grid" aria-label="Booked hours by weekday and hour"></div>
                </div>
            </section>
        </div>

        <div class="algorithm-report-secondary-grid">
        <section class="algorithm-report-panel" aria-labelledby="algorithmPlayersTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmPlayersTitle">Most active players</h3>
                    <p>Top 10 customer accounts by paid bookings and booked hours. Finalized open play sessions are separate; no contact details are shown.</p>
                </div>
                <label class="algorithm-reports-period">
                    <span>Player period</span>
                    <select id="algorithmPlayersRange" aria-label="Player reporting period">
                        <option value="7d">7 days</option>
                        <option value="30d" selected>30 days</option>
                        <option value="3m">3 months</option>
                        <option value="all">All time</option>
                    </select>
                </label>
            </header>
            <p id="algorithmPlayersLimit" class="algorithm-reports-message" role="status" hidden></p>
            <div class="algorithm-table-scroll" tabindex="0" aria-label="Most active players table, scroll horizontally if needed">
                <table class="algorithm-report-table">
                    <caption>Top players in the selected player period</caption>
                    <thead>
                        <tr><th scope="col">Player</th><th scope="col">Paid bookings</th><th scope="col">Booked hours</th><th scope="col">Open play sessions</th></tr>
                    </thead>
                    <tbody id="algorithmPlayersTable"></tbody>
                </table>
            </div>
        </section>

        <section class="algorithm-report-panel" aria-labelledby="algorithmOccupancyTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmOccupancyTitle">Overall occupancy</h3>
                    <p>Booked hours divided by available hours for active courts. No per-court ranking.</p>
                </div>
            </header>
            <p id="algorithmOccupancyValue" class="algorithm-occupancy-value"></p>
            <p id="algorithmOccupancyComparison" class="algorithm-comparison"></p>
        </section>
        </div>

        <div class="algorithm-report-secondary-grid">
        <section class="algorithm-report-panel" aria-labelledby="algorithmRevenueTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmRevenueTitle">Revenue summary</h3>
                    <p>Cash collected and credits used are shown separately. Credits are informational and are never added to cash.</p>
                </div>
            </header>
            <div class="algorithm-table-scroll" tabindex="0" aria-label="Revenue summary table, scroll horizontally if needed">
                <table class="algorithm-report-table">
                    <caption>Revenue for the selected period and comparison with the previous period</caption>
                    <thead>
                        <tr><th scope="col">Measure</th><th scope="col">Current</th><th scope="col">Previous</th></tr>
                    </thead>
                    <tbody id="algorithmRevenueTable"></tbody>
                </table>
            </div>
        </section>

        <section class="algorithm-report-panel" aria-labelledby="algorithmCancellationsTitle">
            <header class="algorithm-report-panel-header">
                <div>
                    <h3 id="algorithmCancellationsTitle">Cancellations</h3>
                    <p id="algorithmCancelledLabel">Cancelled (includes expired unpaid holds). Rates use all bookings on each weekday.</p>
                </div>
            </header>
            <p id="algorithmPendingCount" class="algorithm-pending-count"></p>
            <div class="algorithm-table-scroll" tabindex="0" aria-label="Cancellations by weekday table, scroll horizontally if needed">
                <table class="algorithm-report-table">
                    <caption>Cancelled bookings and cancellation rate by weekday</caption>
                    <thead>
                        <tr><th scope="col">Weekday</th><th scope="col">Bookings</th><th scope="col">Cancelled</th><th scope="col">Rate</th></tr>
                    </thead>
                    <tbody id="algorithmCancellationsTable"></tbody>
                </table>
            </div>
        </section>
        </div>
    </section>
@endsection

@push('scripts')
    <script src="{{ asset('js/admin/algorithm-reports.js') . '?v=' . filemtime(public_path('js/admin/algorithm-reports.js')) }}" defer></script>
@endpush
