<div class="customer-mfa-section">
    @if ($user->hasMfaEnabled())
        <div class="preference-row">
            <div>
                <p class="preference-label">Authenticator App</p>
                <p class="preference-sub">Enabled with a TOTP authenticator app.</p>
            </div>
            <span class="mfa-state-badge">Enabled</span>
        </div>
        <form method="POST" action="{{ role_route('customer.profile.mfa.disable') }}" class="mfa-action-form">
            @csrf
            <label for="disableMfaCode">Current TOTP code or unused recovery code</label>
            <input type="text" id="disableMfaCode" name="mfa_code" maxlength="10" autocomplete="one-time-code" required>
            <button type="submit" class="btn btn-danger">Disable MFA</button>
        </form>
        <form method="POST" action="{{ role_route('customer.profile.mfa.recovery-codes') }}" class="mfa-action-form">
            @csrf
            <label for="regenerateMfaCode">Confirm with a current TOTP code</label>
            <input type="text" id="regenerateMfaCode" name="mfa_code" maxlength="6" inputmode="numeric" autocomplete="one-time-code" required>
            <button type="submit" class="btn btn-secondary">Regenerate Recovery Codes</button>
        </form>
    @else
        <div class="preference-row">
            <div>
                <p class="preference-label">Authenticator App</p>
                <p class="preference-sub">Protect sign-in with a TOTP authenticator app.</p>
            </div>
            <form method="POST" action="{{ role_route('customer.profile.mfa.setup') }}">
                @csrf
                <button type="submit" class="btn btn-primary">Enable MFA</button>
            </form>
        </div>
    @endif
    <div
        class="preference-row mfa-passkey-row passkey-manager"
        id="profilePasskeys"
        data-passkey-manager
        data-list-url="{{ route('user.profile.passkeys.index') }}"
        data-options-url="{{ route('user.profile.passkeys.options') }}"
        data-store-url="{{ route('user.profile.passkeys.store') }}"
        data-delete-url="{{ route('user.profile.passkeys.index') }}"
    >
        <div>
            <p class="preference-label">Biometrics / Passkey</p>
            <p class="preference-sub">Sign in with your device's fingerprint, face recognition, or screen lock. Your biometric data stays on your device.</p>
            <p class="preference-sub">If you use Google sign-in and have not set a password, use Forgot password? on the login page first.</p>
        </div>
        <div class="passkey-manager-controls">
            <ul class="passkey-list" data-passkey-list aria-label="Saved passkeys"></ul>
            <p class="passkey-status" data-passkey-status role="status" aria-live="polite">Loading saved passkeys…</p>
            <button type="button" class="btn btn-secondary" data-passkey-add-button hidden>Add passkey</button>
            <form class="passkey-add-form" data-passkey-add-form hidden>
                <div class="profile-item">
                    <label for="passkeyName">Passkey name</label>
                    <input type="text" id="passkeyName" name="name" maxlength="100" autocomplete="off" required>
                </div>
                <div class="profile-item">
                    <label for="passkeyCurrentPassword">Current password</label>
                    <input type="password" id="passkeyCurrentPassword" name="current_password" autocomplete="current-password" required>
                </div>
                <div class="passkey-form-actions">
                    <button type="button" class="btn btn-secondary" data-passkey-cancel>Cancel</button>
                    <button type="submit" class="btn btn-primary" data-passkey-submit>Add passkey</button>
                </div>
            </form>
        </div>
    </div>
    @if (session('customer_mfa_recovery_codes'))
        <div class="mfa-recovery-panel">
            <p><strong>Save these recovery codes once.</strong></p>
            <ul>
                @foreach (session('customer_mfa_recovery_codes') as $code)
                    <li><code>{{ $code }}</code></li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
