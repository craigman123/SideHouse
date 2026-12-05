(function () {
    const root = document.querySelector('.my-bookings-page');
    const listView = document.getElementById('myBookingListView');
    const calendarView = document.getElementById('myBookingCalendarView');
    const calendarViewButtons = document.querySelectorAll('[data-calendar-view]');
    const rangeButtons = document.querySelectorAll('[data-calendar-nav]');
    const monthInput = document.getElementById('myBookingsMonthInput');
    const weekInput = document.getElementById('myBookingsWeekInput');
    const grid = document.getElementById('myBookingsCalendarGrid');

    if (!root || !listView || !calendarView || !grid) return;

    let bookings = [];
    let calendarRequestSequence = 0;
    let calendarRequestController = null;
    const viewButtons = root.querySelectorAll('[data-bookings-view]');
    const calendarViews = root.querySelector('.my-bookings-calendar-views');
    const today = calendarView.dataset.calendarToday || '';
    const venueTime = (new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Manila',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    })).formatToParts(new Date());
    const venueNowMinutes = Number(venueTime.find((part) => part.type === 'hour')?.value || 0) * 60
        + Number(venueTime.find((part) => part.type === 'minute')?.value || 0);
    const detailsOverlay = document.getElementById('bookingDetailsOverlay');
    const detailsPanel = detailsOverlay?.querySelector('.booking-details-panel');
    const detailsClose = document.getElementById('bookingDetailsClose');
    const detailsLoading = document.getElementById('bookingDetailsLoading');
    const detailsError = document.getElementById('bookingDetailsError');
    const detailsContent = document.getElementById('bookingDetailsContent');
    const detailsQr = document.getElementById('bookingDetailsQr');
    const detailsQrPlaceholder = document.getElementById('bookingDetailsQrPlaceholder');
    const detailsActions = document.getElementById('bookingDetailsActions');
    const calendarMoveHint = document.getElementById('myBookingsCalendarMoveHint');
    const actionModal = document.getElementById('bookingActionModal');
    const actionDialog = actionModal?.querySelector('.booking-action-modal');
    const actionModalTitle = document.getElementById('bookingActionModalTitle');
    const actionModalMessage = document.getElementById('bookingActionModalMessage');
    const actionModalError = document.getElementById('bookingActionModalError');
    const actionModalClose = document.getElementById('bookingActionModalClose');
    const actionModalCancel = document.getElementById('bookingActionModalCancel');
    const actionModalConfirm = document.getElementById('bookingActionModalConfirm');
    let detailsRequest = null;
    let loadedBookingId = null;
    let detailsOpener = null;
    let activeDetails = null;
    let moveBooking = null;
    let interactionBusy = false;
    let interactionLabel = '';
    let actionModalState = null;
    let modalOpener = null;
    let bookingDrag = null;
    let dragDropPending = false;
    let suppressedDragClickId = null;
    let suppressedDragClickTimer = null;
    const pointerDraggingSupported = typeof window.PointerEvent === 'function'
        && typeof window.matchMedia === 'function'
        && !window.matchMedia('(pointer: coarse)').matches;
    const touchDraggingSupported = 'ontouchstart' in window
        || (typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches);

    const pad = (value) => String(value).padStart(2, '0');
    const toDateValue = (date) => `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
    const parseDate = (value) => new Date(`${value}T00:00:00`);
    const addDays = (date, amount) => {
        const result = new Date(date.getTime());
        result.setDate(result.getDate() + amount);
        return result;
    };
    const toMinutes = (value) => {
        const [hours, minutes] = String(value || '00:00').split(':').map(Number);
        return (hours * 60) + minutes;
    };
    const formatHour = (hour) => {
        const displayHour = hour % 24;
        const suffix = displayHour >= 12 ? 'PM' : 'AM';
        const clock = displayHour % 12 || 12;
        return `${clock} ${suffix}`;
    };
    const formatCurrency = (amount) => new Intl.NumberFormat('en-PH', {
        style: 'currency',
        currency: 'PHP',
    }).format(Number(amount) || 0);
    const formatClock = (value) => {
        const [hours, minutes] = String(value || '').split(':').map(Number);
        if (!Number.isFinite(hours) || !Number.isFinite(minutes)) return String(value || '');
        return new Date(2000, 0, 1, hours, minutes).toLocaleTimeString('en-US', {
            hour: 'numeric',
            minute: '2-digit',
        });
    };
    const formatDuration = (value) => {
        const minutes = Math.max(0, Number(value) || 0);
        const hours = Math.floor(minutes / 60);
        const remainder = minutes % 60;
        return [
            hours ? `${hours} hour${hours === 1 ? '' : 's'}` : '',
            remainder ? `${remainder} minute${remainder === 1 ? '' : 's'}` : '',
        ].filter(Boolean).join(' ') || '0 minutes';
    };
    const formatDate = (value) => {
        const date = parseDate(String(value || ''));
        return Number.isNaN(date.getTime())
            ? String(value || '')
            : date.toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
    };
    const isUpcomingBooking = (details) => {
        const status = String(details.status || '').toLowerCase();
        if (!['pending', 'paid', 'confirmed'].includes(status)) return false;
        const date = String(details.date || '').slice(0, 10);
        const start = toMinutes(details.start_time);
        return date > today || (date === today && start > venueNowMinutes);
    };
    const isUpcomingCalendarBooking = (booking) => isUpcomingBooking({
        date: booking.date,
        start_time: booking.start,
        status: booking.status,
    });
    const setDetailsState = (state) => {
        if (!detailsPanel) return;
        detailsLoading.hidden = state !== 'loading';
        detailsError.hidden = state !== 'error';
        detailsContent.hidden = state !== 'content';
        detailsPanel.setAttribute('aria-busy', String(state === 'loading'));
    };
    const fillDetails = (details) => {
        activeDetails = details;
        const values = {
            bookingDetailsCode: details.booking_code,
            bookingDetailsCourt: details.court,
            bookingDetailsDateTime: `${formatDate(details.date)} · ${formatClock(details.start_time)}–${formatClock(details.end_time)}`,
            bookingDetailsDuration: formatDuration(details.duration_minutes),
            bookingDetailsAmount: formatCurrency(details.amount),
            bookingDetailsGiven: formatCurrency(details.given_used),
            bookingDetailsReserved: formatCurrency(details.reserved_used),
            bookingDetailsCash: formatCurrency(details.cash_paid),
            bookingDetailsTotal: formatCurrency(details.total_paid),
            bookingDetailsPaymentMethod: details.payment_method
                ? String(details.payment_method).toUpperCase()
                : 'Not available',
            bookingDetailsPaymentReference: details.payment_reference ?? 'Not available',
            bookingDetailsCreated: details.created_at
                ? new Date(details.created_at).toLocaleString()
                : 'Not available',
        };
        Object.entries(values).forEach(([id, value]) => {
            const element = document.getElementById(id);
            if (element) element.textContent = String(value ?? 'Not available');
        });

        const status = document.getElementById('bookingDetailsStatus');
        const safeStatus = String(details.status || 'unknown').replace(/[^a-z0-9_-]/gi, '');
        status.textContent = String(details.status || 'Unknown');
        status.className = `booking-details-status status-${safeStatus}`;
        renderDetailsActions(details);

        detailsQr.hidden = true;
        detailsQr.removeAttribute('src');
        detailsQrPlaceholder.hidden = true;
        const qrSource = typeof details.qr_image_data === 'string' ? details.qr_image_data : '';
        const isSafeImage = qrSource.startsWith('data:image/svg+xml;base64,')
            || /^https?:\/\//i.test(qrSource);
        if (!isSafeImage) {
            detailsQrPlaceholder.hidden = false;
            return;
        }

        detailsQr.onerror = () => {
            detailsQr.hidden = true;
            detailsQrPlaceholder.hidden = false;
        };
        detailsQr.onload = () => {
            detailsQr.hidden = false;
            detailsQrPlaceholder.hidden = true;
        };
        detailsQr.src = qrSource;
    };
    const closeDetails = () => {
        if (!detailsOverlay || detailsOverlay.hidden || interactionBusy || (actionModal && !actionModal.hidden)) return;
        detailsRequest?.controller.abort();
        detailsRequest = null;
        loadedBookingId = null;
        activeDetails = null;
        detailsOverlay.hidden = true;
        document.body.classList.remove('booking-details-open');
        setDetailsState('loading');
        if (detailsOpener?.isConnected) detailsOpener.focus();
        detailsOpener = null;
    };
    const openDetails = async (bookingId, opener, allowWhileBusy = false) => {
        if (!detailsOverlay || !detailsPanel || !bookingId
            || (interactionBusy && !allowWhileBusy)
            || (actionModal && !actionModal.hidden)) return;
        const id = String(bookingId);
        if (detailsRequest?.id === id || (loadedBookingId === id && !detailsOverlay.hidden)) return;
        detailsRequest?.controller.abort();
        detailsRequest = null;
        loadedBookingId = null;
        detailsOpener = opener || document.activeElement;
        detailsOverlay.hidden = false;
        document.body.classList.add('booking-details-open');
        setDetailsState('loading');
        detailsClose?.focus();

        const controller = new AbortController();
        const request = { id, controller };
        detailsRequest = request;
        try {
            const url = detailsOverlay.dataset.detailsUrl.replace(':id', encodeURIComponent(id));
            const response = await fetch(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            let details;
            try {
                details = await response.json();
            } catch {
                throw new Error('Booking details response was not valid JSON.');
            }
            if (!response.ok) throw new Error('Booking details request failed.');
            if (detailsRequest !== request) return;
            fillDetails({ ...details, id });
            loadedBookingId = id;
            setDetailsState('content');
        } catch (error) {
            if (error.name === 'AbortError' || detailsRequest !== request) return;
            activeDetails = null;
            detailsActions?.replaceChildren();
            setDetailsState('error');
        } finally {
            if (detailsRequest === request) detailsRequest = null;
        }
    };
    const startOfWeek = (date) => addDays(date, -date.getDay());
    const visibleRange = () => {
        if (monthInput.hidden) {
            const weekStart = startOfWeek(parseDate(weekInput.value));
            return { start: weekStart, count: 7, label: 'week' };
        }
        const [year, month] = monthInput.value.split('-').map(Number);
        return { start: new Date(year, month - 1, 1), count: new Date(year, month, 0).getDate(), label: 'month' };
    };

    const currentDate = today || toDateValue(new Date());
    monthInput.value = currentDate.slice(0, 7);
    weekInput.value = currentDate;

    const make = (tag, className, text) => {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    };

    const showToast = (message, type = 'success') => {
        if (typeof window.showToast === 'function') {
            window.showToast(message, type);
            return;
        }

        const container = document.getElementById('toastContainer');
        if (!container) return;
        const toast = make('div', `booking-calendar-toast${type === 'error' ? ' is-error' : ''}`, message);
        toast.setAttribute('role', type === 'error' ? 'alert' : 'status');
        container.append(toast);
        window.setTimeout(() => toast.remove(), 4500);
    };

    const renderDetailsActions = (details) => {
        if (!detailsActions) return;
        detailsActions.replaceChildren();
        if (!isUpcomingBooking(details)) return;

        const controls = make('div', 'booking-action-controls');
        const addButton = (label, className, handler) => {
            const button = make('button', `booking-action-button ${className}`, label);
            button.type = 'button';
            button.disabled = interactionBusy || (actionModal && !actionModal.hidden);
            button.addEventListener('click', handler);
            controls.append(button);
        };

        if (interactionBusy) {
            const loading = make('p', 'booking-action-hint', interactionLabel || 'Please wait…');
            loading.setAttribute('aria-live', 'polite');
            detailsActions.append(loading);
        }
        addButton('Cancel', 'booking-action-button-danger', () => startCancellation(details));
        detailsActions.append(controls);
    };

    const setInteractionBusy = (busy, label = '') => {
        interactionBusy = busy;
        interactionLabel = busy ? label : '';
        const pageControlsDisabled = busy || Boolean(actionModal && !actionModal.hidden);
        if (detailsClose) detailsClose.disabled = pageControlsDisabled;
        root.querySelectorAll('[data-bookings-view], [data-calendar-view], [data-calendar-nav]')
            .forEach((button) => { button.disabled = pageControlsDisabled; });
        monthInput.disabled = pageControlsDisabled;
        weekInput.disabled = pageControlsDisabled;
        if (activeDetails) renderDetailsActions(activeDetails);
        actionDialog?.setAttribute('aria-busy', String(busy));
        if (actionModalClose) actionModalClose.disabled = busy;
        if (actionModalCancel) actionModalCancel.disabled = busy;
        if (actionModalConfirm) {
            actionModalConfirm.disabled = busy;
            actionModalConfirm.textContent = busy
                ? (actionModalState?.busyText || 'Please wait…')
                : (actionModalState?.confirmText || 'Confirm');
        }
    };

    const setMoveHint = (message, isError = false) => {
        if (!calendarMoveHint) return;
        calendarMoveHint.textContent = message;
        calendarMoveHint.hidden = !message;
        calendarMoveHint.classList.toggle('is-error', Boolean(message && isError));
    };

    const showActionModal = (state) => {
        if (!actionModal) return;
        actionModalState = state;
        modalOpener = document.activeElement;
        actionModalTitle.textContent = state.title;
        actionModalMessage.textContent = state.message;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        actionModalConfirm.textContent = state.confirmText;
        actionModal.hidden = false;
        setInteractionBusy(false);
        actionModalConfirm.focus();
    };

    const closeActionModal = () => {
        if (!actionModal || actionModal.hidden || interactionBusy) return;
        const wasReschedule = actionModalState?.kind === 'reschedule';
        actionModal.hidden = true;
        actionModalState = null;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        if (wasReschedule) {
            moveBooking = null;
            setMoveHint('');
        }
        setInteractionBusy(false);
        if (modalOpener?.isConnected) modalOpener.focus();
        modalOpener = null;
    };

    const postJson = async (dataKey, bookingId, payload) => {
        const template = detailsOverlay.dataset[dataKey];
        const url = template.replace(':id', encodeURIComponent(String(bookingId)));
        const csrfToken = detailsOverlay.dataset.csrfToken
            || document.querySelector('meta[name="csrf-token"]')?.content
            || '';
        const headers = {
            Accept: 'application/json',
            'X-CSRF-TOKEN': csrfToken,
        };
        const options = {
            method: 'POST',
            credentials: 'same-origin',
            headers,
        };
        if (payload !== null) {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }

        const response = await fetch(url, options);
        let responseData;
        try {
            responseData = await response.json();
        } catch {
            throw new Error('The server response was not valid JSON.');
        }
        if (!response.ok) {
            const error = new Error(responseData.message || 'The request could not be completed.');
            error.code = String(responseData.code || '');
            error.status = response.status;
            throw error;
        }
        return responseData;
    };

    const updateCreditBalance = (data) => {
        const given = Number(data.given_balance) || 0;
        const reserved = Number(data.reserved_balance) || 0;
        const total = given + reserved;
        const formatted = formatCurrency(total);
        document.querySelectorAll([
            '[data-credit-balance-value]',
            '[data-credit-balance]',
            '#userCreditBalance',
            '#creditBalance',
            '#user-credit-balance',
            '#credit-balance',
        ].join(',')).forEach((element) => {
            element.textContent = formatted;
        });
        window.dispatchEvent(new CustomEvent('sidehouse:credit-balance-updated', {
            detail: {
                given_balance: given,
                reserved_balance: reserved,
                balance: total,
            },
        }));
    };

    const formatListDate = (value) => {
        const dateValue = String(value || '').slice(0, 10);
        const date = parseDate(dateValue);
        return Number.isNaN(date.getTime())
            ? dateValue
            : date.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric' });
    };
    const normalizeClock = (value, fallback) => {
        const clock = String(value || '').match(/(?:T|\s)(\d{2}:\d{2})/);
        return clock ? clock[1] : String(value || fallback).slice(0, 5);
    };

    const updateListRowMoved = (bookingId, target, preview, responseData) => {
        const row = Array.from(listView.querySelectorAll('[data-booking-id]'))
            .find((item) => item.dataset.bookingId === String(bookingId));
        if (!row) return;
        const updatedBooking = responseData.booking && typeof responseData.booking === 'object'
            ? responseData.booking
            : {};
        const date = String(updatedBooking.date || preview.new_date || target.date).slice(0, 10);
        const start = normalizeClock(updatedBooking.start_time || preview.new_start_time, target.start_time);
        const duration = Number(activeDetails?.duration_minutes) || 0;
        const endAt = toMinutes(start) + duration;
        const computedEnd = `${pad(Math.floor((endAt % 1440) / 60))}:${pad(endAt % 60)}`;
        const end = normalizeClock(updatedBooking.end_time || preview.new_end_time, computedEnd);
        const cells = row.querySelectorAll('td');
        if (cells[1]) cells[1].textContent = formatListDate(date);
        if (cells[2]) cells[2].textContent = `${formatClock(start)} – ${formatClock(end)}`;
        row.dataset.booking = `${cells[0]?.textContent.trim() || 'Court'} · ${formatListDate(date)}, ${formatClock(start)}`;
    };

    const updateListRowCancelled = (bookingId) => {
        const row = Array.from(listView.querySelectorAll('[data-booking-id]'))
            .find((item) => item.dataset.bookingId === String(bookingId));
        if (!row) return;
        row.classList.remove('booking-row-confirmed', 'booking-row-paid', 'booking-row-pending');
        row.classList.add('booking-row-cancelled');
        const cells = row.querySelectorAll('td');
        const status = cells[5]?.querySelector('.status');
        if (status) {
            status.className = 'status status-cancelled';
            status.textContent = 'Cancelled';
        }
        const actions = cells[6];
        if (actions) actions.replaceChildren(make('span', 'cell-muted', '—'));
    };

    const refreshBookingViews = async (bookingId) => {
        await loadCalendarRange();
        if (!detailsOverlay.hidden) {
            loadedBookingId = null;
            await openDetails(bookingId, detailsOpener, true);
        }
    };

    const setRangeInput = (view) => {
        const isWeek = view === 'week';
        monthInput.hidden = isWeek;
        weekInput.hidden = !isWeek;
        calendarViewButtons.forEach((button) => {
            const active = button.dataset.calendarView === view;
            button.classList.toggle('is-active', active);
            button.setAttribute('aria-pressed', String(active));
        });
        loadCalendarRange();
    };

    const renderCalendar = () => {
        const range = visibleRange();
        const dates = Array.from({ length: range.count }, (_, index) => addDays(range.start, index));
        const dateValues = dates.map(toDateValue);
        const displayedBookings = bookings.filter((booking) => dateValues.includes(booking.date));
        const summary = document.getElementById('myBookingsCalendarSummary');
        const heading = document.getElementById('myBookingsCalendarHeading');
        const isWeek = range.label === 'week';
        const startHour = Math.min(6, ...bookings.map((booking) => Math.floor(toMinutes(booking.start) / 60)));
        const endHour = Math.max(24, ...bookings.map((booking) => Math.ceil((toMinutes(booking.end) || 1440) / 60)));
        const rowHeight = 64;
        const timeColumnWidth = isWeek ? 42 : 64;
        const dateColumnWidth = 90;
        const chartHeight = (endHour - startHour) * rowHeight;
        const visibleWidth = timeColumnWidth + (dates.length * dateColumnWidth);
        const hourLabels = Array.from({ length: endHour - startHour }, (_, index) => startHour + index);

        heading.textContent = isWeek
            ? `${dates[0].toLocaleDateString('en-US', { month: 'short', day: 'numeric' })} – ${dates[6].toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })}`
            : range.start.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        summary.textContent = `${displayedBookings.length} booking${displayedBookings.length === 1 ? '' : 's'} this ${range.label}.`;

        grid.replaceChildren();
        grid.className = `court-month-grid${isWeek ? ' court-week-grid' : ''}`;
        grid.style.width = isWeek ? '100%' : `${visibleWidth}px`;

        const header = make('div', 'court-month-header');
        header.style.cssText = isWeek
            ? `display:grid;grid-template-columns:${timeColumnWidth}px repeat(7,minmax(0,1fr));position:sticky;top:0;z-index:3;background:var(--surface-2);`
            : `display:flex;position:sticky;top:0;z-index:3;background:var(--surface-2);`;
        const corner = make('div', 'court-month-corner');
        corner.style.cssText = `flex:0 0 ${timeColumnWidth}px;width:${timeColumnWidth}px;border-right:1px solid var(--text-muted);`;
        header.append(corner);

        dates.forEach((date) => {
            const dateValue = toDateValue(date);
            const dateHeader = make('div', `court-month-date-header${dateValue === today ? ' is-today' : ''}`);
            if (!isWeek) {
                dateHeader.style.cssText = `flex:0 0 ${dateColumnWidth}px;width:${dateColumnWidth}px;`;
            }
            dateHeader.append(
                make('strong', '', String(date.getDate())),
                make('span', '', date.toLocaleDateString('en-US', { weekday: 'short' }))
            );
            dateHeader.setAttribute('aria-label', date.toLocaleDateString('en-US', {
                weekday: 'long', month: 'long', day: 'numeric', year: 'numeric',
            }));
            header.append(dateHeader);
        });
        grid.append(header);

        const body = make('div', `court-month-body${isWeek ? ' court-week-body' : ''}`);
        body.style.cssText = isWeek
            ? `position:relative;display:grid;width:100%;grid-template-columns:${timeColumnWidth}px repeat(7,minmax(0,1fr));`
            : 'position:relative;display:flex;';
        const timeColumn = make('div', 'court-month-time-col');
        timeColumn.style.cssText = `flex:0 0 ${timeColumnWidth}px;width:${timeColumnWidth}px;position:sticky;left:0;z-index:2;background:var(--surface);border-right:1px solid var(--text-muted);`;
        hourLabels.forEach((hour) => timeColumn.append(make('div', 'court-month-time-cell', formatHour(hour))));
        body.append(timeColumn);

        dates.forEach((date) => {
            const dateValue = toDateValue(date);
            const dateBookings = displayedBookings
                .filter((booking) => booking.date === dateValue)
                .map((booking) => {
                    const start = toMinutes(booking.start);
                    let end = toMinutes(booking.end);
                    if (end <= start) end += 1440;
                    return { booking, start, end: Math.min(end, 1440), lane: 0, laneCount: 1 };
                })
                .sort((a, b) => a.start - b.start);
            const laneEnds = [];
            dateBookings.forEach((item) => {
                let lane = laneEnds.findIndex((end) => end <= item.start);
                if (lane < 0) lane = laneEnds.length;
                item.lane = lane;
                laneEnds[lane] = item.end;
            });
            dateBookings.forEach((item) => { item.laneCount = Math.max(1, laneEnds.length); });
            dateBookings.forEach((item) => {
                item.isStacked = dateBookings.some((other) =>
                    other !== item && other.start < item.end && other.end > item.start
                );
            });

            const isPastDate = dateValue < today;
            const column = make('div', `court-month-date-col${dateValue === today ? ' is-today' : ''}${isPastDate ? ' is-past' : ''}`);
            column.dataset.date = dateValue;
            column.style.cssText = `${isWeek ? 'min-width:0;width:auto;' : `flex:0 0 ${dateColumnWidth}px;width:${dateColumnWidth}px;`}position:relative;box-sizing:border-box;border-right:1px solid var(--text-muted);`;
            hourLabels.forEach((hour) => {
                const cell = make('div', 'court-month-hour-cell');
                cell.style.height = `${rowHeight}px`;
                cell.dataset.slotDate = dateValue;
                cell.dataset.slotTime = `${pad(hour % 24)}:00`;
                column.append(cell);
            });

            dateBookings.forEach(({ booking, start, end, lane, laneCount, isStacked }) => {
                const top = ((start - (startHour * 60)) / 60) * rowHeight;
                const bottom = Math.min(chartHeight, ((end - (startHour * 60)) / 60) * rowHeight);
                if (top < 0 || top >= chartHeight || bottom <= top) return;

                const status = String(booking.status || 'pending').replace(/[^a-z0-9_-]/gi, '');
                const bar = make('div', `court-month-bar status-${status}`);
                bar.style.cssText = `position:absolute;top:${top}px;left:calc(${lane * 100 / laneCount}% + 2px);width:calc(${100 / laneCount}% - 4px);height:${Math.max(18, bottom - top)}px;background:var(--calendar-booking-fill);border:1px solid var(--calendar-booking-border);border-left:3px solid var(--brand);border-radius:4px;color:var(--calendar-on-fill);`;
                const eventTime = `${booking.start}–${booking.end}`;
                const label = `${booking.court} · ${eventTime} · ${booking.status}`;
                bar.title = label;
                bar.setAttribute('role', 'button');
                bar.setAttribute('aria-label', label);
                bar.setAttribute('tabindex', '0');
                bar.dataset.bookingId = String(booking.id || '');
                bar.classList.add('is-clickable');
                const canDrag = (pointerDraggingSupported || touchDraggingSupported)
                    && !isStacked
                    && isUpcomingCalendarBooking(booking)
                    && !moveBooking
                    && !interactionBusy
                    && !dragDropPending;
                if (canDrag) {
                    bar.classList.add('is-draggable');
                    if (pointerDraggingSupported) {
                        bar.addEventListener('pointerdown', (event) => startBookingDrag(event, booking, bar));
                    }
                    if (touchDraggingSupported) {
                        bar.addEventListener('touchstart', (event) => startTouchBookingDrag(event, booking, bar), { passive: true });
                    }
                }
                bar.append(
                    make('span', 'court-month-bar-copy', booking.court),
                    make('span', 'court-month-bar-time', eventTime)
                );
                bar.addEventListener('click', (event) => {
                    if (suppressedDragClickId === String(booking.id)) {
                        event.preventDefault();
                        event.stopPropagation();
                        suppressedDragClickId = null;
                        if (suppressedDragClickTimer) window.clearTimeout(suppressedDragClickTimer);
                        suppressedDragClickTimer = null;
                        return;
                    }
                    openDetails(booking.id, bar);
                });
                bar.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === ' ' || event.code === 'Space') {
                        event.preventDefault();
                        openDetails(booking.id, bar);
                    }
                });
                const bookingEnd = toMinutes(booking.end);
                if (isPastDate || (dateValue === today && bookingEnd <= venueNowMinutes)) bar.classList.add('is-past');
                column.append(bar);
            });
            body.append(column);
        });
        grid.append(body);
    };

    const clearDragHighlights = () => {
        grid.querySelectorAll('.is-drag-target, .is-drag-target-invalid')
            .forEach((cell) => cell.classList.remove('is-drag-target', 'is-drag-target-invalid'));
    };

    const clearDragVisuals = (state) => {
        clearDragHighlights();
        state.ghost?.remove();
        state.bar.classList.remove('is-dragging');
        calendarView.classList.remove('is-dragging');
        document.body.classList.remove('booking-calendar-dragging');
    };

    const clearDragTarget = (state) => {
        clearDragHighlights();
        state.target = null;
        if (state.ghost) state.ghost.hidden = true;
    };

    const updateDragTarget = (state, point) => {
        const pointed = document.elementFromPoint(point.clientX, point.clientY);
        const column = pointed?.closest('.court-month-date-col[data-date]');
        if (!column || !grid.contains(column)) {
            clearDragTarget(state);
            return;
        }

        const cells = Array.from(column.querySelectorAll('.court-month-hour-cell[data-slot-date][data-slot-time]'));
        const firstCellRect = cells[0]?.getBoundingClientRect();
        const lastCellRect = cells[cells.length - 1]?.getBoundingClientRect();
        if (!firstCellRect || !lastCellRect || firstCellRect.height <= 0
            || point.clientY < firstCellRect.top || point.clientY >= lastCellRect.bottom) {
            clearDragTarget(state);
            return;
        }

        const isMonthView = !monthInput.hidden;
        const startMinutes = isMonthView ? toMinutes(state.booking.start) : null;
        const cell = isMonthView
            ? cells.find((slot) => {
                const slotStart = toMinutes(slot.dataset.slotTime);
                return slotStart <= startMinutes && slotStart + 60 > startMinutes;
            })
            : cells[Math.floor((point.clientY - firstCellRect.top) / firstCellRect.height)];
        if (!cell) {
            clearDragTarget(state);
            return;
        }

        const date = cell.dataset.slotDate;
        const startTime = isMonthView ? String(state.booking.start).slice(0, 5) : cell.dataset.slotTime;
        const targetStartMinutes = toMinutes(startTime);
        const duration = state.durationMinutes;
        const isPast = date < today || (date === today && targetStartMinutes <= venueNowMinutes);
        const endMinutes = targetStartMinutes + duration;

        clearDragHighlights();
        Array.from(grid.querySelectorAll('.court-month-hour-cell[data-slot-date][data-slot-time]'))
            .filter((slot) => {
                if (slot.dataset.slotDate !== date) return false;
                const slotStart = toMinutes(slot.dataset.slotTime);
                return slotStart < endMinutes && slotStart + 60 > targetStartMinutes;
            })
            .forEach((slot) => slot.classList.add(isPast ? 'is-drag-target-invalid' : 'is-drag-target'));

        state.target = { date, start_time: startTime, isPast };
        state.ghost.hidden = false;
        state.ghost.classList.toggle('is-invalid', isPast);
        const rect = cell.getBoundingClientRect();
        const ghostHeight = Math.max(18, rect.height * duration / 60);
        const topOffset = ((targetStartMinutes - toMinutes(cell.dataset.slotTime)) / 60) * rect.height;
        const endClock = `${pad(Math.floor((endMinutes % 1440) / 60))}:${pad(endMinutes % 60)}`;
        state.ghost.style.left = `${rect.left + 2}px`;
        state.ghost.style.top = `${rect.top + topOffset}px`;
        state.ghost.style.width = `${Math.max(0, rect.width - 4)}px`;
        state.ghost.style.height = `${ghostHeight}px`;
        state.ghost.textContent = `${state.booking.court} · ${formatClock(startTime)}–${formatClock(endClock)}`;
    };

    const showDragGhost = (state) => {
        state.ghost = make('div', 'booking-calendar-drag-ghost');
        state.ghost.setAttribute('aria-hidden', 'true');
        document.body.append(state.ghost);
        state.bar.classList.add('is-dragging');
        calendarView.classList.add('is-dragging');
        document.body.classList.add('booking-calendar-dragging');
        setMoveHint('');
    };

    const startBookingDrag = (event, booking, bar) => {
        if (!pointerDraggingSupported
            || event.button !== 0
            || event.isPrimary === false
            || event.pointerType === 'touch'
            || interactionBusy
            || dragDropPending
            || moveBooking
            || (actionModal && !actionModal.hidden)
            || !isUpcomingCalendarBooking(booking)) return;

        let end = toMinutes(booking.end);
        const start = toMinutes(booking.start);
        if (end <= start) end += 1440;
        bookingDrag = {
            booking,
            bar,
            inputType: 'pointer',
            pointerId: event.pointerId,
            startX: event.clientX,
            startY: event.clientY,
            currentX: event.clientX,
            currentY: event.clientY,
            started: false,
            durationMinutes: end - start,
            target: null,
            ghost: null,
        };
    };

    const startTouchBookingDrag = (event, booking, bar) => {
        if (!touchDraggingSupported
            || interactionBusy
            || dragDropPending
            || moveBooking
            || (actionModal && !actionModal.hidden)
            || !isUpcomingCalendarBooking(booking)
            || bookingDrag
            || !event.changedTouches.length) return;

        const touch = event.changedTouches[0];
        let end = toMinutes(booking.end);
        const start = toMinutes(booking.start);
        if (end <= start) end += 1440;
        const state = {
            booking,
            bar,
            inputType: 'touch',
            touchId: touch.identifier,
            startX: touch.clientX,
            startY: touch.clientY,
            currentX: touch.clientX,
            currentY: touch.clientY,
            started: false,
            durationMinutes: end - start,
            target: null,
            ghost: null,
            longPressTimer: null,
        };
        bookingDrag = state;
        state.longPressTimer = window.setTimeout(() => {
            if (bookingDrag !== state) return;
            state.started = true;
            showDragGhost(state);
            updateDragTarget(state, { clientX: state.currentX, clientY: state.currentY });
        }, 450);
    };

    const handleDragPointerMove = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'pointer' || event.pointerId !== state.pointerId) return;
        state.currentX = event.clientX;
        state.currentY = event.clientY;

        if (!state.started) {
            const distance = Math.hypot(event.clientX - state.startX, event.clientY - state.startY);
            if (distance < 7) return;
            state.started = true;
            showDragGhost(state);
        }

        event.preventDefault();
        updateDragTarget(state, event);
    };

    const handleTouchDragMove = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'touch') return;
        const touch = Array.from(event.touches).find((item) => item.identifier === state.touchId);
        if (!touch) return;
        state.currentX = touch.clientX;
        state.currentY = touch.clientY;

        if (!state.started) {
            const distance = Math.hypot(touch.clientX - state.startX, touch.clientY - state.startY);
            if (distance >= 8) {
                window.clearTimeout(state.longPressTimer);
                bookingDrag = null;
                markDragClickHandled(state.booking.id);
            }
            return;
        }

        if (event.cancelable) event.preventDefault();
        updateDragTarget(state, touch);
    };

    const markDragClickHandled = (bookingId) => {
        suppressedDragClickId = String(bookingId);
        if (suppressedDragClickTimer) window.clearTimeout(suppressedDragClickTimer);
        suppressedDragClickTimer = window.setTimeout(() => {
            suppressedDragClickId = null;
            suppressedDragClickTimer = null;
        }, 300);
    };

    const beginMoveAfterDrag = async (state, target) => {
        dragDropPending = true;
        try {
            moveBooking = state.booking;
            setMoveHint('');
            await requestMovePreview(target.date, target.start_time);
        } finally {
            dragDropPending = false;
            if (!interactionBusy && !moveBooking && (!actionModal || actionModal.hidden)) {
                renderCalendar();
            }
        }
    };

    const submitDragDrop = (state) => {
        const target = state.target;
        if (!target || target.isPast || interactionBusy || dragDropPending) return;
        const originalStart = String(state.booking.start).slice(0, 5);
        if (target.date === state.booking.date && target.start_time === originalStart) return;
        void beginMoveAfterDrag(state, target);
    };

    const handleDragPointerUp = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'pointer' || event.pointerId !== state.pointerId) return;
        if (state.started) updateDragTarget(state, event);
        bookingDrag = null;
        clearDragVisuals(state);
        if (!state.started) return;

        markDragClickHandled(state.booking.id);
        submitDragDrop(state);
    };

    const handleTouchDragEnd = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'touch') return;
        const touch = Array.from(event.changedTouches).find((item) => item.identifier === state.touchId);
        if (!touch) return;
        state.currentX = touch.clientX;
        state.currentY = touch.clientY;
        if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
        if (state.started) updateDragTarget(state, touch);
        bookingDrag = null;
        clearDragVisuals(state);
        if (!state.started) return;
        markDragClickHandled(state.booking.id);
        submitDragDrop(state);
    };

    const cancelBookingDrag = () => {
        const state = bookingDrag;
        if (!state) return;
        if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
        bookingDrag = null;
        clearDragVisuals(state);
        if (state.started) markDragClickHandled(state.booking.id);
    };

    if (pointerDraggingSupported) {
        window.addEventListener('pointermove', handleDragPointerMove, { passive: false });
        window.addEventListener('pointerup', handleDragPointerUp);
        window.addEventListener('pointercancel', cancelBookingDrag);
        window.addEventListener('blur', cancelBookingDrag);
    }

    if (touchDraggingSupported) {
        document.addEventListener('touchmove', handleTouchDragMove, { passive: false });
        document.addEventListener('touchend', handleTouchDragEnd);
        document.addEventListener('touchcancel', cancelBookingDrag);
    }

    const loadCalendarRange = async () => {
        const range = visibleRange();
        const start = toDateValue(range.start);
        const end = toDateValue(addDays(range.start, range.count - 1));
        const summary = document.getElementById('myBookingsCalendarSummary');
        const requestSequence = ++calendarRequestSequence;
        calendarRequestController?.abort();

        const controller = new AbortController();
        calendarRequestController = controller;
        setMoveHint('');
        summary.textContent = 'Loading bookings...';
        grid.setAttribute('aria-busy', 'true');

        try {
            const url = new URL('my-bookings/calendar-feed', window.location.href);
            url.searchParams.set('start', start);
            url.searchParams.set('end', end);
            const response = await fetch(url.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            let payload;
            try {
                payload = await response.json();
            } catch {
                throw new Error('Calendar feed response was not valid JSON.');
            }
            if (!response.ok || !Array.isArray(payload.bookings)) {
                throw new Error('Calendar feed request failed.');
            }
            if (requestSequence !== calendarRequestSequence) return;

            bookings = payload.bookings;
            grid.setAttribute('aria-busy', 'false');
            renderCalendar();
        } catch (error) {
            if (error.name === 'AbortError' || requestSequence !== calendarRequestSequence) return;
            bookings = [];
            grid.replaceChildren();
            grid.setAttribute('aria-busy', 'false');
            summary.textContent = 'Could not load bookings. Please try again.';
        } finally {
            if (requestSequence === calendarRequestSequence) calendarRequestController = null;
        }
    };

    const invalidMoveCodes = new Set([
        'insufficient_credit',
        'conflict',
        'past_slot',
        'invalid_slot',
    ]);
    const changedBookingCodes = new Set([
        'booking_not_upcoming',
        'booking_not_fully_paid',
        'booking_not_reschedulable',
    ]);

    const handleMoveError = async (error, bookingId, fromModal) => {
        if (invalidMoveCodes.has(error.code)) {
            if (fromModal) closeActionModal();
            moveBooking = null;
            setMoveHint("Can't move here", true);
            return;
        }

        if (changedBookingCodes.has(error.code)) {
            if (fromModal) closeActionModal();
            moveBooking = null;
            setMoveHint('');
            await refreshBookingViews(bookingId);
            return;
        }

        if (fromModal) closeActionModal();
        moveBooking = null;
        setMoveHint('Could not reschedule this booking. Please try again.', true);
        showToast('Could not reschedule this booking. Please try again.', 'error');
    };

    const finishReschedule = async (bookingId, target, preview, responseData) => {
        const givenRefund = Number(responseData.refunded_credit) || 0;
        const reservedRefund = Number(responseData.refunded_reserved_credit) || 0;
        const totalRefund = givenRefund + reservedRefund;

        if (actionModal && !actionModal.hidden) {
            setInteractionBusy(false);
            closeActionModal();
        } else {
            moveBooking = null;
            setMoveHint('');
        }

        updateListRowMoved(bookingId, target, preview, responseData);
        updateCreditBalance(responseData);
        showToast(
            totalRefund > 0
                ? `Booking rescheduled. ${formatCurrency(totalRefund)} credit returned.`
                : (responseData.message || 'Booking rescheduled.'),
            'success'
        );

        setInteractionBusy(true, 'Updating booking…');
        await refreshBookingViews(bookingId);
        setInteractionBusy(false);
    };

    const requestMovePreview = async (date, startTime) => {
        if (!moveBooking || interactionBusy) return;
        const bookingId = String(moveBooking.id);
        const target = { date, start_time: startTime };
        setMoveHint('');
        setInteractionBusy(true, 'Checking selected time…');

        try {
            const preview = await postJson('reschedulePreviewUrl', bookingId, target);
            if (preview.preview === true) {
                setInteractionBusy(false);
                showActionModal({
                    kind: 'reschedule',
                    bookingId,
                    target,
                    preview,
                    title: 'Confirm reschedule',
                    message: `Moving this booking costs an additional ${formatCurrency(preview.extra)} because it is a peak time and your paid amount does not cover it. The extra will be taken from your credit.`,
                    confirmText: 'Confirm move',
                    busyText: 'Moving…',
                });
                return;
            }

            const responseData = await postJson('rescheduleUrl', bookingId, target);
            await finishReschedule(bookingId, target, preview, responseData);
        } catch (error) {
            setInteractionBusy(false);
            await handleMoveError(error, bookingId, false);
        } finally {
            if (interactionBusy) setInteractionBusy(false);
        }
    };

    const startCancellation = async (details) => {
        if (interactionBusy) return;
        const bookingId = String(details.id);
        setInteractionBusy(true, 'Checking refund…');
        try {
            const preview = await postJson('cancelPreviewUrl', bookingId, null);
            const given = Number(preview.refunded_credit) || 0;
            const reserved = Number(preview.refunded_reserved_credit) || 0;
            setInteractionBusy(false);
            showActionModal({
                kind: 'cancel',
                bookingId,
                title: 'Cancel this booking?',
                message: `This will free the slot. ${formatCurrency(given)} will be returned as given credit and ${formatCurrency(reserved)} as reserved credit.`,
                confirmText: 'Confirm cancellation',
                busyText: 'Cancelling…',
            });
        } catch (error) {
            setInteractionBusy(false);
            showToast('Could not check the cancellation refund. Please try again.', 'error');
        }
    };

    const finishCancellation = async (bookingId, responseData) => {
        const given = Number(responseData.refunded_credit) || 0;
        const reserved = Number(responseData.refunded_reserved_credit) || 0;
        setInteractionBusy(false);
        closeActionModal();
        updateListRowCancelled(bookingId);
        updateCreditBalance(responseData);
        showToast(
            given + reserved > 0
                ? `${formatCurrency(given)} given credit and ${formatCurrency(reserved)} reserved credit returned.`
                : (responseData.message || 'Booking cancelled.'),
            'success'
        );

        setInteractionBusy(true, 'Updating booking…');
        await refreshBookingViews(bookingId);
        setInteractionBusy(false);
    };

    const confirmActionModal = async () => {
        if (!actionModalState || interactionBusy) return;
        const state = actionModalState;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        setInteractionBusy(true, state.busyText);

        try {
            if (state.kind === 'reschedule') {
                const responseData = await postJson('rescheduleUrl', state.bookingId, state.target);
                await finishReschedule(state.bookingId, state.target, state.preview, responseData);
                return;
            }

            if (state.kind === 'cancel') {
                const responseData = await postJson('cancelUrl', state.bookingId, null);
                await finishCancellation(state.bookingId, responseData);
            }
        } catch (error) {
            setInteractionBusy(false);
            if (state.kind === 'reschedule') {
                await handleMoveError(error, state.bookingId, true);
                return;
            }
            actionModalError.textContent = 'Could not cancel this booking. Please try again.';
            actionModalError.hidden = false;
        } finally {
            if (interactionBusy) setInteractionBusy(false);
        }
    };

    viewButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const showCalendar = button.dataset.bookingsView === 'table';
            viewButtons.forEach((item) => {
                const active = item === button;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-pressed', String(active));
            });
            listView.hidden = showCalendar;
            calendarView.hidden = !showCalendar;
            calendarViews.hidden = !showCalendar;
            if (showCalendar) loadCalendarRange();
        });
    });

    calendarViewButtons.forEach((button) => {
        button.addEventListener('click', () => setRangeInput(button.dataset.calendarView));
    });

    monthInput.addEventListener('change', loadCalendarRange);
    weekInput.addEventListener('change', loadCalendarRange);
    rangeButtons.forEach((button) => {
        button.addEventListener('click', () => {
            const range = visibleRange();
            if (button.dataset.calendarNav === 'today') {
                monthInput.value = currentDate.slice(0, 7);
                weekInput.value = currentDate;
            } else if (range.label === 'week') {
                const week = parseDate(weekInput.value);
                weekInput.value = toDateValue(addDays(week, button.dataset.calendarNav === 'next' ? 7 : -7));
            } else {
                const [year, month] = monthInput.value.split('-').map(Number);
                const targetMonth = new Date(year, month - 1 + (button.dataset.calendarNav === 'next' ? 1 : -1), 1);
                monthInput.value = `${targetMonth.getFullYear()}-${pad(targetMonth.getMonth() + 1)}`;
            }
            loadCalendarRange();
        });
    });

    actionModalClose?.addEventListener('click', closeActionModal);
    actionModalCancel?.addEventListener('click', closeActionModal);
    actionModalConfirm?.addEventListener('click', confirmActionModal);
    actionModal?.addEventListener('click', (event) => {
        if (event.target === actionModal) closeActionModal();
    });
    detailsClose?.addEventListener('click', closeDetails);
    detailsOverlay?.addEventListener('click', (event) => {
        if (event.target === detailsOverlay) closeDetails();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (bookingDrag) {
            event.preventDefault();
            cancelBookingDrag();
            return;
        }
        if (actionModal && !actionModal.hidden) {
            if (!interactionBusy) closeActionModal();
            return;
        }
        if (detailsOverlay && !detailsOverlay.hidden) closeDetails();
    });
})();
