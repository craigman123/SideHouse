(function (root) {
    const instances = new Map();

    function initialize() {
        if (typeof root.createSixDigitCodeInput !== 'function') {
            throw new Error('The six-digit code input helper did not load.');
        }

        root.document.querySelectorAll('[data-mfa-code-entry]').forEach((widget) => {
            const sourceInput = widget.querySelector('[data-mfa-code-source]');
            const boxes = widget.querySelector('[data-mfa-code-boxes]');
            const form = widget.closest('form');
            const submitButton = form && form.querySelector('button[type="submit"]');
            const useRecoveryButton = widget.querySelector('[data-mfa-use-recovery]');
            const useAuthenticatorButton = widget.querySelector('[data-mfa-use-authenticator]');
            const modeLabel = widget.querySelector('[data-mfa-recovery-label]');

            if (!(sourceInput instanceof root.HTMLInputElement) || !boxes || !form || !submitButton) {
                throw new Error('An MFA code entry is missing its input, boxes, form, or submit button.');
            }

            const codeInput = root.createSixDigitCodeInput(boxes, sourceInput);
            let recoveryMode = false;
            let busy = false;

            function updateButtonState() {
                submitButton.disabled = busy || (recoveryMode
                    ? sourceInput.value.trim().length === 0
                    : !/^[0-9]{6}$/.test(codeInput.value()));
            }

            function setError(hasError) {
                if (hasError) {
                    widget.dataset.error = 'true';
                } else {
                    delete widget.dataset.error;
                }
            }

            function setRecoveryMode(enabled) {
                recoveryMode = Boolean(enabled);
                codeInput.clear();
                codeInput.setDisabled(recoveryMode);
                boxes.hidden = recoveryMode;
                sourceInput.classList.toggle('mfa-code-source-visible', recoveryMode);
                if (modeLabel) modeLabel.hidden = !recoveryMode;
                if (useRecoveryButton) useRecoveryButton.hidden = recoveryMode;
                if (useAuthenticatorButton) useAuthenticatorButton.hidden = !recoveryMode;
                setError(false);
                updateButtonState();
                if (recoveryMode) {
                    sourceInput.setAttribute('aria-label', 'Recovery code');
                    sourceInput.focus();
                } else {
                    sourceInput.removeAttribute('aria-label');
                    codeInput.focus();
                }
            }

            boxes.addEventListener('input', () => {
                setError(false);
                updateButtonState();
            });
            boxes.addEventListener('paste', updateButtonState);
            boxes.addEventListener('keydown', updateButtonState);
            sourceInput.addEventListener('input', () => {
                if (!recoveryMode) {
                    codeInput.setValue(sourceInput.value, false);
                }
                setError(false);
                updateButtonState();
            });

            if (useRecoveryButton) {
                useRecoveryButton.addEventListener('click', () => setRecoveryMode(true));
            }
            if (useAuthenticatorButton) {
                useAuthenticatorButton.addEventListener('click', () => setRecoveryMode(false));
            }

            const instance = {
                clear() {
                    codeInput.clear();
                    updateButtonState();
                },
                focus() {
                    if (recoveryMode) sourceInput.focus();
                    else codeInput.focus();
                },
                setError,
                setRecoveryMode,
                setBusy(value) {
                    busy = Boolean(value);
                    updateButtonState();
                },
                updateButtonState,
                value: () => codeInput.value(),
            };

            if (sourceInput.id) instances.set(sourceInput.id, instance);
            widget.mfaCodeInput = instance;
            setError(widget.dataset.error === 'true');
            updateButtonState();

            if (!widget.closest('.hidden, [hidden]')) {
                instance.focus();
            }
        });

        root.MfaCodeInputs = {
            get(inputId) {
                return instances.get(inputId) || null;
            },
        };
    }

    if (root.document.readyState === 'loading') {
        root.document.addEventListener('DOMContentLoaded', initialize, { once: true });
    } else {
        initialize();
    }
})(window);
