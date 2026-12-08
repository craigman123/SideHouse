document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('algorithmReportsPage');
    if (!page) return;

    const reportUrl = page.dataset.algorithmReportsUrl;
    const rangeSelect = document.getElementById('algorithmReportsRange');
    const loadingMessage = document.getElementById('algorithmReportsLoading');
    const errorMessage = document.getElementById('algorithmReportsError');
    const monthHeading = document.getElementById('algorithmCalendarMonth');
    const calendarGrid = document.getElementById('algorithmCalendarGrid');
    const calendarDetails = document.getElementById('algorithmCalendarDetails');
    const weekdayMessage = document.getElementById('algorithmWeekdayMessage');
    const busiestWeekday = document.getElementById('algorithmBusiestWeekday');
    const weekdayGrid = document.getElementById('algorithmWeekdayGrid');
    const peakHoursGrid = document.getElementById('algorithmPeakHoursGrid');
    const weekdayNames = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    const displayWeekdays = [1, 2, 3, 4, 5, 6, 0];
    let displayedMonth = currentManilaMonth();
    let selectedRange = rangeSelect.value;
    let currentCalendarDays = [];
    let requestId = 0;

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

    function changeMonth(offset) {
        const [year, month] = displayedMonth.split('-').map(Number);
        const next = new Date(Date.UTC(year, month - 1 + offset, 1));
        displayedMonth = `${next.getUTCFullYear()}-${String(next.getUTCMonth() + 1).padStart(2, '0')}`;
        loadReport();
    }

    function renderCalendar(calendar) {
        currentCalendarDays = calendar.days || [];
        monthHeading.textContent = monthLabel(calendar.month);
        calendarGrid.setAttribute('aria-label', `Booking activity for ${monthLabel(calendar.month)}`);
        calendarGrid.replaceChildren();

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

        const daysByDate = new Map(currentCalendarDays.map((day) => [day.date, day]));
        const [year, month] = calendar.month.split('-').map(Number);
        const firstWeekday = new Date(Date.UTC(year, month - 1, 1)).getUTCDay();
        const mondayOffset = (firstWeekday + 6) % 7;
        const daysInMonth = new Date(Date.UTC(year, month, 0)).getUTCDate();
        const weekCount = Math.ceil((mondayOffset + daysInMonth) / 7);

        for (let week = 0; week < weekCount; week += 1) {
            const row = makeElement('div', 'algorithm-calendar-row');
            row.setAttribute('role', 'row');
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
        const url = new URL(reportUrl, window.location.href);
        url.searchParams.set('range', selectedRange);
        url.searchParams.set('month', displayedMonth);
        url.searchParams.set('players_range', '30d');
        page.setAttribute('aria-busy', 'true');
        loadingMessage.hidden = false;
        errorMessage.hidden = true;

        try {
            const response = await fetch(url.toString(), {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error('Report request failed.');
            const data = await response.json();
            if (currentRequest !== requestId) return;

            renderCalendar(data.calendar);
            renderWeekdayAverages(data.weekday_average);
            renderPeakHours(data.peak_hours);
            calendarDetails.textContent = 'Select a day or week to see its booking counts and booked hours.';
        } catch (error) {
            if (currentRequest !== requestId) return;
            console.error(error);
            errorMessage.hidden = false;
        } finally {
            if (currentRequest === requestId) {
                loadingMessage.hidden = true;
                page.setAttribute('aria-busy', 'false');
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

    document.getElementById('algorithmPreviousMonth').addEventListener('click', () => changeMonth(-1));
    document.getElementById('algorithmNextMonth').addEventListener('click', () => changeMonth(1));
    rangeSelect.addEventListener('change', () => {
        selectedRange = rangeSelect.value;
        loadReport();
    });

    loadReport();
});
