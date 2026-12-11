@extends('layouts.user')

@section('title', 'My Bookings | Side House')
@section('page-title', 'My Bookings')
@section('page-class', 'my-bookings-page')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/user/dashboard.css') }}?v={{ file_exists(public_path('css/user/dashboard.css')) ? filemtime(public_path('css/user/dashboard.css')) : 0 }}">
    <link rel="stylesheet" href="{{ asset('css/user/user-dashboard.css') }}?v={{ file_exists(public_path('css/user/user-dashboard.css')) ? filemtime(public_path('css/user/user-dashboard.css')) : 0 }}">
    <link rel="stylesheet" href="{{ asset('css/booking/bookings-index.css') }}?v={{ file_exists(public_path('css/booking/bookings-index.css')) ? filemtime(public_path('css/booking/bookings-index.css')) : 0 }}">
    <link rel="stylesheet" href="{{ asset('css/shared/bookings-board.css') }}?v={{ file_exists(public_path('css/shared/bookings-board.css')) ? filemtime(public_path('css/shared/bookings-board.css')) : 0 }}">
@endpush

@section('content')

    <div class="panel my-bookings-panel">
        <div class="my-bookings-view-toolbar">
            <div class="my-bookings-view-group" role="group" aria-label="Booking view">
                <button type="button" class="my-bookings-view-button is-active" data-bookings-view="list" aria-pressed="true">List view</button>
                <button type="button" class="my-bookings-view-button" data-bookings-view="table" aria-pressed="false">Table view</button>
            </div>
            <div class="my-bookings-view-group my-bookings-calendar-views" role="group" aria-label="Calendar range" hidden>
                <button type="button" class="my-bookings-view-button" data-calendar-view="week" aria-pressed="false">Week view</button>
                <button type="button" class="my-bookings-view-button is-active" data-calendar-view="month" aria-pressed="true">Month view</button>
            </div>
        </div>

        <section id="myBookingListView" aria-label="Booking history">
        <div class="bookings-toolbar">
            <div>
                <h2 class="bookings-toolbar-title" id="bookingHistoryTitle">Booking History</h2>
                <span class="count-badge">{{ $bookings->total() }} booking(s)</span>
            </div>

            <form method="GET" action="{{ route('user.bookings.index') }}" class="status-filter-form">
                <label for="statusFilter" class="status-filter-label">Status</label>
                <select name="status" id="statusFilter" class="status-filter-select" onchange="this.form.submit()">
                    <option value="all" {{ $status === 'all' ? 'selected' : '' }}>All</option>
                    <option value="pending" {{ $status === 'pending' ? 'selected' : '' }}>Pending</option>
                    <option value="paid" {{ $status === 'paid' ? 'selected' : '' }}>Confirmed</option>
                    <option value="cancelled" {{ $status === 'cancelled' ? 'selected' : '' }}>Cancelled</option>
                </select>
            </form>
        </div>

        @if (session('error'))
            <div class="bookings-message bookings-error" role="alert">{{ session('error') }}</div>
        @endif

        <div class="bookings-skeleton" aria-hidden="true"><span></span><span></span><span></span></div>

        <div class="table-responsive" aria-busy="true">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Court</th>
                        <th>Date</th>
                        <th>Time</th>
                        <th class="col-num">Amount</th>
                        <th>Payment</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($bookings as $booking)
                        @php
                            $isExpired = $booking->status === 'pending'
                                && $booking->expires_at
                                && $booking->expires_at->isPast();
                            $isCancellable = ! $isExpired && $booking->canBeCancelledByCustomer();
                            $isWithinCancelWindow = ! $isExpired && $booking->isWithinCustomerCancellationWindow();
                            $displayStatus = $isExpired ? 'expired' : ($booking->status === 'paid' ? 'confirmed' : $booking->status);
                            $statusClass = $isExpired ? 'expired' : $booking->status;
                        @endphp
                        <tr
                            data-booking-id="{{ $booking->id }}"
                            data-booking="Court {{ $booking->court_id }} &middot; {{ $booking->date->format('D j M') }}, {{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }}"
                            class="booking-row booking-row-{{ $displayStatus }}"
                            @if ($booking->expires_at) data-book-again-url="{{ route('book.index', ['openBooking' => 1, 'court_id' => $booking->court_id]) }}" @endif
                        >
                            <td class="cell-name" data-label="Court">{{ $booking->court?->name ?? 'Court ' . $booking->court_id }}</td>
                            <td data-label="Date">{{ $booking->date->format('d M Y') }}</td>
                            <td data-label="Time">
                                {{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }}
                                &ndash;
                                {{ \Carbon\Carbon::parse($booking->end_time)->format('g:i A') }}
                            </td>
                            <td class="col-num" data-label="Total">&#8369;{{ number_format($booking->amount, 2) }}</td>
                            <td class="cell-muted" data-label="Payment">
                                {{ match ($booking->payment_method) {
                                    'gcash' => 'GCash',
                                    'landbank' => 'Landbank',
                                    'maya' => 'Maya',
                                    default => ucfirst($booking->payment_method ?? 'Unknown'),
                                } }}
                            </td>
                            <td data-label="Status">
                                <span class="status status-{{ $statusClass }}">
                                    {{ $displayStatus === 'confirmed' ? 'Confirmed' : ucfirst($displayStatus) }}
                                </span>
                                @if ($booking->status === 'pending' && !$isExpired && $booking->expires_at)
                                    <span class="booking-countdown" data-expires-at="{{ $booking->expires_at->toIso8601String() }}">Time remaining <strong>--:--</strong></span>
                                @endif
                            </td>
                            <td class="actions-cell" data-label="Actions">
                                @if ($booking->status === 'pending' && !$isExpired)
                                    <a class="booking-action booking-pay-action" href="{{ route('book.waiting', ['booking' => $booking->id]) }}">Pay now / View QR</a>
                                    @if ($isCancellable)
                                        <button type="button" class="btn-icon btn-delete btn-ghost-danger" data-cancel>Cancel</button>
                                    @elseif ($isWithinCancelWindow)
                                        <span class="cell-muted cancel-closed-note">Cancellation closed (less than 1 hour before start)</span>
                                    @endif
                                @elseif ($booking->status === 'paid')
                                    <a class="booking-action booking-pay-action" href="{{ route('book.receipt', ['booking' => $booking->id]) }}">View receipt</a>
                                    @if ($isCancellable)
                                        <button type="button" class="btn-icon btn-delete btn-ghost-danger" data-cancel data-paid="1">Cancel &amp; Refund</button>
                                    @elseif ($isWithinCancelWindow)
                                        <span class="cell-muted cancel-closed-note">Cancellation closed (less than 1 hour before start)</span>
                                    @endif
                                @elseif ($isExpired)
                                    <a class="booking-action booking-retry-action" href="{{ route('book.index', ['openBooking' => 1, 'court_id' => $booking->court_id]) }}">Book again</a>
                                @elseif ($booking->status === 'cancelled')
                                    <span class="cell-muted">&mdash;</span>
                                @else
                                    <span class="cell-muted">&mdash;</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty-row">
                                @if ($status !== 'all')
                                    No {{ $status === 'paid' ? 'confirmed' : $status }} bookings found.
                                @else
                                    <span class="empty-bookings-title">No bookings yet</span>
                                    <a class="booking-action booking-pay-action" href="{{ route('book.index') }}">Book a court</a>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if ($bookings->hasPages())
            <div class="pagination-wrapper">
                <nav aria-label="Booking history pages" class="simple-pagination">
                    @if ($bookings->onFirstPage())
                        <span class="page-btn page-btn-disabled">&larr; Prev</span>
                    @else
                        <a href="{{ $bookings->previousPageUrl() }}" class="page-btn">&larr; Prev</a>
                    @endif

                    <span class="page-info">Page {{ $bookings->currentPage() }} of {{ $bookings->lastPage() }}</span>

                    @if ($bookings->hasMorePages())
                        <a href="{{ $bookings->nextPageUrl() }}" class="page-btn">Next &rarr;</a>
                    @else
                        <span class="page-btn page-btn-disabled">Next &rarr;</span>
                    @endif
                </nav>
            </div>
        @endif
        </section>

        <section
            id="myBookingCalendarView"
            class="my-bookings-calendar-view"
            aria-label="Booking calendar"
            data-calendar-today="{{ now('Asia/Manila')->toDateString() }}"
            data-busy-feed-url="{{ route('user.bookings.busy-feed') }}"
            data-move-options-batch-url="{{ route('user.bookings.move-options.batch') }}"
            data-move-options-url="{{ route('user.bookings.move-options', ':id') }}"
            hidden
        >
            <div class="admin-bookings-page my-bookings-calendar">
                <div class="panel court-board-panel">
                    <div class="court-board-toolbar">
                        <div>
                            <p class="court-board-eyebrow">Your schedule</p>
                            <h2 id="myBookingsCalendarHeading">Month calendar</h2>
                            <p class="court-board-subtitle">All bookings for the selected range.</p>
                        </div>
                        <div class="court-board-controls" aria-label="Choose calendar range">
                            <button type="button" class="court-board-nav" data-calendar-nav="previous" aria-label="Previous range">&lsaquo;</button>
                            <input type="month" id="myBookingsMonthInput" aria-label="Choose a month">
                            <input type="date" id="myBookingsWeekInput" aria-label="Choose a date in the week" hidden>
                            <button type="button" class="court-board-nav" data-calendar-nav="next" aria-label="Next range">&rsaquo;</button>
                            <button type="button" class="court-board-today" data-calendar-nav="today">Today</button>
                        </div>
                    </div>
                    <div id="myBookingsCalendarSummary" class="court-board-summary" aria-live="polite"></div>
                    <p id="myBookingsCalendarMoveHint" class="booking-action-hint my-bookings-calendar-move-hint" role="status" aria-live="polite" hidden></p>
                    <div class="my-bookings-calendar-legend" aria-label="Calendar legend">
                        <span class="my-bookings-calendar-legend-item">
                            <span class="my-bookings-calendar-legend-icon busy-booked" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M5 4.5h12a2 2 0 0 1 2 2v13H8a3 3 0 0 1-3-3v-12Z"/><path d="M8 19.5a3 3 0 0 1-3-3M9 8h7M9 12h7"/></svg></span>
                            Booked
                        </span>
                        <span class="my-bookings-calendar-legend-item">
                            <span class="my-bookings-calendar-legend-icon busy-open-play" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
                            Open play
                        </span>
                        <span class="my-bookings-calendar-legend-item">
                            <span class="my-bookings-calendar-legend-icon busy-open-play-joined" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="m5 12.5 4.5 4.5L19 7"/></svg></span>
                            Joined
                        </span>
                        <span class="my-bookings-calendar-legend-item">
                            <span class="my-bookings-calendar-legend-icon busy-closed" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><path d="M12 14v3"/></svg></span>
                            Closed
                        </span>
                        <span class="my-bookings-calendar-legend-item">
                            <span class="my-bookings-calendar-legend-icon busy-maintenance" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M14.5 6.5a5 5 0 0 0-6.6 6.6L3 18l3 3 4.9-4.9a5 5 0 0 0 6.6-6.6L14 13l-3-3 3.5-3.5Z"/></svg></span>
                            Maintenance
                        </span>
                        <span id="myBookingsMoveLegend" class="my-bookings-calendar-move-legend" hidden>
                            <span class="my-bookings-calendar-legend-item"><span class="my-bookings-calendar-swatch move-allowed" aria-hidden="true"></span>Allowed</span>
                            <span class="my-bookings-calendar-legend-item"><span class="my-bookings-calendar-swatch move-extra" aria-hidden="true"></span>Extra credit needed</span>
                        </span>
                    </div>
                    <div class="court-month-scroll my-bookings-calendar-scroll" id="myBookingsCalendarScroll" tabindex="0" aria-label="Scrollable booking calendar" aria-busy="false">
                        <div id="myBookingsCalendarSkeleton" class="my-bookings-calendar-skeleton my-bookings-calendar-skeleton--month" hidden aria-hidden="true">
                            <div class="my-bookings-calendar-skeleton-month">
                                <div class="my-bookings-calendar-skeleton-header my-bookings-calendar-skeleton-month-header">
                                    <span class="my-bookings-calendar-skeleton-corner"></span>
                                    <span class="my-bookings-calendar-skeleton-month-days"></span>
                                </div>
                                <div class="my-bookings-calendar-skeleton-body my-bookings-calendar-skeleton-month-body">
                                    <span class="my-bookings-calendar-skeleton-time"></span>
                                    <div class="my-bookings-calendar-skeleton-grid my-bookings-calendar-skeleton-month-grid">
                                        <span></span><span></span><span></span>
                                    </div>
                                </div>
                            </div>
                            <div class="my-bookings-calendar-skeleton-week">
                                <div class="my-bookings-calendar-skeleton-header my-bookings-calendar-skeleton-week-header">
                                    <span class="my-bookings-calendar-skeleton-corner"></span>
                                    <span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                                </div>
                                <div class="my-bookings-calendar-skeleton-body my-bookings-calendar-skeleton-week-body">
                                    <span class="my-bookings-calendar-skeleton-time"></span>
                                    <div class="my-bookings-calendar-skeleton-grid my-bookings-calendar-skeleton-week-grid">
                                        <span></span><span></span><span></span><span></span><span></span><span></span><span></span>
                                        <span></span><span></span><span></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <span id="myBookingsCalendarLoadingStatus" class="visually-hidden" role="status" aria-live="polite" aria-atomic="true"></span>
                        <div class="court-month-grid" id="myBookingsCalendarGrid" aria-live="polite"></div>
                    </div>
                </div>
            </div>
        </section>
    </div>

    <script id="myBookingsCalendarData" type="application/json">{!! json_encode(
        $bookings->getCollection()->map(fn ($booking) => [
            'id' => $booking->id,
            'court' => $booking->court?->name ?? 'Court ' . $booking->court_id,
            'date' => $booking->date->format('Y-m-d'),
            'start' => \Carbon\Carbon::parse($booking->start_time)->format('H:i'),
            'end' => \Carbon\Carbon::parse($booking->end_time)->format('H:i'),
            'status' => $booking->status,
        ]),
        JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
    ) !!}</script>

    <div
        class="booking-details-overlay"
        id="bookingDetailsOverlay"
        data-details-url="{{ route('user.bookings.details', ':id') }}"
        data-open-play-details-url="{{ route('user.bookings.open-play.details', ':id') }}"
        data-cancel-preview-url="{{ route('user.bookings.cancel.preview', ':id') }}"
        data-cancel-url="{{ route('user.bookings.cancel', ':id') }}"
        data-reschedule-preview-url="{{ route('user.bookings.reschedule.preview', ':id') }}"
        data-reschedule-url="{{ route('user.bookings.reschedule', ':id') }}"
        data-csrf-token="{{ csrf_token() }}"
        hidden
    >
        <section class="booking-details-panel" role="dialog" aria-modal="true" aria-labelledby="bookingDetailsTitle" aria-busy="false">
            <header class="booking-details-header">
                <div>
                    <p class="booking-details-eyebrow">My bookings</p>
                    <h2 id="bookingDetailsTitle">Booking details</h2>
                </div>
                <button type="button" class="booking-details-close" id="bookingDetailsClose" aria-label="Close booking details">&times;</button>
            </header>

            <div class="booking-details-skeleton" id="bookingDetailsLoading" hidden>
                <span class="visually-hidden" role="status" aria-live="polite" aria-atomic="true">Loading booking details...</span>
                <div class="booking-details-skeleton-receipt" aria-hidden="true">
                    <div class="booking-details-skeleton-heading">
                        <div class="booking-details-skeleton-code">
                            <span class="booking-details-skeleton-bar is-label"></span>
                            <span class="booking-details-skeleton-bar is-code"></span>
                        </div>
                        <span class="booking-details-skeleton-bar is-status"></span>
                    </div>

                    <div class="booking-details-skeleton-rows">
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-short"></span><span class="booking-details-skeleton-bar is-long"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-long"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-short"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-long"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-short"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                        <div class="booking-details-skeleton-row is-total"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-long"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-medium"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-long"></span><span class="booking-details-skeleton-bar is-long"></span></div>
                        <div class="booking-details-skeleton-row"><span class="booking-details-skeleton-bar is-short"></span><span class="booking-details-skeleton-bar is-medium"></span></div>
                    </div>

                    <div class="booking-details-skeleton-qr">
                        <span class="booking-details-skeleton-bar is-qr"></span>
                    </div>
                </div>
                <div class="booking-details-skeleton-actions" aria-hidden="true">
                    <span class="booking-details-skeleton-bar is-button"></span>
                    <span class="booking-details-skeleton-bar is-button"></span>
                </div>
            </div>
            <p class="booking-details-error" id="bookingDetailsError" role="alert" hidden>Could not load booking details. Please try again.</p>

            <div class="booking-details-content" id="bookingDetailsContent" hidden>
                <div class="booking-details-receipt">
                    <div class="booking-details-receipt-heading">
                        <div>
                            <span class="booking-details-label">Booking code</span>
                            <strong id="bookingDetailsCode"></strong>
                        </div>
                        <span class="booking-details-status" id="bookingDetailsStatus"></span>
                    </div>

                    <dl class="booking-details-list">
                        <div><dt>Court</dt><dd id="bookingDetailsCourt"></dd></div>
                        <div><dt>Date &amp; time</dt><dd id="bookingDetailsDateTime"></dd></div>
                        <div><dt>Duration</dt><dd id="bookingDetailsDuration"></dd></div>
                        <div><dt>Booking amount</dt><dd id="bookingDetailsAmount"></dd></div>
                        <div><dt>Given credit</dt><dd id="bookingDetailsGiven"></dd></div>
                        <div><dt>Reserved credit</dt><dd id="bookingDetailsReserved"></dd></div>
                        <div><dt>Cash paid</dt><dd id="bookingDetailsCash"></dd></div>
                        <div class="booking-details-total"><dt>Total paid</dt><dd id="bookingDetailsTotal"></dd></div>
                        <div><dt>Payment method</dt><dd id="bookingDetailsPaymentMethod"></dd></div>
                        <div><dt>Payment reference</dt><dd id="bookingDetailsPaymentReference"></dd></div>
                        <div><dt>Created</dt><dd id="bookingDetailsCreated"></dd></div>
                    </dl>

                    <div class="booking-details-qr-wrap">
                        <img class="booking-details-qr" id="bookingDetailsQr" alt="Booking receipt QR code" hidden>
                        <p class="booking-details-qr-placeholder" id="bookingDetailsQrPlaceholder" hidden>QR not found</p>
                    </div>
                </div>

                <div class="booking-details-actions" id="bookingDetailsActions" aria-label="Booking actions"></div>
            </div>
        </section>
    </div>

    <div class="booking-action-overlay" id="bookingActionModal" hidden>
        <section
            class="booking-action-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="bookingActionModalTitle"
            aria-describedby="bookingActionModalMessage"
            aria-busy="false"
            tabindex="-1"
        >
            <header class="booking-action-modal-header">
                <h2 id="bookingActionModalTitle">Confirm booking action</h2>
                <button type="button" class="booking-action-modal-close" id="bookingActionModalClose" aria-label="Close">&times;</button>
            </header>
            <div class="booking-action-modal-message" id="bookingActionModalMessage"></div>
            <p class="booking-action-modal-error" id="bookingActionModalError" role="alert" hidden></p>
            <div class="booking-action-modal-buttons">
                <button type="button" class="booking-action-button booking-action-button-secondary" id="bookingActionModalCancel">Cancel</button>
                <button type="button" class="booking-action-button booking-action-button-primary" id="bookingActionModalConfirm">Confirm</button>
            </div>
        </section>
    </div>

    <div class="modal-overlay" id="cancelModal" data-cancel-url="{{ route('user.bookings.cancel', ':id') }}">
        <div class="modal-box modal-box-sm">
            <div class="modal-header">
                <h3 id="cancelModalTitle">Cancel this booking?</h3>
                <button type="button" class="modal-close btn-ghost-danger" id="modalClose" aria-label="Close">&times;</button>
            </div>
            <p class="modal-text" id="modalText">This will free up the slot for other players. This can't be undone.</p>
            <p class="modal-text modal-text-refund" id="modalRefundNote" hidden>
                Your payment will be returned as reserved credits in your wallet.
            </p>
            <div class="modal-actions">
                <button type="button" class="btn btn-secondary btn-ghost-cancel" id="modalKeep">Keep booking</button>
                <button type="button" class="btn btn-danger btn-ghost-danger" id="modalConfirm">Cancel booking</button>
            </div>
        </div>
    </div>

    <div class="toast-container" id="toastContainer"></div>

@endsection

@push('scripts')
    <script src="{{ asset('js/config/cancel-booking.js') }}?v={{ file_exists(public_path('js/config/cancel-booking.js')) ? filemtime(public_path('js/config/cancel-booking.js')) : 0 }}" defer></script>
    <script src="{{ asset('js/user/my-bookings.js') }}?v={{ file_exists(public_path('js/user/my-bookings.js')) ? filemtime(public_path('js/user/my-bookings.js')) : 0 }}" defer></script>
    <script src="{{ asset('js/user/my-bookings-calendar.js') }}?v={{ file_exists(public_path('js/user/my-bookings-calendar.js')) ? filemtime(public_path('js/user/my-bookings-calendar.js')) : 0 }}" defer></script>
@endpush
