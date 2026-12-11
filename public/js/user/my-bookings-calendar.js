(function () {
    const root = document.querySelector('.my-bookings-page');
    const listView = document.getElementById('myBookingListView');
    const calendarView = document.getElementById('myBookingCalendarView');
    const calendarViewButtons = document.querySelectorAll('[data-calendar-view]');
    const rangeButtons = document.querySelectorAll('[data-calendar-nav]');
    const monthInput = document.getElementById('myBookingsMonthInput');
    const weekInput = document.getElementById('myBookingsWeekInput');
    const grid = document.getElementById('myBookingsCalendarGrid');
    const calendarScroll = document.getElementById('myBookingsCalendarScroll');
    const calendarSkeleton = document.getElementById('myBookingsCalendarSkeleton');
    const calendarLoadingStatus = document.getElementById('myBookingsCalendarLoadingStatus');

    if (!root || !listView || !calendarView || !grid || !calendarScroll || !calendarSkeleton) return;

    let bookings = [];
    const confirmedBookings = new Map();
    let busyRanges = [];
    let calendarRequestSequence = 0;
    let calendarLoadingSequence = 0;
    let calendarCacheVersion = 0;
    let moveOptionsCacheVersion = 0;
    let moveOptionsVisibleRangeKey = '';
    const calendarFeedCache = new Map();
    const calendarFeedRequests = new Map();
    const moveOptionsCache = new Map();
    const moveOptionsRequests = new Map();
    const moveOptionsControllers = new Map();
    let calendarLoadDebounceTimer = null;
    const viewButtons = root.querySelectorAll('[data-bookings-view]');
    const calendarViews = root.querySelector('.my-bookings-calendar-views');
    const today = calendarView.dataset.calendarToday || '';
    const venueNowParts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(new Date());
    const venuePart = (type) => venueNowParts.find((part) => part.type === type)?.value || '';
    const venueToday = `${venuePart('year')}-${venuePart('month')}-${venuePart('day')}`;
    const venueNowMinutes = Number(venuePart('hour') || 0) * 60 + Number(venuePart('minute') || 0);
    const detailsOverlay = document.getElementById('bookingDetailsOverlay');
    const detailsPanel = detailsOverlay?.querySelector('.booking-details-panel');
    const detailsTitle = document.getElementById('bookingDetailsTitle');
    const detailsClose = document.getElementById('bookingDetailsClose');
    const detailsLoading = document.getElementById('bookingDetailsLoading');
    const detailsError = document.getElementById('bookingDetailsError');
    const detailsContent = document.getElementById('bookingDetailsContent');
    const detailsQr = document.getElementById('bookingDetailsQr');
    const detailsQrPlaceholder = document.getElementById('bookingDetailsQrPlaceholder');
    const detailsActions = document.getElementById('bookingDetailsActions');
    const calendarMoveHint = document.getElementById('myBookingsCalendarMoveHint');
    const moveLegend = document.getElementById('myBookingsMoveLegend');
    const actionModal = document.getElementById('bookingActionModal');
    const actionDialog = actionModal?.querySelector('.booking-action-modal');
    const actionModalTitle = document.getElementById('bookingActionModalTitle');
    const actionModalMessage = document.getElementById('bookingActionModalMessage');
    const actionModalError = document.getElementById('bookingActionModalError');
    const actionModalClose = document.getElementById('bookingActionModalClose');
    const actionModalCancel = document.getElementById('bookingActionModalCancel');
    const actionModalConfirm = document.getElementById('bookingActionModalConfirm');
    let detailsRequest = null;
    let loadedDetailsKey = null;
    let detailsOpener = null;
    let activeDetails = null;
    let moveBooking = null;
    const moveLocks = new Map();
    const inFlightBookings = new Set();
    let interactionBusy = false;
    let interactionLabel = '';
    let actionModalState = null;
    let modalOpener = null;
    let bookingDrag = null;
    let pendingDropState = null;
    let dragDropPending = false;
    let suppressedDragClickId = null;
    let suppressedDragClickTimer = null;
    const pointerDraggingSupported = typeof window.PointerEvent === 'function'
        && typeof window.matchMedia === 'function'
        && !window.matchMedia('(pointer: coarse)').matches;
    const touchDraggingSupported = 'ontouchstart' in window
        || (typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches);

    const pad = (value) => String(value).padStart(2, '0');
    const retryAfterSeconds = (response) => {
        const value = response.headers.get('Retry-After');
        if (!value) return null;
        const seconds = Number(value);
        if (Number.isFinite(seconds) && seconds > 0) return Math.ceil(seconds);
        const retryAt = Date.parse(value);
        return Number.isNaN(retryAt) ? null : Math.max(1, Math.ceil((retryAt - Date.now()) / 1000));
    };
    const rateLimitMessage = (error) => error.retryAfter
        ? `Too many requests, try again in a few seconds (${error.retryAfter}s).`
        : 'Too many requests, try again in a few seconds.';
    const invalidMoveMessage = (code) => {
        if (code === 'conflict') return 'That time is already taken.';
        if (code === 'closed') return 'That time is closed.';
        if (code === 'insufficient_credit') return 'Not enough credit to cover the extra cost.';
        if (code === 'past_slot') return 'That time has already passed.';
        if (code === 'open_play_fixed_time') return "Open play sessions have a fixed time and can't be moved.";
        return "You can't move this booking there.";
    };
    const safeSameOriginHttpUrl = (value) => {
        if (typeof value !== 'string' || value.trim() === '') return null;
        try {
            const url = new URL(value, window.location.href);
            if (!['http:', 'https:'].includes(url.protocol)
                || url.origin !== window.location.origin
                || url.username
                || url.password) {
                return null;
            }
            return url.href;
        } catch {
            return null;
        }
    };
    const readJsonResponse = async (response, invalidJsonMessage) => {
        let responseData = {};
        try {
            responseData = await response.json();
        } catch {
            if (response.ok) throw new Error(invalidJsonMessage);
        }
        if (!response.ok) {
            const error = new Error(responseData.message || 'The request could not be completed.');
            error.code = String(responseData.code || '');
            error.status = response.status;
            error.retryAfter = retryAfterSeconds(response);
            throw error;
        }
        return responseData;
    };
    const fetchJsonWithTimeout = async (url, options, invalidJsonMessage, signal = null) => {
        const controller = new AbortController();
        let timedOut = false;
        const timeout = window.setTimeout(() => {
            timedOut = true;
            controller.abort();
        }, 10000);
        const abortRequest = () => controller.abort();
        if (signal?.aborted) controller.abort();
        else signal?.addEventListener('abort', abortRequest, { once: true });

        try {
            const response = await fetch(url, { ...options, signal: controller.signal });
            return await readJsonResponse(response, invalidJsonMessage);
        } catch (error) {
            if (timedOut) {
                const timeoutError = new Error('The request timed out.');
                timeoutError.name = 'TimeoutError';
                throw timeoutError;
            }
            throw error;
        } finally {
            window.clearTimeout(timeout);
            signal?.removeEventListener('abort', abortRequest);
        }
    };
    const invalidateCalendarCaches = () => {
        calendarCacheVersion += 1;
        moveOptionsCacheVersion += 1;
        calendarFeedCache.clear();
        calendarFeedRequests.clear();
        moveOptionsCache.clear();
        moveOptionsRequests.clear();
        if (!bookingDrag?.started) {
            moveOptionsControllers.forEach((controller) => controller.abort());
            moveOptionsControllers.clear();
        }
    };
    const invalidateMoveOptionsForNavigation = (rangeKey) => {
        if (moveOptionsVisibleRangeKey && moveOptionsVisibleRangeKey !== rangeKey) {
            moveOptionsCacheVersion += 1;
            moveOptionsCache.clear();
            moveOptionsRequests.clear();
            moveOptionsControllers.forEach((controller) => controller.abort());
            moveOptionsControllers.clear();
            if (bookingDrag) {
                bookingDrag.moveOptionsSequence += 1;
                bookingDrag.moveOptionsStatus = 'idle';
                bookingDrag.moveOptionsRangeKey = '';
            }
        }
        moveOptionsVisibleRangeKey = rangeKey;
    };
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
    const formatFullWeekdayDate = (value) => {
        const date = parseDate(String(value || '').slice(0, 10));
        return Number.isNaN(date.getTime())
            ? String(value || '')
            : date.toLocaleDateString('en-US', {
                weekday: 'short',
                month: 'short',
                day: 'numeric',
                year: 'numeric',
            });
    };
    const isUpcomingBooking = (details) => {
        const status = String(details.status || '').toLowerCase();
        if (!['pending', 'paid', 'confirmed'].includes(status)) return false;
        const date = String(details.date || '').slice(0, 10);
        const start = toMinutes(details.start_time);
        return date > venueToday || (date === venueToday && start > venueNowMinutes);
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
    const waitForDetailsSkeletonMinimum = (startedAt, signal) => new Promise((resolve) => {
        const remaining = Math.max(0, 150 - (Date.now() - startedAt));
        if (remaining === 0 || signal.aborted) {
            resolve();
            return;
        }

        let timer = null;
        const finish = () => {
            if (timer !== null) window.clearTimeout(timer);
            signal.removeEventListener('abort', finish);
            resolve();
        };
        timer = window.setTimeout(finish, remaining);
        signal.addEventListener('abort', finish, { once: true });
        if (signal.aborted) finish();
    });
    const fillDetails = (details) => {
        activeDetails = details;
        if (detailsTitle) {
            detailsTitle.textContent = details.kind === 'open_play'
                ? `Open play · ${String(details.session_title || 'Session')}`
                : 'Booking details';
        }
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
        detailsQr.alt = details.kind === 'open_play'
            ? 'Open play receipt QR code'
            : 'Booking receipt QR code';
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
        loadedDetailsKey = null;
        activeDetails = null;
        detailsOverlay.hidden = true;
        document.body.classList.remove('booking-details-open');
        setDetailsState('content');
        if (detailsOpener?.isConnected) detailsOpener.focus();
        detailsOpener = null;
    };
    const openDetails = async (bookingId, opener, allowWhileBusy = false, signal = null, kind = 'booking') => {
        if (!detailsOverlay || !detailsPanel || !bookingId
            || (interactionBusy && !allowWhileBusy)
            || (actionModal && !actionModal.hidden)) return;
        const id = String(bookingId);
        const detailsKind = kind === 'open_play' ? 'open_play' : 'booking';
        const key = `${detailsKind}:${id}`;
        if (detailsRequest?.key === key || (loadedDetailsKey === key && !detailsOverlay.hidden)) return;
        detailsRequest?.controller.abort();
        detailsRequest = null;
        loadedDetailsKey = null;
        detailsOpener = opener || document.activeElement;
        detailsOverlay.hidden = false;
        document.body.classList.add('booking-details-open');
        if (detailsTitle) detailsTitle.textContent = detailsKind === 'open_play' ? 'Open play' : 'Booking details';
        if (detailsError) detailsError.textContent = 'Could not load booking details. Please try again.';
        setDetailsState('loading');
        detailsClose?.focus();

        const loadingStartedAt = Date.now();
        const controller = new AbortController();
        const abortRequest = () => controller.abort();
        if (signal?.aborted) controller.abort();
        else signal?.addEventListener('abort', abortRequest, { once: true });
        const request = { id, key, kind: detailsKind, controller };
        detailsRequest = request;
        try {
            const detailsTemplate = detailsKind === 'open_play'
                ? detailsOverlay.dataset.openPlayDetailsUrl
                : detailsOverlay.dataset.detailsUrl;
            if (!detailsTemplate) throw new Error('Booking details URL is unavailable.');
            const url = detailsTemplate.replace(':id', encodeURIComponent(id));
            const details = await fetchJsonWithTimeout(url, {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }, 'Booking details response was not valid JSON.', controller.signal);
            await waitForDetailsSkeletonMinimum(loadingStartedAt, controller.signal);
            if (detailsRequest !== request) return;
            if (controller.signal.aborted) {
                const abortError = new Error('Booking details request was aborted.');
                abortError.name = 'AbortError';
                throw abortError;
            }
            fillDetails({
                ...details,
                id,
                kind: detailsKind,
                ...(detailsKind === 'open_play' ? { registration_id: id } : {}),
            });
            loadedDetailsKey = key;
            setDetailsState('content');
        } catch (error) {
            if (detailsRequest !== request) return;
            activeDetails = null;
            detailsActions?.replaceChildren();
            detailsError.textContent = error.status === 429
                ? rateLimitMessage(error)
                : 'Could not load booking details. Please try again.';
            setDetailsState('error');
        } finally {
            signal?.removeEventListener('abort', abortRequest);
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
    const visibleRangeKey = () => {
        const range = visibleRange();
        return `${toDateValue(range.start)}:${toDateValue(addDays(range.start, range.count - 1))}`;
    };
    const busySegmentForDate = (busyRange, date) => {
        const startDate = String(busyRange.start || '').slice(0, 10);
        const endDate = String(busyRange.end || '').slice(0, 10);
        if (!startDate || !endDate || date < startDate || date > endDate) return null;
        const start = startDate < date ? 0 : toMinutes(String(busyRange.start).slice(11, 16));
        let end = endDate > date ? 1440 : toMinutes(String(busyRange.end).slice(11, 16));
        if (end <= start) return null;
        return { range: busyRange, start, end };
    };

    const UNAVAILABLE_BUSY_TYPES = new Set(['closed', 'blocked', 'maintenance']);
    const overlapsUnavailableBusy = (date, startMinutes, durationMinutes) => {
        const endMinutes = startMinutes + durationMinutes;
        const base = parseDate(date);
        return [0, 1].some((dayOffset) => {
            const dayValue = toDateValue(addDays(base, dayOffset));
            const shift = dayOffset * 1440;
            return busyRanges.some((range) => {
                if (!UNAVAILABLE_BUSY_TYPES.has(range.type)) return false;
                const segment = busySegmentForDate(range, dayValue);
                return Boolean(segment)
                    && startMinutes < segment.end + shift
                    && endMinutes > segment.start + shift;
            });
        });
    };

    const isOpenPlayBooking = (booking) => {
        if (!booking || String(booking.status || '').toLowerCase() === 'cancelled') return false;
        if (booking.is_open_play === true) return true;
        const start = String(booking.start || '').slice(0, 5);
        const end = String(booking.end || '').slice(0, 5);
        return busyRanges.some((range) => range.type === 'open_play'
            && String(range.start || '').slice(0, 10) === String(booking.date || '')
            && String(range.start || '').slice(11, 16) === start
            && String(range.end || '').slice(11, 16) === end);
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
        if (details.kind === 'open_play') {
            const controls = make('div', 'booking-action-controls');
            const cancelUrl = safeSameOriginHttpUrl(details.cancel_url);
            if (details.can_cancel === true && cancelUrl) {
                const button = make('button', 'booking-action-button booking-action-button-danger', 'Cancel');
                button.type = 'button';
                button.disabled = interactionBusy || (actionModal && !actionModal.hidden);
                button.addEventListener('click', () => startCancellation(details));
                controls.append(button);
            } else if (details.within_cancel_window === true) {
                detailsActions.append(make('p', 'booking-action-hint', 'Cancellation closed (less than 1 hour before start)'));
            }

            const joinUrl = safeSameOriginHttpUrl(details.join_url);
            if (joinUrl) {
                const link = make('a', 'booking-action-button', 'View open play');
                link.href = joinUrl;
                link.setAttribute('aria-disabled', String(interactionBusy || Boolean(actionModal && !actionModal.hidden)));
                link.addEventListener('click', (event) => {
                    if (interactionBusy || (actionModal && !actionModal.hidden)) {
                        event.preventDefault();
                    }
                });
                controls.append(link);
            }

            if (interactionBusy) {
                const loading = make('p', 'booking-action-hint', interactionLabel || 'Please wait…');
                loading.setAttribute('aria-live', 'polite');
                detailsActions.append(loading);
            }
            if (controls.childElementCount) detailsActions.append(controls);
            return;
        }
        if (details.can_cancel !== true && details.within_cancel_window !== true) return;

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
        if (details.can_cancel === true) {
            addButton('Cancel Booking', 'booking-action-button-danger', () => startCancellation(details));
            detailsActions.append(controls);
        } else if (details.within_cancel_window === true) {
            detailsActions.append(make('p', 'booking-action-hint', 'Cancellation closed (less than 1 hour before start)'));
        }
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
        if (busy && actionModal && !actionModal.hidden) actionDialog?.focus();
    };

    const MOVE_CHECKING_TEXT = 'Checking available move times…';
    let moveHintTimer = null;
    const setMoveHint = (message, isError = false, isLoading = false, isWarning = false) => {
        if (!calendarMoveHint) return;
        window.clearTimeout(moveHintTimer);
        calendarMoveHint.textContent = message;
        calendarMoveHint.hidden = !message;
        calendarMoveHint.classList.toggle('is-error', Boolean(message && isError));
        calendarMoveHint.classList.toggle('is-loading', Boolean(message && isLoading));
        calendarMoveHint.classList.toggle('is-warning', Boolean(message && isWarning));
        if (message && isLoading) {
            moveHintTimer = window.setTimeout(() => {
                if (!bookingDrag?.started && calendarMoveHint.classList.contains('is-loading')) {
                    setMoveHint('');
                }
            }, 12000);
        }
    };
    const clearCheckingHint = () => {
        if (calendarMoveHint?.textContent === MOVE_CHECKING_TEXT) setMoveHint('');
    };

    const shakeBooking = (bookingId) => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        const id = String(bookingId);
        const bar = Array.from(grid.querySelectorAll('.court-month-bar[data-booking-id]'))
            .find((item) => item.dataset.bookingId === id);
        if (!bar) return;
        bar.classList.remove('is-move-shake');
        void bar.offsetWidth;
        bar.classList.add('is-move-shake');
        bar.addEventListener('animationend', () => bar.classList.remove('is-move-shake'), { once: true });
        window.setTimeout(() => bar.classList.remove('is-move-shake'), 360);
    };

    const rollbackMove = (bookingId, { shake = false } = {}) => {
        const id = String(bookingId);
        const moveState = moveLocks.get(id);
        if (!moveState) return;
        moveState.cancelled = true;
        moveState.previewController?.abort();
        moveState.actionController?.abort();
        moveLocks.delete(id);
        const bookingIndex = bookings.findIndex((booking) => String(booking.id) === id);
        if (bookingIndex >= 0) bookings[bookingIndex] = { ...moveState.confirmed };
        confirmedBookings.set(id, { ...moveState.confirmed });
        if (String(moveBooking?.id) === id) moveBooking = null;
        renderCalendar();

        if (shake) shakeBooking(id);
    };

    const renderRescheduleModalMessage = (state) => {
        const preview = state.preview || {};
        const requiredFields = [
            'old_date',
            'old_start_time',
            'old_end_time',
            'old_price',
            'new_date',
            'new_start_time',
            'new_end_time',
            'new_price',
            'extra',
            'debit_credit',
            'debit_reserved_credit',
            'given_balance',
            'reserved_balance',
            'given_balance_after',
            'reserved_balance_after',
            'reason',
        ];
        const numericFields = requiredFields.filter((field) => field !== 'reason'
            && !field.endsWith('_date')
            && !field.endsWith('_time'));
        const hasAllFields = requiredFields.every((field) =>
            Object.prototype.hasOwnProperty.call(preview, field)
            && preview[field] !== null
            && preview[field] !== undefined
            && String(preview[field]).trim() !== ''
        ) && numericFields.every((field) => Number.isFinite(Number(preview[field])));
        if (!hasAllFields) {
            actionModalMessage.textContent = state.message
                || `Moving this booking costs an additional ${formatCurrency(preview.extra)}.`;
            return;
        }

        const id = String(state.bookingId);
        const booking = moveLocks.get(id)?.confirmed
            || confirmedBookings.get(id)
            || bookings.find((item) => String(item.id) === id);
        const court = String(booking?.court || 'Court');
        const content = make('div', 'booking-reschedule-summary');
        const routes = make('div', 'booking-reschedule-routes');
        const appendRoute = (label, date, start, end, emphasize = false) => {
            const route = make(
                'div',
                `booking-reschedule-route${emphasize ? ' is-target' : ''}`
            );
            const details = make('div', 'booking-reschedule-route-details');
            route.append(make('strong', 'booking-reschedule-route-label', label));
            details.append(
                make('strong', 'booking-reschedule-court', court),
                make('span', 'booking-reschedule-date', formatFullWeekdayDate(date)),
                make('span', 'booking-reschedule-time', `${formatClock(start)}–${formatClock(end)}`)
            );
            route.append(details);
            routes.append(route);
        };
        const appendAmount = (container, label, amount, extra = false) => {
            const row = make(
                'div',
                `booking-reschedule-detail-row${extra ? ' is-extra' : ''}`
            );
            const rowLabel = make('span', 'booking-reschedule-detail-label', label);
            if (extra) rowLabel.append(make('span', 'booking-reschedule-due', 'Due now'));
            row.append(rowLabel, make('strong', 'booking-reschedule-detail-value', formatCurrency(amount)));
            container.append(row);
        };

        appendRoute('From', preview.old_date, preview.old_start_time, preview.old_end_time);
        appendRoute('To', preview.new_date, preview.new_start_time, preview.new_end_time, true);
        content.append(routes);

        const prices = make('section', 'booking-reschedule-section');
        prices.append(make('h3', 'booking-reschedule-section-title', 'Price breakdown'));
        appendAmount(prices, 'Amount paid', preview.old_price);
        appendAmount(prices, 'New price', preview.new_price);
        appendAmount(prices, 'Additional cost', preview.extra, true);
        content.append(prices);

        const credit = make('section', 'booking-reschedule-section');
        credit.append(make('h3', 'booking-reschedule-section-title', 'Credit'));
        const givenDebit = Number(preview.debit_credit);
        const reservedDebit = Number(preview.debit_reserved_credit);
        if (givenDebit > 0) appendAmount(credit, 'Paid from given credit', givenDebit);
        if (reservedDebit > 0) appendAmount(credit, 'Paid from reserved credit', reservedDebit);
        const balanceBefore = Number(preview.given_balance) + Number(preview.reserved_balance);
        const balanceAfter = Number(preview.given_balance_after) + Number(preview.reserved_balance_after);
        credit.append(make(
            'p',
            'booking-reschedule-balance',
            `Your balance: ${formatCurrency(balanceBefore)} → ${formatCurrency(balanceAfter)}`
        ));
        content.append(credit);

        const reason = String(preview.reason).trim();
        const reasonText = reason.toLowerCase() === 'peak time'
            ? 'Peak time pricing applies to the new slot.'
            : `Reason: ${reason}.`;
        content.append(make('p', 'booking-reschedule-reason', reasonText));
        content.append(make(
            'p',
            'booking-reschedule-note',
            'The extra is deducted from your credit when you confirm. You can drag the booking back to a cheaper slot later to get credit back.'
        ));
        actionModalMessage.replaceChildren(content);
    };

    const showActionModal = (state) => {
        if (!actionModal) return;
        actionModalState = state;
        modalOpener = document.activeElement;
        actionModalTitle.textContent = state.title;
        if (state.kind === 'reschedule') renderRescheduleModalMessage(state);
        else actionModalMessage.textContent = state.message;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        actionModalConfirm.textContent = state.confirmText;
        actionModal.hidden = false;
        setInteractionBusy(false);
        actionModalConfirm.focus();
    };

    const closeActionModal = () => {
        if (!actionModal || actionModal.hidden || interactionBusy) return;
        const closingState = actionModalState;
        actionModal.hidden = true;
        actionModalState = null;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        if (closingState?.kind === 'reschedule') {
            rollbackMove(closingState.bookingId);
            setMoveHint('');
        }
        setInteractionBusy(false);
        if (modalOpener?.isConnected) modalOpener.focus();
        modalOpener = null;
    };

    const postJsonToUrl = async (url, payload, signal = null, useTimeout = false) => {
        const safeUrl = safeSameOriginHttpUrl(url);
        if (!safeUrl) throw new Error('The action URL is invalid.');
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
        if (signal) options.signal = signal;
        if (payload !== null) {
            headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(payload);
        }

        if (useTimeout) {
            return fetchJsonWithTimeout(safeUrl, options, 'The server response was not valid JSON.', signal);
        }
        const response = await fetch(safeUrl, options);
        return readJsonResponse(response, 'The server response was not valid JSON.');
    };

    const postJson = async (dataKey, bookingId, payload, signal = null, useTimeout = false) => {
        const template = detailsOverlay.dataset[dataKey];
        if (!template) throw new Error('The action URL is unavailable.');
        const url = template.replace(':id', encodeURIComponent(String(bookingId)));
        return postJsonToUrl(url, payload, signal, useTimeout);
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
        const start = normalizeClock(
            updatedBooking.start_time || updatedBooking.start || preview.new_start_time,
            target.start_time
        );
        const duration = Number(activeDetails?.duration_minutes)
            || (preview.new_end_time ? (toMinutes(preview.new_end_time) - toMinutes(start) + 1440) % 1440 : 0);
        const endAt = toMinutes(start) + duration;
        const computedEnd = `${pad(Math.floor((endAt % 1440) / 60))}:${pad(endAt % 60)}`;
        const end = normalizeClock(
            updatedBooking.end_time || updatedBooking.end || preview.new_end_time,
            computedEnd
        );
        const cells = row.querySelectorAll('td');
        if (cells[1]) cells[1].textContent = formatListDate(date);
        if (cells[2]) cells[2].textContent = `${formatClock(start)} – ${formatClock(end)}`;
        const amount = Number(responseData.new_price ?? updatedBooking.amount);
        if (cells[3] && Number.isFinite(amount)) cells[3].textContent = `₱${amount.toFixed(2)}`;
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

    const refreshBookingViews = async (bookingId, reopenDetails = true) => {
        const controller = new AbortController();
        const timeout = window.setTimeout(() => controller.abort(), 10000);
        invalidateCalendarCaches();
        try {
            await loadCalendarRange(controller.signal, true);
            if (reopenDetails && !controller.signal.aborted && !detailsOverlay.hidden) {
                loadedDetailsKey = null;
                await openDetails(bookingId, detailsOpener, true, controller.signal);
            }
        } finally {
            window.clearTimeout(timeout);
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
        scheduleCalendarRangeLoad();
    };

    const busyTypeConfig = {
        booked: { className: 'busy-booked', label: 'Booking', icon: 'book' },
        walk_in: { className: 'busy-booked', label: 'Booking', icon: 'book' },
        open_play: { className: 'busy-open-play', label: 'Open play', icon: 'people' },
        blocked: { className: 'busy-closed', label: 'Closed', icon: 'lock' },
        closed: { className: 'busy-closed', label: 'Closed', icon: 'lock' },
        maintenance: { className: 'busy-maintenance', label: 'Maintenance', icon: 'wrench' },
    };
    const getBusyTypeConfig = (type) => (
        Object.prototype.hasOwnProperty.call(busyTypeConfig, type)
            ? busyTypeConfig[type]
            : busyTypeConfig.blocked
    );
    const busyIconMarkup = {
        book: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M5 4.5h12a2 2 0 0 1 2 2v13H8a3 3 0 0 1-3-3v-12Z"/><path d="M8 19.5a3 3 0 0 1-3-3M9 8h7M9 12h7"/></svg>',
        lock: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><rect x="5" y="10" width="14" height="11" rx="2"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/><path d="M12 14v3"/></svg>',
        people: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>',
        wrench: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M14.5 6.5a5 5 0 0 0-6.6 6.6L3 18l3 3 4.9-4.9a5 5 0 0 0 6.6-6.6L14 13l-3-3 3.5-3.5Z"/></svg>',
        check: '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m5 12.5 4.5 4.5L19 7"/></svg>',
    };

    const renderCalendar = () => {
        const range = visibleRange();
        const dates = Array.from({ length: range.count }, (_, index) => addDays(range.start, index));
        const dateValues = dates.map(toDateValue);
        const calendarBookings = bookings.map((booking) => {
            const moveState = moveLocks.get(String(booking.id));
            if (!moveState) return booking;
            if (!moveState.optimisticBooking) return { ...booking, _movePending: true };
            return {
                ...moveState.optimisticBooking,
                _movePending: moveState.phase === 'pending-confirm',
                _moveSaving: moveState.phase === 'saving',
            };
        });
        const displayedBookings = calendarBookings.filter((booking) => dateValues.includes(booking.date));
        const calendarBusyRanges = dates.flatMap((date) => {
            const dateValue = toDateValue(date);
            return busyRanges.map((range) => {
                const segment = busySegmentForDate(range, dateValue);
                return segment ? { ...segment, date: dateValue } : null;
            }).filter(Boolean);
        });
        const summary = document.getElementById('myBookingsCalendarSummary');
        const heading = document.getElementById('myBookingsCalendarHeading');
        const isWeek = range.label === 'week';
        const startHour = Math.min(
            6,
            ...calendarBookings.map((booking) => Math.floor(toMinutes(booking.start) / 60)),
            ...calendarBusyRanges.map((item) => Math.floor(item.start / 60))
        );
        const endHour = Math.max(
            24,
            ...calendarBookings.map((booking) => Math.ceil((toMinutes(booking.end) || 1440) / 60)),
            ...calendarBusyRanges.map((item) => Math.ceil(item.end / 60))
        );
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
            const dateBusy = calendarBusyRanges
                .filter((item) => item.date === dateValue)
                .sort((a, b) => a.start - b.start || String(a.range.court).localeCompare(String(b.range.court)));
            const busyLaneEnds = [];
            dateBusy.forEach((item) => {
                let lane = busyLaneEnds.findIndex((end) => end <= item.start);
                if (lane < 0) lane = busyLaneEnds.length;
                item.lane = lane;
                busyLaneEnds[lane] = item.end;
            });
            dateBusy.forEach((item) => { item.laneCount = Math.max(1, busyLaneEnds.length); });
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

            dateBusy.forEach(({ range, start, end, lane, laneCount }) => {
                const config = getBusyTypeConfig(range.type);
                const isOpenPlay = range.type === 'open_play';
                if (isOpenPlay && displayedBookings.some((item) => isOpenPlayBooking(item)
                    && item.date === dateValue
                    && toMinutes(item.start) === start
                    && (toMinutes(item.end) || 1440) === end)) return;
                const top = ((start - (startHour * 60)) / 60) * rowHeight;
                const bottom = Math.min(chartHeight, ((end - (startHour * 60)) / 60) * rowHeight);
                if (top < 0 || top >= chartHeight || bottom <= top) return;
                const height = Math.max(16, bottom - top);
                const busyBar = make('div', `court-month-busy-bar ${config.className}`);
                busyBar.classList.toggle('is-compact', height <= (isOpenPlay ? rowHeight : rowHeight / 2));
                const isJoined = isOpenPlay && range.joined === true;
                busyBar.classList.toggle('is-joined', isJoined);
                busyBar.style.cssText = `position:absolute;top:${top}px;left:calc(${lane * 100 / laneCount}% + 2px);width:calc(${100 / laneCount}% - 4px);height:${height}px;`;
                busyBar.insertAdjacentHTML('afterbegin', busyIconMarkup[config.icon]);
                if (isOpenPlay) {
                    const slotsValue = Number(range.slots_left);
                    const slotsLeft = Number.isFinite(slotsValue) ? Math.max(0, Math.floor(slotsValue)) : 0;
                    const slotsLabel = slotsLeft === 0
                        ? 'Full'
                        : `${slotsLeft} slot${slotsLeft === 1 ? '' : 's'} left`;
                    const startTime = String(range.start || '').slice(11, 16);
                    const endTime = String(range.end || '').slice(11, 16);
                    const timeRange = `${formatClock(startTime)}–${formatClock(endTime)}`;
                    const rangeDate = parseDate(String(range.start || '').slice(0, 10));
                    const dateLabel = Number.isNaN(rangeDate.getTime())
                        ? String(range.start || '').slice(0, 10)
                        : rangeDate.toLocaleDateString('en-US', {
                            weekday: 'short',
                            month: 'short',
                            day: 'numeric',
                        });
                    const joinUrl = safeSameOriginHttpUrl(range.join_url);
                    const label = `${config.label} ${timeRange}`;
                    const registrationId = String(range.registration_id || '');
                    const hasRegistrationId = /^\d+$/.test(registrationId);
                    busyBar.setAttribute('role', isJoined ? 'button' : 'link');
                    busyBar.setAttribute('tabindex', '0');
                    busyBar.setAttribute('aria-label', isJoined
                        ? `Joined open play, ${dateLabel}, ${formatClock(startTime)} to ${formatClock(endTime)}`
                        : `Open play, ${dateLabel}, ${formatClock(startTime)} to ${formatClock(endTime)}, ${slotsLabel}`);
                    if ((isJoined && !hasRegistrationId) || (!isJoined && !joinUrl)) {
                        busyBar.setAttribute('aria-disabled', 'true');
                    }
                    busyBar.classList.toggle('is-full', slotsLeft === 0);
                    busyBar.title = `${isJoined ? 'Joined open play' : 'Open play'} · ${dateLabel} · ${timeRange} · ${slotsLabel}`;
                    const labelNode = make('span', 'court-month-busy-label');
                    labelNode.append(document.createTextNode(label));
                    let compactMeta = null;
                    if (isJoined) {
                        const joinedLabel = make('span', 'court-month-busy-joined');
                        joinedLabel.insertAdjacentHTML('afterbegin', busyIconMarkup.check);
                        joinedLabel.append(document.createTextNode('Joined'));
                        labelNode.append(document.createTextNode(' · '), joinedLabel);

                        compactMeta = make('span', 'court-month-busy-compact-meta');
                        compactMeta.insertAdjacentHTML('afterbegin', busyIconMarkup.check);
                        compactMeta.append(
                            make('span', '', 'Joined'),
                            make('span', 'court-month-busy-compact-slots', slotsLabel)
                        );
                    }
                    const slotsNode = make('span', 'court-month-busy-slots', slotsLabel);
                    busyBar.append(labelNode);
                    if (compactMeta) busyBar.append(compactMeta);
                    busyBar.append(slotsNode);
                    const activateOpenPlay = (event) => {
                        event.preventDefault();
                        event.stopPropagation();
                        if (calendarView.classList.contains('is-dragging')
                            || document.body.classList.contains('booking-calendar-dragging')
                            || suppressedDragClickId !== null) {
                            return;
                        }
                        if (isJoined) {
                            if (hasRegistrationId) {
                                openDetails(registrationId, busyBar, false, null, 'open_play');
                            }
                            return;
                        }
                        if (!joinUrl) return;
                        window.location.assign(joinUrl);
                    };
                    busyBar.addEventListener('click', activateOpenPlay);
                    busyBar.addEventListener('keydown', (event) => {
                        if (event.key === 'Enter' || event.key === ' ') activateOpenPlay(event);
                    });
                } else {
                    busyBar.setAttribute('aria-hidden', 'true');
                    busyBar.title = config.label;
                    busyBar.append(make('span', 'court-month-busy-label', config.label));
                }
                column.append(busyBar);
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
                const joinedOpenPlay = isOpenPlayBooking(booking);
                if (joinedOpenPlay) {
                    bar.classList.add('is-open-play-booking');
                    bar.title = `Joined open play · ${eventTime}`;
                    bar.setAttribute('aria-label', `Joined open play, ${booking.court}, ${eventTime}`);
                }
                bar.classList.add('is-clickable');
                if (booking._movePending) bar.classList.add('is-move-pending');
                if (booking._moveSaving) bar.classList.add('is-move-saving');
                const bookingId = String(booking.id);
                const dragGuards = {
                    inputSupported: pointerDraggingSupported || touchDraggingSupported,
                    notOpenPlay: !isOpenPlayBooking(booking),
                    notStacked: !isStacked,
                    upcoming: isUpcomingCalendarBooking(booking),
                    notLocked: !moveLocks.has(bookingId),
                    notInFlight: !inFlightBookings.has(bookingId),
                    noMoveInProgress: !moveBooking,
                    interactionIdle: !interactionBusy,
                    noDropPending: !dragDropPending,
                    calendarReady: calendarScroll.getAttribute('aria-busy') !== 'true',
                    gridReady: grid.getAttribute('aria-busy') !== 'true',
                };
                const canDrag = Object.values(dragGuards).every(Boolean);
                if (canDrag) bar.classList.add('is-draggable');
                bar.append(
                    make('span', 'court-month-bar-copy', booking.court),
                    make('span', 'court-month-bar-time', eventTime)
                );
                if (joinedOpenPlay) {
                    const joinedLabel = make('span', 'court-month-bar-joined');
                    joinedLabel.insertAdjacentHTML('afterbegin', busyIconMarkup.check);
                    joinedLabel.append(document.createTextNode('Joined'));
                    bar.append(joinedLabel);
                }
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
        if (bookingDrag?.started) {
            if (bookingDrag.moveOptionsStatus === 'error') clearMoveOptionOverlays();
            else applyMoveOptionOverlays(bookingDrag);
        }
    };

    const clearDragHighlights = () => {
        grid.querySelectorAll('.is-drag-target, .is-drag-target-invalid')
            .forEach((cell) => cell.classList.remove('is-drag-target', 'is-drag-target-invalid'));
    };

    const clearDragVisuals = (state) => {
        clearDragHighlights();
        state.ghost?.remove();
        state.clone?.remove();
        document.querySelectorAll('.booking-calendar-drag-clone, .booking-calendar-drag-ghost')
            .forEach((overlay) => overlay.remove());
        if (state.animationFrame) cancelAnimationFrame(state.animationFrame);
        state.animationFrame = 0;
        state.ghost = null;
        state.clone = null;
        state.started = false;
        state.dragMoved = false;
        if (bookingDrag === state) bookingDrag = null;
        state.bar.classList.remove('is-dragging');
        state.bar.classList.remove('is-move-pending');
        calendarView.classList.remove('is-dragging');
        document.body.classList.remove('booking-calendar-dragging');
        console.assert(
            !document.querySelector('.booking-calendar-drag-clone, .booking-calendar-drag-ghost'),
            'Calendar drag overlays were not fully removed.'
        );
    };

    const clearDragTarget = (state) => {
        clearDragHighlights();
        state.target = null;
        if (state.ghost) state.ghost.hidden = true;
    };

    const clearMoveOptionOverlays = () => {
        grid.classList.remove('has-move-options', 'is-loading-move-options');
        grid.dataset.moveOptionsBusy = 'false';
        grid.querySelectorAll('.is-move-option-dimmed, .is-move-option-allowed, .is-move-option-extra')
            .forEach((cell) => cell.classList.remove(
                'is-move-option-dimmed',
                'is-move-option-allowed',
                'is-move-option-extra'
            ));
        if (moveLegend) moveLegend.hidden = true;
    };

    const resetMoveState = (bookingId = null, { shake = false } = {}) => {
        const id = bookingId === null ? null : String(bookingId);
        const dragStates = new Set([bookingDrag, pendingDropState].filter(Boolean));
        const shakeId = shake ? (id || String(moveBooking?.id || '')) : '';

        moveLocks.forEach((moveState, moveId) => {
            moveState.cancelled = true;
            moveState.previewController?.abort();
            moveState.actionController?.abort();
            const bookingIndex = bookings.findIndex((booking) => String(booking.id) === moveId);
            if (bookingIndex >= 0) bookings[bookingIndex] = { ...moveState.confirmed };
            confirmedBookings.set(moveId, { ...moveState.confirmed });
        });
        if (id && !moveLocks.has(id)) {
            const confirmed = confirmedBookings.get(id);
            const bookingIndex = bookings.findIndex((booking) => String(booking.id) === id);
            if (confirmed && bookingIndex >= 0) bookings[bookingIndex] = { ...confirmed };
        }
        moveLocks.clear();
        inFlightBookings.clear();

        dragStates.forEach((state) => {
            state.cancelled = true;
            state.started = false;
            state.dragMoved = false;
            state.target = null;
            state.moveOptions = [];
            state.moveOptionsStatus = 'idle';
            state.moveOptionsSequence += 1;
            state.moveOptionsPromise = null;
            if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
            clearDragVisuals(state);
        });
        moveOptionsControllers.forEach((controller) => controller.abort());
        moveOptionsControllers.clear();
        moveOptionsRequests.clear();
        moveOptionsCache.clear();
        moveOptionsCacheVersion += 1;

        bookingDrag = null;
        pendingDropState = null;
        dragDropPending = false;
        moveBooking = null;
        clearMoveOptionOverlays();
        clearDragHighlights();
        grid.querySelectorAll('.court-month-bar.is-dragging, .court-month-bar.is-move-pending')
            .forEach((bar) => bar.classList.remove('is-dragging', 'is-move-pending'));
        document.querySelectorAll('.booking-calendar-drag-clone, .booking-calendar-drag-ghost')
            .forEach((overlay) => overlay.remove());
        calendarView.classList.remove('is-dragging');
        document.body.classList.remove('booking-calendar-dragging');
        setInteractionBusy(false);
        setMoveHint('');
        renderCalendar();
        if (shakeId) shakeBooking(shakeId);
    };

    const getMoveOption = (state, date, startTime) => {
    const option = state.moveOptions?.find((item) =>
        String(item.date).slice(0, 10) === date
        && String(item.start_time).slice(0, 5) === String(startTime).slice(0, 5)
    ) || null;
        return option && !overlapsUnavailableBusy(date, toMinutes(startTime), state.durationMinutes)
            ? option : null;
    };

    const cancelMoveOptionsRequest = (state) => {
        const requestKey = `${String(state.booking.id)}:${state.moveOptionsRangeKey}`;
        const controller = moveOptionsControllers.get(requestKey);
        if (state.moveOptionsStatus !== 'loading') return;
        state.moveOptionsSequence += 1;
        state.moveOptionsStatus = 'cancelled';
        controller?.abort();
        moveOptionsControllers.delete(requestKey);
        moveOptionsRequests.delete(requestKey);
    };

    const applyMoveOptionOverlays = (state) => {
        if (state.moveOptionsStatus === 'error') {
            clearMoveOptionOverlays();
            return;
        }
        if (state.moveOptionsStatus === 'loaded' && !state.moveOptions?.length) {
            clearMoveOptionOverlays();
            return;
        }
        grid.classList.add('has-move-options');
        grid.querySelectorAll('.is-move-option-dimmed, .is-move-option-allowed, .is-move-option-extra')
            .forEach((cell) => {
                cell.classList.remove('is-move-option-allowed', 'is-move-option-extra');
                cell.classList.add('is-move-option-dimmed');
            });
        if (moveLegend) moveLegend.hidden = false;
        if (state.moveOptionsStatus === 'loading') {
            grid.classList.add('is-loading-move-options');
            grid.dataset.moveOptionsBusy = 'true';
            return;
        }
        grid.classList.remove('is-loading-move-options');
        grid.dataset.moveOptionsBusy = 'false';
        if (state.moveOptionsStatus !== 'loaded') return;

        const isMonthView = !monthInput.hidden;
        const cells = Array.from(grid.querySelectorAll('.court-month-hour-cell[data-slot-date][data-slot-time]'));
        state.moveOptions.forEach((option) => {
            const date = String(option.date).slice(0, 10);
            const startTime = String(option.start_time).slice(0, 5);
            if (overlapsUnavailableBusy(date, toMinutes(startTime), state.durationMinutes)) return;
            if (isMonthView && startTime !== String(state.booking.start).slice(0, 5)) return;
            if (!isMonthView && toMinutes(startTime) % 60 !== 0) return;
            const start = toMinutes(startTime);
            const end = start + state.durationMinutes;
            const startDate = parseDate(date).getTime();
            cells.forEach((cell) => {
                const dayOffset = Math.round((parseDate(cell.dataset.slotDate).getTime() - startDate) / 86400000);
                const cellStart = (dayOffset * 1440) + toMinutes(cell.dataset.slotTime);
                if (cellStart >= end || cellStart + 60 <= start) return;
                cell.classList.remove('is-move-option-dimmed');
                cell.classList.add(option.needs_extra ? 'is-move-option-extra' : 'is-move-option-allowed');
            });
        });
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
            : cells[Math.min(cells.length - 1, Math.max(0,
                Math.round((point.clientY - firstCellRect.top) / firstCellRect.height)))];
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
        const isConflict = bookings.some((booking) => {
            if (String(booking.id) === String(state.booking.id)
                || String(booking.status).toLowerCase() === 'cancelled'
                || String(booking.court) !== String(state.booking.court)) return false;
            const otherStart = parseDate(booking.date).getTime() + toMinutes(booking.start) * 60000;
            let otherEndMinutes = toMinutes(booking.end);
            if (otherEndMinutes <= toMinutes(booking.start)) otherEndMinutes += 1440;
            const otherEnd = parseDate(booking.date).getTime() + otherEndMinutes * 60000;
            const targetStart = parseDate(date).getTime() + targetStartMinutes * 60000;
            const targetEnd = targetStart + duration * 60000;
            return targetStart < otherEnd && targetEnd > otherStart;
        });
        const isBlocked = overlapsUnavailableBusy(date, targetStartMinutes, duration);
        const optionRangeMatches = state.moveOptionsRangeKey === visibleRangeKey();
        const optionsLoaded = state.moveOptionsStatus === 'loaded'
            && optionRangeMatches
            && Array.isArray(state.moveOptions)
            && state.moveOptions.length > 0;
        const moveOption = optionsLoaded ? getMoveOption(state, date, startTime) : null;
        const isInvalid = isPast || isConflict || isBlocked;
        const skipTargetHighlight = optionsLoaded && !moveOption;

        clearDragHighlights();
        Array.from(grid.querySelectorAll('.court-month-hour-cell[data-slot-date][data-slot-time]'))
            .filter((slot) => {
                if (slot.dataset.slotDate !== date) return false;
                const slotStart = toMinutes(slot.dataset.slotTime);
                return slotStart < endMinutes && slotStart + 60 > targetStartMinutes;
            })
            .forEach((slot) => {
                if (isInvalid) slot.classList.add('is-drag-target-invalid');
                else if (!skipTargetHighlight) slot.classList.add('is-drag-target');
            });

        state.target = {
            date,
            start_time: startTime,
            isPast,
            isConflict,
            isBlocked,
            isAllowed: Boolean(moveOption),
            needsExtra: Boolean(moveOption?.needs_extra),
        };
        state.ghost.hidden = false;
        state.ghost.classList.toggle('is-invalid', isInvalid);
        state.ghost.classList.toggle('is-conflict', isInvalid);
        state.ghost.classList.toggle('is-extra', Boolean(moveOption?.needs_extra));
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

    const dragHitPoint = (state) => ({
        clientX: state.pointerX - state.grabX + (state.clone?.offsetWidth || 0) / 2,
        clientY: state.pointerY - state.grabY - state.liftOffset,
    });

    const animateDragClone = (state) => {
        state.animationFrame = 0;
        if (!state.clone) return;
        const now = performance.now();
        const deltaX = state.pointerX - state.lastFrameX;
        state.lastFrameX = state.pointerX;
        const currentDx = now - state.lastPointerAt < 80 ? deltaX : 0;
        state.smoothedDx = (state.smoothedDx * 0.7) + (currentDx * 0.3);
        const targetAngle = state.reducedMotion ? 0 : Math.max(-10, Math.min(10, state.smoothedDx * 1.15));
        state.angle += (targetAngle - state.angle) * 0.18;
        const rotation = state.reducedMotion ? '' : ` rotate(${state.angle.toFixed(2)}deg)`;
        const scale = state.reducedMotion ? 1 : 1.02;
        state.clone.style.transform = `translate3d(${state.pointerX - state.grabX}px, ${state.pointerY - state.grabY - state.liftOffset}px, 0)${rotation} scale(${scale})`;
        if (bookingDrag === state && state.started) {
            state.animationFrame = requestAnimationFrame(() => animateDragClone(state));
        }
    };

    const updateDragClone = (state, clientX, clientY) => {
        state.pointerX = clientX;
        state.pointerY = clientY;
        state.lastPointerAt = performance.now();
        if (!state.animationFrame) {
            state.animationFrame = requestAnimationFrame(() => animateDragClone(state));
        }
    };

    const startDragVisuals = (state) => {
        const rect = state.bar.getBoundingClientRect();
        state.clone = state.bar.cloneNode(true);
        state.clone.classList.add('booking-calendar-drag-clone');
        state.clone.replaceChildren(
            make('span', 'court-month-bar-copy', state.booking.court),
            make('span', 'court-month-bar-time', `${formatClock(state.booking.start)}–${formatClock(state.booking.end)}`)
        );
        state.clone.setAttribute('aria-hidden', 'true');
        Object.assign(state.clone.style, {
            position: 'fixed',
            left: '0',
            top: '0',
            width: `${rect.width}px`,
            height: `${rect.height}px`,
            opacity: '.96',
            pointerEvents: 'none',
            transformOrigin: `${state.grabX}px ${state.grabY}px`,
        });
        state.ghost = make('div', 'booking-calendar-drag-ghost');
        state.ghost.setAttribute('aria-hidden', 'true');
        document.body.append(state.clone, state.ghost);
        state.bar.classList.add('is-dragging');
        calendarView.classList.add('is-dragging');
        document.body.classList.add('booking-calendar-dragging');
        setMoveHint('');
        void loadMoveOptionsForDrag(state);
        updateDragClone(state, state.pointerX, state.pointerY);
        updateDragTarget(state, dragHitPoint(state));
    };

    const startBookingDrag = (event, booking, bar) => {
        if (!pointerDraggingSupported
            || event.button !== 0
            || event.isPrimary === false
            || event.pointerType === 'touch'
            || isOpenPlayBooking(booking)
            || !bar.classList.contains('is-draggable')
            || interactionBusy
            || dragDropPending
            || calendarScroll.getAttribute('aria-busy') === 'true'
            || grid.getAttribute('aria-busy') === 'true'
            || (actionModal && !actionModal.hidden)
            || moveLocks.has(String(booking.id))
            || inFlightBookings.has(String(booking.id))
            || !isUpcomingCalendarBooking(booking)) return;

        let end = toMinutes(booking.end);
        const start = toMinutes(booking.start);
        if (end <= start) end += 1440;
        const rect = bar.getBoundingClientRect();
        bookingDrag = {
            booking: { ...booking },
            bar,
            inputType: 'pointer',
            pointerId: event.pointerId,
            startX: event.clientX,
            startY: event.clientY,
            pointerX: event.clientX,
            pointerY: event.clientY,
            lastFrameX: event.clientX,
            lastPointerAt: performance.now(),
            smoothedDx: 0,
            angle: 0,
            grabX: event.clientX - rect.left,
            grabY: event.clientY - rect.top,
            liftOffset: 0,
            reducedMotion: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
            started: false,
            dragMoved: false,
            durationMinutes: end - start,
            target: null,
            ghost: null,
            clone: null,
            animationFrame: 0,
            moveOptions: [],
            moveOptionsStatus: 'idle',
            moveOptionsRangeKey: '',
            moveOptionsPromise: null,
            moveOptionsSequence: 0,
            cancelled: false,
        };
        try {
            bar.setPointerCapture(event.pointerId);
        } catch {
            // Pointer capture is optional on older browsers.
        }
    };

    const startTouchBookingDrag = (event, booking, bar) => {
        if (!touchDraggingSupported
            || isOpenPlayBooking(booking)
            || !bar.classList.contains('is-draggable')
            || interactionBusy
            || dragDropPending
            || calendarScroll.getAttribute('aria-busy') === 'true'
            || grid.getAttribute('aria-busy') === 'true'
            || (actionModal && !actionModal.hidden)
            || moveLocks.has(String(booking.id))
            || inFlightBookings.has(String(booking.id))
            || !isUpcomingCalendarBooking(booking)
            || bookingDrag
            || !event.changedTouches.length) return;

        const touch = event.changedTouches[0];
        let end = toMinutes(booking.end);
        const start = toMinutes(booking.start);
        if (end <= start) end += 1440;
        const rect = bar.getBoundingClientRect();
        const state = {
            booking: { ...booking },
            bar,
            inputType: 'touch',
            touchId: touch.identifier,
            startX: touch.clientX,
            startY: touch.clientY,
            pointerX: touch.clientX,
            pointerY: touch.clientY,
            lastFrameX: touch.clientX,
            lastPointerAt: performance.now(),
            smoothedDx: 0,
            angle: 0,
            grabX: touch.clientX - rect.left,
            grabY: touch.clientY - rect.top,
            liftOffset: 24,
            reducedMotion: window.matchMedia('(prefers-reduced-motion: reduce)').matches,
            started: false,
            dragMoved: false,
            durationMinutes: end - start,
            target: null,
            ghost: null,
            clone: null,
            animationFrame: 0,
            longPressTimer: null,
            touchActive: true,
            moveOptions: [],
            moveOptionsStatus: 'idle',
            moveOptionsRangeKey: '',
            moveOptionsPromise: null,
            moveOptionsSequence: 0,
            cancelled: false,
        };
        bookingDrag = state;
        state.longPressTimer = window.setTimeout(() => {
            if (bookingDrag !== state || !state.touchActive) return;
            state.started = true;
            startDragVisuals(state);
        }, 450);
    };

    const handleCalendarPointerDown = (event) => {
        const bar = event.target.closest?.('.court-month-bar[data-booking-id]');
        if (!bar || !grid.contains(bar) || !bar.classList.contains('is-draggable')) return;
        const booking = bookings.find((item) => String(item.id) === bar.dataset.bookingId);
        if (booking) startBookingDrag(event, booking, bar);
    };

    const handleCalendarTouchStart = (event) => {
        const bar = event.target.closest?.('.court-month-bar[data-booking-id]');
        if (!bar || !grid.contains(bar) || !bar.classList.contains('is-draggable')) return;
        const booking = bookings.find((item) => String(item.id) === bar.dataset.bookingId);
        if (booking) startTouchBookingDrag(event, booking, bar);
    };

    const handleDragPointerMove = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'pointer' || event.pointerId !== state.pointerId) return;

        if (!state.started) {
            const distance = Math.hypot(event.clientX - state.startX, event.clientY - state.startY);
            if (distance <= 5) return;
            state.started = true;
            startDragVisuals(state);
        }

        event.preventDefault();
        updateDragClone(state, event.clientX, event.clientY);
        updateDragTarget(state, dragHitPoint(state));
    };

    const handleTouchDragMove = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'touch') return;
        const touch = Array.from(event.touches).find((item) => item.identifier === state.touchId);
        if (!touch) return;

        if (!state.started) {
            const distance = Math.hypot(touch.clientX - state.startX, touch.clientY - state.startY);
            if (distance >= 8) {
                window.clearTimeout(state.longPressTimer);
                bookingDrag = null;
                markDragClickHandled(state.booking.id);
            }
            return;
        }

        state.dragMoved = Math.hypot(touch.clientX - state.startX, touch.clientY - state.startY) > 5;
        if (event.cancelable) event.preventDefault();
        updateDragClone(state, touch.clientX, touch.clientY);
        updateDragTarget(state, dragHitPoint(state));
    };

    const markDragClickHandled = (bookingId) => {
        suppressedDragClickId = String(bookingId);
        if (suppressedDragClickTimer) window.clearTimeout(suppressedDragClickTimer);
        suppressedDragClickTimer = window.setTimeout(() => {
            suppressedDragClickId = null;
            suppressedDragClickTimer = null;
        }, 300);
    };

    const cancelActiveCalendarDrag = () => {
        const state = bookingDrag;
        if (!state?.started) return false;
        const bookingId = state.booking.id;
        resetMoveState(bookingId);
        markDragClickHandled(bookingId);
        return true;
    };

    const cancelPendingDrag = () => {
        const state = bookingDrag;
        if (!state) return false;
        if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
        state.touchActive = false;
        if (state.started) return cancelActiveCalendarDrag();
        bookingDrag = null;
        clearCheckingHint();
        return false;
    };

    const beginMoveAfterDrag = async (state, target) => {
        const bookingId = String(state.booking.id);
        const operationToken = Symbol(bookingId);
        let moveState = null;
        let ownsBusyState = false;
        let ownsInFlightLock = false;
        let ownsDropState = false;
        let failed = false;
        state.operationToken = operationToken;

        try {
            if (moveLocks.has(bookingId) || inFlightBookings.has(bookingId) || interactionBusy) return;
            inFlightBookings.add(bookingId);
            ownsInFlightLock = true;
            pendingDropState = state;
            ownsDropState = true;
            dragDropPending = true;
            clearMoveOptionOverlays();

            const originalStart = String(state.booking.start).slice(0, 5);
            if (target && target.date === state.booking.date && target.start_time === originalStart) return;
            if (!target || target.isPast || target.isConflict) {
                const invalidMove = new Error('The selected time is not available.');
                invalidMove.code = 'conflict';
                throw invalidMove;
            }

            let optionsUnavailable = !Array.isArray(state.moveOptions) || state.moveOptions.length === 0;
            if (state.moveOptionsStatus === 'loading') {
                cancelMoveOptionsRequest(state);
                optionsUnavailable = true;
            } else if (state.moveOptionsStatus === 'error') {
                optionsUnavailable = true;
            } else if (state.moveOptionsStatus !== 'loaded') {
                optionsUnavailable = true;
            }

            if (!optionsUnavailable && !getMoveOption(state, target.date, target.start_time)) {
                optionsUnavailable = true;
            }

            const confirmed = confirmedBookings.get(bookingId)
                || bookings.find((booking) => String(booking.id) === bookingId);
            if (!confirmed) throw new Error('The booking is no longer available.');
            moveState = {
                confirmed: { ...confirmed },
                target: { date: target.date, start_time: target.start_time },
                durationMinutes: state.durationMinutes,
                phase: 'preview',
                optimisticBooking: null,
                previewController: null,
                actionController: null,
                operationToken,
                optionsUnavailable,
            };
            moveLocks.set(bookingId, moveState);
            moveBooking = { ...confirmed };
            renderCalendar();
            ownsBusyState = true;
            await requestMovePreview(target.date, target.start_time, operationToken);
        } catch (error) {
            failed = true;
            if (state.cancelled || error.name === 'AbortError') {
                resetMoveState(bookingId);
                return;
            }

            const shouldShake = error.status !== 429 && !changedBookingCodes.has(error.code);
            resetMoveState(bookingId, { shake: shouldShake });
            if (error.status === 429) {
                setMoveHint('');
                showToast(rateLimitMessage(error), 'warning');
                return;
            }
            if (invalidMoveCodes.has(error.code)) {
                setMoveHint('');
                showToast(invalidMoveMessage(error.code), 'error');
                return;
            }
            if (changedBookingCodes.has(error.code)) {
                setMoveHint('');
                void refreshBookingViews(bookingId);
                return;
            }

            setMoveHint('');
            showToast('Could not reschedule this booking. Please try again.', 'error');
        } finally {
            if (ownsInFlightLock) {
                inFlightBookings.delete(bookingId);
            }
            if (failed && moveState && moveLocks.get(bookingId) === moveState) {
                const bookingIndex = bookings.findIndex((booking) => String(booking.id) === bookingId);
                if (bookingIndex >= 0) bookings[bookingIndex] = { ...moveState.confirmed };
                confirmedBookings.set(bookingId, { ...moveState.confirmed });
                moveLocks.delete(bookingId);
            }
            const pendingConfirmation = !failed
                && moveState
                && moveLocks.get(bookingId) === moveState
                && moveState.phase === 'pending-confirm';
            if (failed || (ownsDropState && !pendingConfirmation)) {
                resetMoveState(bookingId);
            } else {
                if (state.moveOptionsStatus === 'loading') cancelMoveOptionsRequest(state);
                if (pendingDropState === state) pendingDropState = null;
                clearMoveOptionOverlays();
                clearDragVisuals(state);
                if (ownsDropState) dragDropPending = false;
                if (ownsBusyState && interactionBusy) setInteractionBusy(false);
                if (calendarMoveHint?.textContent === 'Checking available move times…'
                    || calendarMoveHint?.textContent === 'Checking selected time…') {
                    setMoveHint('');
                }
                if (ownsInFlightLock) renderCalendar();
            }
        }
    };

    const submitDragDrop = (state) => {
        const target = state.target;
        if (state.inputType === 'touch' && !state.dragMoved) {
            cancelMoveOptionsRequest(state);
            state.started = false;
            clearDragVisuals(state);
            return;
        }
        void beginMoveAfterDrag(state, target);
    };

    const handleDragPointerUp = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'pointer' || event.pointerId !== state.pointerId) return;
        if (state.started) {
            state.pointerX = event.clientX;
            state.pointerY = event.clientY;
            updateDragTarget(state, dragHitPoint(state));
        }
        bookingDrag = null;
        if (!state.started) {
            clearDragVisuals(state);
            return;
        }

        markDragClickHandled(state.booking.id);
        const hasTarget = Boolean(state.target);
        clearDragVisuals(state);
        setMoveHint('');
        if (hasTarget) state.bar.classList.add('is-move-pending');
        submitDragDrop(state);
    };

    const handleTouchDragEnd = (event) => {
        const state = bookingDrag;
        if (!state || state.inputType !== 'touch') return;
        const touch = Array.from(event.changedTouches).find((item) => item.identifier === state.touchId);
        if (!touch) return;
        state.touchActive = false;
        state.pointerX = touch.clientX;
        state.pointerY = touch.clientY;
        if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
        if (state.started) updateDragTarget(state, dragHitPoint(state));
        bookingDrag = null;
        if (!state.started) {
            clearDragVisuals(state);
            return;
        }
        markDragClickHandled(state.booking.id);
        const hasTarget = Boolean(state.target);
        clearDragVisuals(state);
        if (hasTarget) state.bar.classList.add('is-move-pending');
        submitDragDrop(state);
    };

    const cancelBookingDrag = () => {
        const state = bookingDrag;
        if (!state) return;
        const wasStarted = state.started;
        if (state.longPressTimer) window.clearTimeout(state.longPressTimer);
        state.cancelled = true;
        cancelMoveOptionsRequest(state);
        bookingDrag = null;
        clearMoveOptionOverlays();
        clearDragVisuals(state);
        state.started = false;
        setMoveHint(
            state.moveOptionsRateLimited
                ? rateLimitMessage(state.moveOptionsError)
                : (state.moveOptionsStatus === 'error' ? "Couldn't check available times." : ''),
            false,
            false,
            state.moveOptionsStatus === 'error'
        );
        if (wasStarted) markDragClickHandled(state.booking.id);
    };

    if (pointerDraggingSupported) {
        grid.addEventListener('pointerdown', handleCalendarPointerDown);
        window.addEventListener('pointermove', handleDragPointerMove, { passive: false });
        window.addEventListener('pointerup', handleDragPointerUp);
        window.addEventListener('pointercancel', cancelPendingDrag);
    }

    if (touchDraggingSupported) {
        grid.addEventListener('touchstart', handleCalendarTouchStart, { passive: true });
        document.addEventListener('touchmove', handleTouchDragMove, { passive: false });
        document.addEventListener('touchend', handleTouchDragEnd);
        document.addEventListener('touchcancel', cancelPendingDrag);
    }
    window.addEventListener('blur', cancelActiveCalendarDrag);

    const fetchBatchMoveOptions = (start, end) => {
        const rangeKey = `${start}:${end}`;
        const batchCacheKey = `batch:${rangeKey}`;
        if (moveOptionsCache.has(batchCacheKey)) {
            return Promise.resolve(moveOptionsCache.get(batchCacheKey));
        }
        if (moveOptionsRequests.has(batchCacheKey)) {
            return moveOptionsRequests.get(batchCacheKey);
        }

        const url = new URL(
            calendarView.dataset.moveOptionsBatchUrl || 'my-bookings/move-options-batch',
            window.location.href
        );
        url.searchParams.set('start', start);
        url.searchParams.set('end', end);
        const request = (async () => {
            const payload = await fetchJsonWithTimeout(url.toString(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            }, 'Move options response was not valid JSON.');
            if (!payload || typeof payload.options !== 'object') {
                throw new Error('Move options response was invalid.');
            }
            const byBooking = payload.options;
            Object.entries(byBooking).forEach(([bookingId, rawOptions]) => {
                if (!Array.isArray(rawOptions)) return;
                const options = rawOptions
                    .filter((option) => option
                        && typeof option.date === 'string'
                        && typeof option.start_time === 'string')
                    .map((option) => ({
                        date: option.date,
                        start_time: option.start_time,
                        needs_extra: typeof option.needs_extra === 'boolean'
                            ? option.needs_extra
                            : false,
                    }));
                moveOptionsCache.set(`${bookingId}:${rangeKey}`, options);
            });
            moveOptionsCache.set(batchCacheKey, byBooking);
            return byBooking;
        })();
        moveOptionsRequests.set(batchCacheKey, request);
        request.then(
            () => {
                if (moveOptionsRequests.get(batchCacheKey) === request) moveOptionsRequests.delete(batchCacheKey);
            },
            () => {
                if (moveOptionsRequests.get(batchCacheKey) === request) moveOptionsRequests.delete(batchCacheKey);
            }
        );
        return request;
    };

    const fetchMoveOptions = (bookingId, start, end, cacheKey) => {
        if (moveOptionsCache.has(cacheKey)) {
            return Promise.resolve(moveOptionsCache.get(cacheKey));
        }
        if (moveOptionsRequests.has(cacheKey)) {
            return moveOptionsRequests.get(cacheKey);
        }

        const request = (async () => {
            try {
                const byBooking = await fetchBatchMoveOptions(start, end);
                const options = byBooking[bookingId];
                return Array.isArray(options)
                    ? options.filter((option) => option && typeof option.date === 'string'
                        && typeof option.start_time === 'string')
                        .map((option) => ({
                            date: option.date,
                            start_time: option.start_time,
                            needs_extra: typeof option.needs_extra === 'boolean' ? option.needs_extra : false,
                        }))
                    : [];
            } catch (batchError) {
                moveOptionsCache.delete(cacheKey);
                const template = calendarView.dataset.moveOptionsUrl || 'my-bookings/:id/move-options';
                const url = new URL(
                    template.replace(':id', encodeURIComponent(String(bookingId))),
                    window.location.href
                );
                url.searchParams.set('start', start);
                url.searchParams.set('end', end);
                const payload = await fetchJsonWithTimeout(url.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                }, 'Move options response was not valid JSON.');
                if (!Array.isArray(payload.options)) throw batchError;
                const options = payload.options
                    .filter((option) => option && typeof option.date === 'string'
                        && typeof option.start_time === 'string')
                    .map((option) => ({
                        date: option.date,
                        start_time: option.start_time,
                        needs_extra: typeof option.needs_extra === 'boolean' ? option.needs_extra : false,
                    }));
                moveOptionsCache.set(cacheKey, options);
                return options;
            }
        })();
        moveOptionsRequests.set(cacheKey, request);
        request.then(
            () => {
                if (moveOptionsRequests.get(cacheKey) === request) {
                    moveOptionsRequests.delete(cacheKey);
                    moveOptionsControllers.delete(cacheKey);
                }
            },
            () => {
                if (moveOptionsRequests.get(cacheKey) === request) {
                    moveOptionsRequests.delete(cacheKey);
                    moveOptionsControllers.delete(cacheKey);
                }
            }
        );
        return request;
    };

    const loadMoveOptionsForDrag = (state) => {
        const range = visibleRange();
        const start = toDateValue(range.start);
        const end = toDateValue(addDays(range.start, range.count - 1));
        const rangeKey = `${start}:${end}`;
        if (state.moveOptionsRangeKey === rangeKey && state.moveOptionsStatus !== 'idle') {
            if (state.moveOptionsStatus === 'error' && !state.moveOptionsRetried) {
                state.moveOptionsRetried = true;
                state.moveOptionsStatus = 'idle';
            } else {
                return state.moveOptionsPromise || Promise.resolve();
            }
        }

        const sequence = ++state.moveOptionsSequence;
        state.moveOptionsRangeKey = rangeKey;
        state.moveOptionsStatus = 'loading';
        state.moveOptions = [];
        state.moveOptionsRateLimited = false;
        state.moveOptionsError = null;
        setMoveHint('Checking available move times…', false, true);
        applyMoveOptionOverlays(state);

        const promise = (async () => {
            try {
                const bookingId = String(state.booking.id);
                const options = await fetchMoveOptions(bookingId, start, end, `${bookingId}:${rangeKey}`);
                if (state.moveOptionsSequence !== sequence || state.moveOptionsRangeKey !== rangeKey) return;

                state.moveOptions = options;
                state.moveOptionsStatus = 'loaded';
                if (bookingDrag === state && state.started) {
                    setMoveHint('');
                    applyMoveOptionOverlays(state);
                    updateDragTarget(state, dragHitPoint(state));
                } else {
                    clearCheckingHint();
                }
            } catch (error) {
                console.warn('[move-options]', error.name, error.status, error.code, error.message);
                if (state.moveOptionsSequence !== sequence) return;
                state.moveOptions = [];
                state.moveOptionsStatus = 'error';
                state.moveOptionsRateLimited = error.status === 429;
                state.moveOptionsError = error;
                if (bookingDrag !== state) {
                    clearCheckingHint();
                    return;
                }
                if (error.code === 'open_play_fixed_time') {
                    resetMoveState(state.booking.id);
                    showToast("Open play sessions have a fixed time and can't be moved.", 'error');
                    return;
                }
                clearMoveOptionOverlays();
                setMoveHint(
                    "Couldn't check available times. The selected time will be checked before saving.",
                    false,
                    false,
                    true
                );
            }
        })();
        state.moveOptionsPromise = promise;
        return promise;
    };

    const fetchCalendarRange = (start, end, cacheKey, signal = null) => {
        if (calendarFeedCache.has(cacheKey)) {
            return Promise.resolve(calendarFeedCache.get(cacheKey));
        }
        if (calendarFeedRequests.has(cacheKey)) {
            return calendarFeedRequests.get(cacheKey);
        }

        const cacheVersion = calendarCacheVersion;
        const bookingsUrl = new URL('my-bookings/calendar-feed', window.location.href);
        const busyUrl = new URL(calendarView.dataset.busyFeedUrl || 'my-bookings/busy-feed', window.location.href);
        if (bookingDrag?.booking?.id) {
            busyUrl.searchParams.set('ignore_booking_id', String(bookingDrag.booking.id));
        }
        [bookingsUrl, busyUrl].forEach((url) => {
            url.searchParams.set('start', start);
            url.searchParams.set('end', end);
        });
        const request = (async () => {
            const [payload, busyPayload] = await Promise.all([
                fetchJsonWithTimeout(bookingsUrl.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal,
                }, 'Calendar response was not valid JSON.', signal),
                fetchJsonWithTimeout(busyUrl.toString(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                    signal,
                }, 'Busy calendar response was not valid JSON.', signal),
            ]);
            if (!Array.isArray(payload.bookings) || !Array.isArray(busyPayload.busy_ranges)) {
                throw new Error('Calendar feed response was invalid.');
            }
            const data = { bookings: payload.bookings, busyRanges: busyPayload.busy_ranges };
            if (cacheVersion === calendarCacheVersion) calendarFeedCache.set(cacheKey, data);
            return data;
        })();
        calendarFeedRequests.set(cacheKey, request);
        request.then(
            () => {
                if (calendarFeedRequests.get(cacheKey) === request) calendarFeedRequests.delete(cacheKey);
            },
            () => {
                if (calendarFeedRequests.get(cacheKey) === request) calendarFeedRequests.delete(cacheKey);
            }
        );
        return request;
    };

    const applyCalendarRange = (data, rangeKey, requestSequence) => {
        if (requestSequence !== calendarRequestSequence || visibleRangeKey() !== rangeKey) return;
        bookings = data.bookings;
        bookings.forEach((booking) => confirmedBookings.set(String(booking.id), { ...booking }));
        busyRanges = data.busyRanges;
        grid.setAttribute('aria-busy', 'false');
        renderCalendar();
        const range = visibleRange();
        [-range.count, range.count].forEach((offset) => {
            const adjacentStart = addDays(range.start, offset);
            const adjacentEnd = addDays(adjacentStart, range.count - 1);
            const adjacentStartValue = toDateValue(adjacentStart);
            const adjacentEndValue = toDateValue(adjacentEnd);
            const adjacentKey = `${adjacentStartValue}:${adjacentEndValue}`;
            void fetchCalendarRange(adjacentStartValue, adjacentEndValue, adjacentKey).catch(() => {});
            void fetchBatchMoveOptions(adjacentStartValue, adjacentEndValue).catch(() => {});
        });
        if (bookingDrag?.started) {
            updateDragTarget(bookingDrag, dragHitPoint(bookingDrag));
            if (bookingDrag.moveOptionsRangeKey !== rangeKey) {
                void loadMoveOptionsForDrag(bookingDrag);
            }
        }
    };

    const configureCalendarSkeleton = () => {
        const range = visibleRange();
        const dates = Array.from({ length: range.count }, (_, index) => toDateValue(addDays(range.start, index)));
        const calendarBookings = bookings.map((booking) => {
            const moveState = moveLocks.get(String(booking.id));
            return moveState?.optimisticBooking || booking;
        });
        const visibleBusyRanges = dates.flatMap((date) =>
            busyRanges.map((busyRange) => {
                const segment = busySegmentForDate(busyRange, date);
                return segment ? { ...segment, date } : null;
            }).filter(Boolean)
        );
        const startHour = Math.min(
            6,
            ...calendarBookings.map((booking) => Math.floor(toMinutes(booking.start) / 60)),
            ...visibleBusyRanges.map((item) => Math.floor(item.start / 60))
        );
        const endHour = Math.max(
            24,
            ...calendarBookings.map((booking) => Math.ceil((toMinutes(booking.end) || 1440) / 60)),
            ...visibleBusyRanges.map((item) => Math.ceil(item.end / 60))
        );
        const isWeek = range.label === 'week';
        calendarSkeleton.classList.toggle('my-bookings-calendar-skeleton--week', isWeek);
        calendarSkeleton.classList.toggle('my-bookings-calendar-skeleton--month', !isWeek);
        calendarSkeleton.style.setProperty('--my-bookings-calendar-grid-width', `${64 + (range.count * 90)}px`);
        calendarSkeleton.style.setProperty('--my-bookings-calendar-body-height', `${(endHour - startHour) * 64}px`);
    };

    const showCalendarLoading = () => {
        const token = {
            sequence: ++calendarLoadingSequence,
            shownAt: performance.now(),
        };
        configureCalendarSkeleton();
        calendarScroll.setAttribute('aria-busy', 'true');
        grid.setAttribute('aria-busy', 'true');
        calendarScroll.classList.add('is-calendar-loading');
        calendarSkeleton.hidden = false;
        if (calendarLoadingStatus) calendarLoadingStatus.textContent = 'Loading bookings...';
        return token;
    };

    const hideCalendarLoading = async (token) => {
        if (token.sequence !== calendarLoadingSequence) return;
        const remaining = Math.max(0, 120 - (performance.now() - token.shownAt));
        if (remaining) await new Promise((resolve) => window.setTimeout(resolve, remaining));
        if (token.sequence !== calendarLoadingSequence) return;
        calendarSkeleton.hidden = true;
        calendarScroll.classList.remove('is-calendar-loading');
        calendarScroll.setAttribute('aria-busy', 'false');
        grid.setAttribute('aria-busy', 'false');
        calendarSkeleton.style.removeProperty('--my-bookings-calendar-grid-width');
        calendarSkeleton.style.removeProperty('--my-bookings-calendar-body-height');
        if (calendarLoadingStatus) calendarLoadingStatus.textContent = '';
        renderCalendar();
    };

    const loadCalendarRange = async (signal = null, isBackgroundRefresh = false) => {
        const range = visibleRange();
        const start = toDateValue(range.start);
        const end = toDateValue(addDays(range.start, range.count - 1));
        const rangeKey = `${start}:${end}`;
        const summary = document.getElementById('myBookingsCalendarSummary');
        const requestSequence = ++calendarRequestSequence;
        invalidateMoveOptionsForNavigation(rangeKey);
        if (!isBackgroundRefresh) setMoveHint('');

        if (!isBackgroundRefresh && bookingDrag?.started && bookingDrag.moveOptionsRangeKey !== rangeKey) {
            void loadMoveOptionsForDrag(bookingDrag);
        }
        const loadingToken = isBackgroundRefresh ? null : showCalendarLoading();
        try {
            const cached = calendarFeedCache.get(rangeKey);
            const feedPromise = cached
                ? Promise.resolve(cached)
                : fetchCalendarRange(start, end, rangeKey, signal);
            const batchPromise = fetchBatchMoveOptions(start, end);
            let batchReady = true;
            let batchTimedOut = false;
            const batchWithTimeout = Promise.race([
                batchPromise.then(() => true),
                new Promise((resolve) => window.setTimeout(() => {
                    batchTimedOut = true;
                    resolve(false);
                }, 1500)),
            ]);
            const [data] = await Promise.all([feedPromise, batchWithTimeout]);
            if (batchTimedOut) batchReady = false;
            if (requestSequence === calendarRequestSequence && visibleRangeKey() === rangeKey) {
                applyCalendarRange(data, rangeKey, requestSequence);
                if (!batchReady) {
                    void batchPromise.catch(() => {});
                    if (!isBackgroundRefresh) setMoveHint('Move options are still loading…', false, false, false);
                }
            }
        } catch (error) {
            if (requestSequence !== calendarRequestSequence || visibleRangeKey() !== rangeKey) return;
            if (signal?.aborted || error.name === 'AbortError') {
                return;
            }
            if (isBackgroundRefresh) {
                showToast('Could not refresh bookings. Please try again.', 'error');
                return;
            }
            bookings = [];
            busyRanges = [];
            grid.replaceChildren();
            grid.setAttribute('aria-busy', 'false');
            clearMoveOptionOverlays();
            summary.textContent = error.status === 429
                ? rateLimitMessage(error)
                : 'Could not load bookings. Please try again.';
            if (error.status === 429) {
                setMoveHint(rateLimitMessage(error), false, false, true);
                if (bookingDrag?.started) cancelBookingDrag();
            } else if (bookingDrag?.started) {
                bookingDrag.moveOptionsSequence += 1;
                bookingDrag.moveOptionsStatus = 'error';
                setMoveHint("Couldn't check available times.", false, false, true);
            }
        } finally {
            if (loadingToken) await hideCalendarLoading(loadingToken);
        }
    };

    const scheduleCalendarRangeLoad = () => {
        const range = visibleRange();
        invalidateMoveOptionsForNavigation(
            `${toDateValue(range.start)}:${toDateValue(addDays(range.start, range.count - 1))}`
        );
        if (calendarLoadDebounceTimer) window.clearTimeout(calendarLoadDebounceTimer);
        calendarLoadDebounceTimer = window.setTimeout(() => {
            calendarLoadDebounceTimer = null;
            void loadCalendarRange();
        }, 120);
    };

    const invalidMoveCodes = new Set([
        'insufficient_credit',
        'conflict',
        'closed',
        'past_slot',
        'invalid_slot',
        'open_play_fixed_time',
    ]);
    const changedBookingCodes = new Set([
        'booking_not_upcoming',
        'booking_not_fully_paid',
        'booking_not_reschedulable',
    ]);

    const applyOptimisticMove = (bookingId, preview, phase) => {
        const moveState = moveLocks.get(String(bookingId));
        if (!moveState) return;
        const target = moveState.target;
        const date = String(preview.new_date || target.date).slice(0, 10);
        const start = normalizeClock(preview.new_start_time, target.start_time);
        const endAt = toMinutes(start) + moveState.durationMinutes;
        const computedEnd = `${pad(Math.floor((endAt % 1440) / 60))}:${pad(endAt % 60)}`;
        const price = Number(preview.new_price);
        moveState.phase = phase;
        moveState.optimisticBooking = {
            ...moveState.confirmed,
            date,
            start,
            end: normalizeClock(preview.new_end_time, computedEnd),
            amount: Number.isFinite(price) ? price : moveState.confirmed.amount,
        };
        renderCalendar();
    };

    const handleMoveError = (error, bookingId, fromModal) => {
        if (error.name === 'AbortError') {
            resetMoveState(bookingId);
            return;
        }
        const isInvalidMove = invalidMoveCodes.has(error.code);
        const shouldShake = error.status !== 429
            && (isInvalidMove || !changedBookingCodes.has(error.code));
        if (fromModal) closeActionModal();
        resetMoveState(bookingId, { shake: shouldShake });

        if (error.status === 429) {
            setMoveHint('');
            showToast(rateLimitMessage(error), 'warning');
            return;
        }

        if (isInvalidMove) {
            setMoveHint('');
            showToast(error.message || invalidMoveMessage(error.code), 'error');
            if (error.status === 422) {
                const range = visibleRange();
                const start = toDateValue(range.start);
                const end = toDateValue(addDays(range.start, range.count - 1));
                const rangeKey = `${start}:${end}`;
                moveOptionsCache.delete(`batch:${rangeKey}`);
                moveOptionsCache.delete(`${bookingId}:${rangeKey}`);
                moveOptionsRequests.delete(`batch:${rangeKey}`);
                moveOptionsRequests.delete(`${bookingId}:${rangeKey}`);
                void fetchBatchMoveOptions(start, end).catch(() => {});
                void refreshBookingViews(bookingId, false);
            }
            return;
        }

        if (changedBookingCodes.has(error.code)) {
            setMoveHint('');
            void refreshBookingViews(bookingId);
            return;
        }

        setMoveHint('');
        showToast('Could not reschedule this booking. Please try again.', 'error');
    };

    const finishReschedule = async (bookingId, target, preview, responseData) => {
        const givenRefund = Number(responseData.refunded_credit) || 0;
        const reservedRefund = Number(responseData.refunded_reserved_credit) || 0;
        const totalRefund = givenRefund + reservedRefund;
        const id = String(bookingId);
        const moveState = moveLocks.get(id);
        const confirmed = moveState?.confirmed
            || confirmedBookings.get(id)
            || bookings.find((booking) => String(booking.id) === id);
        const updatedBooking = responseData.booking && typeof responseData.booking === 'object'
            ? responseData.booking
            : {};
        const bookingIndex = bookings.findIndex((booking) => String(booking.id) === id);
        if (confirmed) {
            const date = String(updatedBooking.date || target.date).slice(0, 10);
            const start = normalizeClock(
                updatedBooking.start_time || updatedBooking.start,
                preview.new_start_time || target.start_time
            );
            const end = normalizeClock(
                updatedBooking.end_time || updatedBooking.end,
                preview.new_end_time || `${pad(Math.floor(((toMinutes(start) + (moveState?.durationMinutes || 0)) % 1440) / 60))}:${pad((toMinutes(start) + (moveState?.durationMinutes || 0)) % 60)}`
            );
            const price = Number(responseData.new_price ?? updatedBooking.amount ?? updatedBooking.price);
            const serverConfirmedBooking = {
                ...confirmed,
                ...updatedBooking,
                id: confirmed.id,
                status: confirmed.status,
                date,
                start,
                end,
                ...(Number.isFinite(price) ? { amount: price } : {}),
            };
            if (bookingIndex >= 0) bookings[bookingIndex] = serverConfirmedBooking;
            else bookings.push(serverConfirmedBooking);
            confirmedBookings.set(id, { ...serverConfirmedBooking });
        }
        moveLocks.delete(id);
        inFlightBookings.delete(id);
        moveBooking = null;
        setMoveHint('');
        renderCalendar();

        if (actionModal && !actionModal.hidden) {
            setInteractionBusy(false);
            closeActionModal();
        }

        updateListRowMoved(bookingId, target, preview, responseData);
        updateCreditBalance(responseData);
        showToast(
            totalRefund > 0
                ? `Booking rescheduled. ${formatCurrency(totalRefund)} credit returned.`
                : (responseData.message || 'Booking rescheduled.'),
            'success'
        );

        void refreshBookingViews(bookingId);
    };

    const requestMovePreview = async (date, startTime, operationToken) => {
        if (!moveBooking || interactionBusy) return;
        const bookingId = String(moveBooking.id);
        const moveState = moveLocks.get(bookingId);
        if (!moveState || moveState.operationToken !== operationToken) return;
        const isCurrentOperation = () => moveLocks.get(bookingId) === moveState
            && moveState.operationToken === operationToken
            && !moveState.cancelled;
        const target = { date, start_time: startTime };
        setMoveHint('');
        setInteractionBusy(true, 'Checking selected time…');
        const previewController = new AbortController();
        moveState.previewController = previewController;

        const preview = await postJson(
            'reschedulePreviewUrl',
            bookingId,
            target,
            previewController.signal,
            true
        );
        if (!isCurrentOperation()) return;
        moveState.previewController = null;
        if (preview.preview === true) {
            applyOptimisticMove(bookingId, preview, 'pending-confirm');
            setInteractionBusy(false);
            showActionModal({
                kind: 'reschedule',
                bookingId,
                target,
                preview,
                title: 'Confirm reschedule',
                message: `Moving this booking costs an additional ${formatCurrency(preview.extra)} because it is a peak time and your paid amount does not cover it. The extra will be taken from your credit.`,
                confirmText: `Confirm move for ${formatCurrency(preview.extra)}`,
                busyText: 'Moving…',
            });
            return;
        }

        applyOptimisticMove(bookingId, preview, 'saving');
        setInteractionBusy(true, 'Moving booking…');
        const actionController = new AbortController();
        moveState.actionController = actionController;
        const responseData = await postJson(
            'rescheduleUrl',
            bookingId,
            target,
            actionController.signal,
            true
        );
        if (!isCurrentOperation()) return;
        moveState.actionController = null;
        await finishReschedule(bookingId, target, preview, responseData);
    };

    const startCancellation = async (details) => {
        if (interactionBusy) return;
        const bookingId = String(details.id);
        const isOpenPlay = details.kind === 'open_play';
        setInteractionBusy(true, 'Checking refund…');
        try {
            const cancelUrl = isOpenPlay ? safeSameOriginHttpUrl(details.cancel_url) : null;
            if (isOpenPlay && !cancelUrl) throw new Error('The cancellation URL is unavailable.');
            const previewUrl = isOpenPlay
                ? safeSameOriginHttpUrl(details.cancel_preview_url)
                : null;
            if (isOpenPlay && details.cancel_preview_url && !previewUrl) {
                throw new Error('The cancellation preview URL is invalid.');
            }
            const preview = isOpenPlay
                ? (previewUrl ? await postJsonToUrl(previewUrl, null) : null)
                : await postJson('cancelPreviewUrl', bookingId, null);
            const given = Number(preview?.refunded_credit) || 0;
            const reserved = Number(preview?.refunded_reserved_credit) || 0;
            setInteractionBusy(false);
            showActionModal({
                kind: isOpenPlay ? 'cancel_open_play' : 'cancel',
                bookingId,
                cancelUrl,
                openPlayDetails: isOpenPlay ? details : null,
                title: isOpenPlay ? 'Cancel this open play registration?' : 'Cancel this booking?',
                message: isOpenPlay
                    ? `This will cancel your open play registration.${preview
                        ? ` ${formatCurrency(given)} will be returned as given credit and ${formatCurrency(reserved)} as reserved credit.`
                        : ''}`
                    : `This will free the slot. ${formatCurrency(given)} will be returned as given credit and ${formatCurrency(reserved)} as reserved credit.`,
                confirmText: 'Confirm cancellation',
                busyText: 'Cancelling…',
            });
        } catch (error) {
            setInteractionBusy(false);
            if (error.status === 429) {
                showToast(rateLimitMessage(error), 'error');
            } else {
                showToast('Could not check the cancellation refund. Please try again.', 'error');
            }
        }
    };

    const updateJoinedOpenPlayAfterCancel = (registrationId) => {
        const joinedRange = busyRanges.find((range) => (
            range.type === 'open_play'
            && String(range.registration_id || '') === String(registrationId)
        ));
        if (!joinedRange) return;

        const nextSlotsLeft = Math.min(
            Number(joinedRange.capacity) || Number.MAX_SAFE_INTEGER,
            Math.max(0, Number(joinedRange.slots_left) || 0) + 1
        );
        busyRanges.forEach((range) => {
            if (range.type !== 'open_play'
                || String(range.open_play_id) !== String(joinedRange.open_play_id)
                || String(range.court) !== String(joinedRange.court)) return;
            range.joined = false;
            range.registration_id = null;
            range.slots_left = nextSlotsLeft;
        });
    };

    const finishCancellation = async (bookingId, responseData, openPlayDetails = null) => {
        const given = Number(responseData.refunded_credit) || 0;
        const reserved = Number(responseData.refunded_reserved_credit) || 0;
        const bookingIndex = bookings.findIndex((booking) => String(booking.id) === String(bookingId));
        if (bookingIndex >= 0) {
            bookings[bookingIndex] = { ...bookings[bookingIndex], status: 'cancelled' };
            confirmedBookings.set(String(bookingId), { ...bookings[bookingIndex] });
        }
        if (openPlayDetails) updateJoinedOpenPlayAfterCancel(openPlayDetails.registration_id || bookingId);
        setInteractionBusy(false);
        closeActionModal();
        if (openPlayDetails) closeDetails();
        renderCalendar();
        if (openPlayDetails) calendarScroll.focus({ preventScroll: true });
        updateListRowCancelled(bookingId);
        updateCreditBalance(responseData);
        showToast(
            given + reserved > 0
                ? `${formatCurrency(given)} given credit and ${formatCurrency(reserved)} reserved credit returned.`
                : (responseData.message || 'Booking cancelled.'),
            'success'
        );

        void refreshBookingViews(bookingId, !openPlayDetails);
    };

    const confirmActionModal = async () => {
        if (!actionModalState || interactionBusy) return;
        const state = actionModalState;
        const rescheduleId = state.kind === 'reschedule' ? String(state.bookingId) : null;
        const actionBookingId = String(state.bookingId);
        let moveState = null;
        let operationToken = null;
        let ownsInFlightLock = false;
        actionModalError.hidden = true;
        actionModalError.textContent = '';
        setInteractionBusy(true, state.busyText);

        try {
            if (state.kind === 'reschedule') {
                moveState = moveLocks.get(rescheduleId);
                if (!moveState || inFlightBookings.has(rescheduleId)) {
                    throw new Error('This booking is already being updated.');
                }
                operationToken = Symbol(rescheduleId);
                moveState.operationToken = operationToken;
                inFlightBookings.add(rescheduleId);
                ownsInFlightLock = true;
                const controller = new AbortController();
                moveState.actionController = controller;
                const responseData = await postJson(
                    'rescheduleUrl',
                    state.bookingId,
                    state.target,
                    controller.signal,
                    true
                );
                if (moveLocks.get(rescheduleId) !== moveState
                    || moveState.operationToken !== operationToken
                    || moveState.cancelled) return;
                moveState.actionController = null;
                await finishReschedule(state.bookingId, state.target, state.preview, responseData);
                return;
            }

            if (state.kind === 'cancel' || state.kind === 'cancel_open_play') {
                if (inFlightBookings.has(actionBookingId)) {
                    throw new Error('This booking is already being updated.');
                }
                inFlightBookings.add(actionBookingId);
                ownsInFlightLock = true;
                const responseData = state.kind === 'cancel_open_play'
                    ? await postJsonToUrl(state.cancelUrl, null)
                    : await postJson('cancelUrl', state.bookingId, null);
                await finishCancellation(state.bookingId, responseData, state.openPlayDetails);
            }
        } catch (error) {
            setInteractionBusy(false);
            if (state.kind === 'reschedule') {
                if (moveState
                    && moveLocks.get(rescheduleId) === moveState
                    && moveState.operationToken === operationToken) {
                    if (error.name === 'AbortError') {
                        resetMoveState(rescheduleId);
                        closeActionModal();
                    } else {
                        handleMoveError(error, state.bookingId, true);
                    }
                }
                return;
            }
            actionModalError.textContent = error.status === 429
                ? rateLimitMessage(error)
                : state.kind === 'cancel_open_play'
                    ? 'Could not cancel this open play registration. Please try again.'
                    : 'Could not cancel this booking. Please try again.';
            actionModalError.hidden = false;
        } finally {
            if (rescheduleId && operationToken && moveState?.operationToken === operationToken) {
                moveState.actionController = null;
            }
            if (ownsInFlightLock) inFlightBookings.delete(actionBookingId);
            if (interactionBusy) setInteractionBusy(false);
            if (ownsInFlightLock) renderCalendar();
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
            if (showCalendar) scheduleCalendarRangeLoad();
        });
    });

    calendarViewButtons.forEach((button) => {
        button.addEventListener('click', () => setRangeInput(button.dataset.calendarView));
    });

    monthInput.addEventListener('change', scheduleCalendarRangeLoad);
    weekInput.addEventListener('change', scheduleCalendarRangeLoad);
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
            scheduleCalendarRangeLoad();
        });
    });

    actionModalClose?.addEventListener('click', closeActionModal);
    actionModalCancel?.addEventListener('click', closeActionModal);
    actionModalConfirm?.addEventListener('click', confirmActionModal);
    actionModal?.addEventListener('click', (event) => {
        if (event.target === actionModal) closeActionModal();
    });
    actionModal?.addEventListener('keydown', (event) => {
        if (event.key !== 'Tab') return;
        const focusable = Array.from(actionModal.querySelectorAll(
            'button:not(:disabled), a[href], input:not(:disabled), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"])'
        )).filter((element) => !element.hidden && element.getAttribute('aria-hidden') !== 'true');
        if (focusable.length === 0) {
            event.preventDefault();
            actionDialog?.focus();
            return;
        }

        const activeIndex = focusable.indexOf(document.activeElement);
        if (activeIndex === -1) {
            event.preventDefault();
            (event.shiftKey ? focusable[focusable.length - 1] : focusable[0]).focus();
        } else if (event.shiftKey && activeIndex === 0) {
            event.preventDefault();
            focusable[focusable.length - 1].focus();
        } else if (!event.shiftKey && activeIndex === focusable.length - 1) {
            event.preventDefault();
            focusable[0].focus();
        }
    });
    detailsClose?.addEventListener('click', closeDetails);
    detailsOverlay?.addEventListener('click', (event) => {
        if (event.target === detailsOverlay) closeDetails();
    });
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') return;
        if (cancelActiveCalendarDrag()) {
            event.preventDefault();
            return;
        }
        if (actionModal && !actionModal.hidden) {
            if (!interactionBusy) closeActionModal();
            return;
        }
        if (detailsOverlay && !detailsOverlay.hidden) closeDetails();
    });
})();
