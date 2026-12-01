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
    <link rel="stylesheet" href="{{ asset('css/auth/mfa-modal.css') }}">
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
                    <div class=form-group>
                        <input type="text" name="code" maxlength="10" placeholder="6-digit code or recovery code" autocomplete="one-time-code" required autofocus>
                    </div>  
                    @error('code')
                        <div class="mfa-error">{{ $message }}</div>
                    @enderror

                    <button type="submit" class="mfa-btn">Verify</button>
                </form>
            </div>
        </div>
    </div>
</body>
</html>
