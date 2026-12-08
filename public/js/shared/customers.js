document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('customersPage');
    if (!page) return;

    const customersUrl = page.dataset.customersUrl;
    const bookingDetailsUrlTemplate = page.dataset.bookingDetailsUrl;
    const tableBody = document.getElementById('customersTableBody');
    const customersTable = page.querySelector('.customers-table');
    const searchInput = document.getElementById('customerSearch');
    const typeFilter = document.getElementById('customerTypeFilter');
    const typeOptions = Array.from(typeFilter?.querySelectorAll('[data-customer-type]') || []);
    const typeCounts = Array.from(page.querySelectorAll('[data-customer-type-count]'));
    const emptyEl = document.getElementById('customersEmpty');
    const emptyMessage = document.getElementById('customersEmptyMessage');
    const clearFiltersButton = document.getElementById('customerFiltersClear');
    const errorEl = document.getElementById('customersError');

    const modal = document.getElementById('customerBookingsModal');
    const modalClose = document.getElementById('customerBookingsModalClose');
    const modalLabel = document.getElementById('customerBookingsModalLabel');
    const modalList = document.getElementById('customerBookingsList');
    const detailsModal = document.getElementById('customerBookingDetailsModal');
    const detailsModalClose = document.getElementById('customerBookingDetailsModalClose');
    const detailsModalLabel = document.getElementById('customerBookingDetailsModalLabel');
    const detailsContent = document.getElementById('customerBookingDetailsContent');
    const showFinancials = page.dataset.showFinancials === 'true';

    let allCustomers = [];
    const allowedTypes = new Set(['registered', 'guest']);
    const urlType = new URLSearchParams(window.location.search).get('type');
    let activeType = allowedTypes.has(urlType) ? urlType : 'all';
    let highlightedRow = null;
    let highlightTimer = null;
    let highlightClickHandler = null;
    let detailsRequestId = 0;
    let detailsAbortController = null;
    let detailsOpener = null;

    function updateTypeUrl(type) {
        const url = new URL(window.location.href);
        if (type === 'all') url.searchParams.delete('type');
        else url.searchParams.set('type', type);
        history.replaceState(history.state, '', `${url.pathname}${url.search}${url.hash}`);
    }

    function updateTypeOptions() {
        typeOptions.forEach((option) => {
            const selected = option.dataset.customerType === activeType;
            option.setAttribute('aria-checked', String(selected));
            option.tabIndex = selected ? 0 : -1;
            option.classList.toggle('is-active', selected);
        });
    }

    function setActiveType(type, { updateUrl = true } = {}) {
        activeType = allowedTypes.has(type) ? type : 'all';
        updateTypeOptions();
        if (updateUrl) updateTypeUrl(activeType);
        applyFilter();
    }

    function updateTypeCounts() {
        const counts = {
            all: allCustomers.length,
            registered: allCustomers.filter((customer) => customer.type === 'registered').length,
            guest: allCustomers.filter((customer) => customer.type === 'guest').length,
        };
        typeCounts.forEach((count) => {
            count.textContent = `(${counts[count.dataset.customerTypeCount] || 0})`;
        });
    }

    function formatCurrency(n) {
        const value = Number(n) || 0;
        return `\u20b1${value.toLocaleString(undefined, { maximumFractionDigits: 0 })}`;
    }

    function formatDate(dateStr) {
        if (!dateStr) return '—';
        const d = new Date(dateStr + 'T00:00:00');
        if (Number.isNaN(d.getTime())) return dateStr;
        return d.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }

    // Small helper for building an element with a class + text content in
    // one line, since almost every cell/row piece below is just that.
    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = text;
        return node;
    }

    function setLoading(isLoading) {
        page.classList.toggle('is-loading', isLoading);
    }

    function setError(show) {
        if (errorEl) errorEl.hidden = !show;
    }

    // ---------- Table rendering ----------
    // Built entirely with createElement/textContent rather than innerHTML
    // template strings. This is an admin-only view, but every field here
    // (name, email, phone) is still raw customer-entered data, so there's
    // no HTML-injection sink left to reason about at all, regardless of
    // what a static scanner can or can't verify about escaping.

    function buildCustomerRow(c) {
        const tr = document.createElement('tr');
        tr.dataset.key = c.key;

        const typeLabel = c.type === 'registered' ? 'Registered' : 'Guest';
        const typeClass = c.type === 'registered' ? 'type-registered' : 'type-guest';

        // Rank
        const rankTd = el('td', 'col-rank', String(Number(c.rank) || 0));
        rankTd.setAttribute('data-label', '#');
        tr.appendChild(rankTd);

        // Customer (name)
        const nameTd = document.createElement('td');
        nameTd.setAttribute('data-label', 'Customer');
        const nameCell = el('div', 'customer-name-cell');
        nameCell.appendChild(el('span', 'name', c.name));
        nameTd.appendChild(nameCell);
        tr.appendChild(nameTd);

        // Contact (email / phone)
        const contactTd = document.createElement('td');
        contactTd.setAttribute('data-label', 'Contact');
        const contactCell = el('div', 'customer-contact-cell');
        if (c.email) contactCell.appendChild(el('span', null, c.email));
        if (c.phone) contactCell.appendChild(el('span', null, c.phone));
        if (!c.email && !c.phone) contactCell.appendChild(el('span', null, '—'));
        contactTd.appendChild(contactCell);
        tr.appendChild(contactTd);

        // Bookings count
        const bookingsTd = el('td', 'col-num', c.bookings_count.toLocaleString());
        bookingsTd.setAttribute('data-label', 'Bookings');
        tr.appendChild(bookingsTd);

        // Total spent
        const spentTd = el('td', 'col-num', formatCurrency(c.total_spent));
        spentTd.setAttribute('data-label', 'Total Spent');
        tr.appendChild(spentTd);

        // Last booking date
        const lastBookingTd = el('td', null, formatDate(c.last_booking_date));
        lastBookingTd.setAttribute('data-label', 'Last Booking');
        tr.appendChild(lastBookingTd);

        // Type pill
        const typeTd = document.createElement('td');
        typeTd.className = 'col-type';
        typeTd.setAttribute('data-label', 'Type');
        typeTd.appendChild(el('span', `customer-type-pill ${typeClass}`, typeLabel));
        tr.appendChild(typeTd);

        tr.addEventListener('click', () => openCustomerModal(c));
        return tr;
    }

    function renderTable(customers) {
        tableBody.innerHTML = '';

        if (!customers.length) {
            customersTable.hidden = true;
            emptyEl.hidden = false;
            return;
        }
        customersTable.hidden = false;
        emptyEl.hidden = true;

        customers.forEach((c, index) => {
            tableBody.appendChild(buildCustomerRow({ ...c, rank: index + 1 }));
        });
    }

    function applyFilter() {
        const q = (searchInput.value || '').trim().toLowerCase();
        const filtered = allCustomers.filter((c) => {
            const matchesType = activeType === 'all' || c.type === activeType;
            const matchesSearch = !q || (c.name || '').toLowerCase().includes(q)
                || (c.email || '').toLowerCase().includes(q)
                || (c.phone || '').toLowerCase().includes(q);
            return matchesType && matchesSearch;
        });
        if (!filtered.length) {
            const typeName = activeType === 'guest' ? 'guest' : activeType === 'registered' ? 'registered' : 'customer';
            emptyMessage.textContent = q
                ? `No ${typeName} customers match your search.`
                : `No ${typeName} customers found.`;
        }
        renderTable(filtered);
    }

    function clearCustomerHighlight() {
        if (highlightTimer !== null) window.clearTimeout(highlightTimer);
        if (highlightClickHandler) document.removeEventListener('click', highlightClickHandler);
        highlightedRow?.classList.remove('is-highlighted');
        highlightedRow = null;
        highlightTimer = null;
        highlightClickHandler = null;
    }

    function highlightCustomerFromUrl() {
        const highlightValues = new URLSearchParams(window.location.search).getAll('highlight');
        if (highlightValues.length !== 1) return;

        const highlightValue = highlightValues[0];
        const highlightMatch = /^(user|booking)-[0-9]{1,12}$/.exec(highlightValue);
        if (!highlightMatch || highlightMatch[0] !== highlightValue) return;

        searchInput.value = '';
        activeType = 'all';
        updateTypeOptions();
        updateTypeUrl('all');
        applyFilter();

        const [, kind, id] = highlightValue.match(/^(user|booking)-([0-9]{1,12})$/);
        const customer = allCustomers.find((item) => {
            if (kind === 'user') return item.key === `user-${id}`;
            return item.type === 'guest'
                && Array.isArray(item.bookings)
                && item.bookings.some((booking) => String(booking.id) === id);
        });
        if (!customer) return;

        const row = Array.from(tableBody.children).find((item) => item.dataset.key === customer.key);
        if (!row) return;

        highlightedRow = row;
        row.classList.add('is-highlighted');
        const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        row.scrollIntoView({
            behavior: prefersReducedMotion ? 'auto' : 'smooth',
            block: 'center',
            inline: 'nearest',
        });

        highlightClickHandler = clearCustomerHighlight;
        document.addEventListener('click', highlightClickHandler, { once: true });
        highlightTimer = window.setTimeout(clearCustomerHighlight, 4000);
    }

    // ---------- Booking history modal ----------

    function buildBookingRow(b) {
        const statusClass = b.status === 'paid' ? 'status-paid'
            : b.status === 'cancelled' ? 'status-cancelled'
            : 'status-pending';
        const statusLabel = b.status.charAt(0).toUpperCase() + b.status.slice(1);

        const row = el('button', 'customer-booking-row', null);
        row.type = 'button';
        row.setAttribute('aria-label', `View booking for ${b.court || 'court'} on ${b.date || 'date'}`);
        row.addEventListener('click', () => openBookingDetails(b, row));

        const main = el('div', 'customer-booking-main');
        main.appendChild(el('span', 'customer-booking-court', b.court));
        const datetime = el('span', 'customer-booking-datetime');
        datetime.append(`${b.date} \u00b7 ${b.time}`);
        main.appendChild(datetime);
        row.appendChild(main);

        const side = el('div', 'customer-booking-side');
        side.appendChild(el('span', 'customer-booking-amount', formatCurrency(b.amount)));
        side.appendChild(el('span', `status ${statusClass}`, statusLabel));
        row.appendChild(side);

        return row;
    }

    function openCustomerModal(customer) {
        modalLabel.textContent = `${customer.name} — Bookings`;
        modalList.textContent = '';

        customer.bookings.forEach((b) => {
            modalList.appendChild(buildBookingRow(b));
        });

        modal.hidden = false;
        modal.setAttribute('aria-hidden', 'false');
        document.body.style.overflow = 'hidden';
    }

    function closeCustomerModal() {
        closeBookingDetails(false);
        modal.hidden = true;
        modal.setAttribute('aria-hidden', 'true');
        document.body.style.overflow = '';
    }

    function appendDetailRow(section, label, value, className = '') {
        if (value === null || value === undefined || value === '') return;
        const row = el('div', `customer-detail-row ${className}`.trim());
        row.appendChild(el('span', 'customer-detail-label', label));
        if (value instanceof Node) row.appendChild(value);
        else row.appendChild(el('span', 'customer-detail-value', String(value)));
        section.appendChild(row);
    }

    function addDetailsSection(container, title) {
        const section = el('section', 'customer-detail-section');
        section.appendChild(el('h4', 'customer-detail-heading', title));
        container.appendChild(section);
        return section;
    }

    function formatTimestamp(value) {
        if (!value) return '';
        const date = new Date(value);
        return Number.isNaN(date.getTime())
            ? String(value)
            : date.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' });
    }

    function formatPaymentMethod(value) {
        if (!value) return '';
        return String(value).toLowerCase() === 'qrph' ? 'QR Ph' : String(value);
    }

    function formatSchedule(slot) {
        if (!slot) return '';
        const date = slot.date ? formatDate(slot.date) : '';
        const start = slot.start_time ? String(slot.start_time).slice(0, 5) : '';
        const end = slot.end_time ? String(slot.end_time).slice(0, 5) : '';
        return [date, [start, end].filter(Boolean).join('–')].filter(Boolean).join(' · ');
    }

    function formatHistorySchedule(schedule) {
        if (!schedule) return '';
        const date = schedule.date ? formatDate(schedule.date) : '';
        const start = schedule.start_time ? String(schedule.start_time).slice(0, 5) : '';
        const end = schedule.end_time ? String(schedule.end_time).slice(0, 5) : '';
        return [date, [start, end].filter(Boolean).join('–')].filter(Boolean).join(' · ');
    }

    function renderDetailsSkeleton() {
        detailsContent.textContent = '';
        const skeleton = el('div', 'customer-booking-details-skeleton');
        for (let index = 0; index < 6; index += 1) {
            skeleton.appendChild(el('span', 'skeleton'));
        }
        detailsContent.appendChild(skeleton);
    }

    function renderQr(container, qr) {
        if (!qr || typeof qr !== 'object') return;
        let imageSource = '';
        if (typeof qr.image_data === 'string' && /^data:image\/svg\+xml;base64,[A-Za-z0-9+/=]+$/.test(qr.image_data)) {
            imageSource = qr.image_data;
        } else if (typeof qr.image_url === 'string') {
            try {
                if (new URL(qr.image_url).protocol === 'https:') imageSource = qr.image_url;
            } catch (_) {
                return;
            }
        }
        if (!imageSource) return;

        const section = addDetailsSection(container, 'QR');
        const wrapper = el('div', 'customer-booking-qr');
        wrapper.appendChild(el('p', 'customer-booking-qr-label', qr.label || ''));
        const image = document.createElement('img');
        image.src = imageSource;
        image.alt = qr.label || '';
        wrapper.appendChild(image);
        section.appendChild(wrapper);
        if (qr.expires_at) appendDetailRow(section, 'Expires', formatTimestamp(qr.expires_at));
    }

    function renderBookingDetails(booking) {
        detailsContent.textContent = '';

        const scheduleSection = addDetailsSection(detailsContent, 'Schedule');
        appendDetailRow(scheduleSection, 'Court', booking.court);
        if (Array.isArray(booking.slots)) {
            const schedules = el('div', 'customer-detail-value customer-detail-schedules');
            booking.slots.forEach((slot) => {
                const formatted = formatSchedule(slot);
                if (formatted) schedules.appendChild(el('span', null, formatted));
            });
            if (schedules.childElementCount) appendDetailRow(scheduleSection, 'Date and time', schedules);
        }
        if (Number.isFinite(Number(booking.duration_minutes)) && booking.duration_minutes > 0) {
            const hours = Math.floor(booking.duration_minutes / 60);
            const minutes = booking.duration_minutes % 60;
            const duration = [hours ? `${hours} hr${hours === 1 ? '' : 's'}` : '', minutes ? `${minutes} min` : '']
                .filter(Boolean)
                .join(' ');
            appendDetailRow(scheduleSection, 'Duration', duration);
        }
        if (booking.status) {
            const statusClass = booking.status === 'paid' ? 'status-paid'
                : booking.status === 'cancelled' ? 'status-cancelled'
                : 'status-pending';
            const status = el('span', `customer-detail-value status ${statusClass}`, booking.status);
            const statusValue = document.createElement('div');
            statusValue.className = 'customer-detail-status';
            statusValue.appendChild(status);
            if (booking.status === 'pending' && booking.hold_expires_at) {
                statusValue.appendChild(el('span', 'customer-detail-hold', `Hold expires ${formatTimestamp(booking.hold_expires_at)}`));
            }
            appendDetailRow(scheduleSection, 'Status', statusValue);
        }
        appendDetailRow(scheduleSection, 'Source', booking.source === 'walk_in' ? 'Walk-in' : (booking.source || 'Online'));
        appendDetailRow(scheduleSection, 'Created', formatTimestamp(booking.created_at));

        const paymentSection = addDetailsSection(detailsContent, 'Payment');
        appendDetailRow(paymentSection, 'Payment status', booking.payment_status);
        appendDetailRow(paymentSection, 'Method', formatPaymentMethod(booking.payment_method));
        if (showFinancials) {
            appendDetailRow(paymentSection, 'Reference', booking.payment_reference);
            if (booking.amount !== null && booking.amount !== undefined) {
                appendDetailRow(paymentSection, 'Amount', formatCurrency(booking.amount));
            }
        }
        renderQr(detailsContent, booking.qr);

        if (Array.isArray(booking.equipment) && booking.equipment.length) {
            const equipmentSection = addDetailsSection(detailsContent, 'Equipment');
            const equipmentList = el('div', 'customer-detail-value customer-detail-schedules');
            booking.equipment.forEach((item) => {
                if (item && item.name) {
                    equipmentList.appendChild(el('span', null, `${item.name}${item.quantity ? ` × ${item.quantity}` : ''}`));
                }
            });
            if (equipmentList.childElementCount) appendDetailRow(equipmentSection, 'Rented', equipmentList);
            else equipmentSection.remove();
        }

        if (booking.notes) {
            const notesSection = addDetailsSection(detailsContent, 'Notes');
            appendDetailRow(notesSection, 'Booking notes', booking.notes, 'customer-detail-notes');
        }

        if (Array.isArray(booking.schedule_history) && booking.schedule_history.length) {
            const historySection = addDetailsSection(detailsContent, 'Schedule history');
            booking.schedule_history.forEach((entry) => {
                const item = el('article', 'customer-schedule-history-item');
                const eventLabel = entry.event === 'created' ? 'Created by admin'
                    : entry.event === 'rescheduled' ? 'Rescheduled'
                    : 'Schedule override';
                item.appendChild(el('strong', null, eventLabel));
                const when = formatTimestamp(entry.occurred_at);
                if (when) item.appendChild(el('span', 'customer-schedule-history-meta', when));
                if (entry.actor) item.appendChild(el('span', 'customer-schedule-history-meta', entry.actor));
                const oldSchedule = formatHistorySchedule(entry.old);
                const newSchedule = formatHistorySchedule(entry.new);
                if (oldSchedule || newSchedule) {
                    const change = oldSchedule && newSchedule
                        ? `${oldSchedule} → ${newSchedule}`
                        : oldSchedule || newSchedule;
                    item.appendChild(el('p', 'customer-schedule-history-change', change));
                }
                historySection.appendChild(item);
            });
            historySection.appendChild(el('p', 'customer-schedule-history-note', 'Based on logged changes.'));
        }
    }

    function focusableDetailsElements() {
        return Array.from(detailsModal.querySelectorAll('button:not([disabled]), a[href], input:not([disabled]), [tabindex]:not([tabindex="-1"])'))
            .filter((element) => !element.hidden && element.getAttribute('aria-hidden') !== 'true');
    }

    function closeBookingDetails(restoreFocus = true) {
        if (!detailsModal || detailsModal.hidden) return;
        detailsRequestId += 1;
        detailsAbortController?.abort();
        detailsAbortController = null;
        detailsModal.hidden = true;
        detailsModal.setAttribute('aria-hidden', 'true');
        modal.setAttribute('aria-modal', 'true');
        if (restoreFocus && detailsOpener) detailsOpener.focus();
        detailsOpener = null;
    }

    async function openBookingDetails(booking, opener) {
        if (!bookingDetailsUrlTemplate) return;
        detailsAbortController?.abort();
        detailsAbortController = new AbortController();
        const requestId = ++detailsRequestId;
        detailsOpener = opener;
        detailsModalLabel.textContent = `Booking #${booking.id}`;
        detailsModal.hidden = false;
        detailsModal.setAttribute('aria-hidden', 'false');
        modal.setAttribute('aria-modal', 'false');
        detailsContent.setAttribute('aria-busy', 'true');
        renderDetailsSkeleton();
        detailsModalClose.focus();

        try {
            const url = bookingDetailsUrlTemplate.replace('__BOOKING__', encodeURIComponent(String(booking.id)));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: detailsAbortController.signal,
            });
            if (!response.ok) throw new Error(`Failed to load booking details (${response.status})`);
            const data = await response.json();
            if (requestId !== detailsRequestId) return;
            if (!data.booking || typeof data.booking !== 'object') throw new Error('Booking details response was invalid.');
            renderBookingDetails(data.booking);
        } catch (error) {
            if (requestId !== detailsRequestId || error.name === 'AbortError') return;
            detailsContent.textContent = '';
            if (typeof window.showToast === 'function') window.showToast('Could not load booking details.', 'error');
            else console.error(error);
        } finally {
            if (requestId === detailsRequestId) detailsContent.setAttribute('aria-busy', 'false');
        }
    }

    document.addEventListener('keydown', (event) => {
        if (!detailsModal || detailsModal.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopImmediatePropagation();
            closeBookingDetails();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = focusableDetailsElements();
        if (!focusable.length) {
            event.preventDefault();
            detailsContent.focus();
            return;
        }
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (!detailsModal.contains(document.activeElement)) {
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
        } else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }, true);

    detailsModalClose?.addEventListener('click', () => closeBookingDetails());
    detailsModal?.addEventListener('click', (event) => {
        if (event.target === detailsModal) closeBookingDetails();
    });

    if (modalClose) modalClose.addEventListener('click', closeCustomerModal);
    if (modal) {
        modal.addEventListener('click', (e) => {
            if (e.target === modal) closeCustomerModal();
        });
    }
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && modal && !modal.hidden) closeCustomerModal();
    });

    if (searchInput) {
        searchInput.addEventListener('input', applyFilter);
    }

    typeOptions.forEach((option) => {
        option.addEventListener('click', () => setActiveType(option.dataset.customerType));
        option.addEventListener('keydown', (event) => {
            const currentIndex = typeOptions.indexOf(option);
            let nextIndex = null;
            if (event.key === 'ArrowRight' || event.key === 'ArrowDown') nextIndex = (currentIndex + 1) % typeOptions.length;
            if (event.key === 'ArrowLeft' || event.key === 'ArrowUp') nextIndex = (currentIndex - 1 + typeOptions.length) % typeOptions.length;
            if (event.key === 'Home') nextIndex = 0;
            if (event.key === 'End') nextIndex = typeOptions.length - 1;
            if (nextIndex === null) return;
            event.preventDefault();
            setActiveType(typeOptions[nextIndex].dataset.customerType);
            typeOptions[nextIndex].focus();
        });
    });
    clearFiltersButton?.addEventListener('click', () => {
        searchInput.value = '';
        setActiveType('all');
        typeOptions.find((option) => option.dataset.customerType === 'all')?.focus();
    });

    updateTypeOptions();
    if (urlType && !allowedTypes.has(urlType)) updateTypeUrl('all');

    // ---------- Load ----------

    async function loadCustomers() {
        setError(false);
        setLoading(true);
        try {
            const res = await fetch(customersUrl, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error(`Failed to load customers (${res.status})`);
            const data = await res.json();
            allCustomers = data.customers || [];
            updateTypeCounts();
            applyFilter();
            highlightCustomerFromUrl();
        } catch (err) {
            console.error(err);
            setError(true);
        } finally {
            setLoading(false);
        }
    }

    loadCustomers();
});
