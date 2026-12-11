@extends('layouts.user')

@section('page-class', 'user-dashboard-page')
@section('title', 'Dashboard | Side House')
@section('page-title', 'Good Day, ' . ucfirst(explode(' ', $userName)[0]))

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/user/dashboard.css') }}">
    <link rel="stylesheet" href="{{ asset('css/user/user-dashboard.css') }}">
@endpush

@section('content')

    <section class="hero-next-game has-card-icon"
        @if ($nextBooking)
            data-booking-id="{{ $nextBooking->id }}"
            data-booking="Court {{ $nextBooking->court_id }} &middot; {{ \Carbon\Carbon::parse($nextBooking->date)->format('D j M') }}, {{ \Carbon\Carbon::parse($nextBooking->start_time)->format('g:i A') }}"
        @endif
    >
        <div class="hero-info">
            <span class="hero-eyebrow card-icon-label">Your next game<x-card-icon name="calendar" /></span>
            @if ($nextBooking)
                <h2>Court {{ $nextBooking->court_id }} &middot; {{ $nextBooking->status === 'paid' ? 'Confirmed' : ucfirst($nextBooking->status) }}</h2>
                <p class="hero-meta">
                    {{ \Carbon\Carbon::parse($nextBooking->date)->format('l, j F') }} &middot;
                    {{ \Carbon\Carbon::parse($nextBooking->start_time)->format('g:i A') }} &ndash;
                    {{ \Carbon\Carbon::parse($nextBooking->date)->format('l, j F') !== \Carbon\Carbon::parse($nextBooking->end_time)->format('l, j F') ? \Carbon\Carbon::parse($nextBooking->end_time)->format('g:i A, D j M') : \Carbon\Carbon::parse($nextBooking->end_time)->format('g:i A') }}
                </p>
            @else
                <h2>No upcoming games yet</h2>
                <p class="hero-meta">Book a court to see it here.</p>
            @endif

            <p class="countdown-text" id="countdownText" aria-live="polite"></p>

            <div class="countdown flip-clock" id="countdown" aria-live="polite" data-next="{{ $nextBookingIso ?? '' }}" data-end="{{ $nextBookingEndIso ?? '' }}">
                <div class="countdown-unit">
                    <div class="flip-group" data-unit="hours">
                        <div class="flip-digit" data-digit="tens">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                        <div class="flip-digit" data-digit="ones">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                    </div>
                    <label>Hours</label>
                </div>

                <span class="flip-colon">:</span>

                <div class="countdown-unit">
                    <div class="flip-group" data-unit="minutes">
                        <div class="flip-digit" data-digit="tens">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                        <div class="flip-digit" data-digit="ones">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                    </div>
                    <label>Minutes</label>
                </div>

                <span class="flip-colon">:</span>

                <div class="countdown-unit">
                    <div class="flip-group" data-unit="seconds">
                        <div class="flip-digit" data-digit="tens">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                        <div class="flip-digit" data-digit="ones">
                            <div class="flip-card">
                                <div class="flip-card-face flip-card-front">0</div>
                                <div class="flip-card-face flip-card-back">0</div>
                            </div>
                        </div>
                    </div>
                    <label>Seconds</label>
                </div>

                <span class="flip-colon">.</span>

                <div class="countdown-unit">
                    <div class="ms-group" data-unit="ms">
                        <div class="ms-digit" data-digit="tens">0</div>
                        <div class="ms-digit" data-digit="ones">0</div>
                    </div>
                    <label>Milliseconds</label>
                </div>
            </div>

            <a href="/book" class="btn-hero-cta">Book a court</a>
        </div>

        <div class="hero-court" aria-hidden="true">
            <svg viewBox="0 0 240 320" xmlns="http://www.w3.org/2000/svg">
                <rect x="4" y="4" width="232" height="312" rx="10" class="court-surface" />
                <rect x="20" y="20" width="200" height="280" class="court-boundary" />
                <line x1="20" y1="160" x2="220" y2="160" class="court-line net-line" />
                <line x1="20" y1="100" x2="220" y2="100" class="court-line" />
                <line x1="20" y1="220" x2="220" y2="220" class="court-line" />
                <line x1="120" y1="20" x2="120" y2="300" class="court-line" />
                <circle cx="120" cy="70" r="7" class="court-ball" />
            </svg>
        </div>
    </section>

    @unless ($hasPasskeys)
        <section
            class="passkey-prompt-card"
            aria-labelledby="passkey-prompt-title"
            data-passkey-prompt
            data-options-url="{{ route('user.profile.passkeys.options') }}"
            data-store-url="{{ route('user.profile.passkeys.store') }}"
        >
            <div>
                <h2 id="passkey-prompt-title">Make your next sign-in easier</h2>
                <p>Add a passkey to sign in with your device's fingerprint, face recognition, or screen lock. Your biometric data stays on your device. Go to Personal > Profile > Security > Passkey</p>
            </div>
            <div class="passkey-prompt-actions">
                <button type="button" data-passkey-register hidden>Add a passkey</button>
                <p class="passkey-prompt-status" data-passkey-prompt-status role="status" aria-live="polite"></p>
            </div>
        </section>
    @endunless

    <div class="card-grid">
        <div class="card has-card-icon">
            <p class="label card-icon-label">Upcoming Bookings<x-card-icon name="calendar" /></p>
            <p class="value bookings" data-count-up>{{ $upcomingBookings->count() }}</p>
        </div>
        <div class="card has-card-icon">
            <p class="label card-icon-label">Hours Played This Month<x-card-icon name="clock" /></p>
            <p class="value income" data-count-up>{{ number_format($recentBookings->whereBetween('date', [now()->startOfMonth(), now()->endOfMonth()])->count() * 1, 1) }}</p>
        </div>
        <div class="card has-card-icon">
            <p class="label card-icon-label">Favorite Court<x-card-icon name="court" /></p>
            <p class="value bookings">
                {{ $recentBookings->groupBy('court_id')->sortByDesc(fn($g) => $g->count())->keys()->first() ? 'Court ' . $recentBookings->groupBy('court_id')->sortByDesc(fn($g) => $g->count())->keys()->first() : '—' }}
            </p>
        </div>
        {{-- Credits card — balance comes from the View composer via $layoutCreditBalance --}}
        <div class="card card-credits has-card-icon">
            <p class="label card-icon-label">My Credits<x-card-icon name="wallet" /></p>
            <p class="value income">₱{{ number_format($layoutCreditBalance['total'] ?? 0) }}</p>
            <div class="card-credits-breakdown">
                <span>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 8.5 A6.5 6.5 0 1 0 16.5 15.5"/><path d="M11 12 H18"/><path d="M11 2.5 V5.5"/><path d="M11 18.5 V21.5"/></svg>
                    Given <strong>₱{{ number_format($layoutCreditBalance['given'] ?? 0) }}</strong>
                </span>
                <span>
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 6 L18 12 L12 18 L6 12 Z"/><path d="M3.5 12 H20.5"/><path d="M12 2 V6"/><path d="M12 18 V22"/></svg>
                    Reserved <strong>₱{{ number_format($layoutCreditBalance['reserved'] ?? 0) }}</strong>
                </span>
            </div>
            <a href="{{ route('book.index') }}" class="card-credits-link">Use credits →</a>
        </div>
        @if ($dashboardAnnouncements->isNotEmpty())
            <section
                class="card absolute-announcement-card"
                role="region"
                aria-label="Announcements"
                @if ($dashboardAnnouncements->count() > 1)
                    aria-roledescription="carousel"
                    data-announcement-carousel
                    data-announcement-autoplay="5000"
                    tabindex="0"
                @endif
            >
                <div class="announcement-ad-viewport" @if ($dashboardAnnouncements->count() > 1) data-announcement-viewport @endif>
                    <div class="announcement-ad-track" @if ($dashboardAnnouncements->count() > 1) data-announcement-track @endif>
                    @foreach ($dashboardAnnouncements as $index => $announcement)
                        <article
                            class="announcement-ad-slide"
                            @if ($dashboardAnnouncements->count() > 1)
                                role="group"
                                aria-roledescription="slide"
                                data-announcement-slide
                            @endif
                            aria-label="{{ $dashboardAnnouncements->count() > 1 ? 'Announcement '.($index + 1).' of '.$dashboardAnnouncements->count() : 'Announcement' }}"
                            aria-hidden="{{ $index === 0 ? 'false' : 'true' }}"
                        >
                            <x-card-icon :name="$announcement->icon" class="announcement-ad-icon" />
                            <div class="announcement-ad-copy">
                                <h2>{{ $announcement->title }}</h2>
                                <p>{{ $announcement->body }}</p>
                            </div>
                        </article>
                    @endforeach
                    </div>
                </div>

                @if ($dashboardAnnouncements->count() > 1)
                    <div class="announcement-ad-dots" role="group" aria-label="Choose announcement">
                        @foreach ($dashboardAnnouncements as $index => $announcement)
                            <button
                                type="button"
                                class="announcement-ad-dot"
                                data-announcement-dot
                                data-announcement-index="{{ $index }}"
                                aria-label="Show announcement {{ $index + 1 }} of {{ $dashboardAnnouncements->count() }}"
                                @if ($index === 0) aria-current="true" @endif
                            >
                                <span aria-hidden="true"></span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </section>
        @endif
    </div>

    <div class="panel has-card-icon">
        <h2 class="card-icon-label">Available Courts<x-card-icon name="court" /></h2><span class="count-badge" data-count-up>{{ $courts->count() }} Court(s) Available</span>
        <div class="court-grid">
            @forelse ($courts as $court)
                <a href="{{ route('book.index', ['court' => $court->id]) }}" class="court-card court-card-link">
                    <div class="court-card-graphic" aria-hidden="true">
                        <svg viewBox="0 0 120 160" xmlns="http://www.w3.org/2000/svg">
                            <rect x="2" y="2" width="116" height="156" rx="6" class="court-mini-surface" />
                            <rect x="12" y="12" width="96" height="136" class="court-mini-boundary" />
                            <line x1="12" y1="80" x2="108" y2="80" class="court-mini-line court-mini-net" />
                            <line x1="12" y1="48" x2="108" y2="48" class="court-mini-line" />
                            <line x1="12" y1="112" x2="108" y2="112" class="court-mini-line" />
                            <line x1="60" y1="12" x2="60" y2="148" class="court-mini-line" />
                        </svg>
                    </div>
                    <div class="court-card-body">
                        <h3>{{ $court->name }}</h3>
                        <span class="court-type-badge">{{ $court->surface_type ?? 'Court' }}</span>
                        <p class="court-dimensions">{{ $court->length }}m &times; {{ $court->width }}m</p>
                        <p class="court-price">&#8369;{{ number_format($court->hourly_rate, 0) }} <span>/ hour</span></p>
                    </div>
                </a>
            @empty
                <p class="empty-state">No courts available right now.</p>
            @endforelse
        </div>
    </div>

    <div class="panel">
        <h2>Upcoming Bookings</h2>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Court</th>
                        <th>Date</th>
                        <th>Time</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="upcomingBody">
                    @forelse ($upcomingBookings as $booking)
                        <tr data-booking-id="{{ $booking->id }}" data-booking="Court {{ $booking->court_id }} · {{ \Carbon\Carbon::parse($booking->date)->format('D j M') }}, {{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }}">
                            <td class="cell-name">Court {{ $booking->court_id }}</td>
                            <td>{{ \Carbon\Carbon::parse($booking->date)->format('d M Y') }}</td>
                            <td>{{ \Carbon\Carbon::parse($booking->start_time)->format('g:i A') }} &ndash; {{ \Carbon\Carbon::parse($booking->end_time)->format('g:i A') }}</td>
                            <td>
                                <span class="status status-{{ $booking->status }}">
                                    {{ ucfirst($booking->status) }}
                                </span>
                            </td>
                            <td class="actions-cell">
                                @if ($booking->canBeCancelledByCustomer())
                                    <button type="button" class="btn-icon btn-delete btn-ghost-danger" data-cancel>Cancel</button>
                                @elseif ($booking->isWithinCustomerCancellationWindow())
                                    <span class="cell-muted cancel-closed-note">Cancellation closed (less than 1 hour before start)</span>
                                @else
                                    <span class="cell-muted">&mdash;</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-row">No upcoming bookings.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="panel">
        <h2>Recent Activity</h2>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Court</th>
                        <th>Date</th>
                        <th class="col-num">Amount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($recentBookings as $booking)
                        <tr>
                            <td class="cell-name">Court {{ $booking->court_id }}</td>
                            <td>{{ \Carbon\Carbon::parse($booking->date)->format('d M Y') }}</td>
                            <td class="col-num">&#8369;{{ number_format($booking->amount, 0) }}</td>
                            <td>
                                <span class="status status-{{ $booking->status }}">
                                    {{ ucfirst($booking->status) }}
                                </span>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="empty-row">No activity yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-wrapper">
            <nav aria-label="Booking history pages">
                <span class="count-badge" data-count-up>{{ $recentBookings->count() }} recent bookings</span>
            </nav>
        </div>
    </div>

    <div class="modal-overlay" id="cancelModal" data-cancel-url="{{ route('user.bookings.cancel', ':id') }}">
        <div class="modal-box modal-box-sm">
            <div class="modal-header">
                <h3>Cancel this booking?</h3>
                <button type="button" class="modal-close btn-ghost-danger" id="modalClose" aria-label="Close">&times;</button>
            </div>
            <p class="modal-text" id="modalText">This will free up the slot for other players. This can't be undone.</p>
            <div class="modal-actions">
                <button type="button" class="btn btn-primary" id="modalKeep">Keep booking</button>
                <button type="button" class="btn btn-danger btn-ghost-danger" id="modalConfirm">Cancel booking</button>
            </div>
        </div>
    </div>

    <div class="toast-container" id="toastContainer"></div>

@endsection

@push('scripts')
    <script src="{{ asset('js/config/cancel-booking.js') }}" defer></script>
    <script src="{{ asset('js/user/user-dashboard.js') }}" defer></script>
    <script src="{{ asset('js/user/announcement-carousel.js') }}" defer></script>
@endpush
