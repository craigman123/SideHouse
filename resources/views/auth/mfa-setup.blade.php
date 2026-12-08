<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Set up Two-Factor Authentication | Court Booking</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/auth/mfa-modal.css') }}?v={{ filemtime(public_path('css/auth/mfa-modal.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/auth/auth-pages.css') }}">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
    <script src="{{ asset('js/auth/auth-session.js') }}?v={{ filemtime(public_path('js/auth/auth-session.js')) }}" defer></script>
</head>
<body class="auth-page">
    @include('partials.guest.theme-toggle', ['placement' => 'corner'])
    <div class="auth-wrapper">
        <div class="auth-bubble-layer">
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
            <div class="bg-particle"></div>
        </div>

        {{-- Re-uses the same visual language as the mfa-modal, but as a full page
             for users who land here directly (e.g. redirected by admin.mfa
             middleware) instead of through the login-page modal flow. --}}
        <div class="mfa-modal-content" style="position: relative; z-index: 1;">
            <div class="mfa-modal-header">
                <h2>Set up <span class="auth-heading-accent">Two-Factor</span> Authentication</h2>
            </div>

            <div class="mfa-modal-body">
                <p>Scan this QR code with Google Authenticator or Authy:</p>
                <div class="mfa-qr-wrapper">
                    <img
                        src="https://api.qrserver.com/v1/create-qr-code/?size=200x200&data={{ urlencode($qrCodeUrl) }}"
                        alt="QR Code">
                </div>
                <p class="mfa-secret-text">Or enter this code manually:<br><code>{{ $secret }}</code></p>

                <form method="POST" action="{{ $mfaEnableUrl }}">
                    @csrf
                    <div class="form-group">
                        <div class="mfa-code-entry" data-mfa-code-entry data-error="{{ $errors->has('code') ? 'true' : 'false' }}">
                            <div class="mfa-code-inputs" data-mfa-code-boxes role="group" aria-label="6-digit authenticator code"></div>
                            <input type="text" class="mfa-code-source-input" data-mfa-code-source name="code" maxlength="6" placeholder="Enter 6-digit code" autocomplete="one-time-code" required>
                        </div>
                    </div>
                    @error('code')
                        <div class="mfa-error">{{ $message }}</div>
                    @enderror

                    <button type="submit" class="mfa-btn" disabled>Enable MFA</button>
                </form>
                @if ($customerCancelUrl)
                    <form method="POST" action="{{ $customerCancelUrl }}">
                        @csrf
                        <button type="submit" class="mfa-modal-ghost-btn">Cancel</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
    <script src="{{ asset('js/auth/six-digit-code-input.js') }}?v={{ filemtime(public_path('js/auth/six-digit-code-input.js')) }}" defer></script>
    <script src="{{ asset('js/auth/mfa-code-inputs.js') }}?v={{ filemtime(public_path('js/auth/mfa-code-inputs.js')) }}" defer></script>
</body>
</html>
