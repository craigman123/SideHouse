document.addEventListener('DOMContentLoaded', () => {
    // ---------- Scroll-triggered fade-in ----------
    // Runs regardless of whether the booking widget below is present,
    // so the hero/features/footer still animate in on pages without it.
    const fadeEls = document.querySelectorAll('.fade-in');
    if (fadeEls.length > 0 && 'IntersectionObserver' in window) {
        const fadeObserver = new IntersectionObserver((entries, observer) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('visible');
                    observer.unobserve(entry.target);
                }
            });
        }, { root: null, rootMargin: '0px', threshold: 0.05 });

        fadeEls.forEach((el) => fadeObserver.observe(el));
    } else {
        // No IntersectionObserver support — just show everything.
        fadeEls.forEach((el) => el.classList.add('visible'));
    }

    // ---------- FAQ accordion ----------
    // Runs independently of the booking widget too — allow only one
    // answer open at a time within its own .faq-list.
    document.querySelectorAll('.faq-question').forEach((btn) => {
        btn.addEventListener('click', () => {
            const isOpen = btn.getAttribute('aria-expanded') === 'true';
            const list = btn.closest('.faq-list');

            if (list) {
                list.querySelectorAll('.faq-question[aria-expanded="true"]').forEach((other) => {
                    if (other !== btn) other.setAttribute('aria-expanded', 'false');
                });
            }

            btn.setAttribute('aria-expanded', isOpen ? 'false' : 'true');
        });
    });

    // ---------- Court usage statistics (bar chart) ----------
    // Independent of the booking widget — runs as long as #courtStats
    // is on the page, fetching from its own data-stats-url.
    (function initCourtStats() {
        const statsSection = document.getElementById('courtStats');
        if (!statsSection) return;

        const statsUrl = statsSection.dataset.statsUrl;
        const monthLabel = document.getElementById('statsMonthLabel');
        const totalHoursEl = document.getElementById('statsTotalHours');
        const busiestDayEl = document.getElementById('statsBusiestDay');
        const avgHoursEl = document.getElementById('statsAvgHours');
        const chartEl = document.getElementById('statsChart');
        const monthTag = document.getElementById('statsChartMonthLabel');
        const yAxisEl = document.getElementById('statsYAxisNumbers');
        const chartScroll = chartEl ? chartEl.closest('.stats-chart-scroll') : null;

        function updateScrollFade() {
            if (!chartScroll) return;
            const atEnd = chartScroll.scrollWidth - chartScroll.scrollLeft - chartScroll.clientWidth < 4;
            chartScroll.classList.toggle('at-end', atEnd);
        }

        if (chartScroll) {
            chartScroll.addEventListener('scroll', updateScrollFade, { passive: true });
            window.addEventListener('resize', updateScrollFade);
        }

        function formatHours(n) {
            const rounded = Math.round(n * 10) / 10;
            return rounded % 1 === 0 ? `${rounded}` : rounded.toFixed(1);
        }

        // Picks a "nice" axis top and step (1, 2, 5, 10, 20, 50...) for the
        // y-axis, the same way most charting libraries round the top of the
        // scale instead of using the raw max value as the last tick.
        function computeNiceScale(maxValue) {
            const target = Math.max(maxValue, 1);
            const rawStep = target / 5;
            const magnitude = Math.pow(10, Math.floor(Math.log10(rawStep)));
            const residual = rawStep / magnitude;

            let step;
            if (residual > 5) step = 10 * magnitude;
            else if (residual > 2) step = 5 * magnitude;
            else if (residual > 1) step = 2 * magnitude;
            else step = magnitude;
            step = Math.max(1, Math.round(step));

            const axisMax = Math.ceil(target / step) * step;
            const ticks = [];
            for (let v = 0; v <= axisMax; v += step) ticks.push(v);

            return { axisMax, ticks };
        }

        // Numbers on the left ("Number of Bookings" axis) — positioned by
        // % so each one lines up with its matching gridline in the chart.
        function renderYAxis(axisMax, ticks) {
            if (!yAxisEl) return;
            yAxisEl.innerHTML = '';
            ticks.forEach((tick) => {
                const el = document.createElement('span');
                el.className = 'stats-yaxis-tick';
                el.style.bottom = `${(tick / axisMax) * 100}%`;
                el.textContent = tick;
                yAxisEl.appendChild(el);
            });
        }

        // Dashed horizontal guide lines behind the bars, one per tick.
        function renderGridlines(axisMax, ticks) {
            ticks.forEach((tick) => {
                const line = document.createElement('div');
                line.className = 'stats-gridline';
                line.style.bottom = `${(tick / axisMax) * 100}%`;
                chartEl.appendChild(line);
            });
        }


        async function loadStats() {
            if (!statsUrl) {
                chartEl.innerHTML = '<p class="loading-text">Stats endpoint not configured.</p>';
                return;
            }

            try {
                const res = await fetch(statsUrl, { headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error('Failed to load stats');
                const data = await res.json();
                renderStats(data);
            } catch (err) {
                console.error(err);
                chartEl.innerHTML = '<p class="loading-text">Couldn\'t load usage stats right now.</p>';
                monthLabel.textContent = '';
            }
        }

    const grid = document.getElementById('bookNow');
    if (!grid) return;

    // ---------- DYNAMIC RATES & OPENING HOURS ----------
    const ratesContainer = document.getElementById('ratesCardsContainer');
    const weeklyHoursList = document.getElementById('weeklyHoursList');

    if (ratesContainer && weeklyHoursList) {
        // Read data directly from the grid's dataset
        const openHour = parseInt(grid.dataset.openHour, 10);
        const closeHour = parseInt(grid.dataset.closeHour, 10);
        const courtPrice = parseInt(grid.dataset.courtPrice, 10);
        const stepMinutes = parseInt(grid.dataset.stepMinutes, 10);
        const closedWeekdaysRaw = grid.dataset.closedWeekdays || '';

        // Peak/night pricing, read locally rather than relying on the
        // PEAK_* consts declared further down this file — this block runs
        // earlier, so those would still be in their temporal dead zone.
        // Mirrors BusinessSetting::hasPeakPricing()/isPeakHour() on the backend.
        const peakStartHour = grid.dataset.peakStartHour === '' ? null : parseInt(grid.dataset.peakStartHour, 10);
        const peakEndHour = grid.dataset.peakEndHour === '' ? null : parseInt(grid.dataset.peakEndHour, 10);
        const peakAdjustmentType = grid.dataset.peakAdjustmentType || null;
        const peakAdjustmentValue = grid.dataset.peakAdjustmentValue === '' ? null : parseFloat(grid.dataset.peakAdjustmentValue);
        const hasPeakPricing = peakStartHour !== null
            && peakEndHour !== null
            && peakStartHour !== peakEndHour
            && (peakAdjustmentType === 'flat' || peakAdjustmentType === 'percent')
            && peakAdjustmentValue > 0;

        function isPeakHourLocal(hour) {
            if (!hasPeakPricing) return false;
            return peakEndHour > peakStartHour
                ? hour >= peakStartHour && hour < peakEndHour
                : hour >= peakStartHour || hour < peakEndHour;
        }

        function peakRateFor(baseRate) {
            return peakAdjustmentType === 'percent'
                ? baseRate * (1 + peakAdjustmentValue / 100)
                : baseRate + peakAdjustmentValue;
        }

        // Parse closed weekdays (0=Sun, 1=Mon ... 6=Sat)
        const closedWeekdays = closedWeekdaysRaw
            .split(',')
            .map(s => parseInt(s.trim(), 10))
            .filter(n => !isNaN(n));
        
        const dayNames = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

        // --- 1. Build the 3 Dynamic Info Cards ---
        const format12Hour = (hour) => {
            const period = hour >= 12 ? 'PM' : 'AM';
            const h12 = hour % 12 === 0 ? 12 : hour % 12;
            return `${h12}:00 ${period}`;
        };

        const openStr = format12Hour(openHour);
        const closeStr = format12Hour(closeHour);
        const overnight = closeHour <= openHour;
        
        const closedDaysText = closedWeekdays.length > 0 
            ? closedWeekdays.map(d => dayNames[d]).join(', ') 
            : 'None (Open daily)';

        // Walks every bookable hour of the operating day (honoring the
        // same overnight-wrap convention as open/close elsewhere) and
        // groups consecutive hours into peak/non-peak runs, so a single
        // peak window shows up as one or two "off-peak" runs around it
        // (e.g. 8 AM–4 PM off-peak, 4 PM–6 PM peak, 6 PM–11 PM off-peak)
        // rather than one average rate for the whole day.
        function buildRateSegments() {
            const hours = [];
            if (closeHour > openHour) {
                for (let h = openHour; h < closeHour; h++) hours.push(h);
            } else {
                for (let h = openHour; h < 24; h++) hours.push(h);
                for (let h = 0; h < closeHour; h++) hours.push(h);
            }

            const runs = [];
            hours.forEach((h) => {
                const peak = isPeakHourLocal(h);
                const last = runs[runs.length - 1];
                if (last && last.peak === peak) {
                    last.end = h + 1;
                } else {
                    runs.push({ peak, start: h, end: h + 1 });
                }
            });

            return runs;
        }

        let hourlyRateCard;

        if (hasPeakPricing) {
            const segments = buildRateSegments();
            const rateLinesHtml = segments.map((seg) => {
                const rate = seg.peak ? peakRateFor(courtPrice) : courtPrice;
                const label = `${format12Hour(seg.start % 24)} – ${format12Hour(seg.end % 24)}`;
                return `<div class="rate-card-line${seg.peak ? ' rate-card-line-peak' : ''}">`
                    + `<span class="rate-card-line-price">₱${Math.round(rate).toLocaleString()}/hr</span>`
                    + `<span class="rate-card-line-range">${label}</span>`
                    + `</div>`;
            }).join('');

            hourlyRateCard = {
                title: 'Hourly Rate',
                value: rateLinesHtml,
                detail: `Peak pricing applies ${format12Hour(peakStartHour)} – ${format12Hour(peakEndHour)}`,
                isHtml: true,
            };
        } else {
            hourlyRateCard = {
                title: 'Hourly Rate',
                value: `₱${courtPrice.toLocaleString()}`,
                detail: `Per ${stepMinutes}-minute slot`,
            };
        }

        const cardsData = [
            {
                title: 'Opening Hours',
                value: `${openStr} – ${closeStr}`,
                detail: overnight ? 'Overnight operation (wrap-around)' : 'Standard daily schedule'
            },
            hourlyRateCard,
            {
                title: 'Closed Days',
                value: closedDaysText,
                detail: closedWeekdays.length > 0 ? 'No bookings on these days' : 'Open every day of the week'
            }
        ];

        ratesContainer.innerHTML = cardsData.map(card => `
            <div class="rate-card fade-in">
                <div class="rate-card-title">${card.title}</div>
                <div class="rate-card-value${card.isHtml ? ' rate-card-value-multi' : ''}">${card.value}</div>
                <div class="rate-card-details">${card.detail}</div>
            </div>
        `).join('');

        // --- 2. Build the "This Week" Side Panel ---
        const today = new Date();
        const startOfWeek = new Date(today);
        startOfWeek.setDate(today.getDate() - today.getDay() + 1); // Monday

        const weekRows = [];
        for (let i = 0; i < 7; i++) {
            const date = new Date(startOfWeek);
            date.setDate(startOfWeek.getDate() + i);
            const dayIndex = date.getDay(); // 0=Sun
            const isClosed = closedWeekdays.includes(dayIndex);
            
            const dayLabel = dayNames[dayIndex];
            const hoursDisplay = isClosed 
                ? '<span style="color:#f85149;font-weight:600;">Closed</span>' 
                : `${openStr} – ${closeStr}`;

            weekRows.push({ day: dayLabel, hours: hoursDisplay });
        }

        weeklyHoursList.innerHTML = weekRows.map(row => `
            <div class="hours-row">
                <span>${row.day}</span>
                <span>${row.hours}</span>
            </div>
        `).join('');
    }
    // ---------- END DYNAMIC RATES ----------
    // ... (the rest of your existing code continues below) ...

        function renderStats(data) {
            const days = data.days || []; // [{ day, date, hours }]
            monthLabel.textContent = data.month_label || '';

            if (days.length === 0) {
                chartEl.innerHTML = '<p class="loading-text">No bookings yet this month.</p>';
                if (monthTag) monthTag.textContent = data.month_label || '';
                totalHoursEl.textContent = '0';
                busiestDayEl.textContent = '—';
                avgHoursEl.textContent = '0';
                return;
            }

            const totalHours = days.reduce((sum, d) => sum + (d.hours || 0), 0);
            const maxBookings = Math.max(...days.map((d) => d.bookings || 0), 1);
            const busiest = days.reduce((a, b) => ((b.hours || 0) > (a.hours || 0) ? b : a), days[0]);

            totalHoursEl.textContent = formatHours(totalHours);
            avgHoursEl.textContent = formatHours(totalHours / days.length);
            busiestDayEl.textContent = (busiest.hours || 0) > 0
                ? new Date(`${busiest.date}T00:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
                : '—';

            chartEl.innerHTML = '';

            // Title above the chart.
            if (monthTag) monthTag.textContent = data.month_label || '';

            // "Number of Bookings" axis on the left, sharing its scale
            // with the dashed gridlines drawn behind the bars.
            const { axisMax, ticks } = computeNiceScale(maxBookings);
            renderYAxis(axisMax, ticks);
            renderGridlines(axisMax, ticks);

            days.forEach((d) => {
                const hours = d.hours || 0;
                const bookingsCount = d.bookings || 0;
                const isToday = d.date === todayStr();

                const col = document.createElement('div');
                col.className = 'stats-bar-col' + (isToday ? ' stats-bar-today' : '');

                const track = document.createElement('div');
                track.className = 'stats-bar-track';

                const bar = document.createElement('div');
                bar.className = 'stats-bar';
                bar.style.height = `${bookingsCount > 0 ? Math.max((bookingsCount / axisMax) * 100, 3) : 0}%`;
                bar.title = `${new Date(`${d.date}T00:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}: ${bookingsCount} booking${bookingsCount === 1 ? '' : 's'} · ${formatHours(hours)} hr${hours === 1 ? '' : 's'} booked`;

                track.appendChild(bar);
                col.appendChild(track);

                // Date of the month — the x-axis label below each bar.
                const label = document.createElement('span');
                label.className = 'stats-bar-label';
                label.textContent = d.day;
                col.appendChild(label);

                chartEl.appendChild(col);
            });

            // Run after render so scrollWidth reflects the real bar count —
            // hides the fade immediately if everything already fits.
            requestAnimationFrame(updateScrollFade);
        }

        loadStats();
    })();

    const grid = document.getElementById('bookNow');
    if (!grid) return;

    const availabilityUrl = grid.dataset.availabilityUrl;
    const equipmentUrl = grid.dataset.equipmentUrl;
    const paymentUrl = grid.dataset.paymentUrl;
    const storeUrl = grid.dataset.storeUrl;
    const waitingUrlTemplate = grid.dataset.waitingUrlTemplate;

    const OPEN_HOUR = parseInt(grid.dataset.openHour, 10);
    const CLOSE_HOUR = parseInt(grid.dataset.closeHour, 10);
    // Now bound how many individual hour-slots can be selected per
    // booking (min/max count), not a single start+duration value.
    const MIN_DURATION = parseFloat(grid.dataset.minDuration);
    const MAX_DURATION = parseFloat(grid.dataset.maxDuration);
    const STEP_MINUTES = parseInt(grid.dataset.stepMinutes, 10);
    const OVERNIGHT = CLOSE_HOUR <= OPEN_HOUR;

    // Peak/night pricing (admin Configuration page) — display-only
    // preview of the surcharge store()/paymentPage() actually apply
    // server-side. Blank attributes (no window configured, or it was
    // left zero-length) mean peak pricing is off, same as
    // BusinessSetting::hasPeakPricing() on the backend.
    const PEAK_START_HOUR = grid.dataset.peakStartHour === '' ? null : parseInt(grid.dataset.peakStartHour, 10);
    const PEAK_END_HOUR = grid.dataset.peakEndHour === '' ? null : parseInt(grid.dataset.peakEndHour, 10);
    const PEAK_ADJUSTMENT_TYPE = grid.dataset.peakAdjustmentType || null;
    const PEAK_ADJUSTMENT_VALUE = grid.dataset.peakAdjustmentValue === '' ? null : parseFloat(grid.dataset.peakAdjustmentValue);
    const HAS_PEAK_PRICING = PEAK_START_HOUR !== null
        && PEAK_END_HOUR !== null
        && PEAK_START_HOUR !== PEAK_END_HOUR
        && (PEAK_ADJUSTMENT_TYPE === 'flat' || PEAK_ADJUSTMENT_TYPE === 'percent')
        && PEAK_ADJUSTMENT_VALUE > 0;

    // Mirrors BusinessSetting::isPeakHour() — same crosses-midnight
    // convention as OPEN_HOUR/CLOSE_HOUR (peak end <= peak start means
    // the window wraps past midnight).
    function isPeakHour(hour) {
        if (!HAS_PEAK_PRICING) return false;
        return PEAK_END_HOUR > PEAK_START_HOUR
            ? hour >= PEAK_START_HOUR && hour < PEAK_END_HOUR
            : hour >= PEAK_START_HOUR || hour < PEAK_END_HOUR;
    }

    // Days of week (0 = Sunday ... 6 = Saturday) closed every week, plus
    // specific upcoming one-off closure dates — both set on the admin
    // Schedule page. Used to mark the calendar red before the guest even
    // picks a date, instead of only surfacing "closed" after they've
    // opened the time picker.
    const CLOSED_WEEKDAYS = new Set(
        (grid.dataset.closedWeekdays || '')
            .split(',')
            .map((s) => s.trim())
            .filter((s) => s !== '')
            .map(Number)
    );
    // One-off closure dates now carry an optional reason (e.g. "Reserved
    // for a private event") set on the admin Schedule page, so the guest
    // sees *why* a specific date is blocked instead of a generic message.
    // Falls back to parsing the old comma-separated date list (no
    // reasons) if the page hasn't been updated to send JSON yet.
    const CLOSURE_DATES = new Map();
    (function parseClosureDates() {
        const raw = grid.dataset.closureDates || '';
        if (!raw.trim()) return;

        try {
            const parsed = JSON.parse(raw);
            parsed.forEach((entry) => {
                if (entry && entry.date) {
                    CLOSURE_DATES.set(entry.date, entry.reason || null);
                }
            });
            return;
        } catch (err) {
            // Not JSON — fall through to legacy comma-separated parsing.
        }

        raw.split(',')
            .map((s) => s.trim())
            .filter(Boolean)
            .forEach((dateStr) => CLOSURE_DATES.set(dateStr, null));
    })();

    const WEEKDAY_NAMES_FULL = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];

    function isDateClosed(dateStr) {
        if (CLOSURE_DATES.has(dateStr)) return true;
        const weekday = new Date(`${dateStr}T00:00:00`).getDay();
        return CLOSED_WEEKDAYS.has(weekday);
    }

    // Human-readable reason for why a date is closed, for the toast/
    // tooltip shown when a guest taps a closed calendar day. One-off
    // closures use their own reason if the admin set one; recurring
    // weekly closures (e.g. always closed Mondays) get a generic
    // "Closed on Sundays" style message since there's no single event
    // behind them.
    function getClosureReason(dateStr) {
        if (CLOSURE_DATES.has(dateStr)) {
            return CLOSURE_DATES.get(dateStr) || 'Closed for the day.';
        }
        const weekday = new Date(`${dateStr}T00:00:00`).getDay();
        if (CLOSED_WEEKDAYS.has(weekday)) {
            return `Closed every ${WEEKDAY_NAMES_FULL[weekday]}.`;
        }
        return 'This date is closed.';
    }

    // Slot must start at least 1 hour from now. dateStr is the row's own
    // real calendar date (see renderTimeSlots) — every row on a picker
    // page is a real hour on `selectedDate` itself now, whether it's the
    // tail of last night's session or the start of today's, so no
    // overnight rollover math is needed here anymore.
    function isSlotPastAt(dateStr, timeStr) {
        const [h, m] = timeStr.split(':').map(Number);
        const slotDate = new Date(`${dateStr}T00:00:00`);
        slotDate.setHours(h, m, 0, 0);
        return slotDate.getTime() <= Date.now() + 60 * 60 * 1000;
    }


    function getCookie(name) {
        const match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
        return match ? decodeURIComponent(match[1]) : null;
    }

    function csrfHeaders() {
        const metaToken = document.querySelector('meta[name="csrf-token"]')?.content;
        if (metaToken) return { 'X-CSRF-TOKEN': metaToken };

        const cookieToken = getCookie('XSRF-TOKEN');
        if (cookieToken) return { 'X-XSRF-TOKEN': cookieToken };

        return {};
    }

    const equipmentModal = document.getElementById('equipmentModal');
    const paymentModal = document.getElementById('courtPaymentModal');
    const timePickerModal = document.getElementById('timePickerModal');
    const timePickerDateLabel = document.getElementById('timePickerDateLabel');

    const calMonthLabel = document.getElementById('calMonthLabel');
    const calendarGrid = document.getElementById('calendarGrid');
    const calPrev = document.getElementById('calPrev');
    const calNext = document.getElementById('calNext');

    const timeSlotGrid = document.getElementById('timeSlotGrid');
    const timePickerFeeRanges = document.getElementById('timePickerFeeRanges');
    const timePickerFeeTotal = document.getElementById('timePickerFeeTotal');
    const continueToEquipmentBtn = document.getElementById('continueToEquipment');
    const timePickerPrevDayBtn = document.getElementById('timePickerPrevDay');
    const timePickerNextDayBtn = document.getElementById('timePickerNextDay');

    const equipmentGrid = document.getElementById('equipmentGrid');
    const continueToGuestInfoBtn = document.getElementById('continueToGuestInfo');

    const guestNameInput = document.getElementById('guestName');
    const guestContactInput = document.getElementById('guestContact');
    const googleSignInBtnEl = document.getElementById('googleSignInBtn');
    const guestEmailConfirmed = document.getElementById('guestEmailConfirmed');
    const guestEmailConfirmedAddress = document.getElementById('guestEmailConfirmedAddress');
    const guestEmailChangeBtn = document.getElementById('guestEmailChange');
    const guestEmailLabel = document.getElementById('guestEmailLabel');
    const paymentGrid = document.getElementById('paymentGrid');
    const gcashQrPanel = document.getElementById('gcashQrPanel');
    const gcashRefInput = document.getElementById('gcashRefNumber');
    const gcashProofBlock = document.getElementById('gcashProofBlock');
    const mayaQrPanel = document.getElementById('mayaQrPanel');
    const mayaRefInput = document.getElementById('mayaRefNumber');
    const mayaProofBlock = document.getElementById('mayaProofBlock');
    const bookingSummary = document.getElementById('bookingSummary');
    const summaryDate = document.getElementById('summaryDate');
    const summaryTime = document.getElementById('summaryTime');
    const summaryEquipmentRow = document.getElementById('summaryEquipmentRow');
    const summaryEquipment = document.getElementById('summaryEquipment');
    const summaryPayment = document.getElementById('summaryPayment');
    const summaryTotal = document.getElementById('summaryTotal');
    const confirmBtn = document.getElementById('confirmBooking');

    const PAYMENT_LABELS = { gcash: 'GCash', maya: 'Maya', qrph: 'QR Ph' };

    // Every current payment method (GCash, Maya) works the same way:
    // a QR panel opens under the selected button, and the backend
    // requires a guest-entered reference number regardless of which one
    // — see GuestBookingController::store()'s 'payment_reference' rule,
    // which is unconditionally 'required'. These maps let the rest of
    // the payment code stay generic instead of branching on method name.
    const QR_PANELS = { gcash: gcashQrPanel, maya: mayaQrPanel };
    const REF_INPUTS = { gcash: gcashRefInput, maya: mayaRefInput };
    const PROOF_BLOCKS = { gcash: gcashProofBlock, maya: mayaProofBlock };

    function getActiveRefInput() {
        return selectedPayment ? REF_INPUTS[selectedPayment] || null : null;
    }

    function getActiveProofBlock() {
        return selectedPayment ? PROOF_BLOCKS[selectedPayment] || null : null;
    }

    // Opens the QR panel for the selected method and closes every other
    // one, instead of just toggling a single hardcoded gcash panel.
    function syncPaymentQrPanels() {
        Object.entries(QR_PANELS).forEach(([method, panel]) => {
            if (panel) panel.classList.toggle('open', selectedPayment === method);
        });
    }

    let selectedCourt = null;
    let calendarCursor = new Date();
    let selectedDate = null;
    // Individually toggled hour slots (e.g. ['16:00', '17:00', '20:00']),
    // always kept sorted chronologically — no separate duration step.
    let selectedSlots = [];
    let selectedOpenPlayId = null;
    // The real `date` value that gets submitted with the booking — the
    // court's own opening date of whichever session selectedSlots belongs
    // to. For an overnight court this is NOT always selectedDate: picking
    // an early-morning "tail" hour (e.g. 3 AM shown on Aug 20's picker
    // page) belongs to the session that opened the PREVIOUS day (Aug 19),
    // since that's what GuestBookingController::store() expects — it
    // rolls a time earlier than open_hour forward a day relative to
    // whatever `date` it's given. Set on the first slot picked, cleared
    // once selectedSlots empties out again.
    const slotSessions = new Map(); // slot key -> the booking `date` it belongs to
    let activeSessionDate = null;
    let lastRequestedDate = null;
    let currentCloseMinutes = null;
    let selectedPayment = null;
    let bookedRanges = [];
    let timedClosureRanges = [];
    let openPlayRanges = [];
    const openPlayEventsByDate = {};
    let maintenanceRanges = [];
    let equipmentCatalog = []; // [{id, name, category, price, available}]
    let equipmentSelection = {}; // { [equipmentId]: quantity }
    let googleIdToken = null; // raw JWT from Google — sent as-is, verified server-side
    let googleEmail = ''; // decoded from the token, for display only (never trusted on its own)
    const CHECKOUT_DRAFT_KEY = 'sidehouse_guest_checkout_draft';

    const selectionDateTimeFields = document.querySelectorAll('.selection-date-time, #selectionDateTime, #equipmentSelectedTime');
    const selectionEquipmentFields = document.querySelectorAll('.selection-equipment, #selectionEquipment');
    const selectionTotalFields = document.querySelectorAll('.selection-total, #selectionTotal, #equipmentSelectedTotal');
    const equipmentSelectedTime = document.getElementById('equipmentSelectedTime');
    const equipmentSelectedTotal = document.getElementById('equipmentSelectedTotal');
    let continueToEquipmentInFlight = false;
    let continueToGuestInfoInFlight = false;
    let equipmentLocked = false;
    const continueToGuestInfoLabel = continueToGuestInfoBtn?.textContent || 'Continue';

    function updateBookingProgress(step) {
        document.querySelectorAll('[data-booking-step]').forEach((item) => {
            const itemStep = Number(item.dataset.bookingStep);
            item.classList.toggle('active', itemStep === step);
            item.classList.toggle('complete', itemStep < step);
        });
    }

    function updateSelectionSummary() {
        const equipmentLines = Object.entries(equipmentSelection)
            .map(([id, quantity]) => {
                const item = equipmentCatalog.find((candidate) => String(candidate.id) === String(id));
                return item ? `${item.name} ×${quantity}` : null;
            })
            .filter(Boolean);
        const equipmentTotal = Object.entries(equipmentSelection).reduce((total, [id, quantity]) => {
            const item = equipmentCatalog.find((candidate) => String(candidate.id) === String(id));
            return total + (item ? Number(item.price) * Number(quantity) : 0);
        }, 0);
        const total = selectedSlotsTotal() + equipmentTotal;

        const dateTimeLabel = selectedSlots.length
            ? (() => {
                const labels = selectedSlots.map((key) => `${formatDate(key.slice(0, 10))} ${formatCompactTime(key.slice(11))}`);
                return labels.length <= 2
                    ? labels.join(', ')
                    : `${labels.length} hours selected across ${new Set(selectedSlots.map((key) => key.slice(0, 10))).size} date(s)`;
            })()
            : 'Choose a date and time';
        const equipmentLabel = equipmentLines.length ? equipmentLines.join(', ') : 'None selected';
        const totalLabel = `₱${total.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

        selectionDateTimeFields.forEach((field) => { field.textContent = dateTimeLabel; });
        selectionEquipmentFields.forEach((field) => { field.textContent = equipmentLabel; });
        selectionTotalFields.forEach((field) => { field.textContent = totalLabel; });

        if (equipmentSelectedTime && !equipmentSelectedTime.matches('.selection-date-time')) {
            equipmentSelectedTime.textContent = dateTimeLabel;
        }
        if (equipmentSelectedTotal && !equipmentSelectedTotal.matches('.selection-total')) {
            equipmentSelectedTotal.textContent = totalLabel;
        }
    }

    // Validates a same-site path before navigating — waitingUrlTemplate
    // comes from our own page dataset (server-rendered), but the final
    // URL is still checked after the booking ID is substituted in, same
    // guard used in book.js/mfa-modal.js/google-signin.js.
    function safeRedirectPath(path, fallback = '/') {
        if (typeof path === 'string' && /^\/(?!\/|\\)/.test(path)) {
            return path;
        }
        return fallback;
    }

    const pad = (n) => n.toString().padStart(2, '0');
    // NOTE: intentionally NOT using new Date().toISOString().slice(0, 10) —
    // toISOString() always converts to UTC, so for timezones ahead of UTC
    // (e.g. Asia/Manila, UTC+8) the date rolls over up to 8 hours late,
    // making the calendar think it's still "yesterday" right after local
    // midnight. Build the string from local Date components instead so it
    // matches the browser's actual local calendar day.
    const localDateStr = (d = new Date()) => `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
    const todayStr = () => localDateStr();

    function finishBookingReset() {
        closePaymentModal();
        guestNameInput.value = '';
        guestContactInput.value = '';
        clearGoogleSignIn();
        equipmentSelection = {};
        if (gcashRefInput) gcashRefInput.value = '';
        if (mayaRefInput) mayaRefInput.value = '';
        resetBookingState();
        if (restoreCheckoutDraft()) {
            renderCalendar();
            openEquipmentModal();
            return;
        }

        renderCalendar();
    }

    // ---------- Modal open/close (equipment + payment only — the calendar
    // is inline in the page now, not a modal) ----------

    // The topbar is position:fixed and sits above everything (including
    // every modal's own backdrop), so it has to be actively hidden rather
    // than just covered. Called from every modal's open/close instead of
    // toggling a class per-modal, so it stays correct however modals chain
    // into each other (e.g. equipment -> payment -> gcash wait) — it's
    // hidden the moment any .modal-overlay is open, and only comes back
    // once none of them are.
    function syncNavVisibilityForModals() {
        const anyModalOpen = document.querySelector('.modal-overlay.open') !== null;
        document.body.classList.toggle('nav-hidden-for-modal', anyModalOpen);
    }

    function setEquipmentLocked(locked) {
        equipmentLocked = locked;
        equipmentModal.classList.toggle('is-locked', locked);

        ['equipmentModalClose', 'backToBookingFromEquipment', 'backToBookingFromEquipment2'].forEach((id) => {
            const btn = document.getElementById(id);
            if (btn) btn.disabled = locked;
        });

        // Rebuild the steppers so their disabled state matches the lock
        // (they're created fresh in buildEquipmentCard).
        if (equipmentCatalog.length > 0) renderEquipment();
    }

    function openEquipmentModal() {
        updateBookingProgress(2);
        equipmentModal.classList.add('open');
        loadEquipment();
        syncNavVisibilityForModals();
    }

    function closeEquipmentModal() {
        if (equipmentLocked) return;
        equipmentModal.classList.remove('open');
        syncNavVisibilityForModals();
    }

    function openTimePickerModal() {
        if (continueToEquipmentInFlight) {
            continueToEquipmentInFlight = false;
            continueToEquipmentBtn.disabled = false;
            continueToEquipmentBtn.setAttribute('aria-busy', 'false');
        }
        updateBookingProgress(1);
        timePickerModal.classList.add('open');
        if (timeSlotGrid) timeSlotGrid.scrollTop = 0;
        syncNavVisibilityForModals();
    }

    function closeTimePickerModal() {
        timePickerModal.classList.remove('open');
        syncNavVisibilityForModals();
    }

    // ---------- Day-stepper (prev/next day arrows in the time picker
    // header) — swaps the date without leaving the modal or hiding the
    // hour list, so the guest can quickly flip through days and see
    // who's already booked each one. ----------

    function updateDayNavState() {
        if (timePickerPrevDayBtn) {
            timePickerPrevDayBtn.disabled = !selectedDate || selectedDate <= todayStr();
        }
    }

    function addDaysToDateStr(dateStr, deltaDays) {
        const [y, m, d] = dateStr.split('-').map(Number);
        const next = new Date(y, m - 1, d + deltaDays);
        return `${next.getFullYear()}-${pad(next.getMonth() + 1)}-${pad(next.getDate())}`;
    }

    function shiftSelectedDate(deltaDays) {
        if (!selectedDate) return;
        let nextStr = selectedDate;
        for (let i = 0; i < 60; i++) {
            nextStr = addDaysToDateStr(nextStr, deltaDays);
            if (nextStr < todayStr()) return;
            if (!isDateClosed(nextStr)) {
                changeDateInModal(nextStr);
                return;
            }
        }
    }

    if (timePickerPrevDayBtn) {
        timePickerPrevDayBtn.addEventListener('click', () => shiftSelectedDate(-1));
    }
    if (timePickerNextDayBtn) {
        timePickerNextDayBtn.addEventListener('click', () => shiftSelectedDate(1));
    }

    // Same steps as selectDate() below, but for switching days from
    // inside an already-open time picker modal via the arrows — no need
    // to open the modal (it's already open) or touch the page's own
    // calendar buttons.
    async function changeDateInModal(dateStr) {
        selectedDate = dateStr;
        if (timePickerDateLabel) timePickerDateLabel.textContent = formatDate(dateStr);
        updateDayNavState();
        renderTimeSlotSkeleton();

        // Keeps the page's own inline calendar showing the right day
        // highlighted, in case the guest backs all the way out later.
        renderCalendar();

        lastRequestedDate = dateStr;

        const MIN_SKELETON_MS = 300;
        const [availability] = await Promise.all([
            fetchAvailability(dateStr),
            new Promise((resolve) => setTimeout(resolve, MIN_SKELETON_MS)),
        ]);

        if (lastRequestedDate !== dateStr) return;

        if (availability.failed) {
            timeSlotGrid.innerHTML = '<p class="loading-text">Couldn\'t load times. Please try again.</p>';
            return;
        }

        currentCloseMinutes = availability.close_minutes || (CLOSE_HOUR * 60) || 1440;
        if (availability.closed) {
            showToast(availability.closedReason || 'This date just closed for booking.', 'error');
        }

        bookedRanges = availability.booked;
        timedClosureRanges = availability.closedBlocks || [];
        openPlayRanges = availability.open_play || [];
        openPlayEventsByDate[dateStr] = openPlayRanges;
        maintenanceRanges = availability.maintenanceBlocked;
        renderTimeSlots();
        updateTimePickerFee();
        updateSelectionSummary();
    }


    function openPaymentModal() {
        selectedPayment = null;
        paymentGrid.querySelectorAll('.payment-btn').forEach((el) => el.classList.remove('selected'));
        syncPaymentQrPanels();
        updateSummary();
        paymentModal.classList.add('open');
        syncNavVisibilityForModals();
    }

    function closePaymentModal() {
        paymentModal.classList.remove('open');
        syncNavVisibilityForModals();
    }

    // ---------- Google Sign-In (Google confirms the address, not a
    // typed-twice field or a self-serve yes/no) ----------

    function showSignedInState(email) {
        guestEmailConfirmedAddress.textContent = email;
        guestEmailConfirmed.hidden = false;
        googleSignInBtnEl.hidden = true;
        if (guestEmailLabel) guestEmailLabel.hidden = true;
    }

    function showSignedOutState() {
        guestEmailConfirmed.hidden = true;
        googleSignInBtnEl.hidden = false;
        if (guestEmailLabel) guestEmailLabel.hidden = false;
    }

    async function clearGoogleSignIn() {
        googleIdToken = null;
        googleEmail = '';
        window.GuestGoogleAccount?.clearIdentity();
        showSignedOutState();
        const creditWrap = document.getElementById('landingCreditWrap');
        if (creditWrap) creditWrap.hidden = true;
        try {
            await fetch('/guest/credit/switch', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
            });
        } catch (_) {}
        if (window.google && window.google.accounts && window.google.accounts.id) {
            window.google.accounts.id.disableAutoSelect();
        }
    }

    fetch('/guest/credit/state', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then((res) => res.json())
        .then((data) => {
            if (!data.verified) return;
            googleIdToken = 'server-session-verified';
            googleEmail = data.email;
            showSignedInState(data.email);
            if (data.prefill?.name && !guestNameInput.value.trim()) guestNameInput.value = data.prefill.name;
            if (data.prefill?.phone && !guestContactInput.value.trim()) guestContactInput.value = data.prefill.phone;
        })
        .catch(() => {});

    (function initGoogleSignIn() {
        const clientId = grid.dataset.googleClientId;
        if (!clientId || !googleSignInBtnEl) return;
        window.GuestGoogleAccount?.renderVerifiedButton({
            container: googleSignInBtnEl,
            clientId,
            nonceUrl: grid.dataset.creditNonceUrl,
            verifyUrl: grid.dataset.creditVerifyUrl,
            csrfToken: document.querySelector('meta[name="csrf-token"]')?.content || '',
            onVerified: (data, identity) => {
                googleIdToken = 'server-session-verified';
                googleEmail = data.email;
                showSignedInState(data.email);
                if (data.prefill?.name && !guestNameInput.value.trim()) guestNameInput.value = data.prefill.name;
                if (data.prefill?.phone && !guestContactInput.value.trim()) guestContactInput.value = data.prefill.phone;
                document.querySelector('.guest-email-block')?.classList.remove('guest-email-block-invalid');
                window.LandingGuestCredit?.update(data.credit, identity);
                void refreshOpenPlayAvailability();
            },
            onUnmatched: () => {
                googleIdToken = null;
                googleEmail = '';
                showSignedOutState();
                const creditWrap = document.getElementById('landingCreditWrap');
                if (creditWrap) creditWrap.hidden = true;
                showToast('No registered account or unique credit match was found.', 'success');
                void refreshOpenPlayAvailability();
            },
            onError: (error) => {
                showToast(error.message || "Couldn't verify that Google account. Please try again.", 'error');
            },
        }).catch(() => {});
    })();

    guestEmailChangeBtn?.addEventListener('click', clearGoogleSignIn);

    function resetBookingState() {
        selectedDate = null;
        selectedSlots = [];
        selectedOpenPlayId = null;
        slotSessions.clear();
        activeSessionDate = null;
        selectedPayment = null;
        bookedRanges = [];
        equipmentSelection = {};
        calendarCursor = new Date();
        paymentGrid?.querySelectorAll('.payment-btn').forEach((el) => el.classList.remove('selected'));
        syncPaymentQrPanels();
        updateBookingProgress(1);
        updateSelectionSummary();
        closeTimePickerModal();
    }

    function restoreCheckoutDraft() {
        const params = new URLSearchParams(window.location.search);
        if (params.get('resume_booking') !== '1') return false;

        try {
            const draft = JSON.parse(sessionStorage.getItem(CHECKOUT_DRAFT_KEY) || 'null');
            if (!draft || String(draft.courtId) !== String(selectedCourt?.id)
                || typeof draft.date !== 'string' || !Array.isArray(draft.slots)
                || !Array.isArray(draft.equipment)) {
                return false;
            }

            const validSlots = draft.slots.filter((slot) => typeof slot === 'string' && /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/.test(slot));
            if (validSlots.length === 0) return false;

            selectedDate = draft.date;
            activeSessionDate = draft.date;
            selectedSlots = validSlots.sort();
            selectedOpenPlayId = draft.courtBlockId ? String(draft.courtBlockId) : null;
            selectedSlots.forEach((slot) => slotSessions.set(slot, draft.date));
            equipmentSelection = draft.equipment.reduce((selection, item) => {
                const id = Number(item?.id);
                const quantity = Number(item?.quantity);
                if (Number.isInteger(id) && Number.isInteger(quantity) && quantity > 0) {
                    selection[id] = quantity;
                }
                return selection;
            }, {});
            calendarCursor = new Date(`${draft.date}T00:00:00`);

            params.delete('resume_booking');
            const cleanUrl = `${window.location.pathname}${params.toString() ? `?${params}` : ''}${window.location.hash}`;
            window.history.replaceState({}, '', cleanUrl);
            return true;
        } catch (err) {
            console.warn('Could not restore booking draft.', err);
            return false;
        }
    }

    // ---------- Wire up the (only) court from the database ----------
    // There's only one court, so there's nothing for a guest to pick —
    // its details come straight from data-court-* on #bookNow, and the
    // calendar renders immediately since it's inline on the page, not
    // behind a click or a modal.
    // Re-opens the time picker on the previously-selected date, with the
    // guest's slots and equipment already restored by restoreCheckoutDraft()
    // — used when a guest comes back via "Back to equipment" or "Cancel &
    // edit booking" (both redirect here with ?resume_booking=1). Deliberately
    // does NOT reset selectedSlots/slotSessions the way selectDate() does,
    // since those are exactly what we're restoring.
    async function resumeToTimePicker() {
        renderCalendar(); // marks selectedDate's cell .selected
        if (timePickerDateLabel) timePickerDateLabel.textContent = formatDate(selectedDate);
        updateDayNavState();
        openTimePickerModal();
        renderTimeSlotSkeleton();
        lastRequestedDate = selectedDate;

        const MIN_SKELETON_MS = 300;
        const [availability] = await Promise.all([
            fetchAvailability(selectedDate),
            new Promise((resolve) => setTimeout(resolve, MIN_SKELETON_MS)),
        ]);
        if (lastRequestedDate !== selectedDate) return;

        if (availability.failed) {
            timeSlotGrid.innerHTML = '<p class="loading-text">Couldn\'t load times. Please try again.</p>';
            return;
        }

        currentCloseMinutes = availability.close_minutes || (CLOSE_HOUR * 60) || 1440;
        bookedRanges = availability.booked;
        timedClosureRanges = availability.closedBlocks || [];
        openPlayRanges = availability.open_play || [];
        openPlayEventsByDate[selectedDate] = openPlayRanges;
        maintenanceRanges = availability.maintenanceBlocked;
        renderTimeSlots();
        updateTimePickerFee();
        if (availability.closed) {
            showToast(availability.closedReason || 'This date just closed for booking.', 'error');
        } else {
            showToast('Picking up where you left off — your time and equipment are still saved.', 'success');
        }
    }

    function initBooking() {
        if (!grid.dataset.courtId) return; // no active courts — nothing to wire up

        selectedCourt = {
            id: grid.dataset.courtId,
            name: grid.dataset.courtName,
            type: grid.dataset.courtType,
            length: grid.dataset.courtLength,
            width: grid.dataset.courtWidth,
            price: grid.dataset.courtPrice,
        };

        resetBookingState();

        if (restoreCheckoutDraft()) {
            resumeToTimePicker();
            return;
        }

        renderCalendar();
    }

    document.getElementById('equipmentModalClose')?.addEventListener('click', closeEquipmentModal);
    equipmentModal.addEventListener('click', (e) => {
        if (e.target === equipmentModal) closeEquipmentModal();
    });

    document.getElementById('timePickerModalClose')?.addEventListener('click', closeTimePickerModal);
    timePickerModal.addEventListener('click', (e) => {
        if (e.target === timePickerModal) closeTimePickerModal();
    });
    document.getElementById('backToCalendar')?.addEventListener('click', closeTimePickerModal);
    document.getElementById('backToCalendar2')?.addEventListener('click', closeTimePickerModal);

    document.getElementById('courtPaymentModalClose')?.addEventListener('click', closePaymentModal);
    paymentModal?.addEventListener('click', (e) => {
        if (e.target === paymentModal) closePaymentModal();
    });

    continueToEquipmentBtn.addEventListener('click', () => {
        if (continueToEquipmentInFlight) return;
        const missing = getMissingBookingRequirements();
        if (missing.length > 0) {
            showToast(`Please select ${formatList(missing)} to continue.`, 'error');
            return;
        }
        continueToEquipmentInFlight = true;
        continueToEquipmentBtn.disabled = true;
        continueToEquipmentBtn.setAttribute('aria-busy', 'true');
        closeTimePickerModal();
        openEquipmentModal();
    });

    document.getElementById('backToBookingFromEquipment')?.addEventListener('click', () => {
        closeEquipmentModal();
    });
    document.getElementById('backToBookingFromEquipment2')?.addEventListener('click', () => {
        closeEquipmentModal();
    });

    continueToGuestInfoBtn.addEventListener('click', async () => {
        if (continueToGuestInfoInFlight) return;
        continueToGuestInfoInFlight = true;
        continueToGuestInfoBtn.disabled = true;
        continueToGuestInfoBtn.setAttribute('aria-busy', 'true');
        const originalLabel = continueToGuestInfoLabel;
        continueToGuestInfoBtn.textContent = 'Checking stock…';
        setEquipmentLocked(true);
        let shouldUnlockForRetry = false;

        try {
            // The equipment grid only reflects stock as of when this step
            // first loaded — someone else could've taken the last one
            // since. Re-check against the database now, right before
            // moving on, instead of waiting until final submit to find out.
            // activeSessionDate (not selectedDate) — same reasoning as the
            // final booking submit below.
            const params = new URLSearchParams({ date: activeSessionDate || selectedDate });
            if (selectedCourt?.id) params.append('court_id', selectedCourt.id);
            selectedSlots.forEach((key) => params.append('slots[]', key));
            const res = await fetch(`${equipmentUrl}?${params.toString()}`, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('Equipment availability check failed');
            const data = await res.json();
            const freshCatalog = data.equipment || [];
            equipmentCatalog = freshCatalog;

            const shortages = [];
            Object.keys(equipmentSelection).forEach((id) => {
                const fresh = freshCatalog.find((e) => String(e.id) === String(id));
                const available = fresh ? fresh.available : 0;
                const wanted = equipmentSelection[id];

                if (available < wanted) {
                    shortages.push(fresh ? fresh.name : 'An item');
                    if (available <= 0) {
                        delete equipmentSelection[id];
                    } else {
                        equipmentSelection[id] = available;
                    }
                }
            });

            renderEquipment();

            if (shortages.length > 0) {
                showToast(`Sorry, ${formatList(shortages)} sold out for this time while you were browsing — please review your rental.`, 'error');
                shouldUnlockForRetry = true;
                return;
            }

            // Full-page redirect instead of opening the "Almost Done"
            // modal — see GuestBookingController::paymentPage()'s
            // docblock. The guest's picks travel via query params; if
            // they come back with the browser's Back button, bfcache
            // restores this exact page (selectedSlots, equipmentSelection,
            // etc. all still in memory) rather than reloading it fresh.
            const paymentParams = new URLSearchParams({
                court_id: selectedCourt.id,
                date: activeSessionDate || selectedDate,
            });
            if (selectedOpenPlayId !== null) paymentParams.set('court_block_id', selectedOpenPlayId);
            selectedSlots.forEach((key) => paymentParams.append('slots[]', key));
            Object.entries(equipmentSelection).forEach(([id, quantity], i) => {
                paymentParams.append(`equipment[${i}][id]`, id);
                paymentParams.append(`equipment[${i}][quantity]`, quantity);
            });
            window.location.href = `${paymentUrl}?${paymentParams.toString()}`;
        } catch (err) {
            console.error(err);
            showToast("Couldn't confirm equipment availability. Please try again.", 'error');
            shouldUnlockForRetry = true;
        } finally {
            if (shouldUnlockForRetry) {
                setEquipmentLocked(false);
                continueToGuestInfoInFlight = false;
                continueToGuestInfoBtn.disabled = false;
                continueToGuestInfoBtn.setAttribute('aria-busy', 'false');
                continueToGuestInfoBtn.textContent = originalLabel;
            }
        }
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        setEquipmentLocked(false);
        continueToGuestInfoInFlight = false;
        continueToGuestInfoBtn.disabled = false;
        continueToGuestInfoBtn.setAttribute('aria-busy', 'false');
        continueToGuestInfoBtn.textContent = continueToGuestInfoLabel;
        continueToEquipmentInFlight = false;
        continueToEquipmentBtn.disabled = false;
        continueToEquipmentBtn.setAttribute('aria-busy', 'false');
    });

    document.getElementById('backToEquipment')?.addEventListener('click', () => {
        closePaymentModal();
        openEquipmentModal();
    });
    document.getElementById('backToEquipment2')?.addEventListener('click', () => {
        closePaymentModal();
        openEquipmentModal();
    });

    // ---------- Calendar ----------

    calPrev.addEventListener('click', () => {
        calendarCursor.setMonth(calendarCursor.getMonth() - 1);
        renderCalendar();
    });
    calNext.addEventListener('click', () => {
        calendarCursor.setMonth(calendarCursor.getMonth() + 1);
        renderCalendar();
    });

    function renderCalendar() {
        const year = calendarCursor.getFullYear();
        const month = calendarCursor.getMonth();
        calMonthLabel.textContent = calendarCursor.toLocaleDateString('en-US', { month: 'long', year: 'numeric' });

        const firstDay = new Date(year, month, 1).getDay();
        const daysInMonth = new Date(year, month + 1, 0).getDate();
        const today = todayStr();

        calendarGrid.innerHTML = '';

        for (let i = 0; i < firstDay; i++) {
            const blank = document.createElement('span');
            blank.className = 'calendar-day calendar-day-empty';
            calendarGrid.appendChild(blank);
        }

        for (let d = 1; d <= daysInMonth; d++) {
            const dateStr = `${year}-${pad(month + 1)}-${pad(d)}`;
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'calendar-day';
            btn.textContent = d;

            const isPast = dateStr < today;
            const isClosed = !isPast && isDateClosed(dateStr);

            if (isPast) {
                btn.disabled = true;
            } else if (isClosed) {
                // Still clickable (not disabled) so tapping it tells the
                // guest why, instead of just looking unresponsive.
                const reason = getClosureReason(dateStr);
                btn.classList.add('calendar-day-closed');
                btn.setAttribute('aria-label', `${dateStr} — closed. ${reason}`);
                btn.title = reason; // hover tooltip on desktop
                btn.addEventListener('click', () => {
                    showToast(reason, 'error');
                });
            } else {
                btn.addEventListener('click', () => selectDate(dateStr, btn));
            }

            if (dateStr === today) btn.classList.add('calendar-day-today');
            if (dateStr === selectedDate) btn.classList.add('selected');

            calendarGrid.appendChild(btn);
        }
    }

    async function selectDate(dateStr, btn) {
        // Re-opening the same day after "Back" keeps what the guest already
        // picked. Picking a different day still starts fresh.
        const keepSelection = dateStr === selectedDate && selectedSlots.length > 0;

        selectedDate = dateStr;
        if (!keepSelection) {
            selectedSlots = [];
            selectedOpenPlayId = null;
            slotSessions.clear();
            activeSessionDate = null;
        }
        lastRequestedDate = dateStr;

        calendarGrid.querySelectorAll('.calendar-day').forEach((el) => el.classList.remove('selected'));
        btn.classList.add('selected');

        if (timePickerDateLabel) timePickerDateLabel.textContent = formatDate(dateStr);
        updateDayNavState();
        openTimePickerModal();
        renderTimeSlotSkeleton();

        // Sync the fee line and the "Your selection" box right away, so they
        // never show stale data while availability is loading.
        updateTimePickerFee();
        updateSelectionSummary();

        const MIN_SKELETON_MS = 300;
        const [availability] = await Promise.all([
            fetchAvailability(dateStr),
            new Promise((resolve) => setTimeout(resolve, MIN_SKELETON_MS)),
        ]);

        if (lastRequestedDate !== dateStr) return;

        if (availability.failed) {
            timeSlotGrid.innerHTML = '<p class="loading-text">Couldn\'t load times. Please try again.</p>';
            return;
        }

        currentCloseMinutes = availability.close_minutes || (CLOSE_HOUR * 60) || 1440;
        bookedRanges = availability.booked;
        timedClosureRanges = availability.closedBlocks || [];
        openPlayRanges = availability.open_play || [];
        openPlayEventsByDate[dateStr] = openPlayRanges;
        maintenanceRanges = availability.maintenanceBlocked;
        renderTimeSlots();
        updateTimePickerFee();
        updateSelectionSummary();
        if (availability.closed) {
            showToast(availability.closedReason || 'This date just closed for booking.', 'error');
        }
    }

    async function refreshOpenPlayAvailability() {
        if (!selectedDate || !selectedCourt) return;
        const availability = await fetchAvailability(selectedDate);
        if (availability.failed) return;
        bookedRanges = availability.booked;
        timedClosureRanges = availability.closedBlocks || [];
        openPlayRanges = availability.open_play || [];
        openPlayEventsByDate[selectedDate] = openPlayRanges;
        maintenanceRanges = availability.maintenanceBlocked;

        if (selectedOpenPlayId) {
            const currentOpenPlay = openPlayRanges.find((ev) => String(ev.id) === String(selectedOpenPlayId));
            if (currentOpenPlay?.already_booked) {
                selectedSlots = [];
                slotSessions.clear();
                selectedOpenPlayId = null;
                activeSessionDate = null;
                showToast("You've already booked this open play session.", 'error');
            }
        }

        renderTimeSlots();
        updateTimePickerFee();
        updateSelectionSummary();
    }

    function renderTimeSlotSkeleton() {
        timeSlotGrid.innerHTML = '';

        // Same slot-count math as renderTimeSlots(), so the number of
        // placeholders matches the real list that replaces it.
        const spanMinutes = OVERNIGHT ? (24 - OPEN_HOUR + CLOSE_HOUR) * 60 : (CLOSE_HOUR - OPEN_HOUR) * 60;
        const lastStart = spanMinutes - STEP_MINUTES;
        const slotCount = Math.floor(lastStart / STEP_MINUTES) + 1;

        for (let i = 0; i < slotCount; i++) {
            const skeleton = document.createElement('div');
            skeleton.className = 'time-slot-skeleton';
            skeleton.style.animationDelay = `${(i % 8) * 0.05}s`;
            timeSlotGrid.appendChild(skeleton);
        }
    }

    async function fetchAvailability(dateStr) {
        const empty = { booked: [], open_play: [], closed: false, closedReason: null,
            maintenanceBlocked: [], closedBlocks: [], close_minutes: null, failed: true };
        if (!availabilityUrl) return empty;
        try {
            const url = `${availabilityUrl}?court_id=${selectedCourt.id}&date=${dateStr}`;
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            if (!res.ok) throw new Error('Failed to load availability');
            const data = await res.json();
            return {
                booked: data.booked || [],
                open_play: data.open_play || [],
                closed: !!data.closed,
                closedReason: data.closed_reason || null,
                maintenanceBlocked: data.maintenance_blocked || [],
                closedBlocks: data.closed_blocks || [],
                close_minutes: data.close_minutes ?? null,
                failed: false,
            };
        } catch (err) {
            console.error(err);
            return empty;
        }
    }
    // ---------- Time slots ----------

    function timeToMinutes(t) {
        const [h, m] = t.split(':').map(Number);
        return h * 60 + m;
    }

    // Every row rendered for a picker page is a real hour ON that page's
    // selectedDate, and bookedRanges came from fetchAvailability(selectedDate)
    // — which already keys off booking_slots' own real `date` column — so
    // this can compare plain minutes-since-midnight directly, no
    // open-hour-relative wraparound needed. A range's end of "00:00" means
    // midnight/end-of-day (1440), not the very start of the day.
    function isSlotBookedAt(totalMin) {
        const slotEnd = totalMin + STEP_MINUTES;
        return bookedRanges.some((r) => {
            const rangeStart = timeToMinutes(r.start);
            const rangeEnd = timeToMinutes(r.end) || 1440;
            return totalMin < rangeEnd && slotEnd > rangeStart;
        });
    }

    function isSlotClosedAt(totalMin) {
        const end = totalMin + STEP_MINUTES;
        return timedClosureRanges.some((range) => totalMin < (timeToMinutes(range.end) || 1440)
            && end > timeToMinutes(range.start));
    }

    function closureAt(totalMin) {
        const end = totalMin + STEP_MINUTES;
        return timedClosureRanges.find((r) => totalMin < (timeToMinutes(r.end) || 1440)
            && end > timeToMinutes(r.start));
    }

    function openPlayAt(totalMin, dateStr = selectedDate) {
        const end = totalMin + STEP_MINUTES;
        return (openPlayEventsByDate[dateStr] || openPlayRanges).find((event) => totalMin >= timeToMinutes(event.start)
            && end <= (timeToMinutes(event.end) || 1440));
    }

    // Same overlap check as isSlotBookedAt, but against PayMongo
    // maintenance windows instead of existing bookings — a slot in this
    // range can't be paid for right now, so it's treated as unavailable
    // even though nobody has actually booked it.
    function isSlotMaintenanceBlockedAt(totalMin) {
        const slotEnd = totalMin + STEP_MINUTES;
        return maintenanceRanges.some((r) => {
            const rangeStart = timeToMinutes(r.start);
            const rangeEnd = timeToMinutes(r.end) || 1440;
            return totalMin < rangeEnd && slotEnd > rangeStart;
        });
    }

    // Returns the subject line of whichever maintenance window covers this
    // slot, so the tooltip can reference the actual advisory instead of a
    // generic message. Null if no window overlaps (isSlotMaintenanceBlockedAt
    // should be checked first).
    function maintenanceSubjectAt(totalMin) {
        const slotEnd = totalMin + STEP_MINUTES;
        const match = maintenanceRanges.find((r) => {
            const rangeStart = timeToMinutes(r.start);
            const rangeEnd = timeToMinutes(r.end) || 1440;
            return totalMin < rangeEnd && slotEnd > rangeStart;
        });
        return match?.subject || null;
    }

    // Price for a single STEP_MINUTES-long slot (STEP_MINUTES is 60 for
    // the guest widget, so this is normally just the court's hourly rate,
    // but the math stays correct if that ever changes). `hour` (0-23) is
    // the slot's real clock hour — omit it to get the flat, un-adjusted
    // rate. Mirrors BusinessSetting::applyPeakAdjustment(): the surcharge
    // is applied to the hourly rate first, then scaled to the slot length.
    function slotPrice(hour, dateStr = selectedDate) {
        const openPlay = openPlayAt(Number(hour || 0) * 60, dateStr);
        if (openPlay) return Number(openPlay.price_per_player);
        let hourlyRate = Number(selectedCourt.price);
        if (hour !== undefined && isPeakHour(hour)) {
            hourlyRate = PEAK_ADJUSTMENT_TYPE === 'percent'
                ? hourlyRate * (1 + PEAK_ADJUSTMENT_VALUE / 100)
                : hourlyRate + PEAK_ADJUSTMENT_VALUE;
        }

        return hourlyRate * (STEP_MINUTES / 60);
    }

    // Sums the actual per-slot (peak-aware) price across every selected
    // slot key ("YYYY-MM-DD HH:MM"), instead of assuming every slot
    // costs the same flat amount.
    function selectedSlotsTotal() {
        const seen = new Set();
        return selectedSlots.reduce((sum, key) => {
            const hour = Number(keyTime(key).slice(0, 2));
            const ev = openPlayAt(hour * 60, keyDate(key));
            if (ev) {
                const id = `${keyDate(key)} ${ev.start}`;
                if (seen.has(id)) return sum;
                seen.add(id);
            }
            return sum + slotPrice(hour, keyDate(key));
        }, 0);
    }

    // Slot rows show the full "3:00 - 4:00 AM" window rather than just the
    // start time, so it's clear how long each STEP_MINUTES block actually
    // is at a glance. AM/PM is only shown once (on the end time) unless
    // the slot actually crosses noon/midnight, since repeating it on both
    // ends when they match is just noise.
    function formatSlotRange(totalMin) {
        const endMin = (totalMin + STEP_MINUTES) % 1440;
        const startH = Math.floor(totalMin / 60);
        const startM = totalMin % 60;
        const endH = Math.floor(endMin / 60);
        const endM = endMin % 60;

        const formatPart = (h, m) => {
            const period = h >= 12 ? 'PM' : 'AM';
            const hour12 = h % 12 === 0 ? 12 : h % 12;
            return `${hour12}:${pad(m)}${period}`;
        };

        return `${formatPart(startH, startM)} - ${formatPart(endH, endM)}`;
    }

    // 12-hour "4:00 PM" style label for a bare hour (0-23), used only by
    // the closed-divider row — formatSlotRange handles the actual slot
    // rows and needs the fuller start+end range, this just needs a single
    // clock time.
    function formatHourLabel(hour) {
        const period = hour >= 12 ? 'PM' : 'AM';
        const hour12 = hour % 12 === 0 ? 12 : hour % 12;
        return `${hour12}:00 ${period}`;
    }

    // showCloses=false when there's no tail session ending this morning
    // (the previous calendar day was closed, so there's nothing for
    // "Closes at ..." to refer to) — just tell the guest when today's
    // own session opens instead of showing a "Closes" time that doesn't
    // apply to this page.
    function appendClosedDivider(showCloses, closeMinutes) {
        const divider = document.createElement('div');
        divider.className = 'time-slot-closed-divider';
        const closeLabel = showCloses
            ? `<p class="time-slot-closed-divider-label">Closes</p> at ${formatMinutesTo12Hour(closeMinutes ?? CLOSE_HOUR * 60)}`
            : '';
        const openLabel = `<p class="time-slot-open-divider-label">Opens</p> at ${formatHourLabel(OPEN_HOUR)}`;
        divider.innerHTML = closeLabel + (showCloses ? ' · ' : '') + openLabel;
        timeSlotGrid.appendChild(divider);
    }

    // Builds one contiguous run of hourly rows from startMin up to (but
    // not including) endMin, all real times on `selectedDate` itself.
    // `sessionDate` is what actually gets submitted as the booking's
    // `date` if a row in this run gets picked — see activeSessionDate's
    // comment above for why that can differ from selectedDate.

    // ---------- Date-aware slot selection ----------
    // Selections are stored as "YYYY-MM-DD HH:MM" keys (the slot's REAL
    // calendar date + clock time) instead of bare times, so an overnight
    // session that crosses midnight keeps each hour attached to the day
    // it actually falls on, and the same clock hour on two different days
    // can never be confused for one another.
    const slotKey = (dateStr, timeStr) => `${dateStr} ${timeStr}`;
    const keyDate = (key) => key.slice(0, 10);
    const keyTime = (key) => key.slice(11);
    const keyStamp = (key) => new Date(`${keyDate(key)}T${keyTime(key)}:00`).getTime();
    const sortSlotKeys = () => selectedSlots.sort((a, b) => keyStamp(a) - keyStamp(b));

    // "11PM", "12AM", "1:30AM" — compact 12-hour label.
    function formatCompactTime(timeStr) {
        const [h, m] = timeStr.split(':').map(Number);
        const period = h >= 12 ? 'PM' : 'AM';
        const hour12 = h % 12 === 0 ? 12 : h % 12;
        return m === 0 ? `${hour12}${period}` : `${hour12}:${pad(m)}${period}`;
    }

    function formatLongDate(dateStr, withYear) {
        return new Date(`${dateStr}T00:00:00`).toLocaleDateString('en-US',
            withYear
                ? { month: 'long', day: 'numeric', year: 'numeric' }
                : { month: 'long', day: 'numeric' });
    }

    const SLOT_ICONS = {
            arrowUp: `<svg  xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" viewBox="0 0 24 24" ><path d="M12.88 2.53c-.35-.66-1.42-.66-1.77 0l-8.99 17c-.16.31-.15.68.03.98s.51.48.86.48h18c.35 0 .68-.18.86-.48s.19-.67.03-.98zM12 5.13l3.07 5.81-1.07.81-1.4-1.05a.99.99 0 0 0-1.2 0L10 11.75l-1.07-.81zM4.66 18.99l3.32-6.27 1.42 1.07c.36.27.84.27 1.2 0l1.4-1.05 1.4 1.05c.18.13.39.2.6.2s.42-.07.6-.2l1.42-1.07 3.32 6.27z"></path></svg>`,  // peak
            padel:   `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" xmlns="http://www.w3.org/2000/svg"><g transform="rotate(35 12 12)"><ellipse cx="12" cy="8.5" rx="5.5" ry="7"/><path d="M12 15.5V21.5"/><circle cx="9.7" cy="5.5" r="0.9" fill="currentColor" stroke="none"/><circle cx="14.3" cy="5.5" r="0.9" fill="currentColor" stroke="none"/><circle cx="12" cy="8.5" r="0.9" fill="currentColor" stroke="none"/><circle cx="9.7" cy="11.5" r="0.9" fill="currentColor" stroke="none"/><circle cx="14.3" cy="11.5" r="0.9" fill="currentColor" stroke="none"/></g></svg>`, // open play
            wrench:  `<svg  xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" viewBox="0 0 24 24" ><path d="M20.71 6.04a.99.99 0 0 0-.9.27l-3.18 3.18-2.12-2.12 3.18-3.18a.98.98 0 0 0 .27-.9c-.07-.33-.29-.6-.6-.73A7.47 7.47 0 0 0 9.2 4.19a7.49 7.49 0 0 0-1.86 7.52L2.3 16.75c-.19.19-.29.44-.29.71s.11.52.29.71l3.54 3.54c.19.19.44.29.71.29s.52-.11.71-.29l5.04-5.04c2.64.82 5.53.12 7.52-1.86a7.47 7.47 0 0 0 1.63-8.16c-.13-.31-.4-.53-.73-.6Zm-2.32 7.34a5.51 5.51 0 0 1-5.98 1.2c-.37-.15-.8-.07-1.09.22l-4.78 4.78-2.12-2.12 4.78-4.78c.29-.29.37-.71.22-1.09a5.47 5.47 0 0 1 1.2-5.98 5.5 5.5 0 0 1 4.41-1.59l-2.65 2.65a.996.996 0 0 0 0 1.41l3.54 3.54c.19.19.44.29.71.29s.52-.11.71-.29l2.65-2.65c.16 1.61-.4 3.23-1.59 4.42Z"></path></svg>`,  // maintenance
            lock:    `<svg  xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" viewBox="0 0 24 24" ><path d="M6 22h12c1.1 0 2-.9 2-2v-9c0-1.1-.9-2-2-2h-1V7c0-2.76-2.24-5-5-5S7 4.24 7 7v2H6c-1.1 0-2 .9-2 2v9c0 1.1.9 2 2 2M9 7c0-1.65 1.35-3 3-3s3 1.35 3 3v2H9zm-3 4h12v9H6z"></path></svg>`,  // closed
            book:    `<svg  xmlns="http://www.w3.org/2000/svg" width="24" height="24" fill="currentColor" viewBox="0 0 24 24" ><path d="M8 6h9v2H8z"></path><path d="M20 2H6C4.35 2 3 3.35 3 5v14c0 1.65 1.35 3 3 3h15v-2H6c-.55 0-1-.45-1-1s.45-1 1-1h14c.55 0 1-.45 1-1V3c0-.55-.45-1-1-1m-6 14H6c-.35 0-.69.07-1 .18V5c0-.55.45-1 1-1h13v12z"></path></svg>`,  // bookable
        };

    function slotIconEl(kind) {
        if (!kind || !SLOT_ICONS[kind]) return null;
        const el = document.createElement('span');
        el.className = 'time-slot-icon';
        el.setAttribute('aria-hidden', 'true');
        el.innerHTML = SLOT_ICONS[kind]; // your own static SVG, not user data
        return el;
    }

    function renderOpenPlayBlock(openPlay, evStart, evEnd, sessionDate) {
        const keys = openPlayKeys(openPlay, sessionDate);
        const isSelected = keys.length > 0 && keys.every((k) => selectedSlots.includes(k));
        if (isSelected) selectedOpenPlayId = String(openPlay.id);
        const alreadyBooked = Boolean(openPlay.already_booked);
        const full = Number(openPlay.joined) >= Number(openPlay.max_players);
        const past = keys.some((k) => isSlotPastAt(keyDate(k), keyTime(k)));
        const closed = keys.some((k) => isSlotClosedAt(timeToMinutes(keyTime(k))));
        const maint = keys.some((k) => isSlotMaintenanceBlockedAt(timeToMinutes(keyTime(k))));
        const unavailable = full || past || closed || maint || alreadyBooked;
        const spotsLeft = Math.max(0, Number(openPlay.max_players) - Number(openPlay.joined));

        const fmt = (min) => {
            const mm = min % 1440;
            const h = Math.floor(mm / 60);
            const m = mm % 60;
            const period = h >= 12 ? 'PM' : 'AM';
            return `${h % 12 === 0 ? 12 : h % 12}:${pad(m)}${period}`;
        };

        const row = document.createElement('div');
        row.className = 'time-slot-row time-slot-row-openplay'
            + (isSelected ? ' selected' : '') + (unavailable ? ' disabled' : '');
        if (unavailable) {
            row.dataset.unavailableReason = alreadyBooked ? 'already_booked' : full ? 'full' : past ? 'past' : closed ? 'closed' : 'maintenance';
        }

        const times = document.createElement('div');
        times.className = 'time-slot-openplay-times';
        for (let t = evStart; t + STEP_MINUTES <= evEnd; t += STEP_MINUTES) {
            const hourLabel = document.createElement('span');
            hourLabel.className = 'time-slot-row-time';
            hourLabel.textContent = formatSlotRange(t);
            times.appendChild(hourLabel);
}

        const toggle = document.createElement('button');
        toggle.type = 'button';
        toggle.className = 'time-slot-row-toggle time-slot-openplay-toggle' + (isSelected ? ' selected' : '');

        const check = document.createElement('span');
        check.className = 'time-slot-row-check';
        check.textContent = '✓ ';
        check.setAttribute('aria-hidden', 'true');

        const body = document.createElement('span');
        body.className = 'time-slot-openplay-body';

        const title = document.createElement('strong');
        title.className = 'time-slot-openplay-title';
        title.textContent = openPlay.title || 'Open play';

        const meta = document.createElement('span');
        meta.className = 'time-slot-openplay-meta';
        meta.textContent = alreadyBooked
            ? "You've already booked this open play session."
            : full
                ? 'Full'
                : `${spotsLeft} of ${openPlay.max_players} spots left · ₱${Number(openPlay.price_per_player).toLocaleString()} per player`;

        body.appendChild(title);
        body.appendChild(meta);

        const icon = slotIconEl('padel');
        toggle.appendChild(check);
        if (icon) toggle.appendChild(icon);
        toggle.appendChild(body);

        if (unavailable) {
            toggle.disabled = true;
            const reason = alreadyBooked ? "You've already booked this open play session."
                : full ? 'This open play is full'
                : past ? 'This open play has already started'
                : closed ? 'This open play overlaps a closed time'
                : 'This open play is unavailable';
            toggle.title = reason;
            row.dataset.tooltip = reason;
        } else {
            toggle.setAttribute('aria-pressed', String(isSelected));
            toggle.addEventListener('click', () => toggleOpenPlayEvent(openPlay, sessionDate));
        }

        row.appendChild(times);
        row.appendChild(toggle);
        timeSlotGrid.appendChild(row);
    }

    function renderTimeSlotBlock(startMin, endMin, sessionDate) {

        for (let totalMin = startMin; totalMin + STEP_MINUTES <= endMin; totalMin += STEP_MINUTES) {
            const h = Math.floor(totalMin / 60);
            const m = totalMin % 60;
            const timeStr = `${pad(h)}:${pad(m)}`;

            const openPlay = openPlayAt(totalMin);

            if (openPlay) {
                const evStart = timeToMinutes(openPlay.start);
                const evEnd = timeToMinutes(openPlay.end) || 1440;
                renderOpenPlayBlock(openPlay, evStart, evEnd, sessionDate);
                totalMin = evEnd - STEP_MINUTES; // loop adds STEP_MINUTES, skipping the rest of the event
                continue;
            }

            const booked = isSlotBookedAt(totalMin) && !openPlay;
            const timedClosed = isSlotClosedAt(totalMin);
            const full = openPlay && Number(openPlay.joined) >= Number(openPlay.max_players);
            const maintenanceBlocked = isSlotMaintenanceBlockedAt(totalMin);
            const past = isSlotPastAt(selectedDate, timeStr);
            const unavailable = booked || full || maintenanceBlocked || timedClosed || past;

            // Single source of truth for *why* a slot is unavailable — used
            // for both the native browser tooltip (title) and the custom
            // CSS tooltip (dataset.tooltip) below, so they can never drift
            // out of sync with each other.
            const maintenanceSubject = maintenanceBlocked ? maintenanceSubjectAt(totalMin) : null;
            const closure = timedClosed ? closureAt(totalMin) : null;
            const unavailableReason = booked
                ? 'Reserved — already booked by another player'
                : maintenanceBlocked
                    ? (maintenanceSubject
                        ? `Payment temporarily unavailable — ${maintenanceSubject}`
                        : 'Payment system under scheduled maintenance during this time')
                    : timedClosed
                        ? (closure?.type === 'maintenance'
                            ? 'Court under maintenance during this time'
                            : 'Court closed during this time')
                        : past ? 'This time has already passed' : '';

            const isSelected = selectedSlots.includes(slotKey(selectedDate, timeStr));

            const row = document.createElement('div');
            row.className = 'time-slot-row' + (isSelected ? ' selected' : '') + (unavailable ? ' disabled' : '');

            const label = document.createElement('span');
            label.className = 'time-slot-row-time';
            label.textContent = formatSlotRange(totalMin);

            const toggle = document.createElement('button');
            toggle.type = 'button';
            if (unavailable) toggle.title = unavailableReason;
            toggle.className = 'time-slot-row-toggle' + (isSelected ? ' selected' : '');

            const check = document.createElement('span');
            check.className = 'time-slot-row-check';
            check.textContent = '✓ ';
            check.setAttribute('aria-hidden', 'true');

            const priceLabel = document.createElement('span');
            if (timedClosed) {
                priceLabel.textContent = closure?.type === 'maintenance' ? 'Maintenance' : 'Closed';
            } else if (full) {
                priceLabel.textContent = 'Full';
            } else if (openPlay) {
                priceLabel.textContent = `Open play · ${Math.max(0, Number(openPlay.max_players) - Number(openPlay.joined))}/${openPlay.max_players} spots · ₱${Number(openPlay.price_per_player).toLocaleString()}`;
            } else if (booked) {
                priceLabel.textContent = 'Booked';
            } else if (maintenanceBlocked) {
                priceLabel.textContent = 'Unavailable';
            } else if (past) {
                priceLabel.textContent = 'Past';
            } else {
                priceLabel.textContent = `₱${slotPrice(h).toLocaleString()}`;
            }

            let iconKind = null;
            if (timedClosed) {
                iconKind = closure?.type === 'maintenance' ? 'wrench' : 'lock';
            } else if (full || openPlay) {
                iconKind = 'padel';
            } else if (maintenanceBlocked) {
                iconKind = 'wrench';
            } else if (!booked && !past) {
                iconKind = isPeakHour(h) ? 'arrowUp' : 'book';
            }
            const icon = slotIconEl(iconKind);

            if (!booked && !maintenanceBlocked && !timedClosed && !past && isPeakHour(h)) {
                row.classList.add('time-slot-row-peak');
                row.dataset.tooltip = 'Peak pricing applies to this hour';
            }

            toggle.appendChild(check);
            if (icon) toggle.appendChild(icon);
                toggle.appendChild(priceLabel);

            if (unavailable) {
                toggle.disabled = true;
                row.dataset.tooltip = unavailableReason;
            } else {
                toggle.setAttribute('aria-pressed', String(isSelected));
                toggle.addEventListener('click', () => toggleSlot(timeStr, sessionDate));
            }

            row.appendChild(label);
            row.appendChild(toggle);

            timeSlotGrid.appendChild(row);
        }
    }

    function formatMinutesTo12Hour(minutes) {
        if (minutes === 1440) minutes = 0; // midnight
        const h = Math.floor(minutes / 60);
        const m = minutes % 60;
        const period = h >= 12 ? 'PM' : 'AM';
        const hour12 = h % 12 === 0 ? 12 : h % 12;
        return `${hour12}:${pad(m)} ${period}`;
    }

    function renderTimeSlots() {
        timeSlotGrid.innerHTML = '';
        if (!selectedDate) return;

        const tailSessionDate = OVERNIGHT ? addDaysToDateStr(selectedDate, -1) : null;
        const hasTail = OVERNIGHT && !isDateClosed(tailSessionDate);

        if (hasTail) {
            renderTimeSlotBlock(0, CLOSE_HOUR * 60, tailSessionDate);
        }

        if (OVERNIGHT) {
            const closeMin = currentCloseMinutes ?? CLOSE_HOUR * 60;
            appendClosedDivider(true, closeMin);
        }

        const endMin = currentCloseMinutes ?? (OVERNIGHT ? 1440 : CLOSE_HOUR * 60);
        renderTimeSlotBlock(OPEN_HOUR * 60, endMin, selectedDate);
    }

    // Toggles one hour on or off. Selected hours don't need to be
    // contiguous — the backend accepts any set of individual hours, not
    // just a single continuous start+duration range — but they do all
    // have to belong to the same session (see activeSessionDate).

    function openPlayKeys(event, sessionDate = selectedDate) {
        const start = timeToMinutes(event.start);
        let end = timeToMinutes(event.end) || 1440;
        if (end <= start) end += 1440;
        const keys = [];
        for (let t = start; t + STEP_MINUTES <= end; t += STEP_MINUTES) {
            const date = addDaysToDateStr(sessionDate, Math.floor(t / 1440));
            const time = `${pad(Math.floor((t % 1440) / 60))}:${pad(t % 60)}`;
            keys.push(slotKey(date, time));
        }
        return keys;
    }

    function toggleOpenPlayEvent(event, sessionDate) {
        const keys = openPlayKeys(event, sessionDate);
        const allSelected = keys.every((k) => selectedSlots.includes(k));

        if (allSelected) {
            selectedSlots = selectedSlots.filter((k) => !keys.includes(k));
            keys.forEach((k) => slotSessions.delete(k));
            selectedOpenPlayId = null;
        } else {
            if (selectedSlots.length > 0 && selectedOpenPlayId !== String(event.id)) {
                showToast('Select an open play separately from other court times.', 'error');
                return;
            }
            const blocked = keys.some((k) => isSlotPastAt(keyDate(k), keyTime(k))
                || isSlotMaintenanceBlockedAt(timeToMinutes(keyTime(k))));
            if (blocked) {
                showToast('This open play has already started, so it can’t be joined.', 'error');
                return;
            }

            const toAdd = keys.filter((k) => !selectedSlots.includes(k));
            if (selectedSlots.length + toAdd.length > MAX_DURATION) {
                showToast(`This open play is longer than the ${MAX_DURATION}-hour booking limit.`, 'error');
                return;
            }

            toAdd.forEach((k) => {
                selectedSlots.push(k);
                slotSessions.set(k, sessionDate);
            });
            selectedOpenPlayId = String(event.id);
            sortSlotKeys();
        }

        activeSessionDate = selectedSlots.length === 0
            ? null
            : slotSessions.get(selectedSlots[0]) || sessionDate;

        renderTimeSlots();
        updateTimePickerFee();
        updateSelectionSummary();
    }

    function toggleSlot(timeStr, sessionDate) {
        const key = slotKey(selectedDate, timeStr);
        const idx = selectedSlots.indexOf(key);
        const openPlayEvent = openPlayAt(timeToMinutes(timeStr));
        if (openPlayEvent) {
            toggleOpenPlayEvent(openPlayEvent, sessionDate);
            return;
        }

        if (idx >= 0) {
            selectedSlots.splice(idx, 1);
            slotSessions.delete(key);
            activeSessionDate = selectedSlots.length === 0
                ? null
                : slotSessions.get(selectedSlots[0]) || null;
        } else {
            if (selectedOpenPlayId !== null) {
                showToast('Select an open play separately from other court times.', 'error');
                return;
            }
            if (selectedSlots.length >= MAX_DURATION) {
                showToast(`You can book up to ${(MAX_DURATION * STEP_MINUTES / 60)} hour${(MAX_DURATION * STEP_MINUTES / 60) === 1 ? '' : 's'} per booking.`, 'error');
                return;
            }
            selectedSlots.push(key);
            slotSessions.set(key, sessionDate);
            sortSlotKeys();
            activeSessionDate = slotSessions.get(selectedSlots[0]) || sessionDate;
        }

        renderTimeSlots();
        updateTimePickerFee();
        updateSelectionSummary();
    }

    // Running fee shown under the hour list — collapses the selected
    // hours into ranges (e.g. "4:00 PM – 6:00 PM | 8:00 PM – 9:00 PM")
    // instead of one line per hour, so it stays compact no matter how
    // many hours are picked, then shows a single total underneath.
    function updateTimePickerFee() {
        if (!timePickerFeeRanges) return;

        if (selectedSlots.length === 0) {
            timePickerFeeRanges.textContent = 'Select at least one hour';
            timePickerFeeRanges.classList.add('is-empty');
        } else {
            timePickerFeeRanges.textContent = formatSelectedSlotsSummary(' | ');
            timePickerFeeRanges.classList.remove('is-empty');
        }

        if (timePickerFeeTotal) {
            timePickerFeeTotal.textContent = `₱${selectedSlotsTotal().toLocaleString()}`;
        }
    }

    // ---------- Equipment rental ----------

    async function loadEquipment() {
        renderEquipmentSkeleton();

        try {
            const params = new URLSearchParams({ date: activeSessionDate || selectedDate });
            if (selectedCourt?.id) params.append('court_id', selectedCourt.id);
            selectedSlots.forEach((key) => params.append('slots[]', key));
            const url = `${equipmentUrl}?${params.toString()}`;

            const MIN_SKELETON_MS = 300;
            const [res] = await Promise.all([
                fetch(url, { headers: { Accept: 'application/json' } }),
                new Promise((resolve) => setTimeout(resolve, MIN_SKELETON_MS)),
            ]);

            if (!res.ok) {
                console.error('equipment load failed', res.status, await res.text().catch(() => ''));
                equipmentGrid.innerHTML = '<p class="loading-text">Couldn\'t load equipment right now.</p>';
                return;
            }

            const data = await res.json();
            equipmentCatalog = data.equipment || [];
            renderEquipment();
            updateSelectionSummary();
        } catch (err) {
            console.error(err);
            equipmentGrid.innerHTML = '<p class="loading-text">Couldn\'t load equipment right now.</p>';
        }
    }

    function renderEquipmentSkeleton() {
        equipmentGrid.innerHTML = '';

        const EQUIPMENT_SKELETON_COUNT = 4;
        for (let i = 0; i < EQUIPMENT_SKELETON_COUNT; i++) {
            const card = document.createElement('div');
            card.className = 'equipment-card-skeleton';
            card.style.animationDelay = `${i * 0.05}s`;
            card.innerHTML = `
                <div>
                    <div class="equipment-skeleton-line equipment-skeleton-name"></div>
                    <div class="equipment-skeleton-line equipment-skeleton-meta"></div>
                </div>
                <div class="equipment-skeleton-line equipment-skeleton-stepper"></div>
            `;
            equipmentGrid.appendChild(card);
        }
    }

    function renderEquipment() {
        if (equipmentCatalog.length === 0) {
            equipmentGrid.innerHTML = '<p class="loading-text">No equipment available to rent right now.</p>';
            return;
        }

        equipmentGrid.innerHTML = '';
        let lastCategory = null;

        equipmentCatalog.forEach((item) => {
            if (item.category !== lastCategory) {
                const label = document.createElement('p');
                label.className = 'equipment-category-label';
                label.textContent = item.category === 'padel' ? 'Padel' : 'Pickleball';
                equipmentGrid.appendChild(label);
                lastCategory = item.category;
            }

            equipmentGrid.appendChild(buildEquipmentCard(item));
        });
    }

    function buildEquipmentCard(item) {
        const qty = equipmentSelection[item.id] || 0;

        const card = document.createElement('div');
        card.className = 'equipment-card' + (qty > 0 ? ' has-qty' : '');

        const info = document.createElement('div');

        const nameEl = document.createElement('p');
        nameEl.className = 'equipment-card-name';
        nameEl.textContent = item.name;

        const metaEl = document.createElement('p');
        metaEl.className = 'equipment-card-meta' + (item.available === 0 ? ' equipment-sold-out' : '');
        metaEl.innerHTML = `
            ₱${Number(item.price).toLocaleString()} each &middot;
            ${item.available === 0 ? 'Sold out for this time' : `${item.available} available`}
        `;

        info.appendChild(nameEl);
        info.appendChild(metaEl);

        const stepper = document.createElement('div');
        stepper.className = 'equipment-qty-stepper';

        const decBtn = document.createElement('button');
        decBtn.type = 'button';
        decBtn.className = 'qty-btn';
        decBtn.textContent = '−';
        decBtn.disabled = equipmentLocked || qty === 0;

        const qtyValue = document.createElement('span');
        qtyValue.className = 'qty-value';
        qtyValue.textContent = qty;

        const incBtn = document.createElement('button');
        incBtn.type = 'button';
        incBtn.className = 'qty-btn';
        incBtn.textContent = '+';
        incBtn.disabled = equipmentLocked || qty >= item.available;

        decBtn.addEventListener('click', () => {
            if (equipmentLocked) return;
            const current = equipmentSelection[item.id] || 0;
            if (current <= 0) return;
            const next = current - 1;
            if (next === 0) delete equipmentSelection[item.id];
            else equipmentSelection[item.id] = next;
            renderEquipment();
            updateSelectionSummary();
        });

        incBtn.addEventListener('click', () => {
            if (equipmentLocked) return;
            const current = equipmentSelection[item.id] || 0;
            if (current >= item.available) return;
            equipmentSelection[item.id] = current + 1;
            renderEquipment();
            updateSelectionSummary();
        });

        stepper.appendChild(decBtn);
        stepper.appendChild(qtyValue);
        stepper.appendChild(incBtn);

        card.appendChild(info);
        card.appendChild(stepper);
        return card;
    }

    // Equipment is a flat per-booking rental fee (price × quantity) —
    // deliberately NOT multiplied by the number of hours selected. Rent a
    // paddle for a 1-hour booking or a 5-hour one, it's the same charge
    // either way. This matches GuestBookingController::store(), where
    // $equipmentAmount is computed the same flat way server-side.
    function equipmentTotal() {
        return Object.entries(equipmentSelection).reduce((sum, [id, qty]) => {
            const item = equipmentCatalog.find((e) => String(e.id) === String(id));
            return item ? sum + item.price * qty : sum;
        }, 0);
    }

    function equipmentSummaryText() {
        const parts = Object.entries(equipmentSelection).map(([id, qty]) => {
            const item = equipmentCatalog.find((e) => String(e.id) === String(id));
            return item ? `${item.name} ×${qty}` : null;
        }).filter(Boolean);
        return parts.join(', ');
    }

    // ---------- Payment method ----------

    paymentGrid?.addEventListener('click', (e) => {
        const btn = e.target.closest('.payment-btn');
        if (!btn || btn.disabled) return;

        selectedPayment = btn.dataset.method;
        paymentGrid.querySelectorAll('.payment-btn').forEach((el) => el.classList.remove('selected'));
        btn.classList.add('selected');

        syncPaymentQrPanels();

        updateSummary();
    });

    // ---------- Summary + validation ----------

    function formatTime(timeStr) {
        const [h, m] = timeStr.split(':').map(Number);
        const period = h >= 12 ? 'PM' : 'AM';
        const hour12 = h % 12 === 0 ? 12 : h % 12;
        return `${hour12}:${pad(m)} ${period}`;
    }

    function formatDate(dateStr) {
        return new Date(`${dateStr}T00:00:00`).toLocaleDateString('en-US', {
            weekday: 'short', month: 'short', day: 'numeric',
        });
    }

    // Groups selected hours into contiguous ranges for a compact summary
    // — e.g. [16:00, 17:00, 20:00] displays as "4:00 PM – 6:00 PM, 8:00 PM
    // – 9:00 PM" instead of listing every hour separately.
    // "August 19, 2026 11PM - 12AM || August 20 1AM - 2AM | 6AM - 7AM"
    // Contiguous hours collapse into one range (even across midnight),
    // ranges are grouped under the calendar day they start on, and only
    // the first day carries the year.
    function formatSelectedSlotsSummary(separator = ' | ', dateSeparator = ' || ') {
        if (selectedSlots.length === 0) return '';

        sortSlotKeys();

        const ranges = [];
        let rangeStart = selectedSlots[0];
        let rangeEnd = selectedSlots[0];

        for (let i = 1; i < selectedSlots.length; i++) {
            if (keyStamp(selectedSlots[i]) === keyStamp(rangeEnd) + STEP_MINUTES * 60000) {
                rangeEnd = selectedSlots[i];
            } else {
                ranges.push([rangeStart, rangeEnd]);
                rangeStart = selectedSlots[i];
                rangeEnd = selectedSlots[i];
            }
        }
        ranges.push([rangeStart, rangeEnd]);

        const groups = [];
        ranges.forEach(([start, end]) => {
            const endDate = new Date(keyStamp(end) + STEP_MINUTES * 60000);
            const endStr = `${pad(endDate.getHours())}:${pad(endDate.getMinutes())}`;
            const label = `${formatCompactTime(keyTime(start))} - ${formatCompactTime(endStr)}`;
            const day = keyDate(start);
            const group = groups.find((g) => g.date === day);
            if (group) group.ranges.push(label);
            else groups.push({ date: day, ranges: [label] });
        });

        return groups
            .map((g, i) => `${formatLongDate(g.date, i === 0)} ${g.ranges.join(separator)}`)
            .join(dateSeparator);
    }

    function updateSummary() {
        // The booking's real date (what actually gets stored), not
        // necessarily the picker page the guest was on — e.g. a guest
        // booking Aug 20's early-morning tail is really booking a session
        // that opened Aug 19.
        summaryDate.textContent = formatDate(activeSessionDate || selectedDate);
        summaryTime.textContent = formatSelectedSlotsSummary();
        summaryPayment.textContent = selectedPayment ? PAYMENT_LABELS[selectedPayment] : '—';

        const equipText = equipmentSummaryText();
        if (equipText) {
            summaryEquipmentRow.hidden = false;
            summaryEquipment.textContent = equipText;
        } else {
            summaryEquipmentRow.hidden = true;
        }

        const total = selectedSlotsTotal() + equipmentTotal();
        summaryTotal.textContent = `₱${total.toLocaleString()}`;
    }

    function getMissingBookingRequirements() {
        const missing = [];
        if (!selectedDate) missing.push('a date');
        if (selectedSlots.length < MIN_DURATION) {
            missing.push(`at least ${MIN_DURATION} hour${MIN_DURATION === 1 ? '' : 's'}`);
        }
        return missing;
    }

    function getMissingGuestRequirements() {
        const missing = [];
        if (!guestNameInput.value.trim()) missing.push('your name');
        if (!guestContactInput.value.trim()) missing.push('a contact number');
        if (!googleIdToken) missing.push('an email address (sign in with Google)');
        if (!selectedPayment) missing.push('a payment method');
        const activeRefInput = getActiveRefInput();
        // qrph has no typed reference at all — the QR itself carries the
        // amount/identity, so this requirement only applies to gcash/maya.
        if (selectedPayment && selectedPayment !== 'qrph' && !(activeRefInput && activeRefInput.value.trim())) {
            missing.push(`your ${PAYMENT_LABELS[selectedPayment] || 'payment'} reference number`);
        }
        return missing;
    }

    function formatList(items) {
        if (items.length === 1) return items[0];
        if (items.length === 2) return `${items[0]} and ${items[1]}`;
        return `${items.slice(0, -1).join(', ')}, and ${items[items.length - 1]}`;
    }

    // ---------- Confirm ----------

    confirmBtn?.addEventListener('click', async () => {
        const missing = getMissingGuestRequirements();
        if (missing.length > 0) {
            showToast(`Please provide ${formatList(missing)} to continue.`, 'error');
            guestNameInput.classList.toggle('field-invalid', !guestNameInput.value.trim());
            guestContactInput.classList.toggle('field-invalid', !guestContactInput.value.trim());
            document.querySelector('.guest-email-block').classList.toggle('guest-email-block-invalid', !googleIdToken);
            const invalidRefInput = getActiveRefInput();
            getActiveProofBlock()?.classList.toggle(
                'payment-proof-invalid',
                !!selectedPayment && !(invalidRefInput && invalidRefInput.value.trim())
            );
            return;
        }
        document.querySelector('.guest-email-block').classList.remove('guest-email-block-invalid');
        gcashProofBlock?.classList.remove('payment-proof-invalid');
        mayaProofBlock?.classList.remove('payment-proof-invalid');

        if (!selectedCourt || !selectedDate || selectedSlots.length < MIN_DURATION) return;

        confirmBtn.disabled = true;
        const originalLabel = confirmBtn.textContent;
        confirmBtn.textContent = 'Booking…';

        const equipmentPayload = Object.entries(equipmentSelection).map(([id, quantity]) => ({
            id: Number(id),
            quantity,
        }));

        const formData = new FormData();
        formData.append('court_id', selectedCourt.id);
        // The session's own opening date, not necessarily the picker page
        // the guest was looking at — see activeSessionDate's declaration.
        formData.append('date', activeSessionDate || selectedDate);
        selectedSlots.forEach((key, i) => {
            formData.append(`slots[${i}]`, key);
        });
        formData.append('payment_method', selectedPayment);
        formData.append('guest_name', guestNameInput.value.trim());
        formData.append('guest_contact', guestContactInput.value.trim());
        if (!window.__sidehouseCreditCheckoutKey) {
            window.__sidehouseCreditCheckoutKey = (window.crypto?.randomUUID ? window.crypto.randomUUID() : Date.now().toString(36) + '-' + Math.random().toString(36).slice(2));
        }
        formData.append('idempotency_token', window.__sidehouseCreditCheckoutKey);
        const submittedRefInput = getActiveRefInput();
        if (submittedRefInput && submittedRefInput.value.trim()) {
            formData.append('payment_reference', submittedRefInput.value.trim());
        }
        equipmentPayload.forEach((item, i) => {
            formData.append(`equipment[${i}][id]`, item.id);
            formData.append(`equipment[${i}][quantity]`, item.quantity);
        });
        try {
            // No 'Content-Type' header here on purpose — the browser sets
            // multipart/form-data with the correct boundary itself. Setting
            // it manually breaks the upload.
            const res = await fetch(storeUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    ...csrfHeaders(),
                },
                body: formData,
            });

            const data = await res.json().catch(() => ({}));

            if (res.status === 419) {
                showToast('Your session expired. Reloading the page…', 'error');
                setTimeout(() => window.location.reload(), 1200);
                return;
            }

            if (!res.ok) {
                // Laravel validation failures (invalid phone format, etc.)
                // come back as a 422 with an `errors` object keyed by
                // field name. Slot-taken / equipment-stock conflicts are
                // also 422s, but from our own checks — they only carry a
                // plain `message`. Handle these two cases differently:
                // a bad field should keep the guest info open and point
                // at what's wrong, not bounce the user back to time
                // selection and wipe what they typed.
                if (res.status === 422 && data.errors) {
                    const firstError = Object.values(data.errors)[0]?.[0];
                    showToast(firstError || 'Please check the highlighted field.', 'error');

                    guestNameInput.classList.toggle('field-invalid', !!data.errors.guest_name);
                    guestContactInput.classList.toggle('field-invalid', !!data.errors.guest_contact);
                    getActiveProofBlock()?.classList.toggle(
                        'payment-proof-invalid',
                        !!data.errors.payment_reference
                    );

                    confirmBtn.disabled = false;
                    confirmBtn.textContent = originalLabel;
                    return;
                }

                showToast(data.message || 'That slot is no longer available.', 'error');

                selectedSlots = [];
                selectedOpenPlayId = null;
                slotSessions.clear();
                activeSessionDate = null;

                closePaymentModal();
                const refreshedAvailability = await fetchAvailability(selectedDate);
                currentCloseMinutes = refreshedAvailability.close_minutes || (CLOSE_HOUR * 60) || 1440;
                bookedRanges = refreshedAvailability.booked;
                timedClosureRanges = refreshedAvailability.closedBlocks || [];
                openPlayRanges = refreshedAvailability.open_play || [];
                openPlayEventsByDate[selectedDate] = openPlayRanges;
                maintenanceRanges = refreshedAvailability.maintenanceBlocked;
                renderTimeSlots();
                openTimePickerModal();

                confirmBtn.disabled = false;
                confirmBtn.textContent = originalLabel;
                return;
            }

            if (data.booking && data.booking.status === 'paid') {
                // The GCash/Landbank SMS beat the guest to "Confirm" —
                // store() already matched it to this booking retroactively
                // (see GuestBookingController::store()'s UnmatchedPayment
                // claim), so there's nothing left to poll for. The webhook
                // already detected the payment, so close the payment modal
                // now and skip straight to the same success state
                // watchPaymentConfirmation would've landed on.
                showToast('Payment already matched — you\'re all set!', 'success');
                finishBookingReset();
            } else {
                // Full-page redirect instead of opening a modal — see
                // GuestBookingController::waiting()'s docblock. Nothing
                // here can accidentally cancel the booking: closing the
                // tab, hitting back, or refreshing this next page all
                // leave it exactly as-is.
                // ✅ NEW: Remove token from URL
                const waitingUrl = safeRedirectPath(waitingUrlTemplate.replace('__ID__', data.booking_id));
                window.location.href = waitingUrl;
            }
        } catch (err) {
            console.error(err);
            showToast('Something went wrong. Please try again.', 'error');
        } finally {
            confirmBtn.disabled = false;
            confirmBtn.textContent = originalLabel;
        }
    });

    // ---------- Toasts ----------

    function showToast(message, type = 'success') {
        const toastContainer = document.getElementById('toastContainer');
        if (!toastContainer) return;

        const toast = document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.innerHTML = `
            <span class="toast-message"></span>
            <button type="button" class="toast-close btn-ghost-danger" aria-label="Dismiss">&times;</button>
        `;
        toast.querySelector('.toast-message').textContent = message;

        toastContainer.appendChild(toast);

        const remove = () => {
            toast.classList.add('toast-out');
            setTimeout(() => toast.remove(), 300);
        };

        toast.querySelector('.toast-close').addEventListener('click', remove);
        setTimeout(remove, 4000);
    }

    // The payment page redirects here (rather than trying to patch its
    // own state) when store() comes back with a slot/stock conflict, or
    // when the payment was already matched before the guest even hit
    // Confirm — see paymentPage()'s docblock and the payment page's own
    // confirmBooking handler.
    (function showRedirectToast() {
        const params = new URLSearchParams(window.location.search);
        const errorMsg = params.get('booking_error');
        const successMsg = params.get('booking_success');
        if (!errorMsg && !successMsg) return;

        showToast(errorMsg || successMsg, errorMsg ? 'error' : 'success');

        params.delete('booking_error');
        params.delete('booking_success');
        const cleanQuery = params.toString();
        const cleanUrl = window.location.pathname + (cleanQuery ? `?${cleanQuery}` : '') + window.location.hash;
        window.history.replaceState({}, '', cleanUrl);
    })();

    // Render the calendar immediately — it's inline on the page now,
    // not behind a click or a modal.
    initBooking();
});
