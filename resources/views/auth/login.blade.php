<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Login | Court Booking</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/landing/landing-search.css') }}">
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    <link rel="stylesheet" href="{{ asset('css/auth/mfa-modal.css') }}?v={{ filemtime(public_path('css/auth/mfa-modal.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/auth/auth-pages.css') }}?v={{ filemtime(public_path('css/auth/auth-pages.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/auth/password-reset.css') }}?v={{ filemtime(public_path('css/auth/password-reset.css')) }}">
    @if ($christmasThemeEnabled)
        <link rel="stylesheet" href="{{ asset('css/christmas-theme.css') }}?v={{ filemtime(public_path('css/christmas-theme.css')) }}">
    @endif
    <link rel="preconnect" href="https://accounts.google.com">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
    <script src="{{ asset('js/app.js') }}" defer></script>
    <script src="{{ asset('js/auth/auth-session.js') }}?v={{ filemtime(public_path('js/auth/auth-session.js')) }}" defer></script>
    <script src="{{ asset('js/auth/mfa-modal.js') }}?v={{ filemtime(public_path('js/auth/mfa-modal.js')) }}" defer></script>
    @if ($christmasThemeEnabled)
        <script src="{{ asset('js/christmas-theme.js') }}?v={{ filemtime(public_path('js/christmas-theme.js')) }}" defer></script>
    @endif
    <script src="https://accounts.google.com/gsi/client" async defer></script>
