document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('algorithmReportsPage');
    if (!page) return;

    const reportUrl = page.dataset.algorithmReportsUrl;
    const rangeSelect = document.getElementById('algorithmReportsRange');
    const loadingMessage = document.getElementById('algorithmReportsLoading');
    const errorMessage = document.getElementById('algorithmReportsError');
    const monthHeading = document.getElementById('algorithmCalendarMonth');
    const previousMonthButton = document.getElementById('algorithmPreviousMonth');
    const nextMonthButton = document.getElementById('algorithmNextMonth');
    const calendarGrid = document.getElementById('algorithmCalendarGrid');
    const calendarDetails = document.getElementById('algorithmCalendarDetails');
    const weekdayMessage = document.getElementById('algorithmWeekdayMessage');
    const busiestWeekday = document.getElementById('algorithmBusiestWeekday');
    const weekdayGrid = document.getElementById('algorithmWeekdayGrid');
    const peakHoursGrid = document.getElementById('algorithmPeakHoursGrid');
    const summaryPeriod = document.getElementById('algorithmSummaryPeriod');
    const summaryGrid = document.getElementById('algorithmSummaryGrid');
    const playersRange = document.getElementById('algorithmPlayersRange');
    const playersLimit = document.getElementById('algorithmPlayersLimit');
    const playersTable = document.getElementById('algorithmPlayersTable');
    const occupancyValue = document.getElementById('algorithmOccupancyValue');
    const occupancyComparison = document.getElementById('algorithmOccupancyComparison');
    const revenueTable = document.getElementById('algorithmRevenueTable');
    const pendingCount = document.getElementById('algorithmPendingCount');
    const cancellationsTable = document.getElementById('algorithmCancellationsTable');
    const exportButton = document.getElementById('algorithmExportCsv');
    const exportStatus = document.getElementById('algorithmExportStatus');
    const exportUrl = page.dataset.algorithmReportsExportUrl;
    const weekdayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const displayWeekdays = [1, 2, 3, 4, 5, 6, 0];
    const summaryMetrics = [
        { key: 'paid_bookings', label: 'Paid bookings', kind: 'number' },
        { key: 'booked_hours', label: 'Booked hours', kind: 'hours' },
        { key: 'occupancy_percent', label: 'Overall occupancy', kind: 'percent' },
        { key: 'pending_bookings', label: 'Pending bookings', kind: 'number' },
        { key: 'cancelled_bookings', label: 'Cancelled bookings', kind: 'number' },
        { key: 'booking_cash_collected', label: 'Booking cash collected', kind: 'currency' },
        { key: 'membership_card_sales', label: 'Membership card sales', kind: 'currency' },
        { key: 'total_cash_collected', label: 'Total cash collected', kind: 'currency' },
        { key: 'average_booking_cash', label: 'Average booking cash', kind: 'currency' },
        { key: 'membership_cash_share_percent', label: 'Membership share of cash', kind: 'percent' },
        { key: 'credits_used_on_bookings', label: 'Credits used (separate from cash)', kind: 'currency' },
    ];
    let displayedMonth = currentManilaMonth();
    let selectedRange = rangeSelect.value;
    let currentCalendarDays = [];
    let requestId = 0;
    let calendarNavigationLoading = false;
    let calendarLoadingStartedAt = 0;
    let monthFocusTarget = null;
    let hasRenderedInitialReport = false;

    function currentManilaMonth() {
        const parts = new Intl.DateTimeFormat('en', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: '2-digit',
        }).formatToParts(new Date());
        const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));
        return `${values.year}-${values.month}`;
    }

    function makeElement(tag, className, text) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        if (text !== undefined) element.textContent = text;
        return element;
    }

    function formatNumber(value) {
        return Number(value || 0).toLocaleString(undefined, { maximumFractionDigits: 2 });
    }

    function formatHours(value) {
        return `${formatNumber(value)} hours`;
    }

    function formatCurrency(value) {
        return new Intl.NumberFormat('en-PH', {
            style: 'currency',
            currency: 'PHP',
            maximumFractionDigits: 2,
        }).format(Number(value || 0));
    }

    function formatPercent(value) {
        return `${formatNumber(value)}%`;
    }

    function formatMetric(value, kind) {
        if (kind === 'currency') return formatCurrency(value);
        if (kind === 'hours') return formatHours(value);
        if (kind === 'percent') return formatPercent(value);
        return formatNumber(value);
    }

    function formatDifference(current, previous, kind) {
        const difference = Number(current || 0) - Number(previous || 0);
        if (Math.abs(difference) < 0.005) return 'No change from previous period';
        const sign = difference > 0 ? '+' : '-';
        const amount = Math.abs(difference);
        if (kind === 'currency') return `Compared with previous: ${sign}${formatCurrency(amount)}`;
        if (kind === 'percent') return `Compared with previous: ${sign}${formatNumber(amount)} percentage points`;
        if (kind === 'hours') return `Compared with previous: ${sign}${formatHours(amount)}`;
        return `Compared with previous: ${sign}${formatNumber(amount)}`;
    }

    function appendTableRow(tableBody, values) {
        const row = makeElement('tr');
        values.forEach((value) => row.appendChild(makeElement('td', '', String(value ?? ''))));
        tableBody.appendChild(row);
    }

    function renderSummary(summary, period, animate) {
        summaryGrid.replaceChildren();
        summaryPeriod.textContent = `Current: ${period.range}. Previous: ${period.previous_from} to ${period.previous_to}.`;
        summaryMetrics.forEach((metric) => {
            const card = makeElement('article', 'algorithm-summary-card');
            const value = makeElement('strong', 'algorithm-summary-value', formatMetric(summary.current[metric.key], metric.kind));
            if (animate) value.setAttribute('data-count-up', '');
            card.append(
                makeElement('span', 'algorithm-summary-label', metric.label),
                value,
                makeElement('span', 'algorithm-comparison', formatDifference(
                    summary.current[metric.key],
                    summary.previous[metric.key],
                    metric.kind
                ))
            );
            summaryGrid.appendChild(card);
            if (animate) window.SideHouseMotion?.countUp(value, value.textContent);
        });
    }

    function renderPlayers(report) {
        playersTable.replaceChildren();
        playersLimit.hidden = true;
        if (report.capped) {
            playersLimit.textContent = `All-time aggregation is limited to ${formatNumber(report.row_limit)} source rows.`;
            playersLimit.hidden = false;
        }

        (report.items || []).forEach((player) => {
            const row = makeElement('tr');
            const nameCell = makeElement('td');
            nameCell.append(
                makeElement('span', 'algorithm-player-name', String(player.display_name || '')),
                makeElement('span', 'algorithm-player-username', String(player.username ? `@${player.username}` : ''))
            );
            row.append(
                nameCell,
                makeElement('td', '', formatNumber(player.paid_bookings)),
                makeElement('td', '', formatNumber(player.booked_hours)),
                makeElement('td', '', formatNumber(player.open_play_sessions))
            );
            playersTable.appendChild(row);
        });

        if (playersTable.childElementCount === 0) {
            appendTableRow(playersTable, ['No player activity in this period.', '', '', '']);
        }
    }

    function renderOccupancy(summary, animate) {
        occupancyValue.replaceChildren();
        const percentage = makeElement('span', 'algorithm-occupancy-percent', formatPercent(summary.current.occupancy_percent));
        if (animate) percentage.setAttribute('data-count-up', '');
        occupancyValue.append(
            percentage,
            makeElement('span', '', ` (${formatHours(summary.current.booked_hours)} / ${formatHours(summary.current.available_hours)})`)
        );
        if (animate) window.SideHouseMotion?.countUp(percentage, percentage.textContent);
        occupancyComparison.textContent = formatDifference(
            summary.current.occupancy_percent,
            summary.previous.occupancy_percent,
            'percent'
        );
    }

    function renderRevenue(summary) {
        revenueTable.replaceChildren();
        [
            ['Booking cash collected', 'booking_cash_collected', 'currency'],
            ['Membership card sales', 'membership_card_sales', 'currency'],
            ['Total cash collected', 'total_cash_collected', 'currency'],
            ['Average booking cash', 'average_booking_cash', 'currency'],
            ['Share from memberships', 'membership_cash_share_percent', 'percent'],
            ['Credits used on bookings (informational, not cash)', 'credits_used_on_bookings', 'currency'],
        ].forEach(([label, key, kind]) => {
            appendTableRow(revenueTable, [
                label,
                formatMetric(summary.current[key], kind),
                formatMetric(summary.previous[key], kind),
            ]);
        });
    }

    function renderCancellations(report) {
        pendingCount.textContent = `Current pending bookings: ${formatNumber(report.current_pending_count)}`;
        cancellationsTable.replaceChildren();
        (report.by_weekday || []).forEach((day) => {
            appendTableRow(cancellationsTable, [
                weekdayNames[Number(day.weekday)],
                formatNumber(day.bookings),
                formatNumber(day.cancelled),
                formatPercent(Number(day.rate) * 100),
            ]);
        });

        if (cancellationsTable.childElementCount === 0) {
            appendTableRow(cancellationsTable, ['No bookings in this period.', '', '', '']);
        }
    }

    function parseCalendarDate(dateString) {
        const [year, month, day] = dateString.split('-').map(Number);
        return new Date(Date.UTC(year, month - 1, day));
    }

    function shortDate(dateString) {
        return new Intl.DateTimeFormat('en', {
            timeZone: 'UTC',
            month: 'short',
            day: 'numeric',
        }).format(parseCalendarDate(dateString));
    }

    function fullDate(dateString) {
        return new Intl.DateTimeFormat('en', {
            timeZone: 'UTC',
            year: 'numeric',
            month: 'long',
            day: 'numeric',
        }).format(parseCalendarDate(dateString));
    }

    function monthLabel(month) {
        const [year, value] = month.split('-').map(Number);
        return new Intl.DateTimeFormat('en', {
            timeZone: 'UTC',
            month: 'long',
            year: 'numeric',
        }).format(new Date(Date.UTC(year, value - 1, 1)));
    }

    function changeMonth(offset, button) {
        if (calendarNavigationLoading) return;

        const [year, month] = displayedMonth.split('-').map(Number);
        const next = new Date(Date.UTC(year, month - 1 + offset, 1));
        displayedMonth = `${next.getUTCFullYear()}-${String(next.getUTCMonth() + 1).padStart(2, '0')}`;
        monthFocusTarget = button;
        beginCalendarNavigation();
    }

    function setCalendarNavigationBusy(isBusy) {
        calendarGrid.setAttribute('aria-busy', String(isBusy));
        previousMonthButton.disabled = isBusy;
        nextMonthButton.disabled = isBusy;

        if (!isBusy && monthFocusTarget && monthFocusTarget.isConnected) {
            monthFocusTarget.focus({ preventScroll: true });
        }
    }

    function appendCalendarWeekdayHeader() {
        const headingRow = makeElement('div', 'algorithm-calendar-row');
        headingRow.setAttribute('role', 'row');
        const weekHeading = makeElement('span', 'algorithm-calendar-weekday', 'Wk');
        weekHeading.setAttribute('role', 'columnheader');
        headingRow.appendChild(weekHeading);

        ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach((label) => {
            const heading = makeElement('span', 'algorithm-calendar-weekday', label);
            heading.setAttribute('role', 'columnheader');
            headingRow.appendChild(heading);
        });
        calendarGrid.appendChild(headingRow);
    }

    function renderCalendarSkeleton() {
        calendarGrid.setAttribute('aria-label', `Loading booking activity for ${monthLabel(displayedMonth)}`);
        calendarGrid.replaceChildren();
        appendCalendarWeekdayHeader();

        for (let week = 0; week < 6; week += 1) {
            const row = makeElement('div', 'algorithm-calendar-row');
            row.setAttribute('role', 'row');
            const weekPlaceholder = makeElement('span', 'algorithm-calendar-skeleton-week');
            weekPlaceholder.setAttribute('aria-hidden', 'true');
            row.appendChild(weekPlaceholder);

            for (let column = 0; column < 7; column += 1) {
                const square = makeElement('span', 'algorithm-calendar-skeleton-day');
                square.setAttribute('aria-hidden', 'true');
                row.appendChild(square);
            }

            calendarGrid.appendChild(row);
        }
    }

    function renderCalendarError() {
        calendarGrid.setAttribute('aria-label', `Calendar error for ${monthLabel(displayedMonth)}`);
        calendarGrid.replaceChildren();

        const errorPanel = makeElement('div', 'algorithm-calendar-load-error');
        errorPanel.setAttribute('role', 'alert');
        errorPanel.appendChild(makeElement('p', '', `Could not load ${monthLabel(displayedMonth)}.`));
        const retryButton = makeElement('button', 'algorithm-calendar-retry', 'Try again');
        retryButton.type = 'button';
        retryButton.addEventListener('click', beginCalendarNavigation);
        errorPanel.appendChild(retryButton);
        calendarGrid.appendChild(errorPanel);
        calendarDetails.textContent = 'Calendar could not be loaded.';
    }

    function beginCalendarNavigation() {
        calendarNavigationLoading = true;
        calendarLoadingStartedAt = Date.now();
        monthHeading.textContent = monthLabel(displayedMonth);
        calendarDetails.textContent = 'Loading calendar';
        setCalendarNavigationBusy(true);
        renderCalendarSkeleton();
        loadReport();
    }

    async function waitForCalendarSkeletonMinimum() {
        const remaining = calendarLoadingStartedAt + 250 - Date.now();
        if (remaining > 0) {
            await new Promise((resolve) => window.setTimeout(resolve, remaining));
        }
    }

    function renderCalendar(calendar) {
        currentCalendarDays = calendar.days || [];
        monthHeading.textContent = monthLabel(calendar.month);
        calendarGrid.setAttribute('aria-label', `Booking activity for ${monthLabel(calendar.month)}`);
        calendarGrid.replaceChildren();
        appendCalendarWeekdayHeader();

        const daysByDate = new Map(currentCalendarDays.map((day) => [day.date, day]));
        const [year, month] = calendar.month.split('-').map(Number);
        const firstWeekday = new Date(Date.UTC(year, month - 1, 1)).getUTCDay();
        const mondayOffset = (firstWeekday + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();

        for (let week = 0; week < 6; week += 1) {
            const row = makeElement('div', 'algorithm-calendar-row');
            row.setAttribute('role', 'row');
            const weekHasDates = week * 7 - mondayOffset + 1 <= daysInMonth
                && (week + 1) * 7 - mondayOffset >= 1;
            if (!weekHasDates) {
                row.setAttribute('aria-hidden', 'true');
                const emptyWeek = makeElement('span', 'algorithm-calendar-empty');
                emptyWeek.setAttribute('role', 'presentation');
                row.appendChild(emptyWeek);
                for (let column = 0; column < 7; column += 1) {
                    const empty = makeElement('span', 'algorithm-calendar-empty');
                    empty.setAttribute('role', 'presentation');
                    row.appendChild(empty);
                }
                calendarGrid.appendChild(row);
                continue;
            }
            row.dataset.weekRowIndex = String(week);
            const weekButton = makeElement('button', 'algorithm-week-select', `W${week + 1}`);
            weekButton.type = 'button';
            weekButton.dataset.weekIndex = String(week);
            weekButton.setAttribute('role', 'rowheader');
            weekButton.setAttribute('aria-label', `Show week ${week + 1} day-by-day totals`);
            weekButton.title = `Show week ${week + 1} day-by-day totals`;
            row.appendChild(weekButton);

            for (let column = 0; column < 7; column += 1) {
                const dayNumber = week * 7 + column - mondayOffset + 1;
                if (dayNumber < 1 || dayNumber > daysInMonth) {
                    const empty = makeElement('span', 'algorithm-calendar-empty');
                    empty.setAttribute('role', 'presentation');
                    row.appendChild(empty);
                    continue;
                }

                const date = `${calendar.month}-${String(dayNumber).padStart(2, '0')}`;
                const day = daysByDate.get(date) || { date, bookings: 0, booked_hours: 0, level: 0 };
                const button = makeElement('button', 'algorithm-calendar-day');
                button.type = 'button';
                button.dataset.dayDate = date;
                button.dataset.level = String(day.level || 0);
                button.setAttribute('role', 'gridcell');
                button.setAttribute('aria-label', `${shortDate(date)}: ${day.bookings} ${Number(day.bookings) === 1 ? 'booking' : 'bookings'}`);
                button.title = `${fullDate(date)}: ${day.bookings} ${Number(day.bookings) === 1 ? 'booking' : 'bookings'}; ${formatHours(day.booked_hours)} booked`;

                const dateNumber = makeElement('span', 'algorithm-calendar-day-number', String(dayNumber));
                dateNumber.setAttribute('aria-hidden', 'true');
                const count = makeElement('span', 'algorithm-calendar-day-count', formatNumber(day.bookings));
                count.setAttribute('aria-hidden', 'true');
                button.append(dateNumber, count);
                row.appendChild(button);
            }

            calendarGrid.appendChild(row);
        }
    }

    function showDayDetails(date) {
        const day = currentCalendarDays.find((item) => item.date === date);
        if (!day) return;

        calendarGrid.querySelectorAll('.algorithm-calendar-day').forEach((button) => {
            button.classList.toggle('is-selected', button.dataset.dayDate === date);
        });
        calendarGrid.querySelectorAll('.algorithm-week-select').forEach((button) => {
            button.classList.remove('is-selected');
        });
        calendarDetails.textContent = `${fullDate(date)}: ${day.bookings} ${Number(day.bookings) === 1 ? 'booking' : 'bookings'} and ${formatHours(day.booked_hours)} booked.`;
    }

    function showWeekDetails(weekIndex) {
        const [year, month] = displayedMonth.split('-').map(Number);
        const firstWeekday = new Date(Date.UTC(year, month - 1, 1)).getUTCDay();
        const mondayOffset = (firstWeekday + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();
        const dates = [];

        for (let column = 0; column < 7; column += 1) {
            const dayNumber = weekIndex * 7 + column - mondayOffset + 1;
            if (dayNumber >= 1 && dayNumber <= daysInMonth) {
                dates.push(`${displayedMonth}-${String(dayNumber).padStart(2, '0')}`);
            }
        }

        const daysByDate = new Map(currentCalendarDays.map((day) => [day.date, day]));
        const list = makeElement('ul');
        dates.forEach((date) => {
            const day = daysByDate.get(date) || { bookings: 0, booked_hours: 0 };
            const item = makeElement(
                'li',
                '',
                `${fullDate(date)}: ${day.bookings} ${Number(day.bookings) === 1 ? 'booking' : 'bookings'}, ${formatHours(day.booked_hours)} booked.`
            );
            list.appendChild(item);
        });

        calendarDetails.replaceChildren(
            makeElement('strong', '', `Week ${Number(weekIndex) + 1} day-by-day totals`),
            list
        );
        calendarGrid.querySelectorAll('.algorithm-calendar-day').forEach((button) => {
            button.classList.remove('is-selected');
        });
        calendarGrid.querySelectorAll('.algorithm-week-select').forEach((button) => {
            button.classList.toggle('is-selected', Number(button.dataset.weekIndex) === Number(weekIndex));
        });
    }

    function renderWeekdayAverages(report) {
        weekdayGrid.replaceChildren();
        busiestWeekday.hidden = true;
        weekdayMessage.hidden = true;

        if (!report.available) {
            weekdayMessage.textContent = 'Not enough data yet';
            weekdayMessage.hidden = false;
            return;
        }

        const averages = new Map((report.days || []).map((day) => [Number(day.weekday), day]));
        displayWeekdays.forEach((weekday) => {
            const day = averages.get(weekday) || { average_bookings: 0 };
            const row = makeElement('div', 'algorithm-weekday-row');
            row.append(
                makeElement('span', '', weekdayNames[weekday]),
                makeElement('strong', '', `${formatNumber(day.average_bookings)} bookings / day`)
            );
            weekdayGrid.appendChild(row);
        });

        if (report.busiest !== null && report.busiest !== undefined) {
            const day = averages.get(Number(report.busiest)) || { average_bookings: 0 };
            const name = weekdayNames[Number(report.busiest)];
            busiestWeekday.textContent = `${name}s average ${formatNumber(day.average_bookings)} bookings`;
            busiestWeekday.hidden = false;
        }
    }

    function formatHour(hour) {
        const suffix = hour < 12 ? 'a' : 'p';
        const clockHour = hour % 12 || 12;
        return `${clockHour}${suffix}`;
    }

    function formatFullHour(hour) {
        const suffix = hour < 12 ? 'AM' : 'PM';
        const clockHour = hour % 12 || 12;
        return `${clockHour}:00 ${suffix}`;
    }

    function renderPeakHours(rows) {
        peakHoursGrid.replaceChildren();
        const animate = Boolean(window.SideHouseMotion && !hasRenderedInitialReport);
        if (animate) peakHoursGrid.setAttribute('data-motion-heatmap', '');
        const cells = new Map((rows || []).map((cell) => [`${cell.weekday}:${cell.hour}`, cell]));

        const headingRow = makeElement('div', 'algorithm-peak-grid-row');
        headingRow.setAttribute('role', 'row');
        const corner = makeElement('span', 'algorithm-peak-heading', 'Day');
        corner.setAttribute('role', 'columnheader');
        headingRow.appendChild(corner);
        for (let hour = 0; hour < 24; hour += 1) {
            const heading = makeElement('span', 'algorithm-peak-heading', formatHour(hour));
            heading.setAttribute('role', 'columnheader');
            heading.setAttribute('aria-label', formatFullHour(hour));
            headingRow.appendChild(heading);
        }
        peakHoursGrid.appendChild(headingRow);

        displayWeekdays.forEach((weekday) => {
            const row = makeElement('div', 'algorithm-peak-grid-row');
            row.setAttribute('role', 'row');
            const label = makeElement('span', 'algorithm-peak-weekday', weekdayNames[weekday]);
            label.setAttribute('role', 'rowheader');
            row.appendChild(label);

            for (let hour = 0; hour < 24; hour += 1) {
                const cell = cells.get(`${weekday}:${hour}`);
                const cellElement = makeElement('span', 'algorithm-heat-cell');
                if (animate) cellElement.setAttribute('data-motion-heat-cell', '');
                cellElement.setAttribute('role', 'gridcell');

                if (!cell) {
                    cellElement.dataset.state = 'unavailable';
                    cellElement.textContent = '-';
                    cellElement.setAttribute('aria-label', `${weekdayNames[weekday]}, ${formatFullHour(hour)}: unavailable`);
                    cellElement.title = `${weekdayNames[weekday]}, ${formatFullHour(hour)}: unavailable`;
                } else {
                    const bookedHours = Number(cell.booked_hours || 0);
                    cellElement.dataset.level = String(cell.level || 0);
                    cellElement.textContent = bookedHours > 0 ? `${formatNumber(bookedHours)}h` : '0';
                    const summary = bookedHours > 0
                        ? `${formatHours(bookedHours)} booked`
                        : 'no bookings';
                    const labelText = `${weekdayNames[weekday]}, ${formatFullHour(hour)}: ${summary}; ${formatHours(cell.available_hours)} available`;
                    cellElement.setAttribute('aria-label', labelText);
                    cellElement.title = labelText;
                }

                row.appendChild(cellElement);
            }
            peakHoursGrid.appendChild(row);
        });
    }

    async function loadReport() {
        const currentRequest = ++requestId;
        const keepCalendarSkeleton = calendarNavigationLoading;
        const url = new URL(reportUrl, window.location.href);
        url.searchParams.set('range', selectedRange);
        url.searchParams.set('month', displayedMonth);
        url.searchParams.set('players_range', playersRange.value);
        page.setAttribute('aria-busy', 'true');
        loadingMessage.hidden = keepCalendarSkeleton;
        errorMessage.hidden = true;

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error('Report request failed.');
            const data = await response.json();
            if (keepCalendarSkeleton) await waitForCalendarSkeletonMinimum();
            if (currentRequest !== requestId) return;

            const animateInitialData = !hasRenderedInitialReport;
            renderCalendar(data.calendar);
            renderWeekdayAverages(data.weekday_average);
            renderPeakHours(data.peak_hours);
            renderSummary(data.summary, data.period, animateInitialData);
            renderPlayers(data.players);
            renderOccupancy(data.summary, animateInitialData);
            renderRevenue(data.summary);
            renderCancellations(data.cancellations);
            if (animateInitialData) {
                window.SideHouseMotion?.growIn(peakHoursGrid, 'heatmap');
                hasRenderedInitialReport = true;
            }
            calendarDetails.textContent = 'Select a day or week to see its booking counts and booked hours.';
        } catch (error) {
            if (keepCalendarSkeleton) await waitForCalendarSkeletonMinimum();
            if (currentRequest !== requestId) return;
            console.error(error);
            if (keepCalendarSkeleton) {
                renderCalendarError();
            } else {
                errorMessage.hidden = false;
            }
        } finally {
            if (currentRequest === requestId) {
                loadingMessage.hidden = true;
                page.setAttribute('aria-busy', 'false');
                if (keepCalendarSkeleton) {
                    calendarNavigationLoading = false;
                    setCalendarNavigationBusy(false);
                }
            }
        }
    }

    calendarGrid.addEventListener('click', (event) => {
        const dayButton = event.target.closest('[data-day-date]');
        if (dayButton) {
            showDayDetails(dayButton.dataset.dayDate);
            return;
        }

        const weekButton = event.target.closest('[data-week-index]');
        if (weekButton) {
            showWeekDetails(weekButton.dataset.weekIndex);
            return;
        }
        const weekRow = event.target.closest('[data-week-row-index]');
        if (weekRow) showWeekDetails(weekRow.dataset.weekRowIndex);
    });

    previousMonthButton.addEventListener('click', () => changeMonth(-1, previousMonthButton));
    nextMonthButton.addEventListener('click', () => changeMonth(1, nextMonthButton));
    rangeSelect.addEventListener('change', () => {
        selectedRange = rangeSelect.value;
        loadReport();
    });
    playersRange.addEventListener('change', loadReport);
    exportButton.addEventListener('click', async () => {
        exportButton.disabled = true;
        exportStatus.hidden = true;
        const url = new URL(exportUrl, window.location.href);
        url.searchParams.set('range', selectedRange);
        url.searchParams.set('month', displayedMonth);
        url.searchParams.set('players_range', playersRange.value);
        url.searchParams.set('format', 'csv');

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: 'text/csv' },
            });
            if (!response.ok) throw new Error('CSV export request failed.');
            const downloadUrl = URL.createObjectURL(await response.blob());
            const link = makeElement('a');
            link.href = downloadUrl;
            link.download = 'algorithm-reports.csv';
            document.body.appendChild(link);
            link.click();
            link.remove();
            window.setTimeout(() => URL.revokeObjectURL(downloadUrl), 1000);
            exportStatus.textContent = 'CSV report downloaded. The export was recorded in the activity log.';
            exportStatus.hidden = false;
        } catch (error) {
            console.error(error);
            exportStatus.textContent = 'CSV export could not be completed. Please try again.';
            exportStatus.hidden = false;
        } finally {
            exportButton.disabled = false;
        }
    });

    loadReport();
});
