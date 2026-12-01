document.addEventListener('DOMContentLoaded', () => {
    const toastContainer = document.getElementById('membershipToastContainer');
    const flash = document.getElementById('membershipFlash');

    function showToast(message, type = 'success') {
        if (!toastContainer || !message) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.setAttribute('role', 'status');

        const text = document.createElement('span');
        text.className = 'toast-message';
        text.textContent = message;

        const close = document.createElement('button');
        close.className = 'toast-close btn-ghost-danger';
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '×';
        close.addEventListener('click', () => dismissToast(toast));

        toast.append(text, close);
        toastContainer.append(toast);
        window.setTimeout(() => dismissToast(toast), 5000);
    }

    function dismissToast(toast) {
        toast.classList.add('toast-out');
        window.setTimeout(() => toast.remove(), 300);
    }

    if (flash?.dataset.success) showToast(flash.dataset.success);

    const perksOpenButton = document.querySelector('[data-membership-perks-open]');
    const perksModal = document.getElementById('membershipPerksModal');
    if (perksOpenButton && perksModal) {
        const perksCloseButtons = perksModal.querySelectorAll('[data-membership-perks-close]');
        const perksViews = perksModal.querySelectorAll('[data-perks-view]');
        let perksReturnFocus = null;
        let perksPreviousOverflow = '';
        let selectedPlanId = null;
        let selectedPlanTile = null;

        function perksView(name, planId = null) {
            return Array.from(perksViews).find((view) => (
                view.dataset.perksView === name
                && (name === 'list' || view.dataset.planId === planId)
            )) ?? null;
        }

        function showPerksView(name, planId = null, focusSelector = null) {
            const activeView = perksView(name, planId);
            perksViews.forEach((view) => {
                view.hidden = view !== activeView;
            });
            perksModal.scrollTop = 0;
            if (focusSelector) activeView?.querySelector(focusSelector)?.focus();
        }

        function resetPerksView() {
            selectedPlanId = null;
            selectedPlanTile = null;
            showPerksView('list');
        }

        function perksFocusableElements() {
            return Array.from(perksModal.querySelectorAll(
                'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
            )).filter((element) => !element.hidden && element.getClientRects().length > 0);
        }

        function openPerksModal() {
            if (!perksModal.hidden) return;
            perksReturnFocus = perksOpenButton;
            perksPreviousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            perksModal.hidden = false;
            perksModal.setAttribute('aria-hidden', 'false');
            resetPerksView();
            perksModal.querySelector('[data-membership-perks-close]')?.focus();
        }

        function closePerksModal() {
            if (perksModal.hidden) return;
            perksModal.hidden = true;
            perksModal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = perksPreviousOverflow;
            resetPerksView();
            perksReturnFocus?.focus();
        }

        perksOpenButton.addEventListener('click', openPerksModal);
        perksCloseButtons.forEach((button) => button.addEventListener('click', closePerksModal));
        perksModal.querySelectorAll('[data-card-plan-open]').forEach((tile) => {
            tile.addEventListener('click', () => {
                selectedPlanId = tile.dataset.planId;
                selectedPlanTile = tile;
                showPerksView('details', selectedPlanId, '[data-perks-view-heading]');
            });
        });
        perksModal.querySelectorAll('[data-card-plan-back]').forEach((button) => {
            button.addEventListener('click', () => {
                showPerksView('list');
                selectedPlanTile?.focus();
            });
        });
        perksModal.querySelectorAll('[data-card-plan-acquire]').forEach((button) => {
            button.addEventListener('click', () => {
                showPerksView('summary', selectedPlanId, '[data-perks-view-heading]');
            });
        });
        perksModal.querySelectorAll('[data-card-plan-summary-back]').forEach((button) => {
            button.addEventListener('click', () => {
                showPerksView('details', selectedPlanId, '[data-card-plan-acquire]');
            });
        });
        perksModal.addEventListener('click', (event) => {
            if (event.target === perksModal) closePerksModal();
        });
        perksModal.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                closePerksModal();
                return;
            }
            if (event.key !== 'Tab') return;

            const focusable = perksFocusableElements();
            if (!focusable.length) {
                event.preventDefault();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            const activeIndex = focusable.indexOf(document.activeElement);
            if (activeIndex === -1) {
                const position = event.shiftKey
                    ? Node.DOCUMENT_POSITION_PRECEDING
                    : Node.DOCUMENT_POSITION_FOLLOWING;
                const candidates = event.shiftKey ? [...focusable].reverse() : focusable;
                const nextFocusable = candidates.find((element) => document.activeElement.compareDocumentPosition(element) & position);
                event.preventDefault();
                (nextFocusable ?? (event.shiftKey ? last : first)).focus();
                return;
            }
            if (event.shiftKey && (activeIndex === 0 || !perksModal.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (activeIndex === focusable.length - 1 || !perksModal.contains(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        });
    }

    const openButton = document.querySelector('[data-membership-open]');
    const modal = document.getElementById('membershipJoinModal');
    const form = document.querySelector('[data-membership-form]');
    const closeButtons = modal?.querySelectorAll('[data-membership-close]') ?? [];
    const submitButton = form?.querySelector('[data-membership-submit]');
    const fields = {
        skill_level: {
            control: document.getElementById('membershipSkillLevel'),
            error: document.getElementById('membershipSkillLevelError'),
        },
        playing_days: {
            control: modal?.querySelector('[data-error-control="playing_days"]'),
            error: document.getElementById('membershipPlayingDaysError'),
        },
        name: {
            control: document.getElementById('membershipContactName'),
            error: document.getElementById('membershipNameError'),
        },
        phone_number: {
            control: document.getElementById('membershipContactPhone'),
            error: document.getElementById('membershipPhoneError'),
        },
        email: {
            control: document.getElementById('membershipContactEmail'),
            error: document.getElementById('membershipEmailError'),
        },
    };

    if (!openButton || !modal || !form || !submitButton) return;

    let returnFocus = null;
    let previousOverflow = '';

    function clearErrors() {
        Object.values(fields).forEach(({ control, error }) => {
            control?.setAttribute('aria-invalid', 'false');
            if (error) {
                error.textContent = '';
                error.hidden = true;
            }
        });
    }

    function showErrors(errors) {
        let firstInvalidControl = null;
        let hasUnknownError = false;

        Object.entries(errors).forEach(([name, messages]) => {
            const fieldName = name.startsWith('playing_days.') ? 'playing_days' : name;
            const field = fields[fieldName];
            if (!field) {
                hasUnknownError = true;
                return;
            }

            const message = Array.isArray(messages) ? messages[0] : messages;
            field.control?.setAttribute('aria-invalid', 'true');
            if (field.error && typeof message === 'string') {
                field.error.textContent = message;
                field.error.hidden = false;
            }
            firstInvalidControl ??= fieldName === 'playing_days'
                ? modal.querySelector('input[name="playing_days[]"]')
                : field.control;
        });

        if (hasUnknownError) {
            showToast('Some information could not be validated. Please review the form.', 'error');
        }
        firstInvalidControl?.focus();
    }

    function focusableElements() {
        return Array.from(modal.querySelectorAll(
            'button:not([disabled]), input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter((element) => !element.hidden && element.getClientRects().length > 0);
    }

    function openModal() {
        if (!modal.hidden) return;
        clearErrors();
        returnFocus = openButton;
        previousOverflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        modal.querySelector('[data-membership-close]')?.focus();
    }

    function closeModal() {
        if (modal.hidden) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = previousOverflow;
        returnFocus?.focus();
    }

    openButton.addEventListener('click', openModal);
    closeButtons.forEach((button) => button.addEventListener('click', closeModal));
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeModal();
    });
    modal.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            closeModal();
            return;
        }
        if (event.key !== 'Tab') return;

        const focusable = focusableElements();
        if (!focusable.length) {
            event.preventDefault();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && (document.activeElement === first || !modal.contains(document.activeElement))) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && (document.activeElement === last || !modal.contains(document.activeElement))) {
            event.preventDefault();
            first.focus();
        }
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        clearErrors();

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!csrfToken) {
            showToast('Your session token is missing. Refresh the page and try again.', 'error');
            return;
        }

        const payload = {
            skill_level: form.elements.skill_level.value,
            playing_days: Array.from(form.querySelectorAll('input[name="playing_days[]"]:checked'))
                .map((input) => Number(input.value)),
            name: form.elements.name.value,
            phone_number: form.elements.phone_number.value,
            email: form.elements.email.value,
        };

        submitButton.disabled = true;
        form.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
                body: JSON.stringify(payload),
            });

            let result;
            try {
                result = await response.json();
            } catch (error) {
                if (!response.ok) {
                    showToast('We could not submit your membership. Refresh the page and try again.', 'error');
                    return;
                }
                throw new Error('The server returned an unreadable response.');
            }

            if (response.status === 422) {
                showErrors(result.errors ?? {});
                return;
            }

            if (!response.ok) {
                showToast(
                    typeof result.message === 'string'
                        ? result.message
                        : 'We could not submit your membership. Try again.',
                    'error'
                );
                return;
            }

            window.location.reload();
        } catch (error) {
            console.error('Membership registration request failed.', error);
            showToast('We could not submit your membership. Check your connection and try again.', 'error');
        } finally {
            submitButton.disabled = false;
            form.removeAttribute('aria-busy');
        }
    });
});
