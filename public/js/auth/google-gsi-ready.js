(function (global) {
    'use strict';

    const DEFAULT_POLL_MS = 100;
    const DEFAULT_TIMEOUT_MS = 15000;

    let inFlightPromise = null;
    let earlyFailedScript = null;

    function makeError(message, code) {
        const error = new Error(message);
        error.code = code;
        return error;
    }

    function getGoogleIdentity() {
        return global.google && global.google.accounts && global.google.accounts.id
            ? global.google.accounts.id
            : null;
    }

    function findGsiScript() {
        const doc = global.document;
        if (!doc) return null;
        return (
            doc.getElementById('googleIdentityServicesScript') ||
            doc.querySelector('script[src^="https://accounts.google.com/gsi/client"]')
        );
    }

    if (global.document && typeof global.document.addEventListener === 'function') {
        global.document.addEventListener('error', (event) => {
            const target = event && event.target;
            if (!target || target.tagName !== 'SCRIPT') return;
            const src = target.getAttribute ? (target.getAttribute('src') || '') : '';
            if (target.id === 'googleIdentityServicesScript' || src.startsWith('https://accounts.google.com/gsi/client')) {
                if (!inFlightPromise && !getGoogleIdentity()) {
                    earlyFailedScript = target;
                }
            }
        }, true);
    }

    /**
     * Wait until Google Identity Services (`window.google.accounts.id`) is ready.
     *
     * @param {{ timeoutMs?: number, pollMs?: number }} [options]
     * @returns {Promise<object>}
     */
    function sideHouseGoogleReady(options) {
        const readyNow = getGoogleIdentity();
        if (readyNow) {
            earlyFailedScript = null;
            return Promise.resolve(readyNow);
        }

        if (inFlightPromise) {
            return inFlightPromise;
        }

        const opts = options || {};
        const timeoutMs = Number(opts.timeoutMs) > 0 ? Number(opts.timeoutMs) : DEFAULT_TIMEOUT_MS;
        const pollMs = Number(opts.pollMs) > 0 ? Number(opts.pollMs) : DEFAULT_POLL_MS;
        const scriptEl = findGsiScript();

        if (!scriptEl) {
            return Promise.reject(makeError('Google sign-in is unavailable on this page.', 'google-script-missing'));
        }

        if (earlyFailedScript === scriptEl) {
            earlyFailedScript = null;
            return Promise.reject(makeError('Google sign-in could not load.', 'google-script-unavailable'));
        }

        const attemptPromise = new Promise((resolve, reject) => {
            let settled = false;
            let pollTimer = null;
            let timeoutTimer = null;

            function cleanup() {
                if (pollTimer !== null) {
                    global.clearInterval(pollTimer);
                    pollTimer = null;
                }
                if (timeoutTimer !== null) {
                    global.clearTimeout(timeoutTimer);
                    timeoutTimer = null;
                }
                scriptEl.removeEventListener('load', onLoad);
                scriptEl.removeEventListener('error', onError);
                if (inFlightPromise === attemptPromise) {
                    inFlightPromise = null;
                }
            }

            function finishResolve(identity) {
                if (settled) return;
                settled = true;
                earlyFailedScript = null;
                cleanup();
                resolve(identity);
            }

            function finishReject(error) {
                if (settled) return;
                settled = true;
                earlyFailedScript = null;
                cleanup();
                reject(error);
            }

            function checkReady() {
                const identity = getGoogleIdentity();
                if (identity) {
                    finishResolve(identity);
                    return true;
                }
                return false;
            }

            function onLoad() {
                checkReady();
            }

            function onError() {
                finishReject(makeError('Google sign-in could not load.', 'google-script-unavailable'));
            }

            scriptEl.addEventListener('load', onLoad);
            scriptEl.addEventListener('error', onError);

            pollTimer = global.setInterval(checkReady, pollMs);
            timeoutTimer = global.setTimeout(() => {
                if (!checkReady()) {
                    finishReject(makeError('Google sign-in timed out while loading.', 'google-script-timeout'));
                }
            }, timeoutMs);
        });

        inFlightPromise = attemptPromise;
        return attemptPromise;
    }

    global.SideHouseGoogleReady = sideHouseGoogleReady;
})(window);
