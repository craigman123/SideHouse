document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('password-reset-modal');
    const openButton = document.getElementById('password-reset-open');

    if (window.location.hash === '#password-reset-success') {
        if (typeof window.showToast === 'function') {
            window.showToast('Your password has been reset. Please log in.', 'success');
        }
        window.history.replaceState(null, '', window.location.pathname + window.location.search);
    }

    if (!modal || !openButton) return;

    if (typeof window.createSixDigitCodeInput !== 'function') {
        throw new Error('The six-digit code input helper did not load.');
    }

    const dialog = modal.querySelector('.password-reset-dialog');
    const emailForm = modal.querySelector('[data-password-reset-email-form]');
    const codeForm = modal.querySelector('[data-password-reset-code-form]');
    const completeForm = modal.querySelector('[data-password-reset-complete-form]');
    const emailInput = modal.querySelector('#password-reset-email');
    const passwordInput = modal.querySelector('#password-reset-new-password');
    const confirmationInput = modal.querySelector('#password-reset-confirmation');
    const codeContainer = modal.querySelector('[data-password-reset-code-input]');
    const resendButton = modal.querySelector('[data-password-reset-resend]');
    const steps = Array.from(modal.querySelectorAll('[data-password-reset-step]'));
    const codeInput = window.createSixDigitCodeInput(codeContainer);

    let activeEmail = '';
    let resetProof = '';
    let opener = null;
    let cooldownTimer = null;

    function toast(message, type) {
        if (typeof window.showToast === 'function') {
            window.showToast(String(message || 'Unable to complete the password reset.'), type);
        }
    }

    function setStep(name) {
        steps.forEach((step) => {
            step.hidden = step.dataset.passwordResetStep !== name;
        });

        const firstInput = modal.querySelector(`[data-password-reset-step="${name}"] input`);
        if (firstInput) firstInput.focus();
    }

    function clearCooldown() {
        if (cooldownTimer !== null) {
            window.clearInterval(cooldownTimer);
            cooldownTimer = null;
        }
        resendButton.disabled = true;
        resendButton.textContent = 'Resend code (60s)';
    }

    function startCooldown(seconds) {
        clearCooldown();
        let remaining = Math.max(0, Math.ceil(Number(seconds) || 0));
        if (remaining === 0) {
            resendButton.disabled = false;
            resendButton.textContent = 'Resend code';
            return;
        }

        resendButton.disabled = true;
        resendButton.textContent = `Resend code (${remaining}s)`;
        cooldownTimer = window.setInterval(() => {
            remaining -= 1;
            if (remaining <= 0) {
                clearCooldown();
                resendButton.disabled = false;
                resendButton.textContent = 'Resend code';
                return;
            }
            resendButton.textContent = `Resend code (${remaining}s)`;
        }, 1000);
    }

    async function postJson(url, payload) {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify(payload),
        });

        const data = await response.json();
        return { response, data };
    }

    function setBusy(form, busy, idleLabel) {
        const button = form.querySelector('button[type="submit"]');
        if (!button) return;
        button.disabled = busy;
        button.textContent = busy ? 'Please wait…' : idleLabel;
    }

    async function requestCode(isResend) {
        const form = emailForm;
        if (!isResend) activeEmail = emailInput.value.trim();
        if (!activeEmail) {
            toast('Enter your email address.', 'error');
            return;
        }

        if (!isResend) setBusy(form, true, 'Send code');
        resendButton.disabled = true;

        try {
            const { response, data } = await postJson(modal.dataset.requestUrl, { email: activeEmail });
            if (!response.ok) {
                toast(data.message || 'Unable to request a reset code.', 'error');
                if (data.retry_after) startCooldown(data.retry_after);
                else if (isResend) resendButton.disabled = false;
                return;
            }

            codeInput.clear();
            setStep('code');
            startCooldown(60);
            toast(data.message, 'success');
        } catch (error) {
            console.error(error);
            toast('Unable to request a reset code. Please try again.', 'error');
            if (isResend) resendButton.disabled = false;
        } finally {
            if (!isResend) setBusy(form, false, 'Send code');
        }
    }

    function resetToEmailStep(message) {
        resetProof = '';
        codeInput.clear();
        passwordInput.value = '';
        confirmationInput.value = '';
        setStep('email');
        toast(message, 'error');
    }

    function openFlow() {
        opener = document.activeElement;
        activeEmail = '';
        resetProof = '';
        emailForm.reset();
        codeForm.reset();
        completeForm.reset();
        codeInput.clear();
        clearCooldown();
        setStep('email');
        modal.hidden = false;
        emailInput.focus();
    }

    function closeFlow() {
        modal.hidden = true;
        clearCooldown();
        if (opener instanceof HTMLElement) opener.focus();
    }

    openButton.addEventListener('click', openFlow);

    modal.querySelectorAll('[data-password-reset-close]').forEach((element) => {
        element.addEventListener('click', closeFlow);
    });

    document.addEventListener('keydown', (event) => {
        if (modal.hidden) return;

        if (event.key === 'Escape') {
            event.preventDefault();
            closeFlow();
            return;
        }

        if (event.key !== 'Tab') return;
        const focusable = Array.from(dialog.querySelectorAll('button:not(:disabled), input:not(:disabled)'))
            .filter((element) => !element.closest('[hidden]'));
        if (focusable.length === 0) return;

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    emailForm.addEventListener('submit', (event) => {
        event.preventDefault();
        requestCode(false);
    });

    resendButton.addEventListener('click', () => {
        requestCode(true);
    });

    codeForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const code = codeInput.value();
        if (!/^[0-9]{6}$/.test(code)) {
            toast('Enter all six digits.', 'error');
            return;
        }

        const submitButton = codeForm.querySelector('button[type="submit"]');
        submitButton.disabled = true;
        try {
            const { response, data } = await postJson(modal.dataset.verifyUrl, {
                email: activeEmail,
                code,
            });
            if (!response.ok) {
                toast(data.message || 'The code could not be verified.', 'error');
                return;
            }

            resetProof = data.proof;
            setStep('password');
            toast(data.message, 'success');
        } catch (error) {
            console.error(error);
            toast('Unable to verify the code. Please try again.', 'error');
        } finally {
            submitButton.disabled = false;
        }
    });

    completeForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = completeForm.querySelector('button[type="submit"]');
        submitButton.disabled = true;

        try {
            const { response, data } = await postJson(modal.dataset.completeUrl, {
                email: activeEmail,
                proof: resetProof,
                password: passwordInput.value,
                password_confirmation: confirmationInput.value,
            });
            if (!response.ok) {
                if (data.reset_to_start) {
                    resetToEmailStep(data.message);
                } else {
                    toast(data.message || 'Check the password and try again.', 'error');
                }
                return;
            }

            const loginUrl = new URL(modal.dataset.loginUrl, window.location.origin);
            loginUrl.hash = 'password-reset-success';
            window.location.assign(loginUrl.href);
        } catch (error) {
            console.error(error);
            toast('Unable to reset your password. Please try again.', 'error');
        } finally {
            submitButton.disabled = false;
        }
    });
});