</head>
<body class="auth-page{{ $christmasThemeEnabled ? ' christmas-theme' : '' }}">
    @include('partials.guest.theme-toggle', ['placement' => 'corner'])
    <div class="auth-wrapper">
        @if ($christmasThemeEnabled)
            @include('partials.christmas-decorations')
        @endif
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

        <div class="auth-box" @if ($christmasThemeEnabled) data-christmas-snow-panel="auth" @endif>
            <img src="{{ asset('images/logo.png') }}" alt="Side House" style="width: 100%; max-width: 260px; display: block; margin: 0 auto 10px;">
            <h1>Log in to your <span class="auth-heading-accent">account</span></h1>
            <p class="subtitle">{{ $loginLane === 'customer' ? 'Log in to manage your bookings' : 'Log in to the '.ucfirst($loginLane).' dashboard' }}</p>

            <p class="google-caption">Continue with Google</p>
            <p class="google-signin-error" role="status" hidden>Google sign-in couldn't load. Refresh the page.</p>
            <div class="google-signin-shell">
                <div class="google-slot" role="group" aria-label="Sign in with Google">
                    <div
                        id="googleSignInBtn"
                        data-google-client-id="{{ config('services.google.client_id') }}"
                        data-google-auth-url="{{ $googleAuthUrl }}"
                        data-redirect-fallback="{{ $loginHomeUrl }}"
                        data-button-text="continue_with"
                    ></div>
                </div>
                <span class="google-loading-status" aria-live="polite" aria-atomic="true"></span>
            </div>
            <div class="auth-divider"><span>or</span></div>

            <form
                method="POST"
                action="{{ $loginSubmitUrl }}"
                id="login-form"
                data-mfa-setup-init-url="{{ $mfaSetupInitUrl }}"
                data-mfa-enable-url="{{ $mfaEnableUrl }}"
                data-mfa-verify-url="{{ $mfaVerifyUrl }}"
            >
                @csrf

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" value="{{ old('username') }}" autocomplete="{{ $loginLane === 'customer' ? 'username webauthn' : 'username' }}" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <div class="password-wrapper">
                        <input type="password" id="password" name="password" required>
                        <button type="button" class="toggle-password" aria-label="Show password">
                            <svg id="eye-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                <circle cx="12" cy="12" r="3"></circle>
                            </svg>
                        </button>
                    </div>
                </div>

                <button type="submit" class="passkey-login-button" id="loginSubmitBtn">Log In</button>
            </form>

            @if ($loginLane === 'customer')
                <div
                    class="passkey-login"
                    data-passkey-login
                    data-options-url="{{ route('passkeys.options') }}"
                    data-authenticate-url="{{ route('passkeys.login') }}"
                >
                    <button type="button" class="passkey-login-button" data-passkey-login-button hidden>Sign in with a passkey</button>
                    <p class="passkey-login-status" data-passkey-login-status role="status" aria-live="polite"></p>
                </div>
            @endif

            <button type="button" class="password-reset-trigger" id="password-reset-open" aria-haspopup="dialog" aria-controls="password-reset-modal">Forgot password?</button>

            <div class="auth-footer">
                @if ($loginLane === 'customer')
                    <br>Don't have an account? <a href="{{ route('register') }}">Register</a>
                @endif
                <p class="auth-footer-back">Book as Guest <a href="{{ route('landing') }}">here</a></p>
            </div>
        </div>
    </div>

    <div
        class="password-reset-modal"
        id="password-reset-modal"
        data-request-url="{{ route('password.reset.request') }}"
        data-verify-url="{{ route('password.reset.verify') }}"
        data-complete-url="{{ route('password.reset.complete') }}"
        data-login-url="{{ route('login') }}"
        hidden
    >
        <div class="password-reset-backdrop" data-password-reset-close></div>
        <section class="password-reset-dialog" role="dialog" aria-modal="true" aria-labelledby="password-reset-title" tabindex="-1">
            <header class="password-reset-header">
                <h2 id="password-reset-title">Reset your password</h2>
                <button type="button" class="password-reset-close" data-password-reset-close aria-label="Close password reset">&times;</button>
            </header>

            <section class="password-reset-step" data-password-reset-step="email">
                <p>Enter the email address on your account.</p>
                <form data-password-reset-email-form>
                    <div class="form-group">
                        <label for="password-reset-email">Email</label>
                        <input id="password-reset-email" type="email" name="email" autocomplete="email" required>
                    </div>
                    <button class="btn-primary" type="submit">Send code</button>
                </form>
            </section>

            <section class="password-reset-step" data-password-reset-step="code" hidden>
                <p>Enter the six-digit code sent to your email.</p>
                <form data-password-reset-code-form class="booking-search-form">
                    <div class="password-reset-code-inputs" data-password-reset-code-input role="group" aria-label="6-digit verification code"></div>
                    <button class="btn-primary" type="submit">Verify code</button>
                </form>
                <button class="password-reset-resend" type="button" data-password-reset-resend disabled>Resend code (60s)</button>
            </section>

            <section class="password-reset-step" data-password-reset-step="password" hidden>
                <p>Choose a new password with at least 12 characters.</p>
                <form data-password-reset-complete-form>
                    <div class="form-group">
                        <label for="password-reset-new-password">New password</label>
                        <input id="password-reset-new-password" type="password" name="password" autocomplete="new-password" required>
                        <div class="password-strength" id="passwordResetStrength" data-score="0" role="status" aria-live="polite" aria-atomic="true" hidden>
                            <div class="password-strength-bars" aria-hidden="true">
                                <span class="password-strength-segment"></span>
                                <span class="password-strength-segment"></span>
                                <span class="password-strength-segment"></span>
                                <span class="password-strength-segment"></span>
                                <span class="password-strength-segment"></span>
                            </div>
                            <span class="password-strength-label"></span>
                            <span class="password-strength-helper" hidden>Use at least 12 characters</span>
                        </div>
                    </div>
                    <div class="form-group">
                        <label for="password-reset-confirmation">Confirm new password</label>
                        <input id="password-reset-confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
                        <p class="password-match-hint" id="passwordResetMatch" role="status" aria-live="polite" aria-atomic="true" hidden></p>
                    </div>
                    <button class="btn-primary" type="submit">Reset password</button>
                </form>
            </section>
        </section>
    </div>

    {{-- ==================== MFA MODAL ==================== --}}
    <div id="mfa-modal" class="mfa-modal hidden">
        <div class="mfa-modal-overlay"></div>
        <div class="mfa-modal-content">
            <div class="mfa-modal-header">
                <h2 id="mfa-modal-title">Two-Factor Authentication</h2>
                <button type="button" id="mfa-modal-close" class="mfa-modal-close btn-ghost-danger" aria-label="Close">&times;</button>
            </div>

            <div class="mfa-modal-body">
                {{-- SETUP VIEW --}}
                <div id="mfa-setup-view" class="hidden">
                    <p>Scan this QR code with Google Authenticator or Authy:</p>
                    <div class="mfa-qr-wrapper">
                        <div id="mfa-qr-image"></div>
                    </div>
                    <p class="mfa-secret-text">Or enter this code manually:<br><code id="mfa-secret"></code></p>

                    <form id="mfa-setup-form">
                        <div class="mfa-code-entry" data-mfa-code-entry>
                            <div class="mfa-code-inputs" data-mfa-code-boxes role="group" aria-label="6-digit authenticator code"></div>
                            <input type="text" id="mfa-setup-code" class="mfa-code-source-input" data-mfa-code-source maxlength="6" placeholder="Enter 6-digit code" autocomplete="one-time-code" required>
                        </div>
                        <div id="mfa-setup-error" class="mfa-error hidden"></div>
                        <button type="submit" class="mfa-btn" disabled>Enable MFA</button>
                    </form>
                </div>

                {{-- CHALLENGE VIEW --}}
                <div id="mfa-challenge-view" class="hidden">
                    <p>Enter the 6-digit code from your authenticator app<br>(or a recovery code).</p>
                    <form id="mfa-challenge-form">
                        <div class="mfa-code-entry" data-mfa-code-entry>
                            <div class="mfa-code-inputs" data-mfa-code-boxes role="group" aria-label="6-digit authenticator code"></div>
                            <label class="mfa-code-recovery-label" data-mfa-recovery-label for="mfa-challenge-code" hidden>Recovery code</label>
                            <input type="text" id="mfa-challenge-code" class="mfa-code-source-input" data-mfa-code-source maxlength="10" placeholder="6-digit code or recovery code" autocomplete="one-time-code" required>
                            <button type="button" class="mfa-code-mode-link" data-mfa-use-recovery>Use a recovery code instead</button>
                            <button type="button" class="mfa-code-mode-link" data-mfa-use-authenticator hidden>Use authenticator code</button>
                        </div>
                        <div id="mfa-challenge-error" class="mfa-error hidden"></div>
                        <button type="submit" class="mfa-btn" disabled>Verify</button>
                    </form>
                </div>

                {{-- RECOVERY CODES VIEW --}}
                <div id="mfa-recovery-view" class="hidden">
                    <p><strong>Save these recovery codes</strong> in a safe place. Each can only be used once.</p>
                    <ul id="mfa-recovery-list" class="mfa-recovery-list"></ul>
                    <button id="mfa-recovery-continue" class="mfa-btn">Continue to Dashboard</button>
                    <button id="mfa-recovery-close" class="mfa-btn btn-ghost-danger">Close</button>
                </div>
            </div>
        </div>
    </div>

    <script src="{{ asset('js/auth/google-gsi-ready.js') }}?v={{ filemtime(public_path('js/auth/google-gsi-ready.js')) }}" defer></script>
    <script src="{{ asset('js/auth/google-signin.js') }}?v={{ filemtime(public_path('js/auth/google-signin.js')) }}" defer></script>
    <script src="{{ asset('js/auth/six-digit-code-input.js') }}?v={{ filemtime(public_path('js/auth/six-digit-code-input.js')) }}" defer></script>
    <script src="{{ asset('js/auth/mfa-code-inputs.js') }}?v={{ filemtime(public_path('js/auth/mfa-code-inputs.js')) }}" defer></script>
    <script src="{{ asset('js/auth/password-strength.js') }}?v={{ filemtime(public_path('js/auth/password-strength.js')) }}" defer></script>
    <script src="{{ asset('js/auth/password-reset.js') }}?v={{ filemtime(public_path('js/auth/password-reset.js')) }}" defer></script>
    @if ($loginLane === 'customer')
        <script src="{{ asset('js/auth/vendor/simplewebauthn-browser-14.0.0.min.js') }}?v=14.0.0" defer></script>
        <script src="{{ asset('js/auth/passkeys.js') }}?v={{ filemtime(public_path('js/auth/passkeys.js')) }}" defer></script>
    @endif

    <div id="flashData"
        data-error="{{ session('error') ?: ($errors->any() ? $errors->first() : '') }}"
        data-success="{{ session('success') }}"
        style="display:none">
    </div>
    <script src="{{ asset('js/toast/flash-toast.js') }}" defer></script>
</body>
</html>
