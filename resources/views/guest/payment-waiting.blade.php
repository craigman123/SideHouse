<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Waiting for Payment | Side House Paddlers</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/payment-waiting.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/payment-waiting-modal.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shared/page-glow.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
</head>
<body class="wt-body">
    @include('partials.guest.theme-toggle', ['placement' => 'corner'])

    <div class="wt-toast-container" id="toastContainer"></div>
    <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>
        <div class="bg-particle"></div>

    <div
        class="wt-shell"
        id="waitingPage"
        data-booking-id="{{ $booking->id }}"
        data-token="{{ $token }}"
        data-expires-at="{{ optional($booking->expires_at)->toIso8601String() }}"
        data-paymongo-test-mode="{{ str_starts_with((string) config('services.paymongo.secret'), 'sk_test_') ? 'true' : 'false' }}"
        data-create-qr-url="{{ route('guest.book.payment.qrph') }}"
        data-status-url="{{ $statusUrl }}"
        data-cancel-all-url="{{ $cancelAllUrl }}"
        data-landing-url="{{ $landingUrl }}"
        data-receipt-url="{{ $receiptUrl }}"
    >
        <a href="#" class="wt-back btn-ghost-danger" id="backToHome">&larr; Back to home</a>

        <div class="wt-hero">
            <h1>Almost there</h1>
            <p>Scan the QR code below with any GCash, Maya, or InstaPay-enabled bank app to complete payment.</p>
        </div>

        <div class="wt-card">
            <div class="wt-section">
                <p class="wt-section-label">Scan to Pay — QR Ph</p>

                <div class="wt-qr-box" id="qrBox" data-state="loading">
                    <div class="wt-qr-skeleton" id="qrSkeleton" aria-hidden="true"></div>
                    <div class="wt-qr-image-wrap" id="qrImageWrap" hidden>
                        <img id="qrImage" src="" alt="QR Ph payment code">
                    </div>

                    <div class="wt-qr-error" id="qrError" hidden>
                        Couldn't generate your QR code.
                        <br>
                        <button type="button" class="wt-qr-retry" id="qrRetryBtn">Try again</button>
                    </div>
                </div>

                <div class="wt-qr-loading" id="qrLoading">Generating your QR code&hellip;</div>

                <div class="wt-qr-status-line" id="qrStatusLine" hidden>
                    <span class="wt-pulse-dot"></span>
                    <span>Waiting for payment confirmation&hellip;</span>
                </div>
                <a class="wt-test-payment-link" id="qrTestPaymentLink" target="_blank" rel="noopener noreferrer" hidden>
                    Simulate payment (test mode)
                </a>
            </div>

            <div class="wt-section">
                <p class="wt-section-label">Booking Summary</p>

                @foreach ($siblingBookings as $sibling)
                    <div class="wt-line">
                        <span>
                            {{ $sibling->court?->name ?? 'Court' }} &middot;
                            {{ \Carbon\Carbon::parse($sibling->date)->format('M j, Y') }},
                            {{ \Carbon\Carbon::parse($sibling->start_time)->format('g:i A') }}&ndash;{{ \Carbon\Carbon::parse($sibling->end_time)->format('g:i A') }}
                        </span>
                        <strong>&#8369;{{ number_format($sibling->amount, 2) }}</strong>
                    </div>
                @endforeach

                <hr class="wt-line-divider">

                <div class="wt-total-row">
                    <span class="wt-total-label">Total</span>
                    <span class="wt-total-amount">&#8369;{{ number_format($totalAmount, 2) }}</span>
                </div>
            </div>

            <div class="wt-section">
                <div class="wt-float-timer" id="floatTimer">
                    <span class="wt-float-timer-label">Slot held for</span>
                    <span class="wt-float-timer-value" id="floatTimerValue">--:--</span>
                </div>
                <div class="wt-cancel-actions">
                    <button type="button" class="wt-btn-cancel btn-ghost-danger" id="cancelBtn">Cancel this booking</button>
                </div>
            </div>
        </div>
    </div>

    {{-- ==================== CANCEL CONFIRMATION MODAL ==================== --}}
    <div id="wt-confirm-modal" class="wt-confirm-modal hidden">
        <div class="wt-confirm-modal-overlay"></div>
        <div class="wt-confirm-modal-content">
            <h2 class="wt-confirm-modal-title">Cancel this booking?</h2>
            <p class="wt-confirm-modal-message" id="wt-confirm-modal-message">
                All dates in this checkout will be released.
            </p>
            <div class="wt-confirm-modal-actions">
                <button type="button" class="wt-confirm-modal-cancel" id="wt-confirm-modal-cancel">
                    Keep booking
                </button>
                <button type="button" class="wt-confirm-modal-confirm btn-ghost-danger" id="wt-confirm-modal-confirm">
                    Yes, cancel
                </button>
            </div>
        </div>
    </div>

    {{-- ==================== BACK NAVIGATION MODAL ==================== --}}
    <div id="wt-back-nav-modal" class="wt-confirm-modal hidden">
        <div class="wt-confirm-modal-overlay"></div>
        <div class="wt-confirm-modal-content">
            <h2 class="wt-confirm-modal-title">Leave without paying?</h2>
            <p class="wt-confirm-modal-message">
                You have an active booking that's waiting for payment. If you leave now, your slot will be released and you'll need to rebook.
            </p>
            <div class="wt-confirm-modal-actions">
                <button type="button" class="wt-confirm-modal-cancel" id="wt-back-nav-stay">
                    Stay &amp; complete payment
                </button>
                <button type="button" class="wt-confirm-modal-confirm btn-ghost-danger" id="wt-back-nav-leave">
                    Yes, cancel &amp; leave
                </button>
            </div>
        </div>
    </div>

    <script src="{{ asset('js/guest/payment-waiting.js') }}" defer></script>
    <script src="{{ asset('js/payment/qr-cache.js') }}" defer></script>
</body>
</html>
