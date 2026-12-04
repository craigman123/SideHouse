<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Card Confirmed | Side House</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/payment-waiting.css') }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/shared/page-glow.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
</head>
<body class="wt-body user-booking-waiting-page">
    @include('partials.guest.theme-toggle', ['placement' => 'corner'])

    <main class="wt-shell">
        <a href="{{ $membershipUrl }}" class="wt-back">&larr; Back to Memberships</a>

        <header class="wt-hero">
            <h1>Card <span>confirmed</span></h1>
            <p>Your Card is active. Keep this page for your purchase details.</p>
        </header>

        <section class="wt-card panel">
            <section class="wt-section">
                <p class="wt-section-label">Purchase confirmation</p>
                <div class="wt-line gcash-wait-amount">
                    <span>Card</span>
                    <strong>{{ $purchase->plan_name }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Amount paid</span>
                    <strong>₱{{ number_format((float) $paymentReference->cash_paid, 2) }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Credits applied</span>
                    <strong>−₱{{ number_format((float) $purchase->credits_applied, 2) }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Paid on</span>
                    <strong>{{ $purchase->paid_at->timezone('Asia/Manila')->format('F j, Y g:i A') }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Payment reference</span>
                    <strong>{{ $paymentReference->payment_reference ?: ($paymentReference->payment_intent_id ?: $paymentReference->id) }}</strong>
                </div>
                <hr class="wt-line-divider">
                <p class="wt-section-label">Membership term</p>
                <div class="wt-line gcash-wait-amount">
                    <span>Starts</span>
                    <strong>{{ $membership->start_date->format('F j, Y') }}</strong>
                </div>
                <div class="wt-line gcash-wait-amount">
                    <span>Expires</span>
                    <strong>{{ $membership->expiry_date->format('F j, Y') }}</strong>
                </div>
                <div class="wt-cancel-actions modal-actions">
                    <a href="{{ $membershipUrl }}" class="btn btn-secondary">Go to Memberships</a>
                </div>
            </section>
        </section>
    </main>
</body>
</html>
