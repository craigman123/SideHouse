(function (global) {
    const identityKey = 'sidehouse_guest_google_identity';

    function makeError(message, code) {
        const error = new Error(message);
        error.code = code;
        return error;
    }

    function validEmail(value) {
        return typeof value === 'string' && /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(value.trim());
    }

    function pictureUrl(value) {
        if (typeof value !== 'string' || !value.trim()) return '';
        try {
            const url = new URL(value);
            return url.protocol === 'https:' && url.hostname === 'lh3.googleusercontent.com' ? url.href : '';
        } catch (_) {
            return '';
        }
    }

    function readIdentity() {
        try {
            const raw = localStorage.getItem(identityKey);
            if (!raw) return null;

            let saved;
            try {
                saved = JSON.parse(raw);
            } catch (_) {
                return validEmail(raw) ? { email: raw.trim(), name: '', picture: '' } : null;
            }

            if (typeof saved === 'string' && validEmail(saved)) {
                return { email: saved.trim(), name: '', picture: '' };
            }
            if (!saved || typeof saved !== 'object' || Array.isArray(saved) || !validEmail(saved.email)) {
                return null;
            }

            return {
                email: saved.email.trim(),
                name: typeof saved.name === 'string' ? saved.name.trim() : '',
                picture: pictureUrl(saved.picture),
            };
        } catch (_) {
            return null;
        }
    }

    function saveIdentity(identity) {
        if (!identity || !validEmail(identity.email)) return false;
        try {
            localStorage.setItem(identityKey, JSON.stringify({
                email: identity.email.trim(),
                name: typeof identity.name === 'string' ? identity.name.trim() : '',
                picture: pictureUrl(identity.picture),
            }));
            return true;
        } catch (_) {
            return false;
        }
    }

    function clearIdentity() {
        try {
            localStorage.removeItem(identityKey);
        } catch (_) {}
    }

    function decodeCredential(credential) {
        try {
            const encoded = credential.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
            const padded = encoded.padEnd(Math.ceil(encoded.length / 4) * 4, '=');
            const json = decodeURIComponent(atob(padded).split('').map((character) => {
                return '%' + character.charCodeAt(0).toString(16).padStart(2, '0');
            }).join(''));
            return JSON.parse(json);
        } catch (_) {
            return {};
        }
    }

    function waitForGoogleIdentityServices() {
        if (typeof global.SideHouseGoogleReady === 'function') {
            return global.SideHouseGoogleReady();
        }
        if (global.google?.accounts?.id) {
            return Promise.resolve(global.google.accounts.id);
        }
        return Promise.reject(makeError('Google sign-in is unavailable on this page.', 'google-script-missing'));
    }

    function renderLoadingState(container) {
        const doc = global.document;
        if (!doc) return;
        const status = doc.createElement('span');
        status.className = 'google-signin-loading';
        status.textContent = 'Loading Google sign-in…';
        container.replaceChildren(status);
    }

    function renderLoadFailureState(container, error, onRetry, canRetry) {
        const doc = global.document;
        if (!doc) return;
        const wrap = doc.createElement('div');
        wrap.className = 'google-signin-fallback';
        wrap.setAttribute('role', 'status');

        const messageEl = doc.createElement('span');
        messageEl.className = 'google-signin-fallback-text';
        messageEl.textContent = error?.message || 'Google sign-in could not load.';
        wrap.appendChild(messageEl);

        if (canRetry && typeof onRetry === 'function') {
            const retryBtn = doc.createElement('button');
            retryBtn.type = 'button';
            retryBtn.className = 'btn btn-link google-signin-retry';
            retryBtn.textContent = 'Try again';
            retryBtn.addEventListener('click', () => {
                onRetry();
            }, { once: true });
            wrap.appendChild(retryBtn);
        }

        container.replaceChildren(wrap);
    }

    async function requestNonce(url, csrfToken) {
        let response;
        try {
            response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
            });
        } catch (_) {
            throw makeError('Could not reach the server to prepare Google sign-in. Check your connection and try again.', 'nonce-network');
        }

        let data = {};
        try {
            data = await response.json();
        } catch (_) {}

        if (!response.ok || typeof data.nonce !== 'string' || !data.nonce) {
            throw makeError(data.message || 'Could not prepare Google sign-in. Please try again.', 'nonce-failed');
        }
        return data.nonce;
    }

    function renderVerifiedButton(options) {
        const {
            container,
            clientId,
            nonceUrl,
            verifyUrl,
            csrfToken,
            isActive,
            onVerifying,
            onReady,
            onVerified,
            onUnmatched,
            onError,
        } = options;

        if (!container) {
            onError?.(makeError('Google sign-in button is unavailable.', 'button-missing'));
            return Promise.resolve();
        }
        if (!clientId) {
            onError?.(makeError('Google sign-in is not configured on this page.', 'client-id-missing'));
            return Promise.resolve();
        }

        global.GoogleButtonRenderer.dispose(container);
        if (!options.silentLoading) {
            renderLoadingState(container);
        } else {
            container.replaceChildren();
        }

        const canRetry = !options._retried;

        return Promise.all([
            waitForGoogleIdentityServices(),
            requestNonce(nonceUrl, csrfToken),
        ]).then(([googleIdentity, nonce]) => {
            if (isActive && !isActive()) return;

            googleIdentity.disableAutoSelect();
            googleIdentity.initialize({
                client_id: clientId,
                auto_select: false,
                nonce,
                callback: async (response) => {
                    if (isActive && !isActive()) return;
                    if (!response || typeof response.credential !== 'string') {
                        onError?.(makeError('Google did not return a sign-in credential. Please try again.', 'credential-missing'));
                        return;
                    }

                    onVerifying?.();
                    try {
                        let verifyResponse;
                        try {
                            verifyResponse = await fetch(verifyUrl, {
                                method: 'POST',
                                credentials: 'same-origin',
                                headers: {
                                    Accept: 'application/json',
                                    'Content-Type': 'application/json',
                                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                                },
                                body: JSON.stringify({ id_token: response.credential }),
                            });
                        } catch (_) {
                            throw makeError('Could not reach the server to verify Google sign-in. Check your connection and try again.', 'verification-network');
                        }
                        let data = {};
                        try {
                            data = await verifyResponse.json();
                        } catch (_) {}
                        if (!verifyResponse.ok) {
                            throw makeError(data.message || "Couldn't verify that Google account. Please try again.", 'verification-failed');
                        }

                        if (isActive && !isActive()) return;
                        if (!data.verified) {
                            clearIdentity();
                            onUnmatched?.(data);
                            return;
                        }

                        const claims = decodeCredential(response.credential);
                        const identity = {
                            email: data.email,
                            name: (typeof claims.name === 'string' && claims.name.trim()) || data.prefill?.name || '',
                            picture: pictureUrl(claims.picture),
                        };
                        saveIdentity(identity);
                        onVerified?.(data, identity);
                    } catch (error) {
                        if (isActive && !isActive()) return;
                        onError?.(error);
                    }
                },
            });
            global.GoogleButtonRenderer.render(container, (width) => {
                googleIdentity.renderButton(container, {
                    type: 'standard',
                    theme: 'filled_black',
                    size: 'large',
                    text: 'continue_with',
                    shape: 'pill',
                    width,
                });
            }, {
                isActive,
                onReady,
                onError: (error) => {
                    if (!isActive || isActive()) {
                        if (options.handleLoadFailure === false) {
                            onError?.(error);
                        } else {
                            renderLoadFailureState(
                                container,
                                error,
                                () => renderVerifiedButton({ ...options, _retried: true }),
                                canRetry
                            );
                        }
                    }
                },
            });
        }).catch((error) => {
            if (!isActive || isActive()) {
                if (options.handleLoadFailure === false) {
                    onError?.(error);
                } else {
                    renderLoadFailureState(
                        container,
                        error,
                        () => renderVerifiedButton({ ...options, _retried: true }),
                        canRetry
                    );
                }
            }
        });
    }

    global.GuestGoogleAccount = {
        clearIdentity,
        pictureUrl,
        readIdentity,
        renderVerifiedButton,
        saveIdentity,
    };
})(window);
