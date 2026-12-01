document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('membershipModal');
    const summaryModal = document.getElementById('membershipSummaryModal');
    const openButton = document.getElementById('openMembershipModal');
    const closeButton = document.getElementById('membershipModalClose');
    const cancelButton = document.getElementById('cancelMembershipModal');
    const summaryCloseButton = document.getElementById('membershipSummaryClose');
    const backButton = document.getElementById('backToMembershipForm');
    const previewButton = document.getElementById('previewMembershipButton');
    const confirmButton = document.getElementById('confirmMembershipButton');
    const form = document.getElementById('membershipForm');
    const planType = document.getElementById('membershipType');
    const titleInput = document.getElementById('membershipTitle');
    const descriptionInput = document.getElementById('membershipDescription');
    const priceInput = document.getElementById('membershipPrice');
    const discountType = document.getElementById('membershipDiscountType');
    const discountValue = document.getElementById('membershipDiscountValue');
    const discountSuffix = document.getElementById('membershipDiscountSuffix');
    const playersField = document.getElementById('membershipPlayersField');
    const playersInput = document.getElementById('membershipPlayers');
    const expiryInput = document.getElementById('membershipExpiry');
    const expiryHint = document.getElementById('membershipExpiryHint');
    const statusInput = document.getElementById('membershipStatus');
    const editingPlanIdInput = document.getElementById('membershipEditingPlanId');
    const methodOverrideInput = document.getElementById('membershipMethodOverride');
    const modalTitle = document.getElementById('membershipModalTitle');
    const confirmButtonLabel = document.getElementById('confirmMembershipButton');
    const flash = document.getElementById('flash-data');
    const toastContainer = document.getElementById('toastContainer');
    const qrImage = document.getElementById('membershipSummaryQr');

    if (!modal || !summaryModal || !openButton || !form || !previewButton || !confirmButton) return;

    const errorMessages = new Map(
        Array.from(form.querySelectorAll('[data-membership-error]'))
            .map((element) => [element.dataset.membershipError, element])
    );
    const inputs = new Map(
        Array.from(form.elements)
            .filter((element) => element.name)
            .map((element) => [element.name, element])
    );
    let activeModal = null;
    let returnFocus = openButton;
    let previousBodyOverflow = '';
    let allowStoreSubmit = false;
    let originalPlan = null;
    let originalPlanHasMembers = form.dataset.initialHasMembers === 'true';

    function showToast(message, type = 'success') {
        if (!toastContainer || !message) return;
        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        const text = document.createElement('span');
        text.className = 'toast-message';
        text.textContent = message;
        toast.appendChild(text);
        toastContainer.appendChild(toast);
        window.setTimeout(() => toast.remove(), 4000);
    }

    function configureDiscountValue() {
        if (!discountType || !discountValue || !discountSuffix) return;
        const percentage = discountType.value === 'percentage';
        discountValue.min = percentage ? '1' : '0.01';
        discountValue.max = percentage ? '100' : '99999999.99';
        discountValue.step = percentage ? '1' : '0.01';
        discountSuffix.textContent = percentage ? '%' : 'PHP';
    }

    function localDateString(date) {
        const year = date.getFullYear();
        const month = String(date.getMonth() + 1).padStart(2, '0');
        const day = String(date.getDate()).padStart(2, '0');
        return `${year}-${month}-${day}`;
    }

    function configurePlanFields() {
        const isCard = planType.value === 'card';
        const isCoupon = planType.value === 'coupon';
        playersField.hidden = !isCard;
        playersInput.disabled = !isCard;
        playersInput.required = isCard;
        expiryInput.required = isCoupon;
        expiryHint.textContent = isCoupon
            ? 'Coupons require a future expiry date.'
            : 'Cards may have no expiry.';

        const tomorrow = new Date();
        tomorrow.setDate(tomorrow.getDate() + 1);
        const defaultMinimum = localDateString(tomorrow);
        const originalExpiry = originalPlan?.expiryDate || '';
        expiryInput.min = originalExpiry && originalExpiry < defaultMinimum
            ? originalExpiry
            : defaultMinimum;
    }

    function setModalVisible(target, visible) {
        target.hidden = !visible;
        target.setAttribute('aria-hidden', visible ? 'false' : 'true');
        target.classList.toggle('open', visible);
    }

    function focusableElements(target) {
        return Array.from(target.querySelectorAll(
            'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
        )).filter((element) => element.getClientRects().length > 0);
    }

    function openFormModal(restoreErrors = false, focusTarget = null) {
        if (!activeModal) {
            previousBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }

        activeModal = modal;
        setModalVisible(summaryModal, false);
        setModalVisible(modal, true);

        const firstInvalid = restoreErrors ? modal.querySelector('[aria-invalid="true"]') : null;
        const target = focusTarget || firstInvalid || document.getElementById('membershipTitle');
        target?.focus();
    }

    function openSummaryModal() {
        activeModal = summaryModal;
        setModalVisible(modal, false);
        setModalVisible(summaryModal, true);
        summaryCloseButton?.focus();
    }

    function returnToForm() {
        activeModal = modal;
        setModalVisible(summaryModal, false);
        setModalVisible(modal, true);
        previewButton.focus();
    }

    function closeFormModal() {
        if (activeModal !== modal) return;
        setModalVisible(modal, false);
        activeModal = null;
        document.body.style.overflow = previousBodyOverflow;
        if (returnFocus instanceof HTMLElement && returnFocus.isConnected) returnFocus.focus();
    }

    function clearFieldError(name) {
        const message = errorMessages.get(name);
        const input = inputs.get(name);
        if (message) message.textContent = '';
        if (input) input.setAttribute('aria-invalid', 'false');
    }

    function clearFormErrors() {
        for (const name of errorMessages.keys()) clearFieldError(name);
    }

    function setFormMode(plan = null) {
        originalPlan = plan;
        originalPlanHasMembers = Boolean(plan?.hasMembers);
        editingPlanIdInput.value = plan ? String(plan.id) : '';
        methodOverrideInput.disabled = !plan;
        form.action = plan ? plan.updateUrl : form.dataset.storeUrl;
        modalTitle.textContent = plan ? 'Edit membership plan' : 'Add membership';
        confirmButtonLabel.textContent = plan ? 'Confirm changes' : 'Confirm and save';
    }

    function openCreateForm() {
        form.reset();
        clearFormErrors();
        planType.value = '';
        titleInput.value = '';
        descriptionInput.value = '';
        priceInput.value = '';
        discountType.value = 'percentage';
        discountValue.value = '';
        playersInput.value = '';
        expiryInput.value = '';
        statusInput.value = 'active';
        setFormMode();
        configureDiscountValue();
        configurePlanFields();
        returnFocus = openButton;
        openFormModal(false, planType);
    }

    function openEditForm(button) {
        const plan = {
            id: button.dataset.planId,
            type: button.dataset.type || '',
            title: button.dataset.title || '',
            description: button.dataset.description || '',
            price: button.dataset.price || '',
            discountType: button.dataset.discountType || 'percentage',
            discountValue: button.dataset.discountValue || '',
            players: button.dataset.players || '',
            expiryDate: button.dataset.expiryDate || '',
            status: button.dataset.status || 'active',
            hasMembers: button.dataset.hasMembers === 'true',
            updateUrl: button.dataset.updateUrl,
        };

        clearFormErrors();
        planType.value = plan.type;
        titleInput.value = plan.title;
        descriptionInput.value = plan.description;
        priceInput.value = plan.price;
        discountType.value = plan.discountType;
        discountValue.value = plan.discountValue;
        playersInput.value = plan.players;
        expiryInput.value = plan.expiryDate;
        statusInput.value = plan.status;
        setFormMode(plan);
        configureDiscountValue();
        configurePlanFields();
        returnFocus = button;
        openFormModal(false, planType);
    }

    function initialPlanFromForm() {
        if (!form.dataset.initialEditingPlanId) return null;
        return {
            id: form.dataset.initialEditingPlanId,
            type: form.dataset.initialType || '',
            price: form.dataset.initialPrice || '',
            discountType: form.dataset.initialDiscountType || '',
            discountValue: form.dataset.initialDiscountValue || '',
            expiryDate: form.dataset.initialExpiryDate || '',
            hasMembers: form.dataset.initialHasMembers === 'true',
            updateUrl: form.action,
        };
    }

    function sensitivePlanFieldsChanged() {
        if (!originalPlan) return false;
        return planType.value !== originalPlan.type
            || Number(priceInput.value) !== Number(originalPlan.price)
            || discountType.value !== originalPlan.discountType
            || Number(discountValue.value) !== Number(originalPlan.discountValue);
    }

    function displayErrors(errors = {}) {
        let firstInvalid = null;
        let unmappedMessage = '';

        for (const [field, messages] of Object.entries(errors)) {
            const message = Array.isArray(messages) ? messages[0] : messages;
            const fieldMessage = errorMessages.get(field);
            const input = inputs.get(field);

            if (!fieldMessage || typeof message !== 'string') {
                unmappedMessage = typeof message === 'string' ? message : unmappedMessage;
                continue;
            }

            fieldMessage.textContent = message;
            if (input) {
                input.setAttribute('aria-invalid', 'true');
                if (!firstInvalid) firstInvalid = input;
            }
        }

        if (unmappedMessage) showToast(unmappedMessage, 'error');
        return firstInvalid;
    }

    function formatCurrency(value) {
        return new Intl.NumberFormat('en-PH', {
            style: 'currency',
            currency: 'PHP',
        }).format(Number(value));
    }

    function formatDate(value) {
        if (!value) return 'No expiry';
        const [year, month, day] = value.split('-').map(Number);
        return new Intl.DateTimeFormat('en-PH', {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
        }).format(new Date(year, month - 1, day));
    }

    function svgDataUri(svg) {
        const bytes = new TextEncoder().encode(svg);
        let binary = '';
        bytes.forEach((byte) => {
            binary += String.fromCharCode(byte);
        });
        return `data:image/svg+xml;base64,${window.btoa(binary)}`;
    }

    function renderSummary(data) {
        const membership = data.membership;
        document.getElementById('membershipSummaryType').textContent = membership.type === 'coupon' ? 'Coupon' : 'Card';
        document.getElementById('membershipSummaryName').textContent = membership.title;
        document.getElementById('membershipSummaryDescription').textContent = membership.description || 'No description';
        document.getElementById('membershipSummaryPrice').textContent = formatCurrency(membership.price);
        document.getElementById('membershipSummaryDiscount').textContent = membership.discount_type === 'percentage'
            ? `${Number(membership.discount_value).toLocaleString('en-PH')}% off`
            : `${formatCurrency(membership.discount_value)} off`;
        document.getElementById('membershipSummaryPlayers').textContent = membership.type === 'card'
            ? String(membership.players)
            : 'Not applicable';
        document.getElementById('membershipSummaryExpiry').textContent = formatDate(membership.expiry_date);
        document.getElementById('membershipSummaryStatus').textContent = membership.status === 'inactive' ? 'Inactive' : 'Active';
        document.getElementById('membershipSummaryCreated').textContent = membership.created_at;
        qrImage.src = svgDataUri(data.qr_svg);
        qrImage.hidden = false;
        openSummaryModal();
    }

    async function requestSummary() {
        for (const name of errorMessages.keys()) clearFieldError(name);
        previewButton.disabled = true;
        previewButton.setAttribute('aria-busy', 'true');

        try {
            const summaryFormData = new FormData(form);
            summaryFormData.delete('_method');
            const response = await fetch(form.dataset.summaryUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: summaryFormData,
                credentials: 'same-origin',
            });
            const data = await response.json();

            if (response.status === 422) {
                displayErrors(data.errors);
                const firstInvalid = modal.querySelector('[aria-invalid="true"]');
                firstInvalid?.focus();
                return;
            }

            if (!response.ok) {
                showToast(data.message || 'Unable to prepare the membership summary. Please try again.', 'error');
                return;
            }

            if (!data.membership || typeof data.qr_svg !== 'string') {
                showToast('The membership summary could not be prepared. Please try again.', 'error');
                return;
            }

            renderSummary(data);
        } catch {
            showToast('Unable to prepare the membership summary. Check your connection and try again.', 'error');
        } finally {
            previewButton.disabled = false;
            previewButton.removeAttribute('aria-busy');
        }
    }

    openButton.addEventListener('click', openCreateForm);
    document.querySelectorAll('.membership-edit-button').forEach((button) => {
        button.addEventListener('click', () => openEditForm(button));
    });
    document.querySelectorAll('.membership-deactivate-form').forEach((deactivateForm) => {
        deactivateForm.addEventListener('submit', (event) => {
            const planName = deactivateForm.dataset.planName || 'this plan';
            if (!window.confirm(`Deactivate "${planName}"? Existing member records will be kept.`)) {
                event.preventDefault();
            }
        });
    });
    closeButton?.addEventListener('click', closeFormModal);
    cancelButton?.addEventListener('click', closeFormModal);
    summaryCloseButton?.addEventListener('click', returnToForm);
    backButton?.addEventListener('click', returnToForm);
    previewButton.addEventListener('click', requestSummary);
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeFormModal();
    });
    summaryModal.addEventListener('click', (event) => {
        if (event.target === summaryModal) returnToForm();
    });

    document.addEventListener('keydown', (event) => {
        if (!activeModal) return;

        if (event.key === 'Escape') {
            event.preventDefault();
            if (activeModal === summaryModal) returnToForm();
            else closeFormModal();
            return;
        }

        if (event.key !== 'Tab') return;
        const focusable = focusableElements(activeModal);
        if (!focusable.length) {
            event.preventDefault();
            activeModal.focus();
            return;
        }

        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        const activeIndex = focusable.indexOf(document.activeElement);
        if (activeIndex === -1) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    });

    form.addEventListener('input', (event) => {
        const target = event.target;
        if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement || target instanceof HTMLSelectElement) {
            clearFieldError(target.name);
        }
    });
    planType?.addEventListener('change', () => {
        if (planType.value === 'card' && originalPlan?.type !== 'card') {
            playersInput.value = '';
        }
        configurePlanFields();
    });
    discountType?.addEventListener('change', configureDiscountValue);
    configureDiscountValue();
    originalPlan = initialPlanFromForm();
    configurePlanFields();

    form.addEventListener('submit', (event) => {
        if (!allowStoreSubmit) {
            event.preventDefault();
            return;
        }
        allowStoreSubmit = false;
        if (originalPlanHasMembers && sensitivePlanFieldsChanged()
            && !window.confirm('This plan has members. Changing its type, price, or discount may affect them. Continue?')) {
            event.preventDefault();
            return;
        }
        confirmButton.disabled = true;
        confirmButton.setAttribute('aria-busy', 'true');
    });

    confirmButton.addEventListener('click', () => {
        allowStoreSubmit = true;
        form.requestSubmit();
        if (allowStoreSubmit) {
            allowStoreSubmit = false;
            const invalidFields = Array.from(form.elements)
                .filter((element) => element.willValidate && !element.validity.valid);
            const errors = Object.fromEntries(invalidFields.map((element) => [
                element.name,
                [element.validationMessage],
            ]));
            const firstInvalid = displayErrors(errors);
            returnToForm();
            firstInvalid?.focus();
        }
    });

    if (modal.classList.contains('open')) {
        returnFocus = Array.from(document.querySelectorAll('.membership-edit-button'))
            .find((button) => button.dataset.planId === editingPlanIdInput.value) || openButton;
        openFormModal(true);
    }

    showToast(flash?.dataset.success || '');
});
