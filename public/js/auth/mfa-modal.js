document.addEventListener('DOMContentLoaded', () => {
    const loginForm   = document.getElementById('login-form');
    const submitBtn   = document.getElementById('loginSubmitBtn');
    const modal       = document.getElementById('mfa-modal');
    const setupView   = document.getElementById('mfa-setup-view');
    const challengeView = document.getElementById('mfa-challenge-view');
    const recoveryView  = document.getElementById('mfa-recovery-view');
    const setupCodeInput = () => window.MfaCodeInputs?.get('mfa-setup-code');
    const challengeCodeInput = () => window.MfaCodeInputs?.get('mfa-challenge-code');

    // Was previously undefined here — only existed inside google-signin.js's
    // own closure. Read it off the same data attribute on the login page.
    const redirectFallback = document.getElementById('googleSignInBtn')?.dataset.redirectFallback || '/';

    // ---------- Close Modal ----------
    document.getElementById('mfa-modal-close').onclick = () => {
        modal.classList.add('hidden');
    };

    if (!loginForm) return;

    window.addEventListener('customer-mfa-required', async (event) => {
        if (event.detail?.type === 'setup') {
            await openSetupModal();
        } else {
            openChallengeModal();
        }
    });

    // ---------- Login form → AJAX ----------
    loginForm.addEventListener('submit', async (e) => {
        e.preventDefault();

        submitBtn.disabled = true;
        submitBtn.textContent = 'Logging in…';

        const formData = new FormData(loginForm);

        try {
            const res = await fetch(loginForm.action, {
                method: 'POST',
                body: formData,
                headers: {
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json',
                },
            });

            const data = await window.SideHouseAuthSession.readJson(res);
            updateCsrfToken(data.csrf_token);

            if (!res.ok) {
                showToast(data.message || 'Invalid username or password.', 'error');
                submitBtn.disabled = false;
                submitBtn.textContent = 'Log In';
                return;
            }

            if (data.mfa_required) {
                if (data.mfa_urls) {
                    if (typeof data.mfa_urls.setup_init === 'string') {
                        loginForm.dataset.mfaSetupInitUrl = data.mfa_urls.setup_init;
                    }
                    if (typeof data.mfa_urls.enable === 'string') {
                        loginForm.dataset.mfaEnableUrl = data.mfa_urls.enable;
                    }
                    if (typeof data.mfa_urls.verify === 'string') {
                        loginForm.dataset.mfaVerifyUrl = data.mfa_urls.verify;
                    }
                }

                if (data.mfa_type === 'setup') {
                    await openSetupModal();
                } else {
                    openChallengeModal();
                }
                submitBtn.disabled = false;
                submitBtn.textContent = 'Log In';
                return;
            }

            // Normal user
            submitBtn.textContent = 'Redirecting…';
            window.location.href = safeRedirectPath(data.redirect, redirectFallback);
        } catch (err) {
            if (!window.SideHouseAuthSession.handleExpired(err)) {
                console.error(err);
                showToast(err.message || 'Unable to complete login. Please try again.', 'error');
            }
            submitBtn.disabled = false;
            submitBtn.textContent = 'Log In';
        }
    });

    function safeRedirectPath(path, fallback) {
        if (typeof path === 'string' && /^\/(?!\/|\\)/.test(path)) {
            return path;
        }
        return fallback;
    }

    // ---------- Setup Modal ----------
    async function openSetupModal() {
        try {
            const res = await fetch(loginForm.dataset.mfaSetupInitUrl, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
            });

            const data = await window.SideHouseAuthSession.readJson(res);

            const wrapper = document.getElementById('mfa-qr-image');
            wrapper.innerHTML = data.qrCodeSvg;
            document.getElementById('mfa-secret').textContent = data.secret;

            document.getElementById('mfa-modal-title').textContent = 'Set up Two-Factor Authentication';
            setupView.classList.remove('hidden');
            challengeView.classList.add('hidden');
            recoveryView.classList.add('hidden');
            modal.classList.remove('hidden');
            setupCodeInput()?.clear();
            setupCodeInput()?.setError(false);
            setupCodeInput()?.focus();
        } catch (err) {
            if (!window.SideHouseAuthSession.handleExpired(err)) {
                console.error(err);
                showToast(err.message || 'Unable to load MFA setup. Please try again.', 'error');
            }
        }
    }

    document.getElementById('mfa-setup-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const code = document.getElementById('mfa-setup-code').value.trim();
        const errorEl = document.getElementById('mfa-setup-error');
        errorEl.classList.add('hidden');

        const setupSubmitBtn = e.target.querySelector('button[type="submit"]');
        const originalLabel = setupSubmitBtn.textContent;
        setupSubmitBtn.disabled = true;
        setupSubmitBtn.textContent = 'Enabling MFA…';
        setupCodeInput()?.setBusy(true);

        try {
            const res = await fetch(loginForm.dataset.mfaEnableUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ code }),
            });

            const data = await window.SideHouseAuthSession.readJson(res);
            updateCsrfToken(data.csrf_token);

            if (!res.ok) {
                if (data.code === 'mfa_challenge_expired' && data.redirect) {
                    window.location.href = safeRedirectPath(data.redirect, redirectFallback);
                    return;
                }

                errorEl.textContent = data.message || 'Invalid code';
                errorEl.classList.remove('hidden');
                if (res.status === 422) {
                    setupCodeInput()?.clear();
                    setupCodeInput()?.setError(true);
                    setupCodeInput()?.focus();
                }
                setupCodeInput()?.updateButtonState();
                setupSubmitBtn.textContent = originalLabel;
                return;
            }

            // Show recovery codes
            const list = document.getElementById('mfa-recovery-list');
            list.innerHTML = '';
            data.recovery_codes.forEach(code => {
                const li = document.createElement('li');
                li.textContent = code;
                list.appendChild(li);
            });

            setupView.classList.add('hidden');
            recoveryView.classList.remove('hidden');
            document.getElementById('mfa-modal-title').textContent = 'Save your Recovery Codes';

            const continueBtn = document.getElementById('mfa-recovery-continue');
            continueBtn.onclick = () => {
                continueBtn.disabled = true;
                continueBtn.textContent = 'Redirecting to dashboard…';
                window.location.href = safeRedirectPath(data.redirect, redirectFallback);
            };
        } catch (err) {
            if (!window.SideHouseAuthSession.handleExpired(err)) {
                console.error(err);
                errorEl.textContent = err.message || 'Unable to enable MFA. Please try again.';
                errorEl.classList.remove('hidden');
            }
            setupCodeInput()?.updateButtonState();
            setupSubmitBtn.textContent = originalLabel;
        } finally {
            setupCodeInput()?.setBusy(false);
        }
    });

    // ---------- Challenge Modal ----------
    function openChallengeModal() {
        document.getElementById('mfa-modal-title').textContent = 'Two-Factor Authentication';
        setupView.classList.add('hidden');
        recoveryView.classList.add('hidden');
        challengeView.classList.remove('hidden');
        modal.classList.remove('hidden');
        challengeCodeInput()?.setRecoveryMode(false);
        challengeCodeInput()?.setError(false);
        challengeCodeInput()?.focus();
    }

    function updateCsrfToken(token) {
        if (!token) return;
        document.querySelector('meta[name="csrf-token"]').setAttribute('content', token);
    }

    document.getElementById('mfa-challenge-form').addEventListener('submit', async (e) => {
        e.preventDefault();
        const code = document.getElementById('mfa-challenge-code').value.trim();
        const errorEl = document.getElementById('mfa-challenge-error');
        errorEl.classList.add('hidden');

        const verifyBtn = e.target.querySelector('button[type="submit"]');
        const originalLabel = verifyBtn.textContent;
        verifyBtn.disabled = true;
        verifyBtn.textContent = 'Verifying…';
        challengeCodeInput()?.setBusy(true);

        try {
            const res = await fetch(loginForm.dataset.mfaVerifyUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ code }),
            });

            const data = await window.SideHouseAuthSession.readJson(res);
            updateCsrfToken(data.csrf_token);

            if (!res.ok) {
                errorEl.textContent = data.message || 'Invalid code';
                errorEl.classList.remove('hidden');
                if (res.status === 422) {
                    challengeCodeInput()?.clear();
                    challengeCodeInput()?.setError(true);
                    challengeCodeInput()?.focus();
                }
                challengeCodeInput()?.updateButtonState();
                verifyBtn.textContent = originalLabel;
                return;
            }

            verifyBtn.textContent = 'Redirecting to dashboard…';
            window.location.href = safeRedirectPath(data.redirect, redirectFallback);
        } catch (err) {
            if (!window.SideHouseAuthSession.handleExpired(err)) {
                console.error(err);
                errorEl.textContent = err.message || 'Unable to verify MFA. Please try again.';
                errorEl.classList.remove('hidden');
            }
            challengeCodeInput()?.updateButtonState();
            verifyBtn.textContent = originalLabel;
        } finally {
            challengeCodeInput()?.setBusy(false);
        }
    });
});