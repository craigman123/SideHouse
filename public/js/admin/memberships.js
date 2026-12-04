document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('membershipModal');
    const summaryModal = document.getElementById('membershipSummaryModal');
    const detailsModal = document.getElementById('membershipDetailsModal');
    const giveawayModal = document.getElementById('membershipGiveawayModal');
    const openButton = document.getElementById('openMembershipModal');
    const closeButton = document.getElementById('membershipModalClose');
    const cancelButton = document.getElementById('cancelMembershipModal');
    const detailsCloseButton = document.getElementById('membershipDetailsClose');
    const detailsEditButton = document.getElementById('membershipDetailsEdit');
    const detailsDeleteButton = document.getElementById('membershipDetailsDelete');
    const detailsReactivateButton = document.getElementById('membershipDetailsReactivate');
    const detailsDeactivateForm = document.getElementById('membershipDetailsDeactivateForm');
    const detailsDeleteForm = document.getElementById('membershipDetailsDeleteForm');
    const deactivateConfirmModal = document.getElementById('membershipDeactivateConfirmModal');
    const deleteConfirmModal = document.getElementById('membershipDeleteConfirmModal');
    const deactivateConfirmCancel = document.getElementById('membershipDeactivateConfirmCancel');
    const deactivateConfirmAction = document.getElementById('membershipDeactivateConfirmAction');
    const deleteConfirmCancel = document.getElementById('membershipDeleteConfirmCancel');
    const deleteConfirmAction = document.getElementById('membershipDeleteConfirmAction');
    const deleteConfirmError = document.getElementById('membershipDeleteConfirmError');
    const summaryCloseButton = document.getElementById('membershipSummaryClose');
    const backButton = document.getElementById('backToMembershipForm');
    const previewButton = document.getElementById('previewMembershipButton');
    const confirmButton = document.getElementById('confirmMembershipButton');
    const form = document.getElementById('membershipForm');
    const planType = document.getElementById('membershipType');
    const titleInput = document.getElementById('membershipTitle');
    const descriptionInput = document.getElementById('membershipDescription');
    const priceInput = document.getElementById('membershipPrice');
    const priceField = document.getElementById('membershipPriceField');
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
    const giveawayForm = document.getElementById('membershipGiveawayForm');
    const giveawayMode = document.getElementById('membershipGiveawayMode');
    const giveawayEmailList = document.getElementById('membershipGiveawayEmailList');
    const giveawayAddEmailButton = document.getElementById('membershipGiveawayAddEmail');
    const giveawayExpiry = document.getElementById('membershipGiveawayExpiry');
    const giveawayEmailField = document.querySelector('[data-giveaway-emails-field]');
    const giveawayListToggle = document.getElementById('membershipGiveawayListToggle');
    const giveawayListPanel = document.getElementById('membershipGiveawayListPanel');
    const giveawayListAsOf = document.getElementById('membershipGiveawayListAsOf');
    const giveawayListStatus = document.getElementById('membershipGiveawayListStatus');
    const giveawayListLimit = document.getElementById('membershipGiveawayListLimit');
    const giveawayListCategories = document.getElementById('membershipGiveawayListCategories');
    const giveawayInputs = document.querySelector('[data-giveaway-inputs]');
    const giveawayError = document.getElementById('membershipGiveawayError');
    const giveawayConfirmation = document.getElementById('membershipGiveawayConfirmation');
    const giveawaySummary = document.getElementById('membershipGiveawaySummary');
    const giveawayPreflight = document.getElementById('membershipGiveawayPreflight');
    const giveawayResult = document.getElementById('membershipGiveawayResult');
    const giveawaySelectedPlanList = document.getElementById('membershipGiveawaySelectedPlanList');
    const giveawaySelectedPlans = document.getElementById('membershipGiveawaySelectedPlans');
    const giveawayReviewPairs = document.getElementById('membershipGiveawayReviewPairs');
    const giveawayReviewButton = document.getElementById('membershipGiveawayReview');
    const giveawayConfirmButton = document.getElementById('membershipGiveawayConfirm');
    const giveawayEditButton = document.getElementById('membershipGiveawayEdit');
    const giveawayCancelButton = document.getElementById('membershipGiveawayCancel');
    const giveawayCloseButton = document.getElementById('membershipGiveawayClose');
    const filterToggle = document.getElementById('membershipFiltersToggle');
    const filterPanel = document.getElementById('membershipFiltersPanel');
    const filterType = document.getElementById('membershipFilterType');
    const filterStatus = document.getElementById('membershipFilterStatus');
    const filterTitle = document.getElementById('membershipFilterTitle');
    const filterCount = document.getElementById('membershipFilterCount');
    const sortSelect = document.getElementById('membershipSort');
    const clearFiltersButton = document.getElementById('membershipFiltersClear');
    const noMatchesClearButton = document.getElementById('membershipNoMatchesClear');
    const noMatchesMessage = document.getElementById('membershipNoMatches');
    const giveawayModeToggle = document.getElementById('membershipGiveawayModeToggle');
    const giveawayModePanel = document.getElementById('membershipGiveawayModePanel');
    const giveawayModeBackdrop = document.getElementById('membershipGiveawayModeBackdrop');
    const giveawayModeCount = document.getElementById('membershipGiveawayModeCount');
    const giveawayModeCancel = document.getElementById('membershipGiveawayModeCancel');
    const giveawayModeConfirm = document.getElementById('membershipGiveawayModeConfirm');
    const noGivePlansMessage = document.getElementById('membershipNoGivePlans');
    const noGivePlansCancel = document.getElementById('membershipNoGivePlansCancel');
    const resultsCount = document.getElementById('membershipFilterResultsCount');
    const planGrid = document.querySelector('.memberships-grid');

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
    let activeConfirmationModal = null;
    let confirmationReturnFocus = null;
    let returnFocus = openButton;
    let previousBodyOverflow = '';
    let allowStoreSubmit = false;
    let allowDeactivateSubmit = false;
    let originalPlan = null;
    let originalPlanHasMembers = form.dataset.initialHasMembers === 'true';
    let activePlanTrigger = null;
    let activeGiveawayTrigger = null;
    let activeGiveawayPlanIds = null;
    let multiGiveawayActive = false;
    let giveawayModeActive = false;
    let restoreExpiredFilter = false;
    let planFilterController = null;
    let giveawayToken = null;
    let giveawaySession = 0;
    let giveawayListLoaded = false;
    let giveawayListController = null;
    let nextGiveawayEmailId = 1;
    const giveawayEmailStates = new WeakMap();
    const giveawayListCheckboxEmails = new WeakMap();
    const selectedGiveawayEmails = new Set();
    const selectedGiveawayPlans = new Map();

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

    function initializePlanFilters() {
        if (
            !filterToggle || !filterPanel || !filterType || !filterStatus || !filterTitle
            || !filterCount || !sortSelect || !clearFiltersButton || !planGrid || !noMatchesMessage || !resultsCount
        ) {
            return;
        }

        const cards = Array.from(planGrid.querySelectorAll('.membership-card'));
        const collator = new Intl.Collator(undefined, { sensitivity: 'base', numeric: true });

        function manilaToday() {
            const parts = new Intl.DateTimeFormat('en', {
                timeZone: 'Asia/Manila',
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
            }).formatToParts(new Date());
            const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
            return `${values.year}-${values.month}-${values.day}`;
        }

        function isExpired(card, today) {
            return Boolean(card.dataset.expiryDate && card.dataset.expiryDate < today);
        }

        function newestFirst(left, right) {
            return (right.dataset.created || '').localeCompare(left.dataset.created || '')
                || Number(right.dataset.planId || 0) - Number(left.dataset.planId || 0);
        }

        function compareDiscount(left, right) {
            const unitRank = (card) => card.dataset.discountType === 'percentage' ? 0
                : card.dataset.discountType === 'fixed' ? 1
                    : 2;
            const unitDifference = unitRank(left) - unitRank(right);
            if (unitDifference !== 0) return unitDifference;

            const valueDifference = Number(right.dataset.discountValue || 0)
                - Number(left.dataset.discountValue || 0);
            return valueDifference || newestFirst(left, right);
        }

        function sortCards(cardsToSort) {
            return cardsToSort.sort((left, right) => {
                if (sortSelect.value === 'name') {
                    return collator.compare(left.dataset.name || '', right.dataset.name || '')
                        || newestFirst(left, right);
                }

                if (sortSelect.value === 'discount') {
                    return compareDiscount(left, right);
                }

                if (sortSelect.value === 'expiry') {
                    const leftExpiry = left.dataset.expiryDate || '';
                    const rightExpiry = right.dataset.expiryDate || '';
                    if (!leftExpiry && rightExpiry) return 1;
                    if (leftExpiry && !rightExpiry) return -1;
                    return leftExpiry.localeCompare(rightExpiry) || newestFirst(left, right);
                }

                return newestFirst(left, right);
            });
        }

        function updateActiveFilterCount() {
            const count = Number(filterType.value !== 'all')
                + Number(filterStatus.value !== 'all')
                + Number(Boolean(filterTitle.value.trim()));
            filterCount.textContent = String(count);
            filterCount.hidden = count === 0;
            filterToggle.setAttribute('aria-label', count
                ? `Filter plans, ${count} active filters`
                : 'Filter plans');
        }

        function applyFilters() {
            const today = manilaToday();
            const titleQuery = filterTitle.value.trim().toLocaleLowerCase();
            const statusFilter = giveawayModeActive && filterStatus.value === 'expired'
                ? 'all'
                : filterStatus.value;
            const matchingCards = cards.filter((card) => {
                if (filterType.value !== 'all' && card.dataset.type !== filterType.value) return false;
                if (titleQuery && !(card.dataset.name || '').toLocaleLowerCase().includes(titleQuery)) return false;

                if (giveawayModeActive && isExpired(card, today)) return false;
                if (statusFilter === 'expired') return isExpired(card, today);
                if (statusFilter !== 'all') {
                    return !isExpired(card, today) && card.dataset.status === statusFilter;
                }

                return true;
            });
            const matchingSet = new Set(matchingCards);
            sortCards(matchingCards).forEach((card) => planGrid.appendChild(card));
            cards.forEach((card) => {
                card.hidden = !matchingSet.has(card);
            });

            const hasMatches = matchingCards.length > 0;
            const hasGiveablePlans = cards.some((card) => !isExpired(card, today));
            planGrid.hidden = !hasMatches;
            noMatchesMessage.hidden = hasMatches || (giveawayModeActive && !hasGiveablePlans);
            if (noGivePlansMessage) noGivePlansMessage.hidden = !giveawayModeActive || hasGiveablePlans;
            resultsCount.textContent = `${matchingCards.length} ${matchingCards.length === 1 ? 'plan' : 'plans'}`;
            updateActiveFilterCount();
        }

        function clearFilters() {
            filterType.value = 'all';
            filterStatus.value = 'all';
            filterTitle.value = '';
            sortSelect.value = 'newest';
            if (giveawayModeActive) restoreExpiredFilter = false;
            applyFilters();
        }

        function setFilterPanelOpen(isOpen, restoreFocus = false) {
            filterPanel.hidden = !isOpen;
            filterToggle.setAttribute('aria-expanded', String(isOpen));
            if (isOpen) filterType.focus();
            else if (restoreFocus) filterToggle.focus();
        }

        filterToggle.addEventListener('click', () => {
            setFilterPanelOpen(filterPanel.hidden, filterPanel.hidden);
        });
        filterType.addEventListener('change', applyFilters);
        filterStatus.addEventListener('change', () => {
            if (giveawayModeActive) restoreExpiredFilter = false;
            applyFilters();
        });
        filterTitle.addEventListener('input', applyFilters);
        sortSelect.addEventListener('change', applyFilters);
        clearFiltersButton.addEventListener('click', clearFilters);
        noMatchesClearButton?.addEventListener('click', clearFilters);

        document.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !filterPanel.hidden) {
                event.preventDefault();
                setFilterPanelOpen(false, true);
                event.stopImmediatePropagation();
            }
        });
        document.addEventListener('pointerdown', (event) => {
            if (
                !filterPanel.hidden
                && !filterPanel.contains(event.target)
                && !filterToggle.contains(event.target)
            ) {
                setFilterPanelOpen(false);
            }
        });

        updateActiveFilterCount();
        return {
            cards,
            applyFilters,
            isExpired,
            manilaToday,
        };
    }

    function updateGiveawayModeSelection() {
        if (!giveawayModeCount || !giveawayModeConfirm) return;
        const count = selectedGiveawayPlans.size;
        giveawayModeCount.textContent = `${count} ${count === 1 ? 'plan' : 'plans'} selected`;
        giveawayModeConfirm.disabled = count === 0;
        selectedGiveawayPlans.forEach((card) => {
            card.classList.add('membership-card--giveaway-selected');
            card.setAttribute('aria-pressed', 'true');
        });
    }

    function toggleGiveawayPlan(card) {
        const planId = card.dataset.planId;
        if (!planId) return;

        if (selectedGiveawayPlans.has(planId)) {
            selectedGiveawayPlans.delete(planId);
            card.classList.remove('membership-card--giveaway-selected');
            card.setAttribute('aria-pressed', 'false');
        } else {
            selectedGiveawayPlans.set(planId, card);
            card.classList.add('membership-card--giveaway-selected');
            card.setAttribute('aria-pressed', 'true');
        }

        updateGiveawayModeSelection();
    }

    function enterGiveawayMode() {
        if (!giveawayModeToggle || !giveawayModePanel || !giveawayModeBackdrop || !planFilterController) return;

        giveawayModeActive = true;
        restoreExpiredFilter = filterStatus.value === 'expired';
        if (restoreExpiredFilter) filterStatus.value = 'all';
        const expiredOption = filterStatus.querySelector('option[value="expired"]');
        if (expiredOption) expiredOption.disabled = true;

        document.querySelector('.memberships-page')?.classList.add('memberships-page--giveaway-mode');
        giveawayModeBackdrop.hidden = false;
        giveawayModePanel.hidden = false;
        giveawayModeToggle.setAttribute('aria-pressed', 'true');

        planFilterController.cards.forEach((card) => {
            const detailsTrigger = card.querySelector('.membership-card-details-trigger');
            const giveTrigger = card.querySelector('.membership-card-giveaway-trigger');
            card.setAttribute('role', 'button');
            card.setAttribute('tabindex', '0');
            card.setAttribute('aria-pressed', 'false');
            card.setAttribute('aria-label', `Select plan ${card.dataset.name || ''}`);
            if (detailsTrigger) {
                detailsTrigger.disabled = true;
                detailsTrigger.tabIndex = -1;
                detailsTrigger.setAttribute('aria-hidden', 'true');
            }
            if (giveTrigger) giveTrigger.hidden = true;
        });

        planFilterController.applyFilters();
        updateGiveawayModeSelection();
        giveawayModeCancel?.focus();
    }

    function exitGiveawayMode(restoreFocus = true) {
        if (!giveawayModeActive) return;
        giveawayModeActive = false;
        document.querySelector('.memberships-page')?.classList.remove('memberships-page--giveaway-mode');
        if (giveawayModeBackdrop) giveawayModeBackdrop.hidden = true;
        if (giveawayModePanel) giveawayModePanel.hidden = true;
        giveawayModeToggle?.setAttribute('aria-pressed', 'false');

        const expiredOption = filterStatus?.querySelector('option[value="expired"]');
        if (expiredOption) expiredOption.disabled = false;
        if (restoreExpiredFilter && filterStatus?.value === 'all') filterStatus.value = 'expired';
        restoreExpiredFilter = false;

        planFilterController?.cards.forEach((card) => {
            card.classList.remove('membership-card--giveaway-selected');
            card.removeAttribute('role');
            card.removeAttribute('tabindex');
            card.removeAttribute('aria-pressed');
            card.removeAttribute('aria-label');
            const detailsTrigger = card.querySelector('.membership-card-details-trigger');
            const giveTrigger = card.querySelector('.membership-card-giveaway-trigger');
            if (detailsTrigger) {
                detailsTrigger.disabled = false;
                detailsTrigger.removeAttribute('tabindex');
                detailsTrigger.removeAttribute('aria-hidden');
            }
            if (giveTrigger) giveTrigger.hidden = false;
        });
        selectedGiveawayPlans.clear();
        planFilterController?.applyFilters();
        updateGiveawayModeSelection();
        if (restoreFocus && giveawayModeToggle && !giveawayModeToggle.disabled) giveawayModeToggle.focus();
    }

    function initializeGiveawayMode() {
        if (!giveawayModeToggle || !planGrid || !planFilterController) return;

        planFilterController.cards.forEach((card) => {
            card.addEventListener('click', (event) => {
                if (!giveawayModeActive || event.target.closest('button')) return;
                toggleGiveawayPlan(card);
            });
            card.addEventListener('keydown', (event) => {
                if (!giveawayModeActive || event.target !== card) return;
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    toggleGiveawayPlan(card);
                }
            });
        });

        giveawayModeToggle.addEventListener('click', () => {
            if (giveawayModeActive) exitGiveawayMode();
            else enterGiveawayMode();
        });
        giveawayModeCancel?.addEventListener('click', () => exitGiveawayMode());
        noGivePlansCancel?.addEventListener('click', () => exitGiveawayMode());
        giveawayModeConfirm?.addEventListener('click', () => {
            if (!selectedGiveawayPlans.size) return;
            const selectedCards = Array.from(selectedGiveawayPlans.values());
            giveawayModePanel.hidden = true;
            openGiveawayModal(giveawayModeConfirm, Array.from(selectedGiveawayPlans.keys()), selectedCards);
        });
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
        priceField.hidden = isCoupon;
        priceInput.disabled = isCoupon;
        priceInput.required = isCard;
        playersField.hidden = !isCard;
        playersInput.disabled = !isCard;
        playersInput.required = isCard;
        if (isCoupon) {
            expiryHint.textContent = 'Leave empty for no expiry.';
            expiryInput.min = expiryInput.dataset.minDate || localDateString(new Date());
        } else {
            expiryHint.textContent = 'Cards may have no expiry.';
            const tomorrow = new Date();
            tomorrow.setDate(tomorrow.getDate() + 1);
            const defaultMinimum = localDateString(tomorrow);
            const originalExpiry = originalPlan?.expiryDate || '';
            expiryInput.min = originalExpiry && originalExpiry < defaultMinimum
                ? originalExpiry
                : defaultMinimum;
        }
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
        setModalVisible(detailsModal, false);
        setModalVisible(summaryModal, false);
        setModalVisible(modal, true);

        const firstInvalid = restoreErrors ? modal.querySelector('[aria-invalid="true"]') : null;
        const target = focusTarget || firstInvalid || document.getElementById('membershipTitle');
        target?.focus();
    }

    function openSummaryModal() {
        activeModal = summaryModal;
        setModalVisible(detailsModal, false);
        setModalVisible(modal, false);
        setModalVisible(summaryModal, true);
        summaryCloseButton?.focus();
    }

    function returnToForm() {
        activeModal = modal;
        setModalVisible(detailsModal, false);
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

    function closeDetailsModal() {
        if (activeModal !== detailsModal || activeConfirmationModal) return;
        setModalVisible(detailsModal, false);
        activeModal = null;
        document.body.style.overflow = previousBodyOverflow;
        if (returnFocus instanceof HTMLElement && returnFocus.isConnected) returnFocus.focus();
    }

    function openPlanConfirmation(target, focusTarget) {
        if (!target) return;
        if (activeConfirmationModal) closePlanConfirmation();
        confirmationReturnFocus = focusTarget || document.activeElement;
        activeConfirmationModal = target;
        if (activeModal) activeModal.setAttribute('aria-hidden', 'true');
        setModalVisible(target, true);
        target.querySelector('[data-plan-confirm-cancel]')?.focus();
    }

    function closePlanConfirmation(restoreFocus = true) {
        if (!activeConfirmationModal) return;

        const closedModal = activeConfirmationModal;
        setModalVisible(closedModal, false);
        activeConfirmationModal = null;
        if (activeModal) activeModal.setAttribute('aria-hidden', 'false');

        if (
            restoreFocus
            && confirmationReturnFocus instanceof HTMLElement
            && confirmationReturnFocus.isConnected
        ) {
            confirmationReturnFocus.focus();
        }
        confirmationReturnFocus = null;
    }

    async function deleteMembershipPlan() {
        if (!detailsDeleteForm || !deleteConfirmError || !deleteConfirmAction) return;

        deleteConfirmError.hidden = true;
        deleteConfirmError.textContent = '';
        deleteConfirmAction.disabled = true;

        try {
            const csrfToken = detailsDeleteForm.querySelector('input[name="_token"]')?.value || '';
            const response = await fetch(detailsDeleteForm.action, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                },
            });

            let data;
            try {
                data = await response.json();
            } catch {
                throw new Error('Unable to delete the plan. Refresh the page and try again.');
            }

            if (!response.ok) {
                throw new Error(
                    data && typeof data.message === 'string'
                        ? data.message
                        : 'Unable to delete the plan. Refresh the page and try again.'
                );
            }

            closePlanConfirmation(false);
            setModalVisible(detailsModal, false);
            activeModal = null;
            document.body.style.overflow = previousBodyOverflow;
            window.location.reload();
        } catch (error) {
            deleteConfirmError.textContent = error instanceof Error
                ? error.message
                : 'Unable to delete the plan. Refresh the page and try again.';
            deleteConfirmError.hidden = false;
        } finally {
            deleteConfirmAction.disabled = false;
        }
    }

    function giveawayEmailInputs() {
        return Array.from(giveawayEmailList.querySelectorAll('[data-giveaway-email-input]'));
    }

    function normalizeGiveawayEmail(email) {
        return email.trim().toLowerCase();
    }

    function syncGiveawayListCheckboxes() {
        if (!giveawayListPanel) return;
        giveawayListPanel.querySelectorAll('[data-giveaway-list-checkbox]').forEach((checkbox) => {
            checkbox.checked = selectedGiveawayEmails.has(giveawayListCheckboxEmails.get(checkbox));
        });
    }

    function reconcileSelectedGiveawayEmails() {
        for (const email of selectedGiveawayEmails) {
            const stillPresent = giveawayEmailInputs().some(
                (input) => normalizeGiveawayEmail(input.value) === email
            );
            if (!stillPresent) selectedGiveawayEmails.delete(email);
        }
        syncGiveawayListCheckboxes();
    }

    function closeGiveawayListPanel(restoreFocus = true) {
        if (!giveawayListPanel || !giveawayListToggle) return;
        giveawayListPanel.hidden = true;
        giveawayListToggle.setAttribute('aria-expanded', 'false');
        giveawayListToggle.textContent = 'Show list';
        if (restoreFocus && !giveawayListToggle.hidden) giveawayListToggle.focus();
    }

    function updateGiveawayRecipientMode() {
        const selectedMode = giveawayMode.value === 'selected';
        giveawayEmailField.hidden = !selectedMode;
        giveawayListToggle.hidden = !selectedMode;
        if (!selectedMode) closeGiveawayListPanel(false);
    }

    function setGiveawayListStatus(message) {
        giveawayListStatus.textContent = message;
        giveawayListStatus.hidden = message === '';
    }

    function renderGiveawayList(data) {
        giveawayListCategories.replaceChildren();
        const categories = Array.isArray(data.categories) ? data.categories : [];

        categories.forEach((category) => {
            if (!category || typeof category.label !== 'string' || !Array.isArray(category.rows)) return;

            const details = document.createElement('details');
            details.className = 'memberships-giveaway-list-category';
            const heading = document.createElement('summary');
            heading.textContent = category.label;
            details.appendChild(heading);

            const rows = document.createElement('ul');
            rows.className = 'memberships-giveaway-list-rows';
            category.rows.slice(0, 20).forEach((customer) => {
                if (
                    !customer
                    || typeof customer.name !== 'string'
                    || typeof customer.email !== 'string'
                    || customer.email.trim() === ''
                    || typeof customer.value !== 'string'
                ) {
                    return;
                }

                const item = document.createElement('li');
                item.className = 'memberships-giveaway-list-item';
                const label = document.createElement('label');
                label.className = 'memberships-giveaway-list-row';

                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.dataset.giveawayListCheckbox = '';
                checkbox.setAttribute('aria-label', `Select ${customer.name}`);
                giveawayListCheckboxEmails.set(checkbox, normalizeGiveawayEmail(customer.email));
                checkbox.addEventListener('change', () => {
                    const email = giveawayListCheckboxEmails.get(checkbox);
                    if (checkbox.checked) addGiveawayListEmail(email, checkbox);
                    else removeGiveawayListEmail(email);
                });

                const customerDetails = document.createElement('span');
                customerDetails.className = 'memberships-giveaway-list-customer-details';

                const name = document.createElement('span');
                name.className = 'memberships-giveaway-list-name';
                name.textContent = customer.name;

                const value = document.createElement('span');
                value.className = 'memberships-giveaway-list-value';
                value.textContent = customer.value;

                customerDetails.append(name, value);
                label.append(checkbox, customerDetails);
                item.appendChild(label);
                rows.appendChild(item);
            });

            if (!rows.childElementCount) {
                const empty = document.createElement('li');
                empty.className = 'memberships-giveaway-list-empty';
                empty.textContent = 'No customers in this category.';
                rows.appendChild(empty);
            }

            details.appendChild(rows);
            giveawayListCategories.appendChild(details);
        });

        if (!categories.length) {
            setGiveawayListStatus('No ranked customers are available.');
        } else {
            const date = new Date(data.as_of);
            const formattedDate = Number.isNaN(date.getTime())
                ? ''
                : new Intl.DateTimeFormat(undefined, {
                    dateStyle: 'medium',
                    timeStyle: 'short',
                    timeZone: 'Asia/Manila',
                }).format(date);
            giveawayListAsOf.textContent = formattedDate ? `As of ${formattedDate} (Asia/Manila)` : '';
            setGiveawayListStatus('');
        }
        syncGiveawayListCheckboxes();
    }

    function addGiveawayListEmail(email, checkbox) {
        const normalizedEmail = normalizeGiveawayEmail(email);
        const inputs = giveawayEmailInputs();
        const existing = inputs.find((input) => normalizeGiveawayEmail(input.value) === normalizedEmail);
        const uniqueEmails = new Set(
            inputs.map((input) => normalizeGiveawayEmail(input.value)).filter(Boolean)
        );

        if (!existing && uniqueEmails.size >= 100) {
            giveawayListLimit.textContent = 'The 100-recipient limit has been reached. Remove an email before selecting another customer.';
            giveawayListLimit.hidden = false;
            checkbox.checked = false;
            return;
        }

        if (!existing) {
            let target = inputs.find((input) => normalizeGiveawayEmail(input.value) === '');
            if (!target && inputs.length < 100) {
                addGiveawayEmailRow(false);
                target = giveawayEmailInputs().find((input) => normalizeGiveawayEmail(input.value) === '');
            }
            if (!target) {
                giveawayListLimit.textContent = 'The 100-email-field limit has been reached. Remove an email field before selecting another customer.';
                giveawayListLimit.hidden = false;
                checkbox.checked = false;
                return;
            }

            target.value = email;
            target.dataset.giveawayListEmail = normalizedEmail;
        }

        selectedGiveawayEmails.add(normalizedEmail);
        giveawayListLimit.hidden = true;
        validateGiveawayEmailDuplicates();
        syncGiveawayListCheckboxes();
    }

    function removeGiveawayListEmail(email) {
        const normalizedEmail = normalizeGiveawayEmail(email);
        selectedGiveawayEmails.delete(normalizedEmail);
        giveawayEmailInputs().forEach((input) => {
            if (input.dataset.giveawayListEmail === normalizedEmail) {
                input.value = '';
                delete input.dataset.giveawayListEmail;
            }
        });
        giveawayListLimit.hidden = true;
        validateGiveawayEmailDuplicates();
        syncGiveawayListCheckboxes();
    }

    async function loadGiveawayList() {
        if (giveawayListLoaded) return;
        if (giveawayListController) giveawayListController.abort();

        const controller = new AbortController();
        giveawayListController = controller;
        const session = giveawaySession;
        setGiveawayListStatus('Loading giveaway list...');
        giveawayListAsOf.textContent = '';
        giveawayListCategories.replaceChildren();

        try {
            const response = await fetch(giveawayForm.dataset.listUrl, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            const data = await response.json();
            if (session !== giveawaySession) return;
            if (!response.ok || !Array.isArray(data.categories)) {
                throw new Error(data.message || 'The giveaway list is unavailable.');
            }

            renderGiveawayList(data);
            giveawayListLoaded = true;
        } catch (error) {
            if (error.name === 'AbortError' || session !== giveawaySession) return;
            setGiveawayListStatus('The giveaway list is unavailable. Try again.');
        } finally {
            if (giveawayListController === controller) giveawayListController = null;
        }
    }

    function toggleGiveawayList() {
        if (giveawayMode.value !== 'selected') return;
        if (!giveawayListPanel.hidden) {
            closeGiveawayListPanel();
            return;
        }

        giveawayListPanel.hidden = false;
        giveawayListToggle.setAttribute('aria-expanded', 'true');
        giveawayListToggle.textContent = 'Hide list';
        loadGiveawayList();
    }

    function resetGiveawayList() {
        if (giveawayListController) giveawayListController.abort();
        giveawayListController = null;
        giveawayListLoaded = false;
        selectedGiveawayEmails.clear();
        if (giveawayListCategories) giveawayListCategories.replaceChildren();
        if (giveawayListAsOf) giveawayListAsOf.textContent = '';
        if (giveawayListStatus) setGiveawayListStatus('');
        if (giveawayListLimit) {
            giveawayListLimit.hidden = true;
            giveawayListLimit.textContent = '';
        }
        closeGiveawayListPanel(false);
    }

    function closeGiveawaySuggestions(row) {
        const input = row.querySelector('[data-giveaway-email-input]');
        const listbox = row.querySelector('[role="listbox"]');
        const state = giveawayEmailStates.get(input);
        if (state?.timer) window.clearTimeout(state.timer);
        if (state?.controller) state.controller.abort();
        if (state) {
            state.timer = null;
            state.controller = null;
            state.suggestions = [];
            state.activeIndex = -1;
        }
        listbox.replaceChildren();
        listbox.hidden = true;
        input.setAttribute('aria-expanded', 'false');
        input.removeAttribute('aria-activedescendant');
    }

    function validateGiveawayEmailDuplicates() {
        const seen = new Set();
        let duplicateInput = null;

        for (const input of giveawayEmailInputs()) {
            const email = normalizeGiveawayEmail(input.value);
            const error = input.closest('[data-giveaway-email-row]').querySelector('[data-giveaway-email-error]');
            const duplicate = email !== '' && seen.has(email);
            input.setAttribute('aria-invalid', duplicate ? 'true' : 'false');
            error.textContent = duplicate ? 'This email is already listed.' : '';
            if (duplicate && !duplicateInput) duplicateInput = input;
            if (email !== '') seen.add(email);
        }

        const selectedMode = giveawayMode.value === 'selected';
        giveawayReviewButton.disabled = selectedMode && duplicateInput !== null;
        return selectedMode ? duplicateInput : null;
    }

    function updateGiveawayEmailLimit() {
        giveawayAddEmailButton.disabled = giveawayEmailList.querySelectorAll('[data-giveaway-email-row]').length >= 100;
    }

    function setGiveawayInputsDisabled(disabled) {
        giveawayInputs.querySelectorAll('input, select, button').forEach((input) => {
            input.disabled = disabled;
        });
        if (!disabled) updateGiveawayEmailLimit();
    }

    function selectGiveawaySuggestion(input, suggestion) {
        const listEmail = input.dataset.giveawayListEmail;
        if (listEmail && normalizeGiveawayEmail(suggestion.email) !== listEmail) {
            delete input.dataset.giveawayListEmail;
            selectedGiveawayEmails.delete(listEmail);
            syncGiveawayListCheckboxes();
        }
        input.value = suggestion.email;
        reconcileSelectedGiveawayEmails();
        closeGiveawaySuggestions(input.closest('[data-giveaway-email-row]'));
        validateGiveawayEmailDuplicates();
        input.focus();
    }

    function updateGiveawaySuggestionSelection(input, state) {
        const listbox = input.closest('[data-giveaway-email-row]').querySelector('[role="listbox"]');
        const options = Array.from(listbox.querySelectorAll('[role="option"]'));
        options.forEach((option, index) => option.setAttribute('aria-selected', index === state.activeIndex ? 'true' : 'false'));
        const activeOption = options[state.activeIndex];
        if (activeOption) {
            input.setAttribute('aria-activedescendant', activeOption.id);
            activeOption.scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function renderGiveawaySuggestions(input, suggestions) {
        const row = input.closest('[data-giveaway-email-row]');
        const listbox = row.querySelector('[role="listbox"]');
        const state = giveawayEmailStates.get(input);
        const usableSuggestions = suggestions
            .filter((suggestion) => suggestion && typeof suggestion.name === 'string' && typeof suggestion.email === 'string')
            .slice(0, 8);

        state.suggestions = usableSuggestions;
        state.activeIndex = -1;
        listbox.replaceChildren();

        if (!usableSuggestions.length) {
            closeGiveawaySuggestions(row);
            return;
        }

        usableSuggestions.forEach((suggestion, index) => {
            const option = document.createElement('li');
            option.id = `${listbox.id}-option-${index}`;
            option.className = 'memberships-giveaway-suggestion';
            option.setAttribute('role', 'option');
            option.setAttribute('aria-selected', 'false');
            option.textContent = suggestion.name
                ? `${suggestion.name} (${suggestion.email})`
                : suggestion.email;
            option.addEventListener('pointerdown', (event) => event.preventDefault());
            option.addEventListener('click', () => selectGiveawaySuggestion(input, suggestion));
            listbox.appendChild(option);
        });

        listbox.hidden = false;
        input.setAttribute('aria-expanded', 'true');
    }

    function scheduleGiveawaySuggestions(input) {
        const row = input.closest('[data-giveaway-email-row]');
        const state = giveawayEmailStates.get(input);
        if (state.timer) window.clearTimeout(state.timer);
        if (state.controller) state.controller.abort();

        const term = input.value.trim();
        if (term.length < 2) {
            closeGiveawaySuggestions(row);
            return;
        }

        state.timer = window.setTimeout(async () => {
            const controller = new AbortController();
            const session = giveawaySession;
            state.controller = controller;
            const url = new URL(activeGiveawayTrigger.dataset.giveawaySuggestionsUrl, window.location.origin);

            try {
                const response = await fetch(url.toString(), {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': giveawayForm.querySelector('input[name="_token"]').value,
                    },
                    credentials: 'same-origin',
                    cache: 'no-store',
                    signal: controller.signal,
                    body: JSON.stringify({ term }),
                });
                const data = await response.json();
                if (!response.ok) throw new Error('Suggestions request failed.');
                if (
                    session !== giveawaySession
                    || state.controller !== controller
                    || input.value.trim() !== term
                    || activeModal !== giveawayModal
                ) return;
                renderGiveawaySuggestions(input, Array.isArray(data.suggestions) ? data.suggestions : []);
            } catch (error) {
                if (error.name === 'AbortError' || session !== giveawaySession) return;
                if (activeModal === giveawayModal) {
                    giveawayError.textContent = 'Customer suggestions are unavailable. You can still enter an email.';
                    giveawayError.hidden = false;
                }
                closeGiveawaySuggestions(row);
            } finally {
                if (state.controller === controller) state.controller = null;
                state.timer = null;
            }
        }, 250);
    }

    function initializeGiveawayEmailRow(row) {
        const input = row.querySelector('[data-giveaway-email-input]');
        const state = { timer: null, controller: null, suggestions: [], activeIndex: -1 };
        giveawayEmailStates.set(input, state);

        input.addEventListener('input', () => {
            const listEmail = input.dataset.giveawayListEmail;
            if (listEmail && normalizeGiveawayEmail(input.value) !== listEmail) {
                delete input.dataset.giveawayListEmail;
                selectedGiveawayEmails.delete(listEmail);
                syncGiveawayListCheckboxes();
            }
            reconcileSelectedGiveawayEmails();
            validateGiveawayEmailDuplicates();
            scheduleGiveawaySuggestions(input);
        });
        input.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && !row.querySelector('[role="listbox"]').hidden) {
                event.preventDefault();
                event.stopPropagation();
                closeGiveawaySuggestions(row);
                return;
            }
            if (row.querySelector('[role="listbox"]').hidden || !state.suggestions.length) return;
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const direction = event.key === 'ArrowDown' ? 1 : -1;
                state.activeIndex = (state.activeIndex + direction + state.suggestions.length) % state.suggestions.length;
                updateGiveawaySuggestionSelection(input, state);
            } else if (event.key === 'Enter' && state.activeIndex >= 0) {
                event.preventDefault();
                selectGiveawaySuggestion(input, state.suggestions[state.activeIndex]);
            }
        });
        input.addEventListener('blur', () => {
            window.setTimeout(() => {
                if (row.isConnected && !row.contains(document.activeElement)) closeGiveawaySuggestions(row);
            }, 100);
        });
    }

    function addGiveawayEmailRow(focus = true) {
        const labelNumber = giveawayEmailList.querySelectorAll('[data-giveaway-email-row]').length + 1;
        if (labelNumber > 100) return;

        const rowNumber = nextGiveawayEmailId++;
        const row = document.createElement('div');
        row.className = 'memberships-giveaway-email-row';
        row.dataset.giveawayEmailRow = '';

        const label = document.createElement('label');
        label.htmlFor = `membershipGiveawayEmail${rowNumber}`;
        label.textContent = `Customer email ${labelNumber}`;

        const control = document.createElement('div');
        control.className = 'memberships-giveaway-email-control';
        const inputRow = document.createElement('div');
        inputRow.className = 'memberships-giveaway-email-input-row';

        const input = document.createElement('input');
        input.id = `membershipGiveawayEmail${rowNumber}`;
        input.type = 'email';
        input.name = 'emails[]';
        input.autocomplete = 'off';
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-expanded', 'false');
        input.dataset.giveawayEmailInput = '';

        const listbox = document.createElement('ul');
        listbox.className = 'memberships-giveaway-suggestions';
        listbox.id = `membershipGiveawaySuggestions${rowNumber}`;
        listbox.setAttribute('role', 'listbox');
        listbox.setAttribute('aria-label', 'Customer suggestions');
        listbox.hidden = true;
        input.setAttribute('aria-controls', listbox.id);

        const removeButton = document.createElement('button');
        removeButton.type = 'button';
        removeButton.className = 'memberships-button memberships-button-secondary memberships-giveaway-remove-email';
        removeButton.setAttribute('aria-label', `Remove customer email field ${labelNumber}`);
        removeButton.textContent = '×';
        removeButton.addEventListener('click', () => {
            const selectedEmail = input.dataset.giveawayListEmail;
            if (selectedEmail) selectedGiveawayEmails.delete(selectedEmail);
            closeGiveawaySuggestions(row);
            row.remove();
            reconcileSelectedGiveawayEmails();
            validateGiveawayEmailDuplicates();
            updateGiveawayEmailLimit();
            const remainingInputs = giveawayEmailInputs();
            (remainingInputs[Math.max(0, remainingInputs.length - 1)] || giveawayAddEmailButton).focus();
        });

        const error = document.createElement('p');
        error.id = `membershipGiveawayEmailError${rowNumber}`;
        error.className = 'memberships-field-error memberships-giveaway-email-error';
        error.dataset.giveawayEmailError = '';
        error.setAttribute('role', 'alert');
        input.setAttribute('aria-describedby', error.id);

        inputRow.append(input, removeButton);
        control.append(inputRow, listbox);
        row.append(label, control, error);
        giveawayEmailList.appendChild(row);
        initializeGiveawayEmailRow(row);
        updateGiveawayEmailLimit();
        if (focus) input.focus();
    }

    function resetGiveawayEmailRows() {
        const rows = Array.from(giveawayEmailList.querySelectorAll('[data-giveaway-email-row]'));
        rows.slice(1).forEach((row) => {
            closeGiveawaySuggestions(row);
            row.remove();
        });
        const firstRow = rows[0];
        const firstInput = firstRow.querySelector('[data-giveaway-email-input]');
        closeGiveawaySuggestions(firstRow);
        firstInput.value = '';
        delete firstInput.dataset.giveawayListEmail;
        firstInput.setAttribute('aria-invalid', 'false');
        firstRow.querySelector('[data-giveaway-email-error]').textContent = '';
        nextGiveawayEmailId = 1;
        updateGiveawayEmailLimit();
        reconcileSelectedGiveawayEmails();
    }

    initializeGiveawayEmailRow(giveawayEmailList.querySelector('[data-giveaway-email-row]'));

    function openGiveawayModal(trigger, planIds = null, planCards = []) {
        giveawaySession++;
        activeGiveawayTrigger = trigger;
        multiGiveawayActive = Array.isArray(planIds) && planIds.length > 0;
        activeGiveawayPlanIds = multiGiveawayActive ? planIds : null;
        giveawayToken = null;
        giveawayForm.reset();
        resetGiveawayList();
        resetGiveawayEmailRows();
        setGiveawayInputsDisabled(false);
        giveawayError.hidden = true;
        giveawayError.textContent = '';
        giveawayConfirmation.hidden = true;
        giveawayResult.hidden = true;
        giveawayResult.textContent = '';
        giveawayInputs.hidden = false;
        giveawayCancelButton.hidden = false;
        giveawayReviewButton.hidden = false;
        giveawayReviewButton.disabled = false;
        giveawayConfirmButton.hidden = true;
        giveawayConfirmButton.disabled = false;
        giveawayConfirmButton.textContent = 'Confirm';
        giveawayConfirmButton.classList.remove('is-loading');
        giveawayConfirmButton.removeAttribute('aria-busy');
        giveawayEditButton.hidden = true;
        giveawayCancelButton.textContent = 'Cancel';
        updateGiveawayRecipientMode();
        validateGiveawayEmailDuplicates();
        while (giveawaySelectedPlans?.firstChild) giveawaySelectedPlans.removeChild(giveawaySelectedPlans.firstChild);
        if (giveawayReviewPairs) {
            giveawayReviewPairs.hidden = true;
            while (giveawayReviewPairs.firstChild) giveawayReviewPairs.removeChild(giveawayReviewPairs.firstChild);
        }
        if (multiGiveawayActive) {
            planCards.forEach((card) => {
                const item = document.createElement('li');
                item.textContent = card.dataset.name || '';
                giveawaySelectedPlans?.appendChild(item);
            });
            if (giveawaySelectedPlanList) giveawaySelectedPlanList.hidden = false;
            document.getElementById('membershipGiveawayTitle').textContent = `Give ${planIds.length} ${planIds.length === 1 ? 'plan' : 'plans'}`;
        } else {
            if (giveawaySelectedPlanList) giveawaySelectedPlanList.hidden = true;
            const itemLabel = trigger.dataset.planType === 'coupon' ? 'coupon' : 'card';
            document.getElementById('membershipGiveawayTitle').textContent = `Give ${trigger.dataset.cardName} ${itemLabel}`;
        }

        if (!activeModal) {
            previousBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }

        activeModal = giveawayModal;
        setModalVisible(modal, false);
        setModalVisible(summaryModal, false);
        setModalVisible(detailsModal, false);
        setModalVisible(giveawayModal, true);
        giveawayMode.focus();
    }

    function closeGiveawayModal() {
        if (activeModal !== giveawayModal) return;
        const wasMultiGiveaway = multiGiveawayActive;
        giveawaySession++;
        if (giveawayListController) giveawayListController.abort();
        giveawayListController = null;
        giveawayEmailInputs().forEach((input) => closeGiveawaySuggestions(input.closest('[data-giveaway-email-row]')));
        setModalVisible(giveawayModal, false);
        activeModal = null;
        if (wasMultiGiveaway && giveawayModeActive && giveawayModePanel) giveawayModePanel.hidden = false;
        document.body.style.overflow = previousBodyOverflow;
        const focusTarget = wasMultiGiveaway
            ? (giveawayModeActive ? giveawayModeConfirm : giveawayModeToggle)
            : activeGiveawayTrigger;
        if (focusTarget instanceof HTMLElement && focusTarget.isConnected && !focusTarget.hidden) focusTarget.focus();
        activeGiveawayTrigger = null;
        activeGiveawayPlanIds = null;
        multiGiveawayActive = false;
        giveawayToken = null;
    }

    function skipReasonSummary(reasons = {}) {
        const labels = {
            unknown_email: 'unknown email',
            not_customer: 'not a customer',
            ambiguous_email: 'ambiguous email',
            already_active_card: 'already has an active card',
            pending_purchase: 'has a pending card purchase',
            held_coupon: 'already holds an available or reserved coupon',
        };

        return Object.entries(reasons)
            .filter(([, count]) => Number(count) > 0)
            .map(([reason, count]) => `${count} ${labels[reason] || 'skipped'}`)
            .join(', ');
    }

    async function requestGiveawayPreview() {
        giveawayError.hidden = true;
        giveawayError.textContent = '';
        const session = giveawaySession;
        const emails = giveawayEmailInputs().map((input) => input.value);

        const duplicateInput = validateGiveawayEmailDuplicates();
        if (duplicateInput) {
            giveawayError.textContent = 'Remove duplicate email addresses before reviewing this giveaway.';
            giveawayError.hidden = false;
            duplicateInput.focus();
            return;
        }

        if (giveawayMode.value === 'selected' && !emails.some((email) => email.trim() !== '')) {
            giveawayError.textContent = 'Enter at least one customer email address.';
            giveawayError.hidden = false;
            giveawayEmailInputs()[0]?.focus();
            return;
        }

        giveawayEmailInputs().forEach((input) => closeGiveawaySuggestions(input.closest('[data-giveaway-email-row]')));
        setGiveawayInputsDisabled(true);
        giveawayReviewButton.disabled = true;
        giveawayReviewButton.setAttribute('aria-busy', 'true');

        try {
            const previewUrl = multiGiveawayActive
                ? giveawayForm.dataset.multiPreviewUrl
                : activeGiveawayTrigger.dataset.giveawayPreviewUrl;
            const requestBody = {
                mode: giveawayMode.value,
                emails,
                expires_at: giveawayExpiry.value || null,
            };
            if (multiGiveawayActive) requestBody.plan_ids = activeGiveawayPlanIds;

            const response = await fetch(previewUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': giveawayForm.querySelector('input[name="_token"]').value,
                },
                credentials: 'same-origin',
                body: JSON.stringify(requestBody),
            });
            const data = await response.json();
            if (session !== giveawaySession) return;

            if (!response.ok) {
                const validationMessage = Object.values(data.errors || {}).flat()[0];
                giveawayError.textContent = validationMessage || data.message || 'Unable to prepare this giveaway.';
                giveawayError.hidden = false;
                return;
            }

            giveawayToken = data.confirmation_token;
            const recipientLabel = giveawayMode.value === 'all'
                ? `${data.recipient_count} customers`
                : `${data.recipient_count} entered email addresses`;
            if (giveawayReviewPairs) {
                giveawayReviewPairs.hidden = !multiGiveawayActive;
                while (giveawayReviewPairs.firstChild) giveawayReviewPairs.removeChild(giveawayReviewPairs.firstChild);
            }
            if (multiGiveawayActive) {
                giveawaySummary.textContent = `${data.total_grants} of ${data.requested_grants} plan/recipient pairs are eligible for ${recipientLabel}.`;
                (data.review_items || []).forEach((reviewItem) => {
                    const item = document.createElement('li');
                    const outcome = reviewItem.status === 'grant'
                        ? 'Will give'
                        : `Skipped${reviewItem.reason ? `: ${skipReasonSummary({ [reviewItem.reason]: 1 })}` : ''}`;
                    item.textContent = `${reviewItem.plan_name} — ${reviewItem.recipient_name}: ${outcome}`;
                    giveawayReviewPairs?.appendChild(item);
                });
            } else {
                const itemLabel = data.plan_type === 'coupon' ? 'coupon' : 'card';
                giveawaySummary.textContent = `Give ${data.card.name} ${itemLabel} to ${recipientLabel}? Expiry: ${formatDate(data.expires_at)}.`;
            }
            const preflightSkips = skipReasonSummary(data.preflight_skipped);
            giveawayPreflight.textContent = preflightSkips
                ? `Some recipients will be skipped: ${preflightSkips}.`
                : '';
            giveawayConfirmation.hidden = false;
            closeGiveawayListPanel(false);
            giveawayInputs.hidden = true;
            giveawayCancelButton.hidden = true;
            giveawayReviewButton.hidden = true;
            giveawayConfirmButton.hidden = false;
            giveawayEditButton.hidden = false;
            giveawayConfirmButton.focus();
        } catch {
            if (session === giveawaySession) {
                giveawayError.textContent = 'Unable to prepare this giveaway. Check your connection and try again.';
                giveawayError.hidden = false;
            }
        } finally {
            if (session === giveawaySession) {
                setGiveawayInputsDisabled(false);
                giveawayReviewButton.disabled = Boolean(validateGiveawayEmailDuplicates());
                giveawayReviewButton.removeAttribute('aria-busy');
            }
        }
    }

    async function confirmGiveaway() {
        if (!giveawayToken || !activeGiveawayTrigger) return;
        const session = giveawaySession;
        const isMultiGiveaway = multiGiveawayActive;
        let completed = false;
        giveawayError.hidden = true;
        giveawayError.textContent = '';
        giveawayConfirmButton.disabled = true;
        giveawayConfirmButton.textContent = 'Giving...';
        giveawayConfirmButton.classList.add('is-loading');
        giveawayConfirmButton.setAttribute('aria-busy', 'true');
        giveawayEditButton.disabled = true;

        try {
            const giveUrl = isMultiGiveaway
                ? giveawayForm.dataset.multiGiveUrl
                : activeGiveawayTrigger.dataset.giveawayUrl;
            const response = await fetch(giveUrl, {
                method: 'POST',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': giveawayForm.querySelector('input[name="_token"]').value,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ confirmation_token: giveawayToken }),
            });
            const data = await response.json();
            if (session !== giveawaySession) return;

            if (!response.ok) {
                const validationMessage = Object.values(data.errors || {}).flat()[0];
                giveawayError.textContent = validationMessage || data.message || 'Unable to give this card.';
                giveawayError.hidden = false;
                return;
            }

            const reasons = skipReasonSummary(data.skip_reasons);
            giveawayConfirmation.hidden = true;
            giveawayResult.textContent = `Given to ${data.given}, skipped ${data.skipped}${reasons ? `: ${reasons}` : ''}.`;
            giveawayResult.hidden = false;
            giveawayConfirmButton.hidden = true;
            giveawayEditButton.hidden = true;
            giveawayCancelButton.hidden = false;
            giveawayCancelButton.textContent = 'Close';
            giveawayCancelButton.focus();
            giveawayToken = null;
            completed = true;
            if (isMultiGiveaway) exitGiveawayMode(false);
        } catch {
            if (session === giveawaySession) {
                giveawayError.textContent = 'Unable to confirm this giveaway. Check your connection and try again.';
                giveawayError.hidden = false;
            }
        } finally {
            if (session === giveawaySession) {
                giveawayConfirmButton.classList.remove('is-loading');
                giveawayConfirmButton.removeAttribute('aria-busy');
                giveawayConfirmButton.textContent = 'Confirm';
                giveawayConfirmButton.disabled = completed;
                giveawayEditButton.disabled = false;
            }
        }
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

    function openEditForm(button, statusOverride = null) {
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
            status: statusOverride || button.dataset.status || 'active',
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
        returnFocus = button.classList.contains('membership-card')
            ? button.querySelector('.membership-card-details-trigger')
            : button;
        openFormModal(false, planType);
    }

    function openPlanDetails(trigger) {
        const data = trigger.dataset;
        const typeLabel = data.type === 'coupon' ? 'Coupon' : data.type === 'card' ? 'Card' : 'Set type';
        const discountLabel = data.discountType === 'percentage'
            ? `${Number(data.discountValue).toLocaleString('en-PH')}% off`
            : `${formatCurrency(data.discountValue)} off`;
        const qr = trigger.querySelector('.membership-card-qr img');
        const members = JSON.parse(data.members || '[]');
        const memberCount = Number(data.membersCount || 0);
        const detailsMembers = document.getElementById('membershipDetailsMembers');
        const status = data.statusLabel || 'Active';

        document.getElementById('membershipDetailsType').textContent = typeLabel;
        document.getElementById('membershipDetailsName').textContent = data.title || '';
        document.getElementById('membershipDetailsDescription').textContent = data.description || 'No description';
        document.getElementById('membershipDetailsDiscount').textContent = discountLabel;
        document.getElementById('membershipDetailsPrice').textContent = Number(data.price) === 0
            ? 'Free'
            : formatCurrency(data.price);
        document.getElementById('membershipDetailsPriceRow').hidden = data.type === 'coupon';
        document.getElementById('membershipDetailsPlayers').textContent = data.type === 'card'
            ? data.players
            : 'Not applicable';
        const expiryStatus = data.expiryStatus || 'active';
        const expiryDetails = document.getElementById('membershipDetailsExpiry');
        expiryDetails.textContent = formatExpiryDetails(
            data.expiryDate,
            expiryStatus,
            data.expiryDays
        );
        expiryDetails.className = `membership-details-expiry membership-details-expiry--${expiryStatus}`;
        const statusElement = document.getElementById('membershipDetailsStatus');
        const statusDot = document.getElementById('membershipDetailsStatusDot');
        statusElement.className = `membership-details-status membership-details-status--${expiryStatus === 'expired' ? 'expired' : data.status}`;
        document.getElementById('membershipDetailsStatusLabel').textContent = status;
        statusDot.className = `membership-status-dot membership-status-dot--${expiryStatus}`;
        statusDot.setAttribute('aria-label', data.expiryLabel);
        statusDot.title = data.expiryLabel;
        document.getElementById('membershipDetailsMembersCount').textContent = `(${memberCount})`;
        document.getElementById('membershipDetailsNoMembers').hidden = memberCount > 0;
        detailsMembers.hidden = memberCount === 0;
        while (detailsMembers.firstChild) detailsMembers.removeChild(detailsMembers.firstChild);
        members.forEach((name) => {
            const item = document.createElement('li');
            item.textContent = name;
            detailsMembers.appendChild(item);
        });
        if (memberCount > members.length) {
            const more = document.createElement('li');
            more.className = 'membership-card-more';
            more.textContent = `+${memberCount - members.length} more`;
            detailsMembers.appendChild(more);
        }

        if (qr) {
            const detailsQr = document.getElementById('membershipDetailsQr');
            detailsQr.src = qr.getAttribute('src');
            detailsQr.alt = `QR code with plan information for ${data.title || ''}`;
        }

        detailsEditButton.textContent = data.type ? 'Edit' : 'Set type';
        detailsDeactivateForm.action = trigger.dataset.deactivateUrl;
        detailsDeleteForm.action = trigger.dataset.deleteUrl;
        document.getElementById('membershipDeactivateConfirmName').textContent = data.title || '';
        document.getElementById('membershipDeleteConfirmName').textContent = data.title || '';
        deleteConfirmError.hidden = true;
        deleteConfirmError.textContent = '';
        detailsDeactivateForm.hidden = data.status === 'inactive';
        detailsReactivateButton.hidden = data.status !== 'inactive';
        activePlanTrigger = trigger;
        returnFocus = trigger.querySelector('.membership-card-details-trigger');

        if (!activeModal) {
            previousBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }
        activeModal = detailsModal;
        setModalVisible(modal, false);
        setModalVisible(summaryModal, false);
        setModalVisible(detailsModal, true);
        detailsCloseButton?.focus();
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

    function formatExpiryDetails(value, status, daysRemaining) {
        if (!value) return 'No expiry';
        if (status === 'expired') return `Expired on ${formatDate(value)}`;
        if (status === 'expiring-soon') {
            const days = Number(daysRemaining);
            return days === 0 ? 'Expires today' : `Expires in ${days} days`;
        }
        return formatDate(value);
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
        document.getElementById('membershipSummaryPriceRow').hidden = membership.type === 'coupon';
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
    planFilterController = initializePlanFilters();
    initializeGiveawayMode();
    document.querySelectorAll('.membership-card').forEach((trigger) => {
        trigger.querySelector('.membership-card-details-trigger')
            ?.addEventListener('click', () => {
                if (!giveawayModeActive) openPlanDetails(trigger);
            });
    });
    document.querySelectorAll('.membership-card-giveaway-trigger').forEach((trigger) => {
        trigger.addEventListener('click', () => openGiveawayModal(trigger));
    });
    document.querySelectorAll('.membership-deactivate-form').forEach((deactivateForm) => {
        deactivateForm.addEventListener('submit', (event) => {
            if (allowDeactivateSubmit) {
                allowDeactivateSubmit = false;
                return;
            }

            event.preventDefault();
            openPlanConfirmation(
                deactivateConfirmModal,
                deactivateForm.querySelector('button[type="submit"]')
            );
        });
    });
    closeButton?.addEventListener('click', closeFormModal);
    cancelButton?.addEventListener('click', closeFormModal);
    detailsCloseButton?.addEventListener('click', closeDetailsModal);
    detailsEditButton?.addEventListener('click', () => {
        if (activePlanTrigger) openEditForm(activePlanTrigger);
    });
    detailsDeleteButton?.addEventListener('click', () => {
        if (activePlanTrigger) openPlanConfirmation(deleteConfirmModal, detailsDeleteButton);
    });
    detailsReactivateButton?.addEventListener('click', () => {
        if (activePlanTrigger) openEditForm(activePlanTrigger, 'active');
    });
    deactivateConfirmCancel?.addEventListener('click', () => closePlanConfirmation());
    deactivateConfirmAction?.addEventListener('click', () => {
        closePlanConfirmation(false);
        if (typeof detailsDeactivateForm.requestSubmit === 'function') {
            allowDeactivateSubmit = true;
            detailsDeactivateForm.requestSubmit();
        } else {
            detailsDeactivateForm.submit();
        }
    });
    deleteConfirmCancel?.addEventListener('click', () => closePlanConfirmation());
    detailsDeleteForm?.addEventListener('submit', (event) => {
        event.preventDefault();
        void deleteMembershipPlan();
    });
    summaryCloseButton?.addEventListener('click', returnToForm);
    backButton?.addEventListener('click', returnToForm);
    previewButton.addEventListener('click', requestSummary);
    modal.addEventListener('click', (event) => {
        if (event.target === modal) closeFormModal();
    });
    detailsModal.addEventListener('click', (event) => {
        if (event.target === detailsModal) closeDetailsModal();
    });
    summaryModal.addEventListener('click', (event) => {
        if (event.target === summaryModal) returnToForm();
    });
    giveawayModal.addEventListener('click', (event) => {
        if (event.target === giveawayModal) closeGiveawayModal();
    });
    giveawayCloseButton?.addEventListener('click', closeGiveawayModal);
    giveawayCancelButton?.addEventListener('click', closeGiveawayModal);
    giveawayListToggle?.addEventListener('click', toggleGiveawayList);
    giveawayReviewButton?.addEventListener('click', requestGiveawayPreview);
    giveawayConfirmButton?.addEventListener('click', confirmGiveaway);
    giveawayForm.addEventListener('submit', (event) => event.preventDefault());
    giveawayEditButton?.addEventListener('click', () => {
        giveawayToken = null;
        giveawayConfirmation.hidden = true;
        giveawayInputs.hidden = false;
        giveawayCancelButton.hidden = false;
        giveawayReviewButton.hidden = false;
        giveawayConfirmButton.hidden = true;
        giveawayEditButton.hidden = true;
        giveawayEditButton.disabled = false;
        giveawayCancelButton.textContent = 'Cancel';
        updateGiveawayRecipientMode();
        giveawayReviewButton.disabled = Boolean(validateGiveawayEmailDuplicates());
        giveawayMode.focus();
    });
    giveawayAddEmailButton?.addEventListener('click', addGiveawayEmailRow);
    giveawayMode?.addEventListener('change', () => {
        updateGiveawayRecipientMode();
        if (giveawayMode.value === 'all') {
            giveawayEmailInputs().forEach((input) => closeGiveawaySuggestions(input.closest('[data-giveaway-email-row]')));
        }
        validateGiveawayEmailDuplicates();
    });

    document.addEventListener('keydown', (event) => {
        if (activeConfirmationModal && event.key === 'Escape') {
            event.preventDefault();
            closePlanConfirmation();
            return;
        }

        if (!activeModal && giveawayModeActive && event.key === 'Escape') {
            event.preventDefault();
            exitGiveawayMode();
            return;
        }

        if (!activeModal) return;

        if (event.key === 'Escape') {
            event.preventDefault();
            if (activeModal === giveawayModal && !giveawayListPanel.hidden) closeGiveawayListPanel();
            else if (activeModal === giveawayModal) closeGiveawayModal();
            else if (activeModal === summaryModal) returnToForm();
            else if (activeModal === detailsModal) closeDetailsModal();
            else closeFormModal();
            return;
        }

        if (event.key !== 'Tab') return;
        const modalToTrap = activeConfirmationModal || activeModal;
        const focusable = focusableElements(modalToTrap);
        if (!focusable.length) {
            event.preventDefault();
            modalToTrap.focus();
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
        const editingCard = Array.from(document.querySelectorAll('.membership-card'))
            .find((card) => card.dataset.planId === editingPlanIdInput.value);
        returnFocus = editingCard?.querySelector('.membership-card-details-trigger') || openButton;
        openFormModal(true);
    }

    showToast(flash?.dataset.success || '');
});
