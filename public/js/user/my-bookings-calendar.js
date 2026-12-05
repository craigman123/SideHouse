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
    let detailsRequest = null;
    let loadedBookingId = null;
    let detailsOpener = null;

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
    const setDetailsState = (state) => {
        if (!detailsPanel) return;
        detailsLoading.hidden = state !== 'loading';
        detailsError.hidden = state !== 'error';
        detailsContent.hidden = state !== 'content';
        detailsPanel.setAttribute('aria-busy', String(state === 'loading'));
    };
    const fillDetails = (details) => {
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
        if (!detailsOverlay || detailsOverlay.hidden) return;
        detailsRequest?.controller.abort();
        detailsRequest = null;
        loadedBookingId = null;
        detailsOverlay.hidden = true;
        document.body.classList.remove('booking-details-open');
        setDetailsState('loading');
        if (detailsOpener?.isConnected) detailsOpener.focus();
        detailsOpener = null;
    };
    const openDetails = async (bookingId, opener) => {
        if (!detailsOverlay || !detailsPanel || !bookingId) return;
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
            fillDetails(details);
            loadedBookingId = id;
            setDetailsState('content');
        } catch (error) {
            if (error.name === 'AbortError' || detailsRequest !== request) return;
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

            const isPastDate = dateValue < today;
            const column = make('div', `court-month-date-col${dateValue === today ? ' is-today' : ''}${isPastDate ? ' is-past' : ''}`);
            column.dataset.date = dateValue;
            column.style.cssText = `${isWeek ? 'min-width:0;width:auto;' : `flex:0 0 ${dateColumnWidth}px;width:${dateColumnWidth}px;`}position:relative;box-sizing:border-box;border-right:1px solid var(--text-muted);`;
            hourLabels.forEach((hour) => {
                const cell = make('div', 'court-month-hour-cell');
                cell.style.height = `${rowHeight}px`;
                column.append(cell);
            });

            dateBookings.forEach(({ booking, start, end, lane, laneCount }) => {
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
                bar.append(
                    make('span', 'court-month-bar-copy', booking.court),
                    make('span', 'court-month-bar-time', eventTime)
                );
                bar.addEventListener('click', () => openDetails(booking.id, bar));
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

    const loadCalendarRange = async () => {
        const range = visibleRange();
        const start = toDateValue(range.start);
        const end = toDateValue(addDays(range.start, range.count - 1));
        const summary = document.getElementById('myBookingsCalendarSummary');
        const requestSequence = ++calendarRequestSequence;
        calendarRequestController?.abort();

        const controller = new AbortController();
        calendarRequestController = controller;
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

    detailsClose?.addEventListener('click', closeDetails);
    detailsOverlay?.addEventListener('click', (event) => {
        if (event.target === detailsOverlay) closeDetails();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && detailsOverlay && !detailsOverlay.hidden) closeDetails();
    });
})();
