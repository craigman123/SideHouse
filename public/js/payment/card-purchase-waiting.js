(function () {
    'use strict';

    const page = document.getElementById('waitingPage');
    if (!page) return;

    const statusUrl = page.dataset.statusUrl;
    const qrUrl = page.dataset.qrUrl;
    const confirmationUrl = page.dataset.confirmationUrl;
    const expiresAt = page.dataset.expiresAt ? new Date(page.dataset.expiresAt).getTime() : null;
    const statusText = document.getElementById('waitStatus');
    const title = document.getElementById('waitTitle');
    const countdownRow = document.getElementById('waitCountdownRow');
    const countdown = document.getElementById('waitCountdown');
    const qrBox = document.getElementById('qrBox');
    const qrImage = document.getElementById('qrImage');
    const qrImageWrap = document.getElementById('qrImageWrap');
    const qrLoading = document.getElementById('qrLoading');
    const qrError = document.getElementById('qrError');
    const qrErrorMessage = document.getElementById('qrErrorMessage');
    const qrStatusLine = document.getElementById('qrStatusLine');
    const retryButton = document.getElementById('qrRetryBtn');
    const testPaymentLink = document.getElementById('qrTestPaymentLink');
    const isTestMode = page.dataset.paymongoTestMode === 'true';
    const pollIntervalMs = 4000;
    const pollBackoffBaseMs = 1000;
    const pollBackoffMaxMs = 8000;
    let statusTimer;
    let countdownTimer;
    let qrLoadingInFlight = false;
    let statusPollInFlight = false;
    let immediatePollRequested = false;
    let consecutivePollFailures = 0;
    let resolved = page.dataset.initialStatus !== 'pending';

    function csrfHeaders() {
        const token = document.querySelector('meta[name="csrf-token"]')?.content;
        return token ? { 'X-CSRF-TOKEN': token } : {};
    }

    function formatCountdown(milliseconds) {
        const seconds = Math.max(0, Math.floor(milliseconds / 1000));
        return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
    }

    function setStatusText(message) {
        if (statusText && statusText.textContent !== message) {
            statusText.textContent = message;
        }
    }

    function safePaymongoTestUrl(value) {
        if (!isTestMode || typeof value !== 'string') return null;

        try {
            const url = new URL(value);
            const host = url.hostname.toLowerCase();
            const isPayMongoHost = host === 'paymongo.com' || host.endsWith('.paymongo.com');
            if (
                url.protocol === 'https:'
                && isPayMongoHost
                && !url.username
                && !url.password
                && (!url.port || url.port === '443')
            ) {
                return url.href;
            }
        } catch {
            return null;
        }

        return null;
    }

    function showTestPaymentLink(value) {
        if (!testPaymentLink) return;

        const isHoldExpired = expiresAt !== null && Date.now() >= expiresAt;
        const safeUrl = resolved || isHoldExpired ? null : safePaymongoTestUrl(value);
        if (!safeUrl) {
            testPaymentLink.removeAttribute('href');
            testPaymentLink.hidden = true;
            return;
        }

        testPaymentLink.href = safeUrl;
        testPaymentLink.hidden = false;
    }

    function safeQrImageUrl(value) {
        if (typeof value !== 'string') return null;

        const pngDataUri = /^data:image\/png;base64,([A-Za-z0-9+/]+={0,2})$/i.exec(value);
        if (pngDataUri) {
            const base64 = pngDataUri[1];
            if (!base64.startsWith('iVBORw0KGgo')) return null;

            try {
                const canonicalBase64 = window.btoa(window.atob(base64));
                if (canonicalBase64.replace(/=+$/, '') !== base64.replace(/=+$/, '')) return null;
                return value;
            } catch {
                return null;
            }
        }

        try {
            const url = new URL(value);
            return url.protocol === 'https:' ? url.href : null;
        } catch {
            return null;
        }
    }

    function showQrError(message) {
        if (!qrBox || !qrError || !qrErrorMessage) return;
        qrBox.dataset.state = 'error';
        qrLoading.hidden = true;
        qrImageWrap.hidden = true;
        qrStatusLine.hidden = true;
        qrErrorMessage.textContent = message;
        qrError.hidden = false;
    }

    async function loadQr() {
        if (qrLoadingInFlight || resolved || !qrBox) return;
        qrLoadingInFlight = true;
        showTestPaymentLink(null);
        qrBox.dataset.state = 'loading';
        qrError.hidden = true;
        qrLoading.hidden = false;
        qrImageWrap.hidden = true;
        let responseFallbackMessage = 'Could not generate the payment QR. Please try again.';

        try {
            const response = await fetch(qrUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', ...csrfHeaders() },
            });
            const contentType = response.headers.get('content-type') || '';
            const isJsonResponse = /(?:application\/json|\+json)(?:\s*;|$)/i.test(contentType);
            responseFallbackMessage = isJsonResponse
                ? 'The payment QR could not be displayed. Please retry.'
                : 'Could not generate the payment QR. Please try again.';
            const result = isJsonResponse ? await response.json().catch(() => null) : null;
            const imageUrl = safeQrImageUrl(result?.qr_image_url);
            if (!response.ok || !imageUrl) {
                throw new Error(typeof result?.message === 'string'
                    ? result.message
                    : responseFallbackMessage);
            }

            qrImage.onload = () => {
                qrBox.dataset.state = 'ready';
                qrLoading.hidden = true;
                qrImageWrap.hidden = false;
                qrStatusLine.hidden = false;
            };
            qrImage.onerror = () => showQrError('The payment QR could not be displayed. Please retry.');
            qrImage.src = imageUrl;
            showTestPaymentLink(result?.test_url);
        } catch (error) {
            showQrError(error instanceof Error ? error.message : responseFallbackMessage);
        } finally {
            qrLoadingInFlight = false;
        }
    }

    function resolveStatus(status) {
        resolved = true;
        showTestPaymentLink(null);
        window.clearTimeout(statusTimer);
        window.clearInterval(countdownTimer);
        if (countdownRow) countdownRow.hidden = true;
        if (qrBox) qrBox.closest('.wt-section').hidden = true;

        if (status === 'paid') {
            if (confirmationUrl) window.location.replace(confirmationUrl);
            return;
        } else if (status === 'expired') {
            title.textContent = 'Payment hold expired';
            statusText.textContent = 'The payment hold expired. Any held credits have been returned.';
        } else {
            title.textContent = 'Payment needs review';
            statusText.textContent = 'Your payment needs review. The Card is not active yet.';
        }
    }

    function scheduleStatusPoll(delay) {
        window.clearTimeout(statusTimer);
        statusTimer = window.setTimeout(pollStatus, delay);
    }

    function pollStatusNow() {
        if (resolved) return;
        window.clearTimeout(statusTimer);
        if (statusPollInFlight) {
            immediatePollRequested = true;
            return;
        }
        pollStatus();
    }

    async function pollStatus() {
        if (resolved || statusPollInFlight) return;
        statusPollInFlight = true;
        let nextPollDelay = pollIntervalMs;

        try {
            const response = await fetch(statusUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error('Unable to check payment status.');

            const result = await response.json();
            if (['paid', 'expired', 'needs_review'].includes(result.status)) {
                resolveStatus(result.status);
                return;
            }
            consecutivePollFailures = 0;
            setStatusText('We will update this page when your payment is confirmed.');
        } catch (error) {
            consecutivePollFailures++;
            nextPollDelay = Math.min(
                pollBackoffBaseMs * (2 ** (consecutivePollFailures - 1)),
                pollBackoffMaxMs,
            );
            setStatusText('Unable to check payment status right now. Retrying…');
        } finally {
            statusPollInFlight = false;
            if (!resolved) {
                if (immediatePollRequested) {
                    immediatePollRequested = false;
                    pollStatus();
                } else {
                    scheduleStatusPoll(nextPollDelay);
                }
            }
        }
    }

    if (retryButton) retryButton.addEventListener('click', loadQr);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') pollStatusNow();
    });
    window.addEventListener('focus', pollStatusNow);
    window.addEventListener('online', pollStatusNow);
    if (page.dataset.initialStatus === 'paid' && confirmationUrl) {
        window.location.replace(confirmationUrl);
    }
    if (!resolved) {
        loadQr();
        if (expiresAt && countdown) {
            const updateCountdown = () => {
                countdown.textContent = formatCountdown(expiresAt - Date.now());
                if (expiresAt <= Date.now()) showTestPaymentLink(null);
            };
            updateCountdown();
            countdownTimer = window.setInterval(updateCountdown, 1000);
        }
        pollStatus();
    }
})();
