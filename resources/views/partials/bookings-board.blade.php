<div class="admin-bookings-page">
        <header class="admin-bookings-heading">
            <div class="admin-bookings-heading-copy">
                <h2>Manage <span>bookings</span></h2>
                <p>Review reservations, payment status, and court schedules.</p>
            </div>
            <button type="button" class="receipt-check-trigger" data-receipt-check-open
                    aria-haspopup="dialog" aria-controls="receiptCheckDialog">
                Check receipt
            </button>
        </header>

    @php
        $bookingListQueryKeys = ['search', 'date', 'status', 'page'];
        $hasBookingListState = collect($bookingListQueryKeys)->contains(fn ($key) => request()->query->has($key));
        $requestedBookingsView = request()->query('view');
        $initialBookingsView = in_array($requestedBookingsView, ['list', 'board', 'month', 'week'], true)
            ? $requestedBookingsView
            : ($hasBookingListState ? 'list' : 'month');
        $roleGuard = \Illuminate\Support\Facades\Auth::getDefaultDriver();
        $canStoreWalkIn = ! config('auth.multi_guard') || in_array($roleGuard, ['admin', 'owner'], true);
        $canManageWeeklyClosures = ! config('auth.multi_guard') || in_array($roleGuard, ['admin', 'owner'], true);
        $resultsAccess = app(\App\Services\UserAccessService::class);
        $resultsRole = auth()->user() ? $resultsAccess->effectiveRole(auth()->user(), request()) : '';
        $resultsAdminViewAs = auth()->user()
            && app(\App\Services\OpenPlayResultAuthorization::class)
                ->isAdminUsingSwitchAccess(auth()->user(), request());
    @endphp

    <div class="bookings-workspace" id="bookingsWorkspace"
         data-calendar-url="{{ role_route('admin.bookings.calendar') }}"
         data-receipt-verify-url="{{ role_route('admin.receipts.verify') }}"
         data-walk-in-url="{{ $canStoreWalkIn ? role_route('admin.bookings.walk-in.store') : '' }}"
         data-block-store-url="{{ role_route('admin.blocks.store') }}"
         data-booking-update-url-template="{{ role_route('admin.bookings.update', ['booking' => '__ID__']) }}"
         data-booking-cancel-url-template="{{ role_route('admin.bookings.cancel', ['booking' => '__ID__']) }}"
         data-block-update-url-template="{{ role_route('admin.blocks.update', ['block' => '__ID__']) }}"
         data-block-delete-url-template="{{ role_route('admin.blocks.destroy', ['block' => '__ID__']) }}"
         data-open-play-results-store-url-template="{{ role_route('admin.open-play-results.store', ['courtBlock' => '__BLOCK__']) }}"
         data-open-play-results-show-url-template="{{ role_route('admin.open-play-results.show', ['courtBlock' => '__BLOCK__']) }}"
         data-open-play-results-show-result-url-template="{{ role_route('admin.open-play-results.show-result', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-draft-url-template="{{ role_route('admin.open-play-results.draft.update', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-member-search-url="{{ role_route('admin.open-play-results.members.search') }}"
         data-open-play-results-account-url-template="{{ role_route('admin.open-play-results.players.account', ['openPlayResult' => '__RESULT__', 'player' => '__PLAYER__']) }}"
         data-open-play-results-guest-url-template="{{ role_route('admin.open-play-results.players.guest', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-adjustment-url-template="{{ role_route('admin.open-play-results.players.adjustments', ['openPlayResult' => '__RESULT__', 'player' => '__PLAYER__']) }}"
         data-open-play-results-ties-url-template="{{ role_route('admin.open-play-results.ties', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-finalize-url-template="{{ role_route('admin.open-play-results.finalize', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-correct-url-template="{{ role_route('admin.open-play-results.correct', ['openPlayResult' => '__RESULT__']) }}"
         data-open-play-results-guest-contact-url-template="{{ role_route('admin.open-play-results.players.guest-contact.show', ['openPlayResult' => '__RESULT__', 'player' => '__PLAYER__']) }}"
         data-results-role="{{ $resultsRole }}"
         data-open-play-results-staff-add-cutoff-minutes="{{ config('open_play_ranks.staff_add_cutoff_minutes') }}"
         data-open-play-results-guest-contact-cutoff-minutes="{{ config('open_play_ranks.guest_contact_cutoff_minutes') }}"
         data-open-play-results-write-disabled="{{ $resultsAdminViewAs ? 'true' : 'false' }}"
         data-open-play-results-read-only-message="{{ $resultsAdminViewAs ? 'Admin view-as is read-only. Switch back to your admin view to record results.' : '' }}">
        <div class="bookings-view-tabs" role="tablist" aria-label="Bookings views">
            <button type="button" class="bookings-view-tab {{ $initialBookingsView === 'list' ? 'is-active' : '' }}" role="tab" aria-selected="{{ $initialBookingsView === 'list' ? 'true' : 'false' }}" aria-controls="bookingListView" data-bookings-view="list">
                Booking list
            </button>
            <button type="button" class="bookings-view-tab {{ $initialBookingsView === 'board' ? 'is-active' : '' }}" role="tab" aria-selected="{{ $initialBookingsView === 'board' ? 'true' : 'false' }}" aria-controls="courtBoardView" data-bookings-view="board">
                Daily court board
            </button>
            <button type="button" class="bookings-view-tab {{ $initialBookingsView === 'month' ? 'is-active' : '' }}" role="tab" aria-selected="{{ $initialBookingsView === 'month' ? 'true' : 'false' }}" aria-controls="courtMonthView" data-bookings-view="month">
                Month view
            </button>
            <button type="button" class="bookings-view-tab {{ $initialBookingsView === 'week' ? 'is-active' : '' }}" role="tab" aria-selected="{{ $initialBookingsView === 'week' ? 'true' : 'false' }}" aria-controls="courtWeekView" data-bookings-view="week">
                Week view
            </button>
        </div>

        <section id="bookingListView" class="bookings-view-panel" role="tabpanel" @if ($initialBookingsView !== 'list') hidden @endif>
            {{-- Existing filters and table are intentionally kept in this view. --}}
            <div class="panel filters-panel">
                <form method="GET" action="{{ request()->url() }}" class="filters-form">

            <div class="filter-group">
                <label for="search">Customer</label>
                <input type="text" id="search" name="search" placeholder="Search by name..." value="{{ request('search') }}">
            </div>

            <div class="filter-group">
                <label for="date">Date</label>
                <input type="date" id="date" name="date" value="{{ request('date') }}">
            </div>

            <div class="filter-group">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="all" {{ request('status', 'all') === 'all' ? 'selected' : '' }}>All</option>
                    <option value="paid" {{ request('status') === 'paid' ? 'selected' : '' }}>Paid</option>
                    <option value="pending" {{ request('status') === 'pending' ? 'selected' : '' }}>Pending</option>
                    <option value="cancelled" {{ request('status') === 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                </select>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn-filter">Filter</button>
                <a href="{{ request()->url() }}" class="btn-clear btn-ghost-danger">Clear</a>
            </div>

                </form>
            </div>

            <div class="panel bookings-table-panel">
                <h2>All Bookings <span class="count-badge">{{ $bookings->total() }}</span></h2>

                <div class="table-responsive">
                    <table class="data-table">
                <thead>
                    <tr>
                        <th>Customer</th>
                        <th>Court</th>
                        <th>Date</th>
                        <th>Time</th>
                        @if ($showFinancials)<th class="booking-amount-heading col-num">Amount</th>@endif
                        <th>Payment method</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($bookings as $booking)
                        <tr>
                            <td class="cell-name" data-label="Customer">{{ $booking->customer_name }}</td>
                            <td data-label="Court">{{ $booking->court_id ? 'Court ' . $booking->court_id : '—' }}</td>
                            <td data-label="Date">{{ \Carbon\Carbon::parse($booking->date)->format('M d, Y') }}</td>
                            <td data-label="Time">{{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }} - {{ \Carbon\Carbon::parse($booking->end_time)->format('g:i A') }}</td>
                            @if ($showFinancials)<td class="booking-amount col-num" data-label="Amount">₱{{ number_format($booking->amount, 2) }}</td>@endif
                            <td data-label="Payment method"><span class="payment-method-badge">{{ $booking->payment_method ?: 'Not recorded' }}</span></td>
                            <td data-label="Status">
                                <span class="status status-{{ $booking->status }}">
                                    {{ ucfirst($booking->status) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $showFinancials ? 7 : 6 }}" class="empty-row">No bookings found. <a href="{{ request()->url() }}" class="reset-booking-filters">Reset filters</a></td>
                        </tr>
                    @endforelse
                </tbody>
                    </table>
                </div>

                <p class="bookings-results-count">Showing {{ $bookings->firstItem() }} to {{ $bookings->lastItem() }} of {{ $bookings->total() }} results</p>
                @if ($bookings->hasPages())
                    <div class="pagination-wrapper">
                        {{ $bookings->links() }}
                    </div>
                @endif
            </div>
        </section>

        <section id="courtBoardView" class="bookings-view-panel" role="tabpanel" @if ($initialBookingsView !== 'board') hidden @endif>
            <div class="panel court-board-panel">
                <div class="court-board-toolbar">
                    <div>
                        <p class="court-board-eyebrow">Operations view</p>
                        <h2>Daily court board</h2>
                        <p class="court-board-subtitle">Live view of bookings, closures, and rented equipment.</p>
                    </div>
                    <div class="court-board-controls" aria-label="Choose board date">
                        <button type="button" class="court-board-nav" data-board-date="previous" aria-label="Previous day">‹</button>
                        <input type="date" id="courtBoardDate" value="{{ request('date', $businessSettings->today) }}" min="{{ \Carbon\CarbonImmutable::parse($businessSettings->today, 'Asia/Manila')->subDay()->toDateString() }}" max="{{ \Carbon\CarbonImmutable::parse($businessSettings->today, 'Asia/Manila')->addMonths(6)->toDateString() }}">
                        <button type="button" class="court-board-nav" data-board-date="next" aria-label="Next day">›</button>
                        <button type="button" class="btn-clear court-board-today" data-board-date="today">Today</button>
                    </div>
                </div>

                <div class="court-board-legend" aria-label="Calendar item legend">
                    <span class="legend-booking">Booking</span><span data-calendar-legend-icon="lock" class="legend-closed">Closed</span><span data-calendar-legend-icon="wrench" class="legend-maintenance">Maintenance</span><span data-calendar-legend-icon="padel" class="legend-open-play">Open play</span>
                </div>

                <div id="courtBoardSummary" class="court-board-summary" aria-live="polite"></div>
                <div class="court-calendar-empty-state" data-calendar-empty-state="board" role="status" hidden>No bookings on this day.</div>
                <div class="court-calendar-error-state" data-calendar-error-state="board" role="alert" hidden>
                    <span data-calendar-error-message></span>
                    <button type="button" class="btn-clear court-calendar-retry" data-calendar-retry="board">Retry</button>
                </div>
                <div id="courtBoardRegion" class="court-board-region" data-calendar-loader="board" @if ($initialBookingsView === 'board') aria-busy="true" @endif>
                    <div id="courtBoardSkeleton" class="court-board court-board-skeleton" data-calendar-skeleton="board" aria-hidden="true">
                        @foreach ($courts as $court)
                            <section class="court-board-court court-board-skeleton-card">
                                <div class="court-board-court-heading">
                                    <span class="court-board-skeleton-line court-board-skeleton-line--title"></span>
                                    <span class="court-board-skeleton-line court-board-skeleton-line--count"></span>
                                </div>
                                <div class="court-board-events">
                                    <span class="court-board-skeleton-line court-board-skeleton-line--event"></span>
                                    <span class="court-board-skeleton-line court-board-skeleton-line--event"></span>
                                </div>
                            </section>
                        @endforeach
                    </div>
                    <span class="court-calendar-loading-label" data-calendar-loading-label="board" aria-hidden="true">Loading bookings...</span>
                    <span id="courtBoardLoadingStatus" class="visually-hidden court-calendar-loading-status" data-calendar-loading-status="board" role="status" aria-live="polite" aria-atomic="true">Loading bookings...</span>
                    <div id="courtBoard" class="court-board" aria-live="polite"></div>
                </div>
            </div>
        </section>
        <section id="courtMonthView" class="bookings-view-panel" role="tabpanel" @if ($initialBookingsView !== 'month') hidden @endif>
            <div class="panel court-board-panel">
                <div class="court-board-toolbar">
                    <div>
                        <p class="court-board-eyebrow">Operations view</p>
                        <h2>Month calendar</h2>
                        <p class="court-board-subtitle">Every booking for the month, laid out by date and time.</p>
                    </div>
                    <div class="court-board-controls" aria-label="Choose calendar month">
                        <button type="button" class="court-board-nav" data-month-nav="previous" aria-label="Previous month">‹</button>
                        <input type="month" id="courtMonthInput" value="{{ \Carbon\CarbonImmutable::parse($businessSettings->today, 'Asia/Manila')->format('Y-m') }}">
                        <button type="button" class="court-board-nav" data-month-nav="next" aria-label="Next month">›</button>
                        <button type="button" class="btn-click-moth court-board-today" data-month-nav="today">This month</button>
                    </div>
                </div>

                <div class="court-board-legend" aria-label="Calendar item legend">
                    <span class="legend-booking">Booking</span><span data-calendar-legend-icon="lock" class="legend-closed">Closed</span><span data-calendar-legend-icon="wrench" class="legend-maintenance">Maintenance</span><span data-calendar-legend-icon="padel" class="legend-open-play">Open play</span>
                </div>

                <div id="courtMonthSummary" class="court-board-summary" aria-live="polite"></div>
                <div class="court-calendar-empty-state" data-calendar-empty-state="month" role="status" hidden>No bookings this month.</div>
                <div class="court-calendar-error-state" data-calendar-error-state="month" role="alert" hidden>
                    <span data-calendar-error-message></span>
                    <button type="button" class="btn-clear court-calendar-retry" data-calendar-retry="month">Retry</button>
                </div>
                <div class="court-month-scroll" data-calendar-loader="month" @if ($initialBookingsView === 'month') aria-busy="true" @endif>
                    <span class="court-calendar-loading-label" data-calendar-loading-label="month" aria-hidden="true">Loading bookings...</span>
                    <div class="court-calendar-skeleton court-calendar-skeleton--month" data-calendar-skeleton="month" aria-hidden="true">
                        <div class="court-calendar-skeleton-header">
                            <span class="court-calendar-skeleton-corner"></span>
                            <span class="court-calendar-skeleton-month-days"></span>
                        </div>
                        <div class="court-calendar-skeleton-body">
                            <span class="court-calendar-skeleton-time court-calendar-skeleton-time--month"></span>
                            <div class="court-calendar-skeleton-grid court-calendar-skeleton-grid--month">
                                <span></span><span></span><span></span>
                            </div>
                        </div>
                    </div>
                    <span class="visually-hidden court-calendar-loading-status" data-calendar-loading-status="month" role="status" aria-live="polite" aria-atomic="true">Loading bookings...</span>
                    <div id="courtMonthGrid" class="court-month-grid" aria-live="polite"></div>
                </div>
                @if (auth()->user() && app(\App\Services\UserAccessService::class)->allows(auth()->user(), 'calendar_events.manage') && $canManageWeeklyClosures)
                    @include('partials.specific-date-closures')
                @endif
            </div>
        </section>
        <section id="courtWeekView" class="bookings-view-panel" role="tabpanel" @if ($initialBookingsView !== 'week') hidden @endif>
            <div class="panel court-board-panel">
                <div class="court-board-toolbar">
                    <div>
                        <p class="court-board-eyebrow">Operations view</p>
                        <h2 id="courtWeekRangeHeading">Week calendar</h2>
                        <p class="court-board-subtitle">Bookings and court events for the selected week.</p>
                    </div>
                    <div class="court-board-controls" aria-label="Choose calendar week">
                        <button type="button" class="court-board-nav" data-week-nav="previous" aria-label="Previous week">‹</button>
                        <input type="date" id="courtWeekInput" value="{{ request('date', $businessSettings->today) }}" aria-label="Choose a date in the week">
                        <button type="button" class="court-board-nav" data-week-nav="next" aria-label="Next week">›</button>
                        <button type="button" class="btn-clear court-board-today" data-week-nav="today">This week</button>
                    </div>
                </div>
                <div class="court-board-legend" aria-label="Calendar item legend">
                    <span class="legend-booking">Booking</span><span data-calendar-legend-icon="lock" class="legend-closed">Closed</span><span data-calendar-legend-icon="wrench" class="legend-maintenance">Maintenance</span><span data-calendar-legend-icon="padel" class="legend-open-play">Open play</span>
                </div>
                <div id="courtWeekSummary" class="court-board-summary" aria-live="polite"></div>
                <div class="court-calendar-empty-state" data-calendar-empty-state="week" role="status" hidden>No bookings this week.</div>
                <div class="court-calendar-error-state" data-calendar-error-state="week" role="alert" hidden>
                    <span data-calendar-error-message></span>
                    <button type="button" class="btn-clear court-calendar-retry" data-calendar-retry="week">Retry</button>
                </div>
                <div class="court-week-scroll court-month-scroll" data-calendar-loader="week" @if ($initialBookingsView === 'week') aria-busy="true" @endif>
                    <span class="court-calendar-loading-label" data-calendar-loading-label="week" aria-hidden="true">Loading bookings...</span>
                    <div class="court-calendar-skeleton court-calendar-skeleton--week" data-calendar-skeleton="week" aria-hidden="true">
                        <div class="court-calendar-skeleton-header">
                            <span class="court-calendar-skeleton-corner"></span>
                            <span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                        </div>
                        <div class="court-calendar-skeleton-body">
                            <span class="court-calendar-skeleton-time court-calendar-skeleton-time--week"></span>
                            <div class="court-calendar-skeleton-grid court-calendar-skeleton-grid--week">
                                <span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                                <span></span><span></span><span></span>
                            </div>
                        </div>
                    </div>
                    <span class="visually-hidden court-calendar-loading-status" data-calendar-loading-status="week" role="status" aria-live="polite" aria-atomic="true">Loading bookings...</span>
                    <div id="courtWeekGrid" class="court-month-grid court-week-grid" aria-live="polite"></div>
                </div>
                @if (auth()->user() && app(\App\Services\UserAccessService::class)->allows(auth()->user(), 'calendar_events.manage') && $canManageWeeklyClosures)
                    @include('partials.specific-date-closures')
                @endif
            </div>
        </section>
    </div>

    <div class="court-block-modal-overlay" id="courtBlockModal" hidden>
        <section class="court-block-modal" role="dialog" aria-modal="true" aria-labelledby="courtBlockModalTitle">
            <button type="button" class="court-block-modal-close btn-ghost-danger" id="courtBlockModalClose" aria-label="Close dialog" style="display: none;">&times;</button>

            <div id="courtBlockFormPanel">
                <h2 id="courtBlockModalTitle">Add calendar event</h2>
                <p class="court-block-modal-intro">Choose what to apply to this time range.</p>
                <form id="courtBlockForm">
                    <p class="court-block-required-legend"><span class="required-mark" aria-hidden="true">*</span> required</p>
                    <div class="court-block-form-grid">
                        <label><span>Type <span class="required-mark" aria-hidden="true">*</span></span>
                            <select name="type" id="courtBlockType" required aria-required="true">
                                <option value="closed" data-event-permission="calendar_events.manage">Closed</option>
                                <option value="maintenance" data-event-permission="calendar_events.manage">Maintenance</option>
                                <option value="open_play" data-event-permission="calendar_events.open_play">Open play</option>
                                <option value="walk_in" data-permission="bookings.create" @disabled(! $canStoreWalkIn)>Walk-in</option>
                            </select>
                        </label>
                        <label><span>Court <span class="required-mark" aria-hidden="true" hidden>*</span></span>
                            <select name="court_id" id="courtBlockCourt" aria-required="false"></select>
                        </label>
                        <label><span>Title <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="title" id="courtBlockTitle" type="text" maxlength="255" required aria-required="true">
                        </label>
                        <label class="walk-in-field" hidden><span>Customer name <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="customer_name" id="courtWalkInCustomer" type="text" maxlength="255" aria-required="false">
                        </label>
                        <label class="walk-in-field" hidden>Contact number (optional)
                            <input name="contact_number" id="courtWalkInContact" type="tel" maxlength="30">
                        </label>
                        <label class="walk-in-field" hidden>Email (optional)
                            <input name="email" id="courtWalkInEmail" type="email" maxlength="255">
                        </label>
                        <label><span>Date <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="block_date" id="courtBlockDate" type="date" required aria-required="true">
                        </label>
                        <label><span>Start time <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="start_time" id="courtBlockStart" type="time" required aria-required="true">
                        </label>
                        <label><span>End time <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="end_time" id="courtBlockEnd" type="time" required aria-required="true">
                        </label>
                        <label class="open-play-field" hidden><span>Max players <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="max_players" id="courtBlockMaxPlayers" type="number" min="1" step="1" aria-required="false">
                        </label>
                        <label class="open-play-field" hidden><span>Price per player (PHP) <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="price_per_player" id="courtBlockPricePerPlayer" type="number" min="0" step="0.01" aria-required="false">
                        </label>
                        <label class="walk-in-field" hidden><span>Amount <span class="required-mark" aria-hidden="true">*</span></span>
                            <input name="amount" id="courtWalkInAmount" type="number" min="0" step="0.01" aria-required="false">
                        </label>
                        <label class="walk-in-field" hidden><span>Payment method <span class="required-mark" aria-hidden="true">*</span></span>
                            <select name="payment_method" id="courtWalkInPayment" aria-required="false"><option value="cash">Cash</option><option value="gcash">GCash</option></select>
                        </label>
                        <label class="court-block-notes-field" data-block-field>Notes
                            <textarea name="notes" id="courtBlockNotes" rows="3" maxlength="5000"></textarea>
                        </label>
                        <label class="walk-in-field" hidden>Notes
                            <textarea name="walk_in_notes" id="courtWalkInNotes" rows="3" maxlength="5000"></textarea>
                        </label>
                    </div>
                    <p class="court-block-modal-message" id="courtBlockFormMessage" role="status" aria-live="polite"></p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary btn-ghost-danger" id="courtBlockCancel">Cancel</button>
                        <button type="submit" class="court-block-primary" id="courtBlockSave">Save event</button>
                    </div>
                </form>
            </div>

            <div id="courtBlockDetailsPanel" hidden>
                <h2 id="courtBlockDetailsTitle"></h2>
                <p id="courtBlockDetailsMeta" class="court-block-modal-intro"></p>
                <p id="courtBlockDetailsNotes"></p>
                <section id="courtBlockPlayersSection" class="court-block-players" hidden aria-labelledby="courtBlockPlayersTitle">
                    <h3 id="courtBlockPlayersTitle"></h3>
                    <ol id="courtBlockPlayersList" class="court-block-player-list"></ol>
                    <p id="courtBlockPlayersEmpty" class="court-block-player-empty"></p>
                </section>
                <p class="court-past-edit-note" id="courtBlockPastNote" hidden>Past calendar events are read-only except for notes.</p>
                <div class="court-block-record-results-row" hidden>
                    <button type="button" class="court-block-record-results-trigger" id="courtBlockRecordResultsOpen"
                            data-court-block-id="" aria-haspopup="dialog" aria-controls="openPlayResultsDialog"
                            aria-label="Record Results" hidden>
                        Record Results
                    </button>
                </div>
                <div class="court-block-modal-actions">
                    <button type="button" class="court-block-secondary btn-ghost-danger" id="courtBlockDetailsClose">Close</button>
                    <button type="button" class="court-block-primary" id="courtBlockResultsOpen" hidden>Results</button>
                    <button type="button" class="court-block-secondary" id="courtBlockEditOpen">Edit event</button>
                    <button type="button" class="court-block-danger" id="courtBlockDelete">Delete event</button>
                </div>
            </div>

            <div id="courtBlockEditPanel" hidden>
                <h2 id="courtBlockEditTitle">Edit calendar event</h2>
                <form id="courtBlockEditForm">
                    <p class="court-past-edit-note" data-past-edit-note hidden>Past calendar events are read-only except for notes.</p>
                    <p class="court-block-required-legend"><span class="required-mark" aria-hidden="true">*</span> required</p>
                    <div class="court-block-form-grid">
                        <label><span>Type <span class="required-mark" aria-hidden="true">*</span></span><select name="type" required aria-required="true"><option value="closed" data-event-permission="calendar_events.manage">Closed</option><option value="maintenance" data-event-permission="calendar_events.manage">Maintenance</option><option value="open_play" data-event-permission="calendar_events.open_play">Open play</option></select></label>
                        <label><span>Court</span><select name="court_id" aria-required="false"></select></label>
                        <label><span>Title <span class="required-mark" aria-hidden="true">*</span></span><input name="title" type="text" maxlength="255" required aria-required="true"></label>
                        <label><span>Date <span class="required-mark" aria-hidden="true">*</span></span><input name="block_date" type="date" required aria-required="true"></label>
                        <label><span>Start time <span class="required-mark" aria-hidden="true">*</span></span><input name="start_time" type="time" required aria-required="true"></label>
                        <label><span>End time <span class="required-mark" aria-hidden="true">*</span></span><input name="end_time" type="time" required aria-required="true"></label>
                        <label class="open-play-edit-field" hidden><span>Max players <span class="required-mark" aria-hidden="true">*</span></span><input name="max_players" type="number" min="1" step="1" aria-required="false"></label>
                        <label class="open-play-edit-field" hidden><span>Price per player (PHP) <span class="required-mark" aria-hidden="true">*</span></span><input name="price_per_player" type="number" min="0" step="0.01" aria-required="false"></label>
                        <label class="court-block-notes-field">Notes<textarea name="notes" rows="3" maxlength="5000"></textarea></label>
                    </div>
                    <p class="court-block-modal-message" id="courtBlockEditMessage" role="status" aria-live="polite"></p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary btn-ghost-danger" id="courtBlockEditCancel">Back</button>
                        <button type="submit" class="court-block-primary">Save event</button>
                    </div>
                </form>
            </div>

            <div id="courtBookingDetailsPanel" hidden>
                <h2 id="courtBookingDetailsTitle">Booking details</h2>
                <section id="courtBookingDetailsCustomerSection" class="court-booking-details-section" aria-labelledby="courtBookingDetailsCustomerHeading">
                    <h3 id="courtBookingDetailsCustomerHeading">Customer</h3>
                    <dl class="court-booking-details-list">
                        <div id="courtBookingDetailsNameRow" class="court-booking-details-row" hidden><dt>Name</dt><dd id="courtBookingDetailsName"></dd></div>
                        <div id="courtBookingDetailsContactRow" class="court-booking-details-row" hidden><dt>Contact</dt><dd id="courtBookingDetailsContact"></dd></div>
                        <div id="courtBookingDetailsEmailRow" class="court-booking-details-row" hidden><dt>Email</dt><dd id="courtBookingDetailsEmail"></dd></div>
                    </dl>
                </section>
                <section id="courtBookingDetailsScheduleSection" class="court-booking-details-section" aria-labelledby="courtBookingDetailsScheduleHeading">
                    <h3 id="courtBookingDetailsScheduleHeading">Schedule</h3>
                    <dl class="court-booking-details-list">
                        <div id="courtBookingDetailsCourtRow" class="court-booking-details-row" hidden><dt>Court</dt><dd id="courtBookingDetailsCourt"></dd></div>
                        <div id="courtBookingDetailsDateRow" class="court-booking-details-row" hidden><dt>Date</dt><dd id="courtBookingDetailsDate"></dd></div>
                        <div id="courtBookingDetailsTimeRow" class="court-booking-details-row" hidden><dt>Time</dt><dd id="courtBookingDetailsTime"></dd></div>
                        <div id="courtBookingDetailsDurationRow" class="court-booking-details-row" hidden><dt>Duration</dt><dd id="courtBookingDetailsDuration"></dd></div>
                        <div id="courtBookingDetailsStatusRow" class="court-booking-details-row" hidden><dt>Status</dt><dd id="courtBookingDetailsMeta"></dd></div>
                        <div id="courtBookingDetailsSourceRow" class="court-booking-details-row" hidden><dt>Source</dt><dd id="courtBookingDetailsSource"></dd></div>
                        <div id="courtBookingDetailsSlotsRow" class="court-booking-details-row" hidden>
                            <dt>Slots</dt>
                            <dd><ul id="courtBookingDetailsSlots" class="court-booking-details-items"></ul></dd>
                        </div>
                    </dl>
                </section>
                <section id="courtBookingDetailsPaymentSection" class="court-booking-details-section" aria-labelledby="courtBookingDetailsPaymentHeading">
                    <h3 id="courtBookingDetailsPaymentHeading">Payment</h3>
                    <dl class="court-booking-details-list">
                        <div id="courtBookingDetailsAmountRow" class="court-booking-details-row" hidden><dt>Amount</dt><dd id="courtBookingDetailsAmount"></dd></div>
                        <div id="courtBookingDetailsSummaryRow" class="court-booking-details-row" hidden><dt>Summary</dt><dd id="courtBookingDetailsSummary"></dd></div>
                    </dl>
                </section>
                <section id="courtBookingDetailsEquipmentSection" class="court-booking-details-section" aria-labelledby="courtBookingDetailsEquipmentHeading" hidden>
                    <h3 id="courtBookingDetailsEquipmentHeading">Equipment</h3>
                    <ul id="courtBookingDetailsEquipment" class="court-booking-details-items"></ul>
                </section>
                <section id="courtBookingDetailsNotesSection" class="court-booking-details-section" aria-labelledby="courtBookingDetailsNotesHeading" hidden>
                    <h3 id="courtBookingDetailsNotesHeading">Notes</h3>
                    <p id="courtBookingDetailsNotes"></p>
                </section>
                <p class="court-block-modal-message" id="courtBookingDetailsMessage" role="status" aria-live="polite"></p>
                <p class="court-past-edit-note" id="courtBookingPastNote" hidden>Past bookings can't be edited.</p>
                <div class="court-block-modal-actions">
                    <button type="button" class="court-block-secondary btn-ghost-danger" id="courtBookingDetailsClose">Close</button>
                    <button type="button" class="court-block-secndary btn-ghost-danger" id="courtBookingCancelOpen" data-permission="bookings.cancel">Cancel booking</button>
                    <button type="button" class="court-block-primary" id="courtBookingEditOpen" data-permission="bookings.edit">Edit booking</button>
                </div>
            </div>

            <div id="courtBookingEditPanel" hidden>
                <h2 id="courtBookingEditTitle">Edit booking</h2>
                <form id="courtBookingEditForm">
                    <p class="court-past-edit-note" data-past-edit-note hidden>Past bookings can't be edited.</p>
                    <p class="court-block-required-legend"><span class="required-mark" aria-hidden="true">*</span> required</p>
                    <div class="court-block-form-grid">
                        <label><span>Customer name <span class="required-mark" aria-hidden="true">*</span></span><input name="customer_name" type="text" maxlength="255" required aria-required="true"></label>
                        <label><span>Contact number <span class="required-mark" aria-hidden="true">*</span><span class="contact-optional-note" hidden>(optional)</span></span><input name="contact_number" type="tel" maxlength="30" required aria-required="true"></label>
                        <label><span>Email (optional)</span><input name="email" type="email" maxlength="255"></label>
                        <label><span>Court <span class="required-mark" aria-hidden="true">*</span></span><select name="court_id" required aria-required="true"></select></label>
                        <label><span>Date <span class="required-mark" aria-hidden="true">*</span></span><input name="date" type="date" required aria-required="true"></label>
                        <label><span>Start time <span class="required-mark" aria-hidden="true">*</span></span><input name="start_time" type="time" required aria-required="true"></label>
                        <label><span>End time <span class="required-mark" aria-hidden="true">*</span></span><input name="end_time" type="time" required aria-required="true"></label>
                        <label>Amount<input name="amount" type="number" min="0" step="0.01" readonly></label>
                        <label class="court-booking-price-ack-field" hidden><span><input name="acknowledge_price_change" type="checkbox" value="1"> I acknowledge the booking price change <span class="required-mark" aria-hidden="true" hidden>*</span></span></label>
                        <label class="court-block-notes-field">Notes<textarea name="notes" rows="3" maxlength="5000"></textarea></label>
                    </div>
                    <p class="court-block-modal-message" id="courtBookingEditMessage" role="status" aria-live="polite"></p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary btn-ghost-danger" id="courtBookingEditCancel">Back</button>
                        <button type="submit" class="court-block-primary" data-permission="bookings.edit">Save booking</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
    </div>

    <div class="court-block-delete-confirm-overlay" id="bookingCancelConfirmOverlay" hidden>
        <section class="court-block-delete-confirm-dialog" id="bookingCancelConfirmDialog" role="alertdialog" aria-modal="true"
                 aria-labelledby="bookingCancelConfirmTitle"
                 aria-describedby="bookingCancelConfirmDetails bookingCancelConfirmWarning"
                 aria-busy="false" tabindex="-1">
            <h2 id="bookingCancelConfirmTitle">Cancel booking?</h2>
            <p id="bookingCancelConfirmDetails"></p>
            <p id="bookingCancelConfirmWarning" class="court-block-delete-confirm-warning">
                The booking will be cancelled and any eligible credit will be returned.
            </p>
            <label class="court-booking-cancel-reason" for="bookingCancelReason">
                Reason (optional)
                <textarea id="bookingCancelReason" maxlength="255" rows="3"></textarea>
            </label>
            <p class="court-block-modal-message" id="bookingCancelConfirmMessage" role="status" aria-live="polite"></p>
            <div class="court-block-modal-actions court-block-delete-confirm-actions">
                <button type="button" class="court-block-primary" id="bookingCancelConfirmBack">Keep booking</button>
                <button type="button" class="court-block-danger court-block-delete-confirm-danger" id="bookingCancelConfirmSubmit">Cancel booking</button>
            </div>
        </section>
    </div>

    <div class="court-block-delete-confirm-overlay" id="courtBlockDeleteConfirmOverlay" hidden>
        <section class="court-block-delete-confirm-dialog" role="alertdialog" aria-modal="true"
                 aria-labelledby="courtBlockDeleteConfirmTitle"
                 aria-describedby="courtBlockDeleteConfirmDetails courtBlockDeleteConfirmWarning"
                 aria-busy="false" tabindex="-1">
            <h2 id="courtBlockDeleteConfirmTitle">Delete event?</h2>
            <p id="courtBlockDeleteConfirmDetails"></p>
            <p id="courtBlockDeleteConfirmWarning" class="court-block-delete-confirm-warning">
                This action can't be undone.
            </p>
            <p class="court-block-modal-message" id="courtBlockDeleteConfirmMessage" role="status" aria-live="polite"></p>
            <div class="court-block-modal-actions court-block-delete-confirm-actions">
                <button type="button" class="court-block-secondary" id="courtBlockDeleteConfirmCancel">Cancel</button>
                <button type="button" class="court-block-danger court-block-delete-confirm-danger" id="courtBlockDeleteConfirmSubmit">Delete event</button>
            </div>
        </section>
    </div>

    <div class="receipt-check-overlay" data-receipt-check-overlay hidden>
        <section class="receipt-check-dialog" id="receiptCheckDialog" role="dialog" aria-modal="true"
                 aria-labelledby="receiptCheckTitle" aria-describedby="receiptCheckDescription"
                 aria-busy="false" tabindex="-1">
            <header class="receipt-check-header">
                <div>
                    <p class="court-board-eyebrow">Payment verification</p>
                    <h2 id="receiptCheckTitle">Check receipt</h2>
                    <p id="receiptCheckDescription">Choose how you want to check this receipt.</p>
                </div>
                <button type="button" class="receipt-check-close" data-receipt-close aria-label="Close receipt checker">
                    <span class="final-polish-btn-secondary-side" aria-hidden="true">&times;</span>
                </button>
            </header>

            <section class="receipt-check-screen" data-receipt-screen="choice">
                <div class="receipt-check-methods">
                    <button type="button" class="receipt-check-method court-block-primary" data-receipt-method="scan">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                            <path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3M8 8h3v3H8zM14 8h3v3h-3zM14 14h3v3h-3zM8 14h2M8 17h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        <span>Scan QR</span>
                    </button>
                    <button type="button" class="receipt-check-method" data-receipt-method="type">
                        <svg aria-hidden="true" viewBox="0 0 24 24" fill="none">
                            <path d="M4 7h16M4 12h16M4 17h10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                            <path d="M17 16v4M15 18h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                        </svg>
                        <span>Type receipt number</span>
                    </button>
                </div>
            </section>

            <section class="receipt-check-screen" data-receipt-screen="scan" hidden>
                <p class="receipt-check-instructions" data-receipt-scan-message role="status" aria-live="polite">
                    Point the camera at the receipt QR code.
                </p>
                <div class="receipt-check-camera" data-receipt-camera hidden>
                    <video data-receipt-video muted playsinline aria-label="Live receipt QR camera preview"></video>
                </div>
                <form class="receipt-check-form" data-receipt-form="scan" hidden novalidate>
                    <label class="receipt-check-field">
                        <span>Scan with your scanner</span>
                        <input type="text" name="code" maxlength="128" autocomplete="off" autocapitalize="off"
                               spellcheck="false" inputmode="text" aria-describedby="receiptScanError">
                    </label>
                    <p class="calendar-field-error receipt-check-error" id="receiptScanError" data-receipt-error="scan"
                       role="alert" hidden></p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary" data-receipt-back>Back</button>
                        <button type="submit" class="court-block-primary">Check receipt</button>
                    </div>
                </form>
                <div class="receipt-check-actions" data-receipt-camera-actions hidden>
                    <button type="button" class="court-block-secondary" data-receipt-back>Back</button>
                </div>
            </section>

            <section class="receipt-check-screen" data-receipt-screen="type" hidden>
                <form class="receipt-check-form" data-receipt-form="type" novalidate>
                    <label class="receipt-check-field">
                        <span>Receipt number</span>
                        <input type="text" name="code" maxlength="128" autocomplete="off" autocapitalize="off"
                               spellcheck="false" inputmode="text" aria-describedby="receiptTypeError">
                    </label>
                    <p class="calendar-field-error receipt-check-error" id="receiptTypeError" data-receipt-error="type"
                       role="alert" hidden></p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary" data-receipt-back>Back</button>
                        <button type="submit" class="court-block-primary">Check receipt</button>
                    </div>
                </form>
            </section>

            <section class="receipt-check-screen receipt-check-result" data-receipt-screen="result" hidden>
                <div class="receipt-check-result-state" data-receipt-result role="status" aria-live="polite"></div>
                <div class="receipt-check-details" data-receipt-details></div>
                <div class="court-block-modal-actions">
                    <button type="button" class="court-block-secondary" data-receipt-another>Check another</button>
                    <button type="button" class="court-block-primary" data-receipt-close>Close</button>
                </div>
            </section>
        </section>
    </div>

    <div class="open-play-results-overlay" data-open-play-results-overlay hidden>
        <section class="open-play-results-dialog" id="openPlayResultsDialog" role="dialog" aria-modal="true" aria-labelledby="openPlayResultsTitle" tabindex="-1">
            <header class="open-play-results-header">
                <div>
                    <p class="court-board-eyebrow">Open play</p>
                    <h2 id="openPlayResultsTitle" data-results-title>Results</h2>
                    <p class="open-play-results-meta" data-results-meta></p>
                </div>
                <div class="open-play-results-header-actions">
                    <button type="button" class="court-block-primary" data-results-open-add-player
                            aria-haspopup="dialog" aria-controls="openPlayAddPlayerDialog" hidden>Add Player</button>
                </div>
            </header>
            <p class="open-play-results-notice" data-results-add-cutoff-note role="status" hidden></p>
            <p class="open-play-results-notice" data-results-read-only hidden role="status"></p>
            <p class="open-play-results-notice open-play-results-notice--review" data-results-review hidden role="alert"></p>
            <p class="court-block-modal-message" data-results-message role="status" aria-live="polite"></p>
            <div class="open-play-results-roster" data-results-players></div>
            <div class="open-play-add-player-overlay" data-add-player-overlay hidden>
                <section class="open-play-add-player-dialog" id="openPlayAddPlayerDialog" role="dialog" aria-modal="true"
                         aria-labelledby="openPlayAddPlayerTitle" tabindex="-1">
                    <header class="open-play-add-player-header">
                        <h3 id="openPlayAddPlayerTitle">Add Player</h3>
                        <button type="button" class="court-block-modal-close btn-ghost-danger"
                                data-add-player-close aria-label="Close Add Player">&times;</button>
                    </header>
                    <p class="open-play-results-notice" data-results-add-cutoff-note role="status" hidden></p>
                    <div class="open-play-add-player-tabs" role="tablist" aria-label="Player type">
                        <button type="button" role="tab" id="openPlayAddMemberTab" aria-selected="true"
                                aria-controls="openPlayAddMemberPanel" data-add-player-tab="member">Member</button>
                        <button type="button" role="tab" id="openPlayAddGuestTab" aria-selected="false"
                                aria-controls="openPlayAddGuestPanel" data-add-player-tab="guest" tabindex="-1">Guest</button>
                    </div>
                    <section id="openPlayAddMemberPanel" role="tabpanel" aria-labelledby="openPlayAddMemberTab"
                             data-add-player-panel="member">
                        <form class="open-play-results-inline-form" data-results-member-search>
                            <label class="open-play-results-field">Search registered members
                                <input type="search" name="q" minlength="2" maxlength="80" autocomplete="off" placeholder="Name or email">
                            </label>
                            <button type="submit" class="court-block-secondary">Search</button>
                        </form>
                        <div class="open-play-results-search-results" data-results-member-options></div>
                    </section>
                    <section id="openPlayAddGuestPanel" role="tabpanel" aria-labelledby="openPlayAddGuestTab"
                             data-add-player-panel="guest" hidden>
                        <form class="open-play-results-inline-form" data-results-guest-form>
                            <label class="open-play-results-field">Guest name
                                <input type="text" name="name" maxlength="100" required>
                            </label>
                            <label class="open-play-results-field">Email
                                <input type="email" name="email" maxlength="255" autocomplete="email" required>
                            </label>
                            <label class="open-play-results-field">Phone (optional)
                                <input type="tel" name="phone" maxlength="20" pattern="\+?[0-9\s().-]{7,20}" autocomplete="tel">
                            </label>
                            <button type="submit" class="court-block-secondary">Add guest</button>
                        </form>
                    </section>
                    <p class="open-play-results-help">Added players are walk-ins and do not create a booking or payment.</p>
                    <div class="court-block-modal-actions">
                        <button type="button" class="court-block-secondary" data-add-player-close>Close</button>
                    </div>
                </section>
            </div>
            <section class="open-play-results-correction" data-results-correction hidden aria-labelledby="openPlayCorrectionTitle">
                <h3 id="openPlayCorrectionTitle">Correction reason</h3>
                <label class="open-play-results-field">Required reason
                    <textarea name="correction_reason" rows="3" maxlength="500"></textarea>
                </label>
                <p class="calendar-field-error" data-correction-error hidden></p>
                <button type="button" class="court-block-secondary" data-results-cancel-correction>Cancel correction</button>
            </section>
            <section class="open-play-results-finalize-confirm" data-results-finalize-confirm hidden aria-labelledby="openPlayFinalizeConfirmTitle">
                <h3 id="openPlayFinalizeConfirmTitle">Confirm finalization</h3>
                <p>These tokens and promotions will be recorded once you finalize.</p>
                <ul data-results-finalize-summary></ul>
                <div class="court-block-modal-actions">
                    <button type="button" class="court-block-secondary btn-ghost-danger" data-results-cancel-finalize>Cancel</button>
                    <button type="button" class="court-block-primary" data-results-confirm-finalize>Confirm finalize</button>
                </div>
            </section>
            <p class="open-play-results-help" data-results-finalize-hint></p>
            <footer class="court-block-modal-actions open-play-results-actions">
                <button type="button" class="court-block-secondary open-play-results-close" data-results-close>Close</button>
                <button type="button" class="court-block-primary" data-results-save>Save draft</button>
                <button type="button" class="court-block-primary" data-results-finalize>Finalize</button>
                <button type="button" class="court-block-primary" data-results-submit-correction hidden>Submit correction</button>
                <button type="button" class="court-block-primary" data-results-correct hidden>Correct</button>
            </footer>
        </section>
    </div>

    <div class="open-play-standings-overlay" data-open-play-standings-overlay hidden>
        <section class="open-play-standings-dialog" role="dialog" aria-modal="true"
                 aria-labelledby="openPlayStandingsTitle" tabindex="-1">
            <header class="open-play-standings-header">
                <div>
                    <p class="court-board-eyebrow">Open play leaderboard</p>
                    <h2 id="openPlayStandingsTitle" data-standings-title></h2>
                    <p class="open-play-results-meta" data-standings-meta></p>
                </div>
                <span class="open-play-standings-finalized" data-standings-finalized></span>
                <button type="button" class="court-block-modal-close btn-ghost-danger"
                        data-standings-close aria-label="Close leaderboard">&times;</button>
            </header>
            <p class="open-play-standings-empty" data-standings-empty role="status" hidden>
                No players were recorded for this open play.
            </p>
            <section data-standings-ranked-section aria-labelledby="openPlayStandingsRankedTitle">
                <h3 id="openPlayStandingsRankedTitle">Leaderboard</h3>
                <div class="open-play-standings-table-wrap" role="region" tabindex="0"
                     aria-label="Ranked leaderboard table">
                    <table class="open-play-standings-table data-table" aria-label="Finalized open-play leaderboard">
                        <thead>
                            <tr>
                                <th scope="col">Place</th>
                                <th scope="col">Player</th>
                                <th scope="col">Type</th>
                                <th scope="col" class="col-num">Wins</th>
                                <th scope="col" class="col-num">Losses</th>
                                <th scope="col" class="col-num">Tokens</th>
                            </tr>
                        </thead>
                        <tbody data-standings-ranked></tbody>
                    </table>
                </div>
            </section>
            <section data-standings-also-section aria-labelledby="openPlayStandingsAlsoTitle" hidden>
                <h3 id="openPlayStandingsAlsoTitle">Also played</h3>
                <div class="open-play-standings-table-wrap" role="region" tabindex="0"
                     aria-label="Also played table">
                    <table class="open-play-standings-table data-table" aria-label="Players without a placement">
                        <thead>
                            <tr>
                                <th scope="col">Place</th>
                                <th scope="col">Player</th>
                                <th scope="col">Type</th>
                                <th scope="col" class="col-num">Wins</th>
                                <th scope="col" class="col-num">Losses</th>
                                <th scope="col" class="col-num">Tokens</th>
                            </tr>
                        </thead>
                        <tbody data-standings-also></tbody>
                    </table>
                </div>
            </section>
        </section>
    </div>

@push('scripts')
    @php
        $courtBoardData = [
            'bookings'         => $courtBoardBookings,
            'closures'         => $courtBoardClosures,
            'blocks'           => $courtBoardBlocks,
            'closingCutoffs'   => $courtBoardClosingCutoffs,
            'courts'           => $courts,
            'businessSettings' => [
                'open_hour'       => $businessSettings->open_hour,
                'close_hour'      => $businessSettings->close_hour,
                'closed_weekdays' => $businessSettings->closed_weekdays,
                'step_minutes'    => $businessSettings->step_minutes,
                'peak_start_hour' => $businessSettings->peak_start_hour,
                'peak_end_hour' => $businessSettings->peak_end_hour,
                'peak_adjustment_type' => $businessSettings->peak_adjustment_type,
                'peak_adjustment_value' => $businessSettings->peak_adjustment_value,
                'today' => $businessSettings->today,
                'server_time' => $businessSettings->server_time,
            ],
            'permissions' => $permissions,
            'pricingRules' => $pricingRules ?? app(\App\Services\BookingPricingService::class)->clientRules(),
        ];
    @endphp
    <link rel="stylesheet" href="{{ asset('css/shared/polish-adjust.css') . '?v=' . filemtime(public_path('css/shared/polish-adjust.css')) }}">
    <script id="courtBoardData" type="application/json">{!! json_encode($courtBoardData, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) !!}</script>
    <script src="{{ asset('js/shared/booking-price-calculator.js') . '?v=' . filemtime(public_path('js/shared/booking-price-calculator.js')) }}" defer></script>
    <script src="{{ asset('js/shared/bookings-board-watchdog.js') . '?v=' . filemtime(public_path('js/shared/bookings-board-watchdog.js')) }}" defer></script>
    <script src="{{ asset('js/shared/bookings-board.js') . '?v=' . filemtime(public_path('js/shared/bookings-board.js')) }}" defer></script>
    <script src="{{ asset('js/shared/open-play-results.js') . '?v=' . filemtime(public_path('js/shared/open-play-results.js')) }}" defer></script>
    <script src="{{ asset('js/shared/receipt-verification.js') . '?v=' . filemtime(public_path('js/shared/receipt-verification.js')) }}" defer></script>
@endpush
