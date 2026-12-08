<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Register | Court Booking</title>
    <script src="{{ asset('js/guest/theme-toggle.js') }}"></script>
    <link rel="stylesheet" href="{{ asset('css/tokens.css') }}">
    <link rel="stylesheet" href="{{ asset('css/fonts.css') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}">
     <link rel="stylesheet" href="{{ asset('css/auth/auth-pages.css') }}?v={{ filemtime(public_path('css/auth/auth-pages.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/guest/theme-toggle.css') }}">
    <link rel="stylesheet" href="{{ asset('css/auth/auth-pages.css') }}?v={{ filemtime(public_path('css/auth/auth-pages.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/auth/password-reset.css') }}?v={{ filemtime(public_path('css/auth/password-reset.css')) }}">
    @if ($christmasThemeEnabled)
        <link rel="stylesheet" href="{{ asset('css/christmas-theme.css') }}?v={{ filemtime(public_path('css/christmas-theme.css')) }}">
    @endif
    <link rel="preconnect" href="https://accounts.google.com">
    <link rel="icon" type="image/png" href="{{ asset('images/tab_icon.png') }}">
    <script src="{{ asset('js/app.js') }}" defer></script>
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
            <h1>Create your <span class="auth-heading-accent">account</span></h1>
            <p class="subtitle">Create an account to manage bookings</p>

            <p class="google-caption">Sign up with Google</p>
            <p class="google-signin-error" role="status" hidden>Google sign-in couldn't load. Refresh the page.</p>
            <div class="google-signin-shell">
                <div class="google-slot" role="group" aria-label="Sign in with Google">
                    <div
                        id="googleSignInBtn"
                        data-google-client-id="{{ config('services.google.client_id') }}"
                        data-google-auth-url="{{ route('auth.google') }}"
                        data-redirect-fallback="{{ route('user.dashboard') }}"
                        data-button-text="signup_with"
                    ></div>
                </div>
                <span class="google-loading-status" aria-live="polite" aria-atomic="true"></span>
            </div>
            <div class="auth-divider"><span>or</span></div>

            <form method="POST" action="{{ route('register.submit') }}">
                @csrf

                <div class="form-group">
                    <label for="name">Full Name</label>
                    <input type="text" id="name" name="name" value="{{ old('name') }}" required>
                </div>

                <div class="form-group">
                    <label for="username">Username</label>
                    <input type="text" id="username" name="username" value="{{ old('username') }}" required>
                </div>

                <div class="form-group">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="{{ old('email') }}" required>
                </div>

                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" required>
                    <div class="password-strength" id="registerPasswordStrength" data-score="0" role="status" aria-live="polite" aria-atomic="true" hidden>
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
                    <label for="password_confirmation">Confirm Password</label>
                    <input type="password" id="password_confirmation" name="password_confirmation" required>
                    <p class="password-match-hint" id="registerPasswordMatch" role="status" aria-live="polite" aria-atomic="true" hidden></p>
                </div>

                <button type="submit" class="passkey-login-button" id="registerSubmitBtn">Register</button>
            </form>

            <div class="auth-footer">
                Already have an account? <a href="{{ route('login') }}">Log In</a>
                <br><button type="button" class="password-reset-trigger" id="password-reset-open" aria-haspopup="dialog" aria-controls="password-reset-modal">Forgot password?</button>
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
                <form data-password-reset-code-form>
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
                    </div>
                    <div class="form-group">
                        <label for="password-reset-confirmation">Confirm new password</label>
                        <input id="password-reset-confirmation" type="password" name="password_confirmation" autocomplete="new-password" required>
                    </div>
                    <button class="btn-primary" type="submit">Reset password</button>
                </form>
            </section>
        </section>
    </div>

    <script src="{{ asset('js/auth/auth-session.js') }}?v={{ filemtime(public_path('js/auth/auth-session.js')) }}" defer></script>
    <script src="{{ asset('js/payment/register-form.js') }}" defer></script>
    <script src="{{ asset('js/auth/google-gsi-ready.js') }}?v={{ filemtime(public_path('js/auth/google-gsi-ready.js')) }}" defer></script>
    <script src="{{ asset('js/auth/google-signin.js') }}?v={{ filemtime(public_path('js/auth/google-signin.js')) }}" defer></script>
    <script src="{{ asset('js/auth/six-digit-code-input.js') }}?v={{ filemtime(public_path('js/auth/six-digit-code-input.js')) }}" defer></script>
    <script src="{{ asset('js/auth/password-strength.js') }}?v={{ filemtime(public_path('js/auth/password-strength.js')) }}" defer></script>
    <script src="{{ asset('js/auth/password-reset.js') }}?v={{ filemtime(public_path('js/auth/password-reset.js')) }}" defer></script>

    <div id="flashData"
        data-error="{{ $errors->any() ? $errors->first() : '' }}"
        data-success="{{ session('success') }}"
        style="display:none">
    </div>
    <script src="{{ asset('js/toast/flash-toast.js') }}" defer></script>
</body>
</html>
