document.addEventListener('DOMContentLoaded', () => {
    const flash = document.getElementById('flash-data');
    const toastContainer = document.getElementById('toastContainer');
    const modal = document.getElementById('announcementModal');
    const openBtn = document.getElementById('openAnnouncementModal');
    const closeBtn = document.getElementById('closeAnnouncementModal');
    const cancelBtn = document.getElementById('cancelAnnouncementModal');
    const confirmModal = document.getElementById('confirmSendModal');
    const confirmSendBtn = document.getElementById('confirmSendBtn');
    const cancelSendConfirm = document.getElementById('cancelSendConfirm');
    const deleteModal = document.getElementById('confirmDeleteModal');
    const confirmDeleteBtn = document.getElementById('confirmDeleteBtn');
    const cancelDeleteConfirm = document.getElementById('cancelDeleteConfirm');
    const form = document.getElementById('announcementForm');
    const sendBtn = document.getElementById('sendAnnouncementBtn');
    const typeInput = document.getElementById('announcementType');
    const absoluteFields = document.getElementById('absoluteAnnouncementFields');
    const storeUrl = form?.dataset.storeUrl;
    const fieldErrors = {
        title: document.getElementById('titleError'),
        body: document.getElementById('bodyError'),
        type: document.getElementById('typeError'),
        icon: document.getElementById('iconError'),
        start_date: document.getElementById('startDateError'),
        end_date: document.getElementById('endDateError'),
        is_active: document.getElementById('activeError'),
    };

    let pendingDeleteUrl = null;
    let pendingDeleteRow = null;

    function csrfToken() {
        return form?.querySelector('input[name="_token"]')?.value
            || document.querySelector('meta[name="csrf-token"]')?.content
            || '';
    }

    function showToast(message, type = 'success') {
        if (!toastContainer) return;
        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.innerHTML = '<span class="toast-message"></span><button type="button" class="toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>';
        toast.querySelector('.toast-message').textContent = message;
        toastContainer.appendChild(toast);
        const remove = () => { toast.classList.add('toast-out'); setTimeout(() => toast.remove(), 300); };
        toast.querySelector('.toast-close').addEventListener('click', remove);
        setTimeout(remove, 4000);
    }

    if (flash?.dataset.success) showToast(flash.dataset.success, 'success');

    function clearErrors() {
        form?.querySelectorAll('.field-invalid').forEach((element) => element.classList.remove('field-invalid'));
        Object.values(fieldErrors).forEach((element) => {
            if (!element) return;
            element.hidden = true;
            element.textContent = '';
        });
    }

    function updateTypeFields() {
        const absolute = typeInput.value === 'absolute';
        absoluteFields.hidden = !absolute;
        absoluteFields.querySelectorAll('[data-required-for-absolute]').forEach((element) => {
            element.required = absolute;
            element.disabled = !absolute;
        });
    }

    function openModal(reset = true) {
        clearErrors();
        if (reset) form.reset();
        updateTypeFields();
        modal.classList.add('open');
        document.getElementById('title').focus();
    }

    function closeModal() {
        modal.classList.remove('open');
    }

    openBtn?.addEventListener('click', () => openModal(true));
    closeBtn?.addEventListener('click', closeModal);
    cancelBtn?.addEventListener('click', closeModal);
    typeInput?.addEventListener('change', updateTypeFields);
    modal?.addEventListener('click', (event) => {
        if (event.target === modal) closeModal();
    });
    updateTypeFields();

    function closeConfirm() {
        confirmModal.classList.remove('open');
    }

    cancelSendConfirm?.addEventListener('click', closeConfirm);
    confirmModal?.addEventListener('click', (event) => {
        if (event.target === confirmModal) closeConfirm();
    });

    function openDeleteConfirm(url, row) {
        pendingDeleteUrl = url;
        pendingDeleteRow = row;
        deleteModal.classList.add('open');
    }

    function closeDeleteConfirm() {
        deleteModal.classList.remove('open');
        pendingDeleteUrl = null;
        pendingDeleteRow = null;
    }

    cancelDeleteConfirm?.addEventListener('click', closeDeleteConfirm);
    deleteModal?.addEventListener('click', (event) => {
        if (event.target === deleteModal) closeDeleteConfirm();
    });

    const tableBody = document.getElementById('announcementsTableBody');
    tableBody?.addEventListener('click', async (event) => {
        const deleteButton = event.target.closest('.row-delete-btn');
        if (deleteButton) {
            openDeleteConfirm(deleteButton.dataset.deleteUrl, deleteButton.closest('tr'));
            return;
        }

        const activeButton = event.target.closest('.announcement-active-toggle');
        if (!activeButton) return;

        const nextActive = activeButton.dataset.isActive !== '1';
        activeButton.disabled = true;
        try {
            const response = await fetch(activeButton.dataset.toggleUrl, {
                method: 'PATCH',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify({ is_active: nextActive }),
            });
            const data = await response.json();
            if (!response.ok) {
                showToast(data.message || 'Could not update this announcement.', 'error');
                return;
            }

            activeButton.dataset.isActive = data.is_active ? '1' : '0';
            activeButton.setAttribute('aria-pressed', data.is_active ? 'true' : 'false');
            activeButton.textContent = data.is_active ? 'On' : 'Off';
            showToast(data.message, 'success');
        } catch (error) {
            console.error(error);
            showToast('Could not update this announcement. Please try again.', 'error');
        } finally {
            activeButton.disabled = false;
        }
    });

    confirmDeleteBtn?.addEventListener('click', async () => {
        if (!pendingDeleteUrl || !pendingDeleteRow) return;

        const url = pendingDeleteUrl;
        const row = pendingDeleteRow;
        const rowDeleteButton = row.querySelector('.row-delete-btn');
        closeDeleteConfirm();
        confirmDeleteBtn.disabled = true;
        if (rowDeleteButton) rowDeleteButton.disabled = true;

        try {
            const response = await fetch(url, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
            });
            const data = await response.json();

            if (!response.ok) {
                showToast(data.message || 'Could not delete this announcement.', 'error');
                if (rowDeleteButton) rowDeleteButton.disabled = false;
                return;
            }

            row.remove();
            showToast(data.message || 'Announcement deleted.', 'success');
            if (tableBody && tableBody.children.length === 0) {
                document.getElementById('announcementsListWrap').replaceChildren(
                    Object.assign(document.createElement('p'), {
                        className: 'modal-text',
                        id: 'noAnnouncementsMsg',
                        textContent: 'No announcements have been sent yet.',
                    }),
                );
            }
        } catch (error) {
            console.error(error);
            showToast('Could not delete this announcement. Please try again.', 'error');
            if (rowDeleteButton) rowDeleteButton.disabled = false;
        } finally {
            confirmDeleteBtn.disabled = false;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (deleteModal?.classList.contains('open')) { closeDeleteConfirm(); return; }
        if (confirmModal?.classList.contains('open')) { closeConfirm(); return; }
        if (modal?.classList.contains('open')) closeModal();
    });

    function appendCell(row, value) {
        const cell = document.createElement('td');
        cell.textContent = value;
        row.appendChild(cell);
        return cell;
    }

    function appendTypeCell(row, item) {
        const cell = row.insertCell();
        if (item.type !== 'absolute') {
            cell.textContent = 'Minimal';
            return;
        }

        const icon = window.SideHouseCardIcons.create(item.icon);
        const iconLabel = item.icon.split('-')
            .map((part) => part.charAt(0).toUpperCase() + part.slice(1))
            .join(' ');
        icon.classList.add('icon-chip--compact', 'announcement-type-icon');
        icon.setAttribute('role', 'img');
        icon.setAttribute('aria-label', `Absolute: ${iconLabel}`);
        icon.title = `Absolute: ${iconLabel}`;
        cell.appendChild(icon);
    }

    function prependAnnouncement(item) {
        let currentTableBody = document.getElementById('announcementsTableBody');
        if (!currentTableBody) {
            const table = document.createElement('table');
            table.className = 'data-table';
            table.id = 'announcementsTable';
            const head = table.createTHead().insertRow();
            ['Type', 'Title', 'Message', 'Dashboard schedule', 'Status', 'Sent', ''].forEach((label) => {
                const heading = document.createElement('th');
                heading.textContent = label;
                head.appendChild(heading);
            });
            currentTableBody = table.createTBody();
            currentTableBody.id = 'announcementsTableBody';
            document.getElementById('announcementsListWrap').replaceChildren(table);
        }

        const row = currentTableBody.insertRow(0);
        row.dataset.announcementId = item.id;
        appendTypeCell(row, item);
        appendCell(row, item.title);
        appendCell(row, item.body.length > 80 ? `${item.body.slice(0, 80)}…` : item.body);
        appendCell(row, item.type === 'absolute' ? `${item.start_date} – ${item.end_date}` : '—');

        const statusCell = row.insertCell();
        if (item.type === 'absolute') {
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'announcement-active-toggle';
            toggle.dataset.toggleUrl = item.active_url;
            toggle.dataset.isActive = item.is_active ? '1' : '0';
            toggle.setAttribute('aria-pressed', item.is_active ? 'true' : 'false');
            toggle.textContent = item.is_active ? 'On' : 'Off';
            statusCell.appendChild(toggle);
        } else {
            statusCell.textContent = 'Sent';
        }

        appendCell(row, item.created_at);
        const actionsCell = row.insertCell();
        const deleteButton = document.createElement('button');
        deleteButton.type = 'button';
        deleteButton.className = 'row-delete-btn';
        deleteButton.dataset.deleteUrl = item.delete_url;
        deleteButton.setAttribute('aria-label', 'Delete announcement');
        deleteButton.textContent = 'Delete';
        actionsCell.appendChild(deleteButton);
    }

    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        if (!form.reportValidity()) return;
        confirmModal.classList.add('open');
    });

    confirmSendBtn?.addEventListener('click', async () => {
        closeConfirm();
        clearErrors();
        confirmSendBtn.disabled = true;
        sendBtn.disabled = true;
        const originalLabel = sendBtn.textContent;
        sendBtn.textContent = 'Sending…';

        try {
            const response = await fetch(storeUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: new FormData(form),
            });
            const data = await response.json();

            if (response.status === 422 && data.errors) {
                openModal(false);
                Object.entries(fieldErrors).forEach(([name, errorElement]) => {
                    const input = form.elements.namedItem(name);
                    if (!data.errors[name] || !errorElement) return;
                    if (input instanceof RadioNodeList) {
                        input.forEach((radio) => radio.classList.add('field-invalid'));
                    } else {
                        input?.classList.add('field-invalid');
                    }
                    errorElement.textContent = data.errors[name][0];
                    errorElement.hidden = false;
                });
                return;
            }

            if (!response.ok) {
                showToast(data.message || 'Could not send this announcement.', 'error');
                return;
            }

            closeModal();
            document.getElementById('noAnnouncementsMsg')?.remove();
            prependAnnouncement(data.announcement);
            showToast(data.message, 'success');
        } catch (error) {
            console.error(error);
            showToast('Could not send this announcement. Please try again.', 'error');
        } finally {
            confirmSendBtn.disabled = false;
            sendBtn.disabled = false;
            sendBtn.textContent = originalLabel;
        }
    });
});
