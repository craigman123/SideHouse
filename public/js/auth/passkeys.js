(function () {
    const webAuthn = window.SimpleWebAuthnBrowser;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    async function readJson(response) {
        const contentType = response.headers.get('content-type') || '';
        const payload = contentType.includes('application/json')
            ? await response.json().catch(() => ({}))
            : {};

        if (!response.ok) {
            throw new Error(payload.message || 'The passkey request could not be completed. Please try again.');
        }

        return payload;
    }

    function requestHeaders(includeCsrf = false) {
        const headers = { Accept: 'application/json' };
        if (includeCsrf) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = csrfToken;
        }
        return headers;
    }

    function toastPasskeyMessage(message, type, setStatus) {
        if (typeof window.showToast === 'function') {
            window.showToast(message, type);
            setStatus('');
        } else if (type === 'error') {
            setStatus(message, 'error');
        }
    }

    async function supportsPasskeys() {
        return Boolean(
            window.isSecureContext
            && webAuthn
            && await webAuthn.browserSupportsWebAuthn()
        );
    }

    function formatDate(value) {
        if (!value) return '';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString();
    }

    async function registerPasskey(root, button, setStatus, onCreated) {
        const idleLabel = button.textContent;
        button.disabled = true;
        button.textContent = 'Waiting for device…';
        setStatus('Follow your device prompt to create a passkey.');

        try {
            const optionsResponse = await fetch(root.dataset.optionsUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: requestHeaders(true),
                body: JSON.stringify({}),
            });
            const options = await readJson(optionsResponse);
            const credential = await webAuthn.startRegistration({ optionsJSON: options });
            const saveResponse = await fetch(root.dataset.storeUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: requestHeaders(true),
                body: JSON.stringify({
                    start_registration_response: JSON.stringify(credential),
                }),
            });
            const result = await readJson(saveResponse);
            await onCreated(result);
            toastPasskeyMessage('Passkey added.', 'success', setStatus);
        } catch (error) {
            const cancelled = error.name === 'NotAllowedError'
                || error.name === 'AbortError'
                || error.code === 'ERROR_CEREMONY_ABORTED';
            toastPasskeyMessage(
                cancelled ? 'Passkey setup was cancelled. You can try again.' : error.message,
                'error',
                setStatus
            );
        } finally {
            button.disabled = false;
            button.textContent = idleLabel;
        }
    }

    function initializeManager(manager) {
        const list = manager.querySelector('[data-passkey-list]');
        const status = manager.querySelector('[data-passkey-status]');
        const addButton = manager.querySelector('[data-passkey-add-button]');
        let browserSupported = null;

        function setStatus(message, state = '') {
            status.textContent = message;
            status.dataset.state = state;
        }

        function makePasskeyRow(passkey) {
            const item = document.createElement('li');
            item.className = 'passkey-list-item';

            const details = document.createElement('div');
            details.className = 'passkey-list-details';

            const name = document.createElement('strong');
            name.textContent = passkey.name;
            details.appendChild(name);

            const addedDate = formatDate(passkey.created_at);
            if (addedDate) {
                const added = document.createElement('span');
                added.textContent = `Added ${addedDate}`;
                details.appendChild(added);
            }

            const usedDate = formatDate(passkey.last_used_at);
            if (usedDate) {
                const used = document.createElement('span');
                used.textContent = `Last used ${usedDate}`;
                details.appendChild(used);
            }

            const removeButton = document.createElement('button');
            removeButton.type = 'button';
            removeButton.className = 'btn btn-secondary passkey-remove-button';
            removeButton.textContent = 'Remove';
            removeButton.setAttribute('aria-label', `Remove passkey ${passkey.name}`);
            removeButton.addEventListener('click', async () => {
                if (!window.confirm(`Remove "${passkey.name}"?`)) return;

                removeButton.disabled = true;
                setStatus('Removing passkey…');
                try {
                    const baseUrl = manager.dataset.deleteUrl.replace(/\/$/, '');
                    const response = await fetch(`${baseUrl}/${encodeURIComponent(passkey.id)}`, {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: requestHeaders(true),
                    });
                    const result = await readJson(response);
                    await loadPasskeys();
                    toastPasskeyMessage(result.message || 'Passkey removed.', 'success', setStatus);
                } catch (error) {
                    toastPasskeyMessage(error.message, 'error', setStatus);
                    removeButton.disabled = false;
                }
            });

            item.append(details, removeButton);
            return item;
        }

        async function loadPasskeys() {
            setStatus('Loading saved passkeys…');
            try {
                const response = await fetch(manager.dataset.listUrl, {
                    credentials: 'same-origin',
                    headers: requestHeaders(),
                });
                const result = await readJson(response);
                const passkeys = Array.isArray(result.passkeys) ? result.passkeys : [];
                list.replaceChildren(...passkeys.map(makePasskeyRow));

                if (!passkeys.length) {
                    setStatus(
                        browserSupported === false
                            ? 'Passkeys are not supported in this browser. You can still remove saved passkeys.'
                            : 'No passkeys saved yet.'
                    );
                } else {
                    setStatus('');
                }

                addButton.disabled = passkeys.length >= 5;
                if (addButton.disabled) setStatus('You can save up to five passkeys.');
            } catch (error) {
                list.replaceChildren();
                toastPasskeyMessage(error.message, 'error', setStatus);
            }
        }

        addButton.addEventListener('click', () => {
            registerPasskey(manager, addButton, setStatus, async () => {
                await loadPasskeys();
            });
        });

        supportsPasskeys().then((supported) => {
            browserSupported = supported;
            if (supported) {
                addButton.hidden = false;
            } else {
                addButton.hidden = true;
                setStatus('Passkeys are not supported in this browser. You can still remove saved passkeys.');
            }
        }).catch(() => {
            browserSupported = false;
            toastPasskeyMessage(
                'Passkey support could not be checked. You can still remove saved passkeys.',
                'error',
                setStatus
            );
        });

        loadPasskeys();
    }

    function initializePrompt(prompt) {
        const button = prompt.querySelector('[data-passkey-register]');
        const status = prompt.querySelector('[data-passkey-prompt-status]');

        function setStatus(message, state = '') {
            status.textContent = message;
            status.dataset.state = state;
        }

        button.addEventListener('click', () => {
            registerPasskey(prompt, button, setStatus, async () => {
                prompt.hidden = true;
            });
        });

        supportsPasskeys().then((supported) => {
            button.hidden = !supported;
            if (!supported) {
                setStatus('Passkeys are not supported in this browser.');
            }
        }).catch(() => {
            button.hidden = true;
            toastPasskeyMessage('Passkey support could not be checked.', 'error', setStatus);
        });
    }

    function initializeLogin(login) {
        const button = login.querySelector('[data-passkey-login-button]');
        const status = login.querySelector('[data-passkey-login-status]');
        const usernameInput = document.getElementById('username');

        function setStatus(message, state = '') {
            status.textContent = message;
            status.dataset.state = state;
        }

        function safeRedirectPath(path) {
            return typeof path === 'string' && /^\/(?!\/|\\)/.test(path)
                ? path
                : '/my-dashboard';
        }

        async function runLogin(useAutofill = false) {
            if (!useAutofill) {
                button.disabled = true;
                button.textContent = 'Waiting for passkey…';
                setStatus('Follow your device prompt. Your password form remains available.');
            }

            try {
                const optionsResponse = await fetch(login.dataset.optionsUrl, {
                    credentials: 'same-origin',
                    headers: requestHeaders(),
                });
                const options = await readJson(optionsResponse);
                const assertion = await webAuthn.startAuthentication({
                    optionsJSON: options,
                    useBrowserAutofill: useAutofill,
                });
                const response = await fetch(login.dataset.authenticateUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: requestHeaders(true),
                    body: JSON.stringify({
                        start_authentication_response: JSON.stringify(assertion),
                    }),
                });
                const result = await readJson(response);

                window.location.assign(safeRedirectPath(result.redirect));
            } catch (error) {
                const cancelled = error.name === 'NotAllowedError'
                    || error.name === 'AbortError'
                    || error.code === 'ERROR_CEREMONY_ABORTED';
                if (!useAutofill || !cancelled) {
                    toastPasskeyMessage(
                        cancelled
                            ? 'Passkey sign-in was cancelled. You can still use your password.'
                            : error.message,
                        'error',
                        setStatus
                    );
                }
            } finally {
                if (!useAutofill) {
                    button.disabled = false;
                    button.textContent = 'Sign in with a passkey';
                }
            }
        }

        button.addEventListener('click', () => runLogin());

        supportsPasskeys().then(async (supported) => {
            if (!supported) return;
            button.hidden = false;

            try {
                if (
                    usernameInput
                    && typeof webAuthn.browserSupportsWebAuthnAutofill === 'function'
                    && await webAuthn.browserSupportsWebAuthnAutofill()
                ) {
                    runLogin(true);
                }
            } catch (error) {
                setStatus('Passkey autofill is unavailable. Use the passkey button or your password.');
            }
        }).catch(() => {
            button.hidden = true;
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('[data-passkey-manager]').forEach(initializeManager);
        document.querySelectorAll('[data-passkey-prompt]').forEach(initializePrompt);
        document.querySelectorAll('[data-passkey-login]').forEach(initializeLogin);
    });
})();
