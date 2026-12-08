document.addEventListener('DOMContentLoaded', function () {
    var btnEl = document.getElementById('googleSignInBtn');
    if (!btnEl) return;
    var loadingShell = btnEl.closest('.google-signin-shell') || btnEl.parentElement;
    var googleSlot = btnEl.closest('.google-slot') || btnEl;

    var clientId = btnEl.dataset.googleClientId;
    var authUrl = btnEl.dataset.googleAuthUrl;
    var authBox = btnEl.closest('.auth-box');
    var errorMessage = authBox ? authBox.querySelector('.google-signin-error') : null;
    var googleInitializationStarted = false;
    var googleLoadFailed = false;
    var hasRetried = false;
    var waitingNotice = null;
    var retryButton = null;

    function showWaitingState() {
        if (errorMessage) errorMessage.hidden = true;
        if (retryButton && retryButton.parentNode) {
            retryButton.parentNode.removeChild(retryButton);
            retryButton = null;
        }
        if (googleSlot && googleSlot !== btnEl) {
            googleSlot.hidden = true;
        }
        if (!waitingNotice) {
            waitingNotice = document.createElement('p');
            waitingNotice.className = 'google-signin-loading';
            waitingNotice.textContent = 'Loading Google sign-in…';
        }
        if (loadingShell && !waitingNotice.parentNode) {
            loadingShell.appendChild(waitingNotice);
        }
    }

    function clearWaitingState() {
        if (waitingNotice && waitingNotice.parentNode) {
            waitingNotice.parentNode.removeChild(waitingNotice);
        }
        if (googleSlot && googleSlot !== btnEl) {
            googleSlot.hidden = false;
        }
    }

    function showGoogleLoadFailure(reason, allowRetry) {
        if (googleLoadFailed) return;
        googleLoadFailed = true;
        clearWaitingState();
        if (googleSlot && googleSlot !== btnEl) {
            googleSlot.hidden = true;
        }
        if (errorMessage) {
            errorMessage.textContent = (hasRetried || !allowRetry)
                ? "Google sign-in couldn't load. Refresh the page."
                : 'Google sign-in could not load.';
            errorMessage.hidden = false;
        }
        if (allowRetry && !hasRetried && loadingShell) {
            if (!retryButton) {
                retryButton = document.createElement('button');
                retryButton.type = 'button';
                retryButton.className = 'btn btn-link google-signin-retry';
                retryButton.textContent = 'Try again';
                retryButton.addEventListener('click', function () {
                    hasRetried = true;
                    startGoogleLoadAttempt();
                }, { once: true });
            }
            if (!retryButton.parentNode) {
                loadingShell.appendChild(retryButton);
            }
        }
        console.error('Google sign-in could not be initialized:', reason);
    }

    function isGoogleIdentityServicesReady() {
        return Boolean(window.google && window.google.accounts && window.google.accounts.id);
    }

    function initializeAndRenderGoogleButton() {
        if (googleInitializationStarted || !isGoogleIdentityServicesReady()) return;
        googleInitializationStarted = true;
        googleLoadFailed = false;
        clearWaitingState();
        if (errorMessage) errorMessage.hidden = true;
        if (retryButton && retryButton.parentNode) {
            retryButton.parentNode.removeChild(retryButton);
            retryButton = null;
        }

        try {
            window.google.accounts.id.initialize({
                client_id: clientId,
                callback: handleGoogleCredential,
                auto_select: false,
            });
            window.google.accounts.id.renderButton(btnEl, {
                type: 'icon',
                theme: 'outline',
                size: 'large',
                shape: 'circle',
            });
        } catch (error) {
            googleInitializationStarted = false;
            showGoogleLoadFailure(error, true);
        }
    }

    function startGoogleLoadAttempt() {
        googleLoadFailed = false;
        if (!clientId || !authUrl) {
            showGoogleLoadFailure(new Error('Google sign-in configuration is missing.'), false);
            return;
        }

        if (isGoogleIdentityServicesReady()) {
            initializeAndRenderGoogleButton();
            return;
        }

        showWaitingState();

        var waitReady = typeof window.SideHouseGoogleReady === 'function'
            ? window.SideHouseGoogleReady()
            : Promise.reject(new Error('Google sign-in helper is unavailable.'));

        waitReady.then(function () {
            initializeAndRenderGoogleButton();
        }).catch(function (error) {
            showGoogleLoadFailure(error, true);
        });
    }

    startGoogleLoadAttempt();

    function getCookie(name) {
        var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : null;
    }

    function csrfHeaders() {
        var metaToken = document.querySelector('meta[name="csrf-token"]');
        if (metaToken && metaToken.content) return { 'X-CSRF-TOKEN': metaToken.content };
        var cookieToken = getCookie('XSRF-TOKEN');
        if (cookieToken) return { 'X-XSRF-TOKEN': cookieToken };
        return {};
    }

    var redirectFallback = btnEl.dataset.redirectFallback || '/';
    var authSubmitBtn = document.getElementById('loginSubmitBtn') || document.getElementById('registerSubmitBtn');
    var authForm = authSubmitBtn ? authSubmitBtn.form : null;
    var authFormInFlight = false;
    var googleInFlight = false;
    var googleLockedSubmit = false;
    var submitWasDisabled = false;
    var redirectFallbackTimer = null;

    function lockGoogleButton() {
        btnEl.classList.add('google-btn-wrap-locked');
        btnEl.setAttribute('aria-disabled', 'true');
    }

    function unlockGoogleButton() {
        if (googleInFlight || authFormInFlight) return;
        btnEl.classList.remove('google-btn-wrap-locked');
        btnEl.removeAttribute('aria-disabled');
    }

    function startGoogleLoading() {
        googleInFlight = true;
        submitWasDisabled = authSubmitBtn ? authSubmitBtn.disabled : false;
        googleLockedSubmit = Boolean(authSubmitBtn && !submitWasDisabled);
        if (googleLockedSubmit) authSubmitBtn.disabled = true;
        btnEl.classList.remove('google-btn-wrap-locked');
        btnEl.classList.add('google-btn-wrap-loading');
        loadingShell.classList.add('google-btn-wrap-loading');
        btnEl.setAttribute('aria-disabled', 'true');
        btnEl.setAttribute('aria-busy', 'true');
        var status = loadingShell.querySelector('.google-loading-status');
        if (status) status.textContent = 'Logging in...';
    }

    function resetGoogleLoading() {
        if (redirectFallbackTimer) {
            clearTimeout(redirectFallbackTimer);
            redirectFallbackTimer = null;
        }
        googleInFlight = false;
        btnEl.classList.remove('google-btn-wrap-loading');
        loadingShell.classList.remove('google-btn-wrap-loading');
        btnEl.removeAttribute('aria-busy');
        var status = loadingShell.querySelector('.google-loading-status');
        if (status) status.textContent = '';
        if (googleLockedSubmit && authSubmitBtn) authSubmitBtn.disabled = submitWasDisabled;
        googleLockedSubmit = false;
        unlockGoogleButton();
    }

    if (authForm) {
        authForm.addEventListener('submit', function (event) {
            if (googleInFlight) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return;
            }
            authFormInFlight = true;
            lockGoogleButton();
        }, true);
    }

    if (authSubmitBtn && window.MutationObserver) {
        var submitObserver = new MutationObserver(function () {
            if (!authSubmitBtn.disabled && authFormInFlight) {
                authFormInFlight = false;
                unlockGoogleButton();
            }
        });
        submitObserver.observe(authSubmitBtn, { attributes: true, attributeFilter: ['disabled'] });
    }

    // Only allow same-site paths ("/something", never "//host" or "/\host",
    // which browsers treat as protocol-relative → external redirect) —
    // same guard used in mfa-modal.js and book.js.
    function safeRedirectPath(path, fallback) {
        if (typeof path === 'string' && /^\/(?!\/|\\)/.test(path)) {
            return path;
        }
        return fallback;
    }

    async function handleGoogleCredential(response) {
        if (googleInFlight || authFormInFlight) return;
        startGoogleLoading();

        try {
            var res = await fetch(authUrl, {
                method: 'POST',
                headers: Object.assign(
                    { 'Content-Type': 'application/json', Accept: 'application/json' },
                    csrfHeaders()
                ),
                body: JSON.stringify({ id_token: response.credential }),
            });

            var data = await window.SideHouseAuthSession.readJson(res);

            if (!res.ok) {
                showToast(data.message || (btnEl.dataset.buttonText === 'signup_with'
                    ? "Couldn't sign up with Google. Please try again."
                    : "Couldn't sign in with Google. Please try again."), 'error');
                resetGoogleLoading();
                return;
            }

            if (data.mfa_required) {
                var loginForm = document.getElementById('login-form');
                if (loginForm && data.mfa_urls) {
                    if (typeof data.mfa_urls.setup_init === 'string') loginForm.dataset.mfaSetupInitUrl = data.mfa_urls.setup_init;
                    if (typeof data.mfa_urls.enable === 'string') loginForm.dataset.mfaEnableUrl = data.mfa_urls.enable;
                    if (typeof data.mfa_urls.verify === 'string') loginForm.dataset.mfaVerifyUrl = data.mfa_urls.verify;
                }
                window.dispatchEvent(new CustomEvent('customer-mfa-required', {
                    detail: { type: data.mfa_type || 'challenge' }
                }));
                resetGoogleLoading();
                return;
            }

            showToast(data.message || (btnEl.dataset.buttonText === 'signup_with' ? 'Account created!' : 'Signed in!'), 'success');
            window.location.href = safeRedirectPath(data.redirect, redirectFallback);
            redirectFallbackTimer = setTimeout(resetGoogleLoading, 10000);
        } catch (err) {
            if (!window.SideHouseAuthSession.handleExpired(err)) {
                console.error(err);
                showToast(err.message || "Couldn't complete Google sign-in. Please try again.", 'error');
            }
            resetGoogleLoading();
        }
    }

});
