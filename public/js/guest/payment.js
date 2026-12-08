(function () {

    const box = document.getElementById('paymentPage');
    const receiptUrlTemplate = box.dataset.receiptUrlTemplate;
    const courtId = box.dataset.courtId;
    const courtBlockId = box.dataset.courtBlockId;
    const openPlayDuplicateNotice = document.getElementById('openPlayDuplicateNotice');
    const initialDuplicateOpenPlay = box.dataset.openPlayAlreadyBooked === '1';
    const date = box.dataset.date;
    const slots = JSON.parse(box.dataset.slots || '[]');
    const equipmentPayload = JSON.parse(box.dataset.equipment || '[]');
    const storeUrl = box.dataset.storeUrl;
    const waitingUrlTemplate = box.dataset.waitingUrlTemplate;
    const landingUrl = box.dataset.landingUrl;
    const googleClientId = box.dataset.googleClientId;
    const creditNonceUrl = box.dataset.creditNonceUrl;
    const creditVerifyUrl = box.dataset.creditVerifyUrl;
    const creditStateUrl = box.dataset.creditStateUrl;
    const creditSwitchUrl = box.dataset.creditSwitchUrl;

    const guestNameInput = document.getElementById('guestName');
    const guestContactInput = document.getElementById('guestContact');
    const guestEmailSavedInput = document.getElementById('guestEmailSaved');
    const googleSignInBtnEl = document.getElementById('googleSignInBtn');
    const guestEmailConfirmed = document.getElementById('guestEmailConfirmed');
    const guestEmailConfirmedAddress = document.getElementById('guestEmailConfirmedAddress');
    const guestGoogleName = document.getElementById('guestGoogleName');
    const guestGooglePicture = document.getElementById('guestGooglePicture');
    const guestGoogleInitials = document.getElementById('guestGoogleInitials');
    const guestEmailChangeBtn = document.getElementById('guestEmailChange');
    const guestEmailLabel = document.getElementById('guestEmailLabel');
    const guestCreditOverview = document.querySelector('.guest-credit-overview');
    const guestEmailSwitchDialog = document.getElementById('guestEmailSwitchDialog');
    const guestEmailSwitchMessage = document.getElementById('guestEmailSwitchMessage');
    const guestEmailSwitchStatus = document.getElementById('guestEmailSwitchStatus');
    const guestEmailSwitchGoogleButton = document.getElementById('guestEmailSwitchGoogleButton');
    const guestEmailSwitchRetry = document.getElementById('guestEmailSwitchRetry');
    const guestEmailSwitchCancel = document.getElementById('guestEmailSwitchCancel');
    const paymentGrid = document.getElementById('paymentGrid');
    const summaryPayment = document.getElementById('summaryPayment');
    const confirmBtn = document.getElementById('confirmBooking');
    if (confirmBtn && initialDuplicateOpenPlay) {
        confirmBtn.disabled = true;
        confirmBtn.setAttribute('aria-disabled', 'true');
    }
    const checkoutSteps = document.querySelectorAll('[data-checkout-step]');

    const selectedPayment = 'qrph';
    let googleIdToken = null;
    let googleEmail = null;
    let guestIdentityVerified = false;
    let confirmInFlight = false;
    const CHECKOUT_DRAFT_KEY = 'sidehouse_guest_checkout_draft';
    const GUEST_IDENTITY_KEY = 'sidehouse_guest_google_identity';
    let storedGuestIdentity = null;
    let guestIdentityStorageCorrupt = false;
    let identitySessionReset = Promise.resolve();

    let prefillInFlight = false;
    let guestCredit = null;
    let guestCreditCheckoutKey = null;
    const backBtn = document.getElementById('backToEquipment2');

    const givenIcon = box.dataset.givenIcon;
    const reservedIcon = box.dataset.reservedIcon;
    const googleSkeletonEl = document.getElementById('googleSignInSkeleton');
    const creditBoxEl = document.getElementById('guestCreditPayment');
    const useCreditEl = document.getElementById('useGuestCredit');
    const summaryTotalEl = document.getElementById('summaryTotal');
    const originalSummaryTotal = summaryTotalEl ? summaryTotalEl.textContent : '';
    let signingIn = false;

    const CREDIT_ICONS = {
    given: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M16.5 8.5 A6.5 6.5 0 1 0 16.5 15.5"/><path d="M11 12 H18"/><path d="M11 2.5 V5.5"/><path d="M11 18.5 V21.5"/></svg>',
    reserved: '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 6 L18 12 L12 18 L6 12 Z"/><path d="M3.5 12 H20.5"/><path d="M12 2 V6"/><path d="M12 18 V22"/></svg>',
    };

    function setCredit(el, kind, amount, minus = false) {
        if (!el) return;
        const n = Math.max(0, Number(amount) || 0);
        el.replaceChildren();
        if (minus && n > 0) el.append('-');

        const icon = document.createElement('span');
        icon.className = 'credit-icon';
        icon.innerHTML = CREDIT_ICONS[kind === 'reserved' ? 'reserved' : 'given']; // static markup, no user data
        el.append(icon, n.toLocaleString());

        el.classList.toggle('is-used', minus && n > 0);
    }

    function setSigningIn(on) {
        signingIn = on;

        [guestNameInput, guestContactInput, confirmBtn, backBtn, guestEmailChangeBtn, useCreditEl]
            .forEach((el) => { if (el) el.disabled = on; });

        box.classList.toggle('is-signing-in', on);
        googleSignInBtnEl?.classList.toggle('is-locked', on);
        googleSignInBtnEl?.classList.toggle('is-hidden-while-signing', on);
        if (googleSkeletonEl) googleSkeletonEl.hidden = !on;

        if (creditBoxEl) {
            creditBoxEl.classList.toggle('is-loading', on);
            if (on) creditBoxEl.hidden = false;
            else if (!guestCredit) creditBoxEl.hidden = true;
        }
    }

    document.querySelector('.payment-page-exit')?.addEventListener('click', (e) => {
        if (signingIn) e.preventDefault();
});

    function setConfirmLocked(isLocked) {
        [guestNameInput, guestContactInput, backBtn, guestEmailChangeBtn]
            .forEach((el) => { if (el) el.disabled = isLocked; });

        googleSignInBtnEl?.classList.toggle('is-locked', isLocked);
        box.classList.toggle('is-confirming', isLocked);
    }

    function setPrefillLoading(isLoading) {
        prefillInFlight = isLoading;

        const nameLoading = document.getElementById('guestNameLoading');
        const contactLoading = document.getElementById('guestContactLoading');

        [guestNameInput, guestContactInput, confirmBtn, backBtn, guestEmailChangeBtn]
            .forEach((el) => { if (el) el.disabled = isLoading; });

        // Google's button renders in an iframe, so block it via CSS instead
        googleSignInBtnEl?.classList.toggle('is-locked', isLoading);
        box.classList.toggle('is-prefilling', isLoading);

        if (nameLoading) nameLoading.hidden = !isLoading;
        if (contactLoading) contactLoading.hidden = !isLoading;
    }

    function createCheckoutKey() {
        if (guestCreditCheckoutKey) return guestCreditCheckoutKey;
        if (window.crypto?.getRandomValues) {
            const bytes = new Uint8Array(24);
            window.crypto.getRandomValues(bytes);
            guestCreditCheckoutKey = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
        } else {
            guestCreditCheckoutKey = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2);
        }
        return guestCreditCheckoutKey;
    }

    function updateCreditDisplay(credit) {
        if (!credit) return;
        guestCredit = credit;
        if (creditBoxEl) creditBoxEl.hidden = false;
        setCredit(document.getElementById('guestGivenBalance'), 'given', credit.given);
        setCredit(document.getElementById('guestReservedBalance'), 'reserved', credit.reserved);
        setCredit(document.getElementById('guestCreditTotal'), 'given', credit.total);
        updateCreditSummary();
    }

    function updateCreditSummary() {
        if (!guestCredit) return;
        const total = Number(box.dataset.totalAmount || 0);
        const useCredit = useCreditEl?.checked !== false;
        let remaining = useCredit ? total : 0;
        let givenUsed = useCredit ? Math.min(Number(guestCredit.given || 0), remaining) : 0;
        remaining -= givenUsed;
        let reservedUsed = useCredit ? Math.min(Number(guestCredit.reserved || 0), remaining) : 0;
        remaining -= reservedUsed;
        const minimumCash = 1;
        if (remaining > 0 && remaining < minimumCash) {
            const needed = minimumCash - remaining;
            const fromReserved = Math.min(Number(guestCredit.reserved || 0) - reservedUsed, needed);
            reservedUsed += fromReserved;
            remaining -= fromReserved;
            if (remaining > 0) {
                const fromGiven = Math.min(Number(guestCredit.given || 0) - givenUsed, remaining);
                givenUsed += fromGiven;
                remaining -= fromGiven;
            }
        }
        const cashDue = Math.max(0, useCredit ? total - givenUsed - reservedUsed : total);

        setCredit(document.getElementById('guestGivenUsed'), 'given', givenUsed, true);
        setCredit(document.getElementById('guestReservedUsed'), 'reserved', reservedUsed, true);
        setCredit(document.getElementById('guestCreditDiscount'), 'given', givenUsed + reservedUsed, true);
        document.getElementById('guestCashDue').textContent = `₱${cashDue.toLocaleString()}`;

        // Final review total follows what is actually left to pay
        if (summaryTotalEl) {
            summaryTotalEl.textContent = useCredit
                ? `₱${cashDue.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
                : originalSummaryTotal;
        }
}

    document.getElementById('useGuestCredit')?.addEventListener('change', updateCreditSummary);

    async function restoreVerifiedGuestState() {
        if (guestIdentityStorageCorrupt) {
            identitySessionReset = clearGoogleSignIn();
            await identitySessionReset;
            return;
        }

        setPrefillLoading(true);
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 8000);
        try {
            const response = await fetch(creditStateUrl, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
                credentials: 'same-origin',
            });
            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.message || 'Could not restore the verified guest session.');
            }
            if (!data.verified || typeof data.email !== 'string') {
                removeStoredGuestIdentity();
                return;
            }

            if (data.prefill?.name && !guestNameInput.value.trim()) {
                guestNameInput.value = data.prefill.name;
            }
            if (data.prefill?.phone && !guestContactInput.value.trim()) {
                guestContactInput.value = data.prefill.phone;
            }

            const cachedIdentity = storedGuestIdentity
                && storedGuestIdentity.email.toLowerCase() === data.email.toLowerCase()
                ? storedGuestIdentity
                : null;
            if (storedGuestIdentity && !cachedIdentity) removeStoredGuestIdentity();

            googleEmail = data.email;
            showSignedInState({
                email: data.email,
                name: cachedIdentity?.name || data.prefill?.name || '',
                picture: cachedIdentity?.picture || '',
            });
            if (data.credit) updateCreditDisplay(data.credit);
        } catch (err) {
            console.warn('Verified guest state failed:', err);
        } finally {
            clearTimeout(timeout);
            setPrefillLoading(false);
        }
    }

    const GUEST_FIELDS_KEY = 'sidehouse_guest_checkout_fields';

    function removeStoredGuestIdentity() {
        storedGuestIdentity = null;
        try {
            localStorage.removeItem(GUEST_IDENTITY_KEY);
        } catch (_) {}
    }

    function readStoredGuestIdentity() {
        try {
            const raw = localStorage.getItem(GUEST_IDENTITY_KEY);
            if (raw === null) return null;

            let saved;
            try {
                saved = JSON.parse(raw);
            } catch (_) {
                if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(raw.trim())) {
                    return { email: raw.trim(), name: '', picture: '' };
                }
                guestIdentityStorageCorrupt = true;
                removeStoredGuestIdentity();
                return null;
            }

            if (typeof saved === 'string' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(saved.trim())) {
                return { email: saved.trim(), name: '', picture: '' };
            }
            if (!saved || typeof saved !== 'object' || Array.isArray(saved) || typeof saved.email !== 'string' || !saved.email.trim()) {
                guestIdentityStorageCorrupt = true;
                removeStoredGuestIdentity();
                return null;
            }

            return {
                email: saved.email.trim(),
                name: typeof saved.name === 'string' ? saved.name.trim() : '',
                picture: typeof saved.picture === 'string' ? saved.picture.trim() : '',
            };
        } catch (_) {
            return null;
        }
    }

    function saveGuestFields() {
        try {
            localStorage.setItem(GUEST_FIELDS_KEY, JSON.stringify({
                name: guestNameInput.value.trim(),
                contact: guestContactInput.value.trim(),
            }));
        } catch (_) {}
    }

    storedGuestIdentity = readStoredGuestIdentity();

    function restoreGuestFields() {
        try {
            const saved = JSON.parse(localStorage.getItem(GUEST_FIELDS_KEY) || 'null');
            if (!saved) return;
            if (saved.name && !guestNameInput.value.trim()) guestNameInput.value = saved.name;
            if (saved.contact && !guestContactInput.value.trim()) guestContactInput.value = saved.contact;
        } catch (_) {}
    }

    guestNameInput.addEventListener('input', saveGuestFields);
    guestContactInput.addEventListener('input', saveGuestFields);
    restoreGuestFields();

    // Keep only non-sensitive booking choices. This lets the waiting page
    // return an unpaid checkout to the equipment step without relying on
    // bfcache, while never storing the Google token or payment reference.
    function saveCheckoutDraft() {
        try {
            sessionStorage.setItem(CHECKOUT_DRAFT_KEY, JSON.stringify({
                courtId: String(courtId),
                courtBlockId: courtBlockId || null,
                date,
                slots,
                equipment: equipmentPayload,
            }));
        } catch (err) {
            console.warn('Could not save booking draft.', err);
        }
    }

    function clearCheckoutDraft() {
        try {
            sessionStorage.removeItem(CHECKOUT_DRAFT_KEY);
        } catch (err) {
            console.warn('Could not clear booking draft.', err);
        }
    }

    saveCheckoutDraft();

    // ---------- CSRF ----------

    function getCookie(name) {
        const match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : null;
    }

    function csrfHeaders() {
        const metaToken = document.querySelector('meta[name="csrf-token"]')?.content;
        if (metaToken) return { 'X-CSRF-TOKEN': metaToken };

        const cookieToken = getCookie('XSRF-TOKEN');
        if (cookieToken) return { 'X-XSRF-TOKEN': cookieToken };

        return {};
    }

    // Validates a same-site path before navigating — waitingUrlTemplate
    // comes from our own page dataset (server-rendered), but the final
    // URL is still checked after the booking ID/token are substituted in,
    // same guard used in book.js/guest-book.js/mfa-modal.js/google-signin.js.
    function safeRedirectPath(path, fallback = '/') {
        if (typeof path === 'string' && /^\/(?!\/|\\)/.test(path)) {
            return path;
        }
        return fallback;
    }

    // ---------- Toasts ----------

    function showToast(message, type = 'success') {
        const toastContainer = document.getElementById('toastContainer');
        if (!toastContainer) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.innerHTML = `
            <span class="toast-message"></span>
            <button type="button" class="toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>
        `;
        toast.querySelector('.toast-message').textContent = message;

        toastContainer.appendChild(toast);

        const remove = () => {
            toast.classList.add('toast-out');
            setTimeout(() => toast.remove(), 300);
        };

        toast.querySelector('.toast-close').addEventListener('click', remove);
        setTimeout(remove, 4000);
    }

    // ---------- Payment method selection ----------

    function syncPaymentQrPanels() {
        summaryPayment.textContent = 'QR Ph';
        if (selectedPayment) {
            checkoutSteps.forEach((step) => {
                const stepNumber = Number(step.dataset.checkoutStep);
                step.classList.toggle('active', stepNumber === 4);
                step.classList.toggle('complete', stepNumber < 4);
            });
        }
    }

    syncPaymentQrPanels();
    restoreVerifiedGuestState();

    // ---------- Google sign-in ----------

    function googlePictureUrl(value) {
        if (typeof value !== 'string' || !value) return '';
        try {
            const url = new URL(value);
            return url.protocol === 'https:' && url.hostname === 'lh3.googleusercontent.com' ? url.href : '';
        } catch (_) {
            return '';
        }
    }

    function guestInitials(name, email) {
        const source = (name || email.split('@')[0] || email).trim();
        const words = source.split(/\s+/).filter(Boolean);
        const initials = words.length > 1
            ? words[0].charAt(0) + words[words.length - 1].charAt(0)
            : source.slice(0, 2);
        return initials.toLocaleUpperCase();
    }

    function showSignedInState(identity) {
        const email = identity.email;
        const name = typeof identity.name === 'string' ? identity.name.trim() : '';
        const picture = googlePictureUrl(identity.picture);
        guestIdentityVerified = true;
        guestEmailLabel.hidden = true;
        googleSignInBtnEl.hidden = true;
        guestEmailConfirmed.hidden = false;
        guestEmailSavedInput.value = email;
        guestEmailConfirmedAddress.textContent = email;
        guestGoogleName.textContent = name;
        guestGoogleName.hidden = !name;
        guestGoogleInitials.textContent = guestInitials(name, email);
        guestGoogleInitials.hidden = false;
        guestGooglePicture.hidden = true;
        guestGooglePicture.removeAttribute('src');
        guestGooglePicture.alt = `Profile picture of ${name || email}`;
        if (picture) {
            guestGooglePicture.src = picture;
            guestGooglePicture.hidden = false;
            guestGoogleInitials.hidden = true;
        }
        guestCreditOverview?.classList.add('has-account');
    }

    async function clearGoogleSignIn() {
        googleIdToken = null;
        googleEmail = null;
        guestIdentityVerified = false;
        guestEmailLabel.hidden = false;
        googleSignInBtnEl.hidden = false;
        guestEmailConfirmed.hidden = true;
        guestEmailSavedInput.value = '';
        guestGoogleName.textContent = '';
        guestGoogleName.hidden = true;
        guestGooglePicture.hidden = true;
        guestGooglePicture.removeAttribute('src');
        guestGoogleInitials.textContent = '';
        guestCreditOverview?.classList.remove('has-account');
        removeStoredGuestIdentity();

        guestCredit = null;
        if (creditBoxEl) creditBoxEl.hidden = true;
        if (summaryTotalEl) summaryTotalEl.textContent = originalSummaryTotal;

        try {
            const response = await fetch(creditSwitchUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', ...csrfHeaders() },
            });
            if (!response.ok) throw new Error('Could not clear the verified guest session.');
        } catch (_) {
            showToast('Could not clear the verified Google session. Please try again.', 'error');
        }
        if (window.google && window.google.accounts && window.google.accounts.id) {
            window.google.accounts.id.disableAutoSelect();
        }
    }

    let switchRequest = 0;

    guestGooglePicture.addEventListener('error', () => {
        guestGooglePicture.hidden = true;
        guestGooglePicture.removeAttribute('src');
        guestGoogleInitials.hidden = false;
    });

    function handleVerifiedGoogleAccount(data, identity) {
        googleIdToken = 'server-session-verified';
        googleEmail = data.email;
        storedGuestIdentity = identity;
        showSignedInState(identity);
        if (data.prefill?.name && !guestNameInput.value.trim()) guestNameInput.value = data.prefill.name;
        if (data.prefill?.phone && !guestContactInput.value.trim()) guestContactInput.value = data.prefill.phone;
        updateCreditDisplay(data.credit);
        document.querySelector('.guest-email-block')?.classList.remove('guest-email-block-invalid');
    }

    function accountSwitchErrorMessage(error) {
        if (
            error?.code === 'google-script-unavailable' ||
            error?.code === 'google-script-missing' ||
            error?.code === 'google-script-timeout'
        ) {
            return 'Google sign-in could not load. Check your connection or content blocker and try again.';
        }
        if (error?.code === 'client-id-missing') {
            return 'Google sign-in is not configured on this page. Please try again later.';
        }
        return error?.message || 'Could not prepare Google account switching. Please try again.';
    }

    function renderGoogleLoadFallback(container, isActive, error, canRetry) {
        const wrap = document.createElement('div');
        wrap.className = 'google-signin-fallback';
        wrap.setAttribute('role', 'status');

        const messageEl = document.createElement('span');
        messageEl.className = 'google-signin-fallback-text';
        messageEl.textContent = accountSwitchErrorMessage(error);
        wrap.appendChild(messageEl);

        if (canRetry) {
            const retryBtn = document.createElement('button');
            retryBtn.type = 'button';
            retryBtn.className = 'btn btn-link google-signin-retry';
            retryBtn.textContent = 'Try again';
            retryBtn.addEventListener('click', () => {
                configureGoogleButton(container, isActive, false, true);
            }, { once: true });
            wrap.appendChild(retryBtn);
        }

        container.replaceChildren(wrap);
    }

    let switchRetried = false;

    function configureGoogleButton(container, isActive, isSwitch = false, isRetry = false) {
        const helper = window.GuestGoogleAccount;
        if (!helper) {
            const error = new Error('Google sign-in could not load. Check your connection or content blocker and try again.');
            error.code = 'google-script-unavailable';
            if (isSwitch) {
                guestEmailSwitchStatus.textContent = accountSwitchErrorMessage(error);
                guestEmailSwitchStatus.dataset.state = 'error';
                guestEmailSwitchStatus.hidden = false;
                guestEmailSwitchRetry.hidden = switchRetried;
            } else {
                renderGoogleLoadFallback(container, isActive, error, !isRetry);
            }
            return;
        }

        const waitReady = typeof window.SideHouseGoogleReady === 'function'
            ? window.SideHouseGoogleReady()
            : Promise.resolve();

        if (!isSwitch && !(window.google && window.google.accounts && window.google.accounts.id)) {
            const loading = document.createElement('span');
            loading.className = 'google-signin-loading';
            loading.textContent = 'Loading Google sign-in…';
            container.replaceChildren(loading);
        }

        waitReady.then(() => {
            if (isActive && !isActive()) return;
            return helper.renderVerifiedButton({
                container,
                clientId: googleClientId,
                nonceUrl: creditNonceUrl,
                verifyUrl: creditVerifyUrl,
                csrfToken: document.querySelector('meta[name="csrf-token"]')?.content || '',
                isActive,
                silentLoading: isSwitch,
                handleLoadFailure: !isSwitch,
                _retried: isRetry,
                onVerifying: () => setSigningIn(true),
                onReady: () => {
                    if (!isSwitch || !isActive()) return;
                    guestEmailSwitchStatus.hidden = true;
                    guestEmailSwitchStatus.dataset.state = '';
                    guestEmailSwitchRetry.hidden = true;
                },
                onVerified: (data, identity) => {
                    handleVerifiedGoogleAccount(data, identity);
                    setSigningIn(false);
                    if (isSwitch && guestEmailSwitchDialog.open) guestEmailSwitchDialog.close();
                },
                onUnmatched: async () => {
                    setSigningIn(false);
                    await clearGoogleSignIn();
                    if (isSwitch && guestEmailSwitchDialog.open) guestEmailSwitchDialog.close();
                    showToast('Google sign-in is verified, but no registered account or unique credit match was found.', 'error');
                },
                onError: (error) => {
                    setSigningIn(false);
                    if (isSwitch && isActive()) {
                        guestEmailSwitchStatus.textContent = accountSwitchErrorMessage(error);
                        guestEmailSwitchStatus.dataset.state = 'error';
                        guestEmailSwitchStatus.hidden = false;
                        guestEmailSwitchRetry.hidden = switchRetried;
                        return;
                    }
                    if (!isSwitch) showToast(error.message || "Couldn't verify that Google account. Please try again.", 'error');
                },
            });
        }).catch((error) => {
            if (isActive && !isActive()) return;
            if (isSwitch) {
                guestEmailSwitchStatus.textContent = accountSwitchErrorMessage(error);
                guestEmailSwitchStatus.dataset.state = 'error';
                guestEmailSwitchStatus.hidden = false;
                guestEmailSwitchRetry.hidden = switchRetried;
                return;
            }
            renderGoogleLoadFallback(container, isActive, error, !isRetry);
        });
    }

    function openAccountSwitchDialog() {
        if (!guestIdentityVerified || !googleEmail || guestEmailSwitchDialog.open) return;
        switchRetried = false;
        guestEmailSwitchMessage.textContent = `Credits are tied to ${googleEmail}. Switching to another account will use that account's credits.`;
        guestEmailSwitchStatus.textContent = 'Loading Google sign-in…';
        guestEmailSwitchStatus.dataset.state = 'loading';
        guestEmailSwitchStatus.hidden = false;
        guestEmailSwitchRetry.hidden = true;
        guestEmailSwitchGoogleButton.replaceChildren();
        guestEmailSwitchDialog.showModal();
        const requestId = ++switchRequest;
        configureGoogleButton(
            guestEmailSwitchGoogleButton,
            () => guestEmailSwitchDialog.open && requestId === switchRequest,
            true
        );
    }

    function retryAccountSwitch() {
        if (!guestEmailSwitchDialog.open || switchRetried) return;
        switchRetried = true;
        const requestId = ++switchRequest;
        guestEmailSwitchStatus.textContent = 'Loading Google sign-in…';
        guestEmailSwitchStatus.dataset.state = 'loading';
        guestEmailSwitchStatus.hidden = false;
        guestEmailSwitchRetry.hidden = true;
        guestEmailSwitchGoogleButton.replaceChildren();
        configureGoogleButton(
            guestEmailSwitchGoogleButton,
            () => guestEmailSwitchDialog.open && requestId === switchRequest,
            true
        );
    }

    guestEmailChangeBtn.addEventListener('click', openAccountSwitchDialog);
    guestEmailSwitchCancel.addEventListener('click', () => {
        switchRequest += 1;
        guestEmailSwitchGoogleButton.replaceChildren();
        guestEmailSwitchDialog.close();
    });
    guestEmailSwitchRetry.addEventListener('click', retryAccountSwitch);
    guestEmailSwitchDialog.addEventListener('cancel', () => {
        switchRequest += 1;
        guestEmailSwitchGoogleButton.replaceChildren();
    });
    guestEmailSwitchDialog.addEventListener('close', () => guestEmailChangeBtn.focus());

    (function initGoogleSignIn() {
        if (!googleSignInBtnEl) return;
        identitySessionReset.then(() => {
            configureGoogleButton(googleSignInBtnEl, () => true);
        });
    })();

    // ---------- Back ----------
    // history.back() rather than a link to the landing page — the
    // guest's date/time/equipment picks live only in that page's
    // JS memory, and the browser's bfcache restores that exact
    // state on a back-navigation as long as nothing here forced a
    // hard reload of it. See GuestBookingController::paymentPage()'s
    // docblock.

    function returnToEquipment() {
        saveCheckoutDraft();
        window.location.href = `${landingUrl}?resume_booking=1`;
    }

    document.getElementById('backToEquipment')?.addEventListener('click', returnToEquipment);
    document.getElementById('backToEquipment2')?.addEventListener('click', returnToEquipment);

    // ---------- Confirm ----------

    function formatList(items) {
        if (items.length === 1) return items[0];
        if (items.length === 2) return `${items[0]} and ${items[1]}`;
        return `${items.slice(0, -1).join(', ')}, and ${items[items.length - 1]}`;
    }

    function getMissingGuestRequirements() {
        const missing = [];
        if (!guestNameInput.value.trim()) missing.push('your name');
        if (!guestContactInput.value.trim()) missing.push('a contact number');
        if (!guestIdentityVerified) missing.push('an email address (sign in with Google)');
        return missing;
    }

    confirmBtn.addEventListener('click', async () => {
    if (confirmInFlight || prefillInFlight) return;
        const missing = getMissingGuestRequirements();
        if (missing.length > 0) {
            showToast(`Please provide ${formatList(missing)} to continue.`, 'error');
            guestNameInput.classList.toggle('field-invalid', !guestNameInput.value.trim());
            guestContactInput.classList.toggle('field-invalid', !guestContactInput.value.trim());
            document.querySelector('.guest-email-block')?.classList.toggle('guest-email-block-invalid', !guestIdentityVerified);
            return;
        }
        document.querySelector('.guest-email-block')?.classList.remove('guest-email-block-invalid');

        confirmInFlight = true;
        setConfirmLocked(true);     
        confirmBtn.disabled = true;
        confirmBtn.setAttribute('aria-busy', 'true');
        const originalLabel = confirmBtn.textContent;
        confirmBtn.textContent = 'Booking…';

        const formData = new FormData();
        formData.append('court_id', courtId);
        if (courtBlockId) formData.append('court_block_id', courtBlockId);
        formData.append('date', date);
        slots.forEach((key, i) => {
            formData.append(`slots[${i}]`, key);
        });
        formData.append('payment_method', 'qrph');
        formData.append('guest_name', guestNameInput.value.trim());
        formData.append('guest_contact', guestContactInput.value.trim());
        formData.append('use_credit', document.getElementById('useGuestCredit')?.checked ? '1' : '0');
        formData.append('idempotency_token', createCheckoutKey());
        equipmentPayload.forEach((item, i) => {
            formData.append(`equipment[${i}][id]`, item.id);
            formData.append(`equipment[${i}][quantity]`, item.quantity);
        });

        try {
            // No 'Content-Type' header here on purpose — the
            // browser sets multipart/form-data with the correct
            // boundary itself.
            const res = await fetch(storeUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    ...csrfHeaders(),
                },
                body: formData,
            });

            const data = await res.json().catch(() => ({}));

            if (res.status === 419) {
                showToast('Your session expired. Taking you back to the booking page…', 'error');
                setTimeout(() => { window.location.href = landingUrl; }, 1200);
                return;
            }

            if (!res.ok) {
                if (res.status === 422 && data.errors) {
                    const firstError = Object.values(data.errors)[0]?.[0];
                    showToast(firstError || 'Please check the highlighted field.', 'error');

                    guestNameInput.classList.toggle('field-invalid', !!data.errors.guest_name);
                    guestContactInput.classList.toggle('field-invalid', !!data.errors.guest_contact);

                    confirmInFlight = false;
                    setConfirmLocked(false); 
                    confirmBtn.disabled = false;
                    confirmBtn.setAttribute('aria-busy', 'false');
                    confirmBtn.textContent = originalLabel;
                    return;
                }

                if (data.code === 'open_play_already_booked' || data.message === "You've already booked this open play session.") {
                    const dupMsg = data.message || "You've already booked this open play session.";
                    showToast(dupMsg, 'error');
                    if (openPlayDuplicateNotice) {
                        openPlayDuplicateNotice.textContent = dupMsg;
                        openPlayDuplicateNotice.hidden = false;
                    }
                    confirmInFlight = false;
                    setConfirmLocked(false);
                    confirmBtn.disabled = false;
                    confirmBtn.setAttribute('aria-busy', 'false');
                    confirmBtn.textContent = originalLabel;
                    return;
                }

                // Slot/stock conflict — the time picker isn't on
                // this page, so send the guest back to the
                // calendar to pick again rather than trying to
                // patch state here.
                const params = new URLSearchParams({
                    booking_error: data.message || 'That slot is no longer available. Please pick another time.',
                });
                window.location.href = `${landingUrl}?${params.toString()}`;
                return;
            }

            saveGuestFields();

            if (data.status === 'paid') {
                clearCheckoutDraft();
                const receiptUrl = safeRedirectPath(
                    receiptUrlTemplate.replace('__ID__', data.booking_id)
                        + `?token=${encodeURIComponent(data.poll_token)}`,
                    landingUrl
                );
                window.location.replace(receiptUrl);
                return;
            }

            // Full-page redirect to the waiting step — see
            // GuestBookingController::waiting()'s docblock.
            const waitingUrl = safeRedirectPath(
                waitingUrlTemplate.replace('__ID__', data.booking_id)
                    + `?token=${encodeURIComponent(data.poll_token)}`
            );
            window.location.replace(waitingUrl);
        } catch (err) {
            console.error(err);
            showToast('Something went wrong. Please try again.', 'error');
            confirmInFlight = false;
            setConfirmLocked(false); 
            confirmBtn.disabled = false;
            confirmBtn.setAttribute('aria-busy', 'false');
            confirmBtn.textContent = originalLabel;
        }
    });

    window.addEventListener('pageshow', (e) => {
        if (e.persisted) {
            confirmInFlight = false;
            setConfirmLocked(false); 
            confirmBtn.disabled = false;
            confirmBtn.textContent = 'Confirm Booking';
            confirmBtn.removeAttribute('aria-busy');
            setPrefillLoading(false);
        }
    });
})();




