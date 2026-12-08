<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Two-Factor Authentication | Court Booking</title>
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

        <div class="mfa-modal-content" style="position: relative; z-index: 1;">
            <div class="mfa-modal-header">
                <h2>Two-Factor <span class="auth-heading-accent">Authentication</span></h2>
            </div>

            <div class="mfa-modal-body">
                <p>Enter the 6-digit code from your authenticator app<br>(or a recovery code).</p>

                <form method="POST" action="{{ $mfaVerifyUrl }}">
                    @csrf
                    <div class="form-group">
                        <div class="mfa-code-entry" data-mfa-code-entry data-error="{{ $errors->has('code') ? 'true' : 'false' }}">
                            <div class="mfa-code-inputs" data-mfa-code-boxes role="group" aria-label="6-digit authenticator code"></div>
                            <label class="mfa-code-recovery-label" data-mfa-recovery-label for="mfa-challenge-code" hidden>Recovery code</label>
                            <input type="text" id="mfa-challenge-code" class="mfa-code-source-input" data-mfa-code-source name="code" maxlength="10" placeholder="6-digit code or recovery code" autocomplete="one-time-code" required autofocus>
                            <button type="button" class="mfa-code-mode-link" data-mfa-use-recovery>Use a recovery code instead</button>
                            <button type="button" class="mfa-code-mode-link" data-mfa-use-authenticator hidden>Use authenticator code</button>
                        </div>
                    </div>
                    @error('code')
                        <div class="mfa-error">{{ $message }}</div>
                    @enderror

                    <button type="submit" class="mfa-btn" disabled>Verify</button>
                </form>
            </div>
        </div>
    </div>
    <script src="{{ asset('js/auth/six-digit-code-input.js') }}?v={{ filemtime(public_path('js/auth/six-digit-code-input.js')) }}" defer></script>
    <script src="{{ asset('js/auth/mfa-code-inputs.js') }}?v={{ filemtime(public_path('js/auth/mfa-code-inputs.js')) }}" defer></script>
</body>
</html>
