<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Card Payment | Side House</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shared/card-icons.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/payment-waiting.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/user/user-booking-flow.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shared/page-glow.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
</head>
<body class="wt-body user-booking-waiting-page">
    @include('partials.guest.theme-toggle', ['placement' => 'corner'])

    <main
        class="wt-shell"
        id="waitingPage"
        data-purchase-id="{{ $purchase->id }}"
        data-status-url="{{ $statusUrl }}"
        data-qr-url="{{ $qrUrl }}"
        data-membership-url="{{ $membershipUrl }}"
        data-confirmation-url="{{ $confirmationUrl }}"
        data-initial-status="{{ $purchase->status }}"
        data-expires-at="{{ $purchase->expires_at?->toIso8601String() }}"
        data-paymongo-test-mode="{{ str_starts_with((string) config('services.paymongo.secret'), 'sk_test_') ? 'true' : 'false' }}"
    >
        <a href="{{ $membershipUrl }}" class="wt-back">&larr; Back to Memberships</a>

        <header class="wt-hero">
            <h1 id="waitTitle">
                @if ($purchase->status === 'paid')
                    Discount acquired
                @elseif ($purchase->status === 'expired')
                    Payment hold expired
                @elseif ($purchase->status === 'needs_review')
                    Payment needs review
                @else
                    Complete your Card purchase
                @endif
            </h1>
            <p>Scan the QR code below with any QR Ph-enabled banking app to pay for your Card.</p>
        </header>

        <section class="wt-card panel">
            @if ($purchase->status === 'pending')
                <section class="wt-section">
                    <p class="wt-section-label">Scan to Pay — QR Ph</p>
                    <p class="payment-qr-instructions">The QR code is for this Card purchase only. The amount is already filled in.</p>
                    <div class="payment-qr-panel" id="qrphWaitPanel">
                        <div class="wt-qr-box" id="qrBox" data-state="loading">
                            <div class="wt-qr-skeleton" id="qrSkeleton" aria-hidden="true"></div>
                            <div class="wt-qr-image-wrap payment-qr-image-wrap" id="qrImageWrap" hidden>
                                <img id="qrImage" alt="Scan to pay for your Card via QR Ph" class="payment-qr-image">
                            </div>
                            <div class="wt-qr-error payment-qr-fallback" id="qrError" hidden>
                                <span id="qrErrorMessage">QR unavailable, retry</span>
                                <button type="button" id="qrRetryBtn" class="wt-qr-retry btn btn-secondary">Try again</button>
                            </div>
                        </div>
                        <p class="wt-qr-loading" id="qrLoading">Generating your QR code…</p>
                        <p class="wt-qr-status-line" id="qrStatusLine" hidden>
                            <span class="wt-pulse-dot" aria-hidden="true"></span>
                            <span>Waiting for payment confirmation…</span>
                        </p>
                        <a
                            class="wt-test-payment-link"
                            id="qrTestPaymentLink"
                            target="_blank"
                            rel="noopener noreferrer"
                            aria-label="Authorize this Card purchase in PayMongo test mode"
                            hidden
                        >
                            Authorize payment (test mode)
                        </a>
                    </div>
                </section>
            @endif

            <section class="wt-section">
                <p class="wt-section-label">Card purchase summary</p>
                <div class="wt-line gcash-wait-amount">
                    <span><strong>{{ $purchase->plan_name }}</strong></span>
                    <strong>₱{{ number_format((float) $purchase->plan_price, 2) }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Credits applied</span>
                    <strong>−₱{{ number_format((float) $purchase->credits_applied, 2) }}</strong>
                </div>
                <hr class="wt-line-divider">
                <div class="wt-total-row">
                    <span class="wt-total-label">Total to pay</span>
                    <span class="wt-total-amount">₱{{ number_format((float) $purchase->amount_due, 2) }}</span>
                </div>
                <p class="gcash-wait-status" id="waitStatus" role="status" aria-live="polite">
                    @if ($purchase->status === 'paid')
                        Your Card discount is active.
                    @elseif ($purchase->status === 'expired')
                        The payment hold expired. Any held credits have been returned.
                    @elseif ($purchase->status === 'needs_review')
                        Your payment needs review. The Card is not active yet.
                    @else
                        We will update this page when your payment is confirmed.
                    @endif
                </p>
                @if ($purchase->status === 'pending')
                    <div class="wt-float-timer gcash-wait-countdown" id="waitCountdownRow">
                        <span class="wt-float-timer-label">Payment hold ends in</span>
                        <strong class="wt-float-timer-value" id="waitCountdown">--:--</strong>
                    </div>
                @endif
                <div class="wt-cancel-actions modal-actions">
                    <a href="{{ $membershipUrl }}" class="btn btn-secondary">Return to Memberships</a>
                </div>
            </section>
        </section>
    </main>

    <script src="{{ asset('js/payment/card-purchase-waiting.js') }}" defer></script>
</body>
</html>
