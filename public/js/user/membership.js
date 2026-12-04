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

    const activeDiscountsButton = document.querySelector('[data-active-discounts-open]');
    const activeDiscountsModal = document.getElementById('activeDiscountsModal');
    if (activeDiscountsButton && activeDiscountsModal) {
        const activeViews = activeDiscountsModal.querySelectorAll('[data-active-cards-view]');
        const activeError = activeDiscountsModal.querySelector('[data-active-discounts-error]');
        let activeCardId = null;
        let activeReturnFocus = null;
        let activePreviousOverflow = '';
        let activeModalBusy = false;
        let activeControlsBeforeBusy = [];
        const neglectModal = document.getElementById('membershipNeglectModal');
        const neglectTitle = document.getElementById('membershipNeglectTitle');
        const neglectError = document.getElementById('membershipNeglectError');
        const neglectCancel = neglectModal?.querySelector('[data-neglect-cancel]');
        const neglectConfirm = neglectModal?.querySelector('[data-neglect-confirm]');
        let neglectReturnFocus = null;
        let neglectPreviousOverflow = '';
        let neglectBusy = false;

        function openNeglectModal(button) {
            if (!neglectModal || !neglectTitle || !neglectConfirm || !neglectError) return;

            neglectReturnFocus = button;
            neglectPreviousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            activeDiscountsModal.setAttribute('aria-hidden', 'true');
            neglectModal.hidden = false;
            neglectModal.setAttribute('aria-hidden', 'false');
            neglectModal.setAttribute('aria-busy', 'false');
            neglectTitle.textContent = `Remove ${button.dataset.cardName} permanently?`;
            neglectConfirm.dataset.neglectUrl = button.dataset.neglectUrl;
            neglectConfirm.disabled = false;
            if (neglectCancel) neglectCancel.disabled = false;
            neglectError.hidden = true;
            neglectError.textContent = '';
            neglectCancel?.focus();
        }

        function closeNeglectModal() {
            if (!neglectModal || neglectModal.hidden || neglectBusy) return;

            neglectModal.hidden = true;
            neglectModal.setAttribute('aria-hidden', 'true');
            activeDiscountsModal.setAttribute('aria-hidden', 'false');
            document.body.style.overflow = neglectPreviousOverflow;
            neglectReturnFocus?.focus();
        }

        function activeView(name, membershipId = null) {
            return Array.from(activeViews).find((view) => (
                view.dataset.activeCardsView === name
                && (name === 'list' || view.dataset.membershipId === membershipId)
            )) ?? null;
        }

        function showActiveView(name, membershipId = null, focusHeading = false) {
            const selectedView = activeView(name, membershipId);
            activeViews.forEach((view) => {
                view.hidden = view !== selectedView;
            });
            activeDiscountsModal.scrollTop = 0;
            if (focusHeading) selectedView?.querySelector('[data-active-card-heading]')?.focus();
        }

        function setActiveModalBusy(isBusy) {
            if (isBusy === activeModalBusy) return;
            activeModalBusy = isBusy;
            activeDiscountsModal.setAttribute('aria-busy', String(isBusy));

            if (isBusy) {
                activeControlsBeforeBusy = Array.from(activeDiscountsModal.querySelectorAll('button'))
                    .map((button) => [button, button.disabled]);
                activeControlsBeforeBusy.forEach(([button]) => {
                    button.disabled = true;
                });
                return;
            }

            activeControlsBeforeBusy.forEach(([button, wasDisabled]) => {
                button.disabled = wasDisabled;
            });
            activeControlsBeforeBusy = [];
        }

        function showActiveError(message) {
            if (!activeError) return;
            activeError.textContent = message;
            activeError.hidden = !message;
        }

        function activeFocusableElements() {
            return Array.from(activeDiscountsModal.querySelectorAll(
                'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), [tabindex]:not([tabindex="-1"])'
            )).filter((element) => !element.hidden && element.getClientRects().length > 0);
        }

        function openActiveDiscounts() {
            if (!activeDiscountsModal.hidden) return;
            activeReturnFocus = activeDiscountsButton;
            activePreviousOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            activeDiscountsModal.hidden = false;
            activeDiscountsModal.setAttribute('aria-hidden', 'false');
            showActiveError('');
            showActiveView('list');
            activeDiscountsModal.querySelector('[data-active-discounts-close]')?.focus();
        }

        function closeActiveDiscounts() {
            if (activeDiscountsModal.hidden || activeModalBusy) return;
            activeDiscountsModal.hidden = true;
            activeDiscountsModal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = activePreviousOverflow;
            showActiveError('');
            showActiveView('list');
            activeReturnFocus?.focus();
        }

        activeDiscountsButton.addEventListener('click', openActiveDiscounts);
        activeDiscountsModal.querySelectorAll('[data-active-discounts-close]').forEach((button) => {
            button.addEventListener('click', closeActiveDiscounts);
        });
        activeDiscountsModal.querySelectorAll('[data-active-card-open]').forEach((tile) => {
            tile.addEventListener('click', () => {
                activeCardId = tile.dataset.membershipId;
                showActiveView('details', activeCardId, true);
            });
        });
        activeDiscountsModal.querySelectorAll('[data-active-card-back]').forEach((button) => {
            button.addEventListener('click', () => {
                showActiveView('list');
                activeDiscountsModal.querySelector(`[data-active-card-open][data-membership-id="${activeCardId}"]`)?.focus();
            });
        });
        activeDiscountsModal.querySelectorAll('[data-active-card-deactivate]').forEach((button) => {
            button.addEventListener('click', () => showActiveView('confirm', activeCardId, true));
        });
        activeDiscountsModal.querySelectorAll('[data-active-card-confirm-back]').forEach((button) => {
            button.addEventListener('click', () => showActiveView('details', activeCardId, true));
        });
        activeDiscountsModal.querySelectorAll('[data-card-deactivate]').forEach((button) => {
            button.addEventListener('click', async () => {
                if (activeModalBusy) return;

                setActiveModalBusy(true);
                showActiveError('');

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                    const response = await fetch(button.dataset.deactivateUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                    });
                    const result = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        throw new Error(typeof result.message === 'string'
                            ? result.message
                            : 'We could not deactivate this Card. Please try again.');
                    }

                    window.location.reload();
                } catch (error) {
                    showActiveError(error instanceof Error
                        ? error.message
                        : 'We could not deactivate this Card. Check your connection and try again.');
                    setActiveModalBusy(false);
                }
            });
        });
        activeDiscountsModal.querySelectorAll('[data-card-activate]').forEach((button) => {
            button.addEventListener('click', async () => {
                if (activeModalBusy) return;

                setActiveModalBusy(true);
                showActiveError('');

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                    const response = await fetch(button.dataset.activateUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                    });
                    const result = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        throw new Error(typeof result.message === 'string'
                            ? result.message
                            : 'We could not activate this Card. Please try again.');
                    }

                    window.location.reload();
                } catch (error) {
                    showActiveError(error instanceof Error
                        ? error.message
                        : 'We could not activate this Card. Check your connection and try again.');
                    setActiveModalBusy(false);
                }
            });
        });
        activeDiscountsModal.querySelectorAll('[data-active-card-neglect]').forEach((button) => {
            button.addEventListener('click', () => openNeglectModal(button));
        });
        neglectCancel?.addEventListener('click', closeNeglectModal);
        neglectConfirm?.addEventListener('click', async () => {
            if (neglectBusy || !neglectConfirm.dataset.neglectUrl) return;

            neglectBusy = true;
            neglectConfirm.disabled = true;
            if (neglectCancel) neglectCancel.disabled = true;
            neglectModal?.setAttribute('aria-busy', 'true');
            if (neglectError) {
                neglectError.hidden = true;
                neglectError.textContent = '';
            }

            try {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                const response = await fetch(neglectConfirm.dataset.neglectUrl, {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                });
                const result = await response.json().catch(() => ({}));

                if (!response.ok) {
                    throw new Error(typeof result.message === 'string'
                        ? result.message
                        : 'We could not remove this Card. Please try again.');
                }

                window.location.reload();
            } catch (error) {
                if (neglectError) {
                    neglectError.textContent = error instanceof Error
                        ? error.message
                        : 'We could not remove this Card. Check your connection and try again.';
                    neglectError.hidden = false;
                }
                neglectBusy = false;
                neglectConfirm.disabled = false;
                if (neglectCancel) neglectCancel.disabled = false;
                neglectModal?.setAttribute('aria-busy', 'false');
            }
        });
        neglectModal?.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                closeNeglectModal();
                return;
            }
            if (event.key !== 'Tab') return;

            const focusable = Array.from(neglectModal.querySelectorAll('button:not([disabled])'));
            if (!focusable.length) {
                event.preventDefault();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && (document.activeElement === first || !neglectModal.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !neglectModal.contains(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        });
        activeDiscountsModal.addEventListener('click', (event) => {
            if (event.target === activeDiscountsModal && !activeModalBusy) closeActiveDiscounts();
        });
        activeDiscountsModal.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                if (!activeModalBusy) closeActiveDiscounts();
                return;
            }
            if (event.key !== 'Tab') return;

            const focusable = activeFocusableElements();
            if (!focusable.length) {
                event.preventDefault();
                return;
            }

            const first = focusable[0];
            const last = focusable[focusable.length - 1];
            if (event.shiftKey && (document.activeElement === first || !activeDiscountsModal.contains(document.activeElement))) {
                event.preventDefault();
                last.focus();
            } else if (!event.shiftKey && (document.activeElement === last || !activeDiscountsModal.contains(document.activeElement))) {
                event.preventDefault();
                first.focus();
            }
        });
    }

    const perksOpenButton = document.querySelector('[data-membership-perks-open]');
    const perksModal = document.getElementById('membershipPerksModal');
    if (perksOpenButton && perksModal) {
        const perksCloseButtons = perksModal.querySelectorAll('[data-membership-perks-close]');
        const perksViews = perksModal.querySelectorAll('[data-perks-view]');
        const perksError = document.getElementById('membershipPerksError');
        let perksReturnFocus = null;
        let perksPreviousOverflow = '';
        let selectedPlanId = null;
        let selectedPlanTile = null;
        let selectedPreviewUrl = null;
        let modalBusy = false;
        let controlsBeforeBusy = [];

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
            selectedPreviewUrl = null;
            showPerksView('list');
        }

        function setModalBusy(isBusy) {
            if (isBusy === modalBusy) return;
            modalBusy = isBusy;
            perksModal.setAttribute('aria-busy', String(isBusy));

            if (isBusy) {
                controlsBeforeBusy = Array.from(perksModal.querySelectorAll('button, input, select, textarea'))
                    .map((control) => [control, control.disabled]);
                controlsBeforeBusy.forEach(([control]) => {
                    control.disabled = true;
                });
                return;
            }

            controlsBeforeBusy.forEach(([control, wasDisabled]) => {
                control.disabled = control.matches('[data-card-plan-confirm]')
                    && control.dataset.paymentAvailable === 'false'
                    ? true
                    : wasDisabled;
            });
            controlsBeforeBusy = [];
        }

        function showPerksError(message) {
            if (!perksError) return;
            perksError.textContent = message;
            perksError.hidden = !message;
        }

        function setPreviewText(view, field, value) {
            view.querySelectorAll(`[data-preview-field="${field}"]`).forEach((element) => {
                element.textContent = value;
            });
        }

        function renderPreview(view, result) {
            setPreviewText(view, 'name', result.card.name);
            setPreviewText(view, 'discount', result.card.discount_label);
            setPreviewText(view, 'validity', result.card.validity_label);
            setPreviewText(view, 'plan-price', result.card.plan_price_label);
            setPreviewText(view, 'balance', result.credits.available_balance_label);
            setPreviewText(view, 'given-balance', result.credits.given_balance_label);
            setPreviewText(view, 'reserved-balance', result.credits.reserved_balance_label);
            setPreviewText(view, 'credits-applied', result.credits.applied_label);
            setPreviewText(view, 'checkout-price', result.card.checkout_price_label);
            setPreviewText(view, 'summary-credits', `−${result.credits.applied_label}`);
            setPreviewText(view, 'amount-due', result.amount_due_label);
            setPreviewText(view, 'buyer', result.buyer_name);

            const qr = view.querySelector('[data-preview-field="qr"]');
            if (qr) {
                qr.src = `data:image/svg+xml;base64,${result.card.qr_svg_base64}`;
                qr.hidden = false;
            }

            const useCredits = view.querySelector('[data-preview-field="use-credits"]');
            if (useCredits) useCredits.checked = result.use_credits;

            const confirmButton = view.querySelector('[data-card-plan-confirm]');
            if (confirmButton) {
                confirmButton.textContent = result.amount_due <= 0 ? 'Acquire with credits' : 'Continue to payment';
                confirmButton.setAttribute('aria-label', `${confirmButton.textContent} for ${result.card.name}`);
                confirmButton.dataset.paymentAvailable = String(result.payment_available);
                confirmButton.disabled = !result.payment_available;
            }

            const roundingNote = view.querySelector('[data-preview-field="rounding-note"]');
            if (roundingNote) {
                roundingNote.textContent = result.card.price_rounding_note;
                roundingNote.hidden = !result.card.price_rounding_note;
            }

            const minimumWarning = view.querySelector('[data-preview-field="minimum-warning"]');
            if (minimumWarning) {
                minimumWarning.textContent = result.payment_warning;
                minimumWarning.hidden = result.payment_available;
            }
        }

        async function loadPreview(url, useCredits, openPreview) {
            if (modalBusy || !url || !selectedPlanId) return;

            setModalBusy(true);
            showPerksError('');
            try {
                const requestUrl = new URL(url, window.location.origin);
                requestUrl.searchParams.set('use_credits', useCredits ? '1' : '0');
                const response = await fetch(requestUrl.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                });

                let result;
                try {
                    result = await response.json();
                } catch (error) {
                    throw new Error('The server returned an unreadable response.');
                }

                if (!response.ok) {
                    throw new Error(
                        typeof result.message === 'string'
                            ? result.message
                            : 'We could not load this card preview. Please try again.'
                    );
                }

                const view = perksView('preview', selectedPlanId);
                if (!view) throw new Error('This card preview is unavailable. Please refresh the page.');
                renderPreview(view, result);
                if (openPreview) showPerksView('preview', selectedPlanId, '[data-perks-view-heading]');
            } catch (error) {
                showPerksError(error instanceof Error
                    ? error.message
                    : 'We could not load this card preview. Check your connection and try again.');
            } finally {
                setModalBusy(false);
            }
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
            perksModal.setAttribute('aria-busy', 'false');
            showPerksError('');
            resetPerksView();
            perksModal.querySelector('[data-membership-perks-close]')?.focus();
        }

        function closePerksModal() {
            if (perksModal.hidden || modalBusy) return;
            perksModal.hidden = true;
            perksModal.setAttribute('aria-hidden', 'true');
            document.body.style.overflow = perksPreviousOverflow;
            showPerksError('');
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
                selectedPreviewUrl = button.dataset.previewUrl;
                loadPreview(selectedPreviewUrl, true, true);
            });
        });
        perksModal.querySelectorAll('[data-card-plan-preview-back]').forEach((button) => {
            button.addEventListener('click', () => {
                showPerksView('details', selectedPlanId, '[data-card-plan-acquire]');
            });
        });
        perksModal.querySelectorAll('[data-preview-field="use-credits"]').forEach((toggle) => {
            toggle.addEventListener('change', () => {
                loadPreview(selectedPreviewUrl, toggle.checked, false);
            });
        });
        perksModal.querySelectorAll('[data-card-plan-confirm]').forEach((button) => {
            button.addEventListener('click', async () => {
                if (modalBusy || button.disabled) return;

                const view = button.closest('[data-perks-view="preview"]');
                const useCredits = view?.querySelector('[data-preview-field="use-credits"]')?.checked ?? true;
                setModalBusy(true);
                showPerksError('');

                try {
                    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
                    const response = await fetch(button.dataset.purchaseUrl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                        body: JSON.stringify({
                            membership_plan_id: button.dataset.planId,
                            use_credits: useCredits,
                        }),
                    });
                    const result = await response.json().catch(() => ({}));

                    if (!response.ok) {
                        throw new Error(typeof result.message === 'string'
                            ? result.message
                            : 'We could not start this purchase. Please try again.');
                    }

                    const destination = result.status === 'paid' ? result.redirect_url : result.waiting_url;
                    if (typeof destination !== 'string' || !destination) {
                        throw new Error('The server returned an invalid purchase response.');
                    }

                    window.location.assign(destination);
                } catch (error) {
                    showPerksError(error instanceof Error
                        ? error.message
                        : 'We could not start this purchase. Check your connection and try again.');
                    setModalBusy(false);
                }
            });
        });
        perksModal.addEventListener('click', (event) => {
            if (event.target === perksModal && !modalBusy) closePerksModal();
        });
        perksModal.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                event.preventDefault();
                if (modalBusy) return;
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

    const openButton = document.querySelector('[data-membership-open], [data-profile-edit]');
    const form = document.querySelector('[data-membership-form]');
    const modal = form?.closest('.membership-modal-overlay');
    const closeButtons = modal?.querySelectorAll('[data-membership-close]') ?? [];
    const submitButton = form?.querySelector('[data-membership-submit]');
    const fields = {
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
    let formBusy = false;
    let controlsBeforeFormBusy = [];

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
        if (modal.hidden || formBusy) return;
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = previousOverflow;
        returnFocus?.focus();
    }

    openButton.addEventListener('click', openModal);
    closeButtons.forEach((button) => button.addEventListener('click', closeModal));
    modal.addEventListener('click', (event) => {
        if (event.target === modal && !formBusy) closeModal();
    });
    modal.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            if (!formBusy) closeModal();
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
        if (formBusy) return;
        clearErrors();

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
        if (!csrfToken) {
            showToast('Your session token is missing. Refresh the page and try again.', 'error');
            return;
        }

        const payload = {
            playing_days: Array.from(form.querySelectorAll('input[name="playing_days[]"]:checked'))
                .map((input) => Number(input.value)),
            name: form.elements.name.value,
            phone_number: form.elements.phone_number.value,
            email: form.elements.email.value,
        };

        formBusy = true;
        controlsBeforeFormBusy = Array.from(modal.querySelectorAll('button'))
            .map((button) => [button, button.disabled]);
        controlsBeforeFormBusy.forEach(([button]) => {
            button.disabled = true;
        });
        modal.setAttribute('aria-busy', 'true');
        form.setAttribute('aria-busy', 'true');

        let submissionSucceeded = false;
        try {
            const response = await fetch(form.action, {
                method: form.dataset.httpMethod ?? 'POST',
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

            submissionSucceeded = true;
            window.location.reload();
        } catch (error) {
            console.error('Membership registration request failed.', error);
            showToast('We could not submit your membership. Check your connection and try again.', 'error');
        } finally {
            if (!submissionSucceeded) {
                formBusy = false;
                controlsBeforeFormBusy.forEach(([button, wasDisabled]) => {
                    button.disabled = wasDisabled;
                });
                controlsBeforeFormBusy = [];
                modal.setAttribute('aria-busy', 'false');
                form.removeAttribute('aria-busy');
            }
        }
    });
});
