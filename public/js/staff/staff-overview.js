(() => {
    const page = document.getElementById('staffOverview');
    const payload = document.getElementById('staffOverviewData');
    if (!page || !payload || !page.dataset.overviewUrl) return;

    const bookingCount = document.getElementById('staffTodayBookingCount');
    const courtCount = document.getElementById('staffCourtCount');
    const courts = document.getElementById('staffCourtStatus');
    const upcoming = document.getElementById('staffUpcomingBookings');
    const openPlay = document.getElementById('staffOpenPlay');
    const equipmentPrep = document.getElementById('staffEquipmentPrep');
    const sync = document.getElementById('staffSyncStatus');
    const error = document.getElementById('staffOverviewError');
    const retry = document.getElementById('staffOverviewRetry');
    let current = JSON.parse(payload.textContent || '{}');
    let timer = null;

    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined && text !== null) node.textContent = String(text);
        return node;
    };

    const renderRows = (target, rows, emptyText, build) => {
        target.replaceChildren();
        if (!Array.isArray(rows) || rows.length === 0) {
            target.append(element('p', 'staff-overview-empty', emptyText));
            return;
        }
        rows.forEach((row) => target.append(build(row)));
    };

    const bookingsUrl = (query) => {
        if (!page.dataset.bookingsUrl) return '';
        const url = new URL(page.dataset.bookingsUrl, window.location.origin);
        Object.entries(query).forEach(([key, value]) => {
            if (value !== null && value !== undefined && value !== '') {
                url.searchParams.set(key, String(value));
            }
        });
        return url.toString();
    };

    const venueDate = (value) => {
        if (!value) return '';
        const parts = new Intl.DateTimeFormat('en', {
            timeZone: 'Asia/Manila',
            year: 'numeric',
            month: '2-digit',
            day: '2-digit',
        }).formatToParts(new Date(value));
        const fields = Object.fromEntries(parts.map((part) => [part.type, part.value]));
        return `${fields.year}-${fields.month}-${fields.day}`;
    };

    const buildRow = (title, time, meta, options = {}) => {
        const row = element(options.url ? 'a' : 'div', `staff-overview-row${options.url ? ' staff-overview-row--link has-card-icon' : ''}`);
        if (options.url) {
            row.href = options.url;
            row.dataset.accent = options.accent || 'court';
            row.setAttribute('aria-label', options.ariaLabel || `View ${title || 'booking'} in Bookings`);
            row.append(window.SideHouseCardIcons.create(options.icon || 'court'));
        }
        row.append(element('strong', '', title || '—'));
        row.append(element('span', '', time || ''));
        if (meta) row.append(element('span', 'staff-overview-row-meta', meta));
        return row;
    };

    const renderOpenPlay = (session) => {
        const hasSession = Boolean(session);
        const canOpenBookings = Boolean(page.dataset.bookingsUrl);
        const pane = element(canOpenBookings ? 'a' : 'section', 'panel staff-overview-card staff-open-play-card has-card-icon');

        if (canOpenBookings) {
            const url = new URL(page.dataset.bookingsUrl, window.location.origin);
            url.searchParams.set('view', 'week');
            url.searchParams.set('date', session?.date || venueDate(current.metrics?.as_of));
            if (session?.id) url.searchParams.set('highlight_open_play', String(session.id));
            pane.href = url.toString();
            pane.setAttribute(
                'aria-label',
                session
                    ? `View ${session.title} on ${session.date_label} in Bookings`
                    : 'View open play sessions in Bookings',
            );
        }

        if (session?.is_today) pane.classList.add('is-today');

        const header = element('header', 'dashboard-panel-header staff-open-play-header');
        const title = element('h2', 'card-icon-label', 'Open play');
        title.append(window.SideHouseCardIcons.create('padel'));
        header.append(title);

        if (hasSession) {
            const statusLabels = { active: 'Active', upcoming: 'Upcoming', soon: 'Soon' };
            const status = statusLabels[session.status] ? session.status : 'soon';
            const indicator = element('span', `staff-open-play-status staff-open-play-status--${status}`);
            indicator.setAttribute('aria-label', `Open play status: ${statusLabels[status]}`);
            indicator.setAttribute('role', 'status');
            const dot = element('span', 'staff-open-play-status-dot');
            dot.setAttribute('aria-hidden', 'true');
            indicator.append(dot, element('span', '', statusLabels[status]));
            header.append(indicator);
        }

        pane.append(header);
        const body = element('div', 'dashboard-panel-body staff-open-play-content');

        if (!hasSession) {
            const empty = element('div', 'staff-open-play-empty');
            const iconNamespace = 'http://www.w3.org/2000/svg';
            const icon = document.createElementNS(iconNamespace, 'svg');
            icon.setAttribute('viewBox', '0 0 24 24');
            icon.setAttribute('aria-hidden', 'true');
            icon.setAttribute('focusable', 'false');
            const rect = document.createElementNS(iconNamespace, 'rect');
            rect.setAttribute('x', '3');
            rect.setAttribute('y', '5');
            rect.setAttribute('width', '18');
            rect.setAttribute('height', '16');
            rect.setAttribute('rx', '2');
            const path = document.createElementNS(iconNamespace, 'path');
            path.setAttribute('d', 'M16 3v4M8 3v4M3 11h18M8 15h3');
            icon.append(rect, path);
            empty.append(icon, element('h3', '', 'No upcoming open play'));
            empty.append(element('p', '', 'Check back later for the next session.'));
            body.append(empty);
        } else {
            const details = element('div', 'staff-open-play-details');
            details.append(element('h3', 'staff-open-play-title', session.title || 'Open play'));
            details.append(element('p', 'staff-open-play-court', session.court || 'All courts'));

            const schedule = element('div', 'staff-open-play-schedule');
            schedule.append(element('span', '', session.date_label || session.date || ''));
            schedule.append(element('span', '', session.time || ''));
            details.append(schedule);

            const players = element('div', 'staff-open-play-players');
            const participantNames = Array.isArray(session.participants) ? session.participants.slice(0, 3) : [];
            const metricSession = current.metrics?.open_play_sessions?.find((item) => String(item.id) === String(session.id));
            const participantCount = Math.max(0, Number(metricSession?.joining_count ?? session.participant_count ?? 0));
            const maxPlayers = metricSession?.max_players;
            const joiningLabel = maxPlayers === null || maxPlayers === undefined
                ? `${participantCount} joining`
                : `${participantCount} / ${Number(maxPlayers)} joining`;
            players.append(element('p', 'staff-open-play-player-count', joiningLabel));
            if (participantNames.length > 0) {
                const names = element('div', 'staff-open-play-player-names');
                participantNames.forEach((name) => names.append(element('span', 'staff-open-play-player-name', name || 'Player')));
                const moreCount = Math.max(0, participantCount - participantNames.length);
                if (moreCount > 0) names.append(element('span', 'staff-open-play-player-more', `+${moreCount} more`));
                players.append(names);
            }

            body.append(details, players);
        }

        pane.append(body);
        openPlay.replaceChildren(pane);
    };

    const render = (data) => {
        current = data;
        const bookingCountText = Number(data.booking_count || 0).toLocaleString();
        const courtCountText = Number(data.court_count || 0).toLocaleString();
        if (window.SideHouseMotion) {
            window.SideHouseMotion.countUp(bookingCount, bookingCountText);
            window.SideHouseMotion.countUp(courtCount, courtCountText);
        } else {
            bookingCount.textContent = bookingCountText;
            courtCount.textContent = courtCountText;
        }
        const courtMetrics = new Map((data.metrics?.courts_now || []).map((court) => [String(court.court_id), court]));
        renderRows(courts, data.courts, 'No courts are configured yet.', (court) => {
            const metrics = courtMetrics.get(String(court.court_id));
            const details = [];
            if (metrics) {
                const bookingCount = Number(metrics.booking_count || 0);
                const pendingCount = Number(metrics.pending_count || 0);
                details.push(`${bookingCount} ${bookingCount === 1 ? 'booking' : 'bookings'}`);
                if (pendingCount > 0) details.push(`${pendingCount} pending`);
                if (metrics.open_play_active && metrics.open_play_player_count !== null) {
                    details.push(`${Number(metrics.open_play_player_count || 0)} open-play players`);
                }
            }
            return buildRow(court.name, court.status, details.join(' · '), {
                url: bookingsUrl({ view: 'board', date: venueDate(current.metrics?.as_of) }),
                ariaLabel: `View ${court.name} booking status in Bookings`,
                icon: 'court',
                accent: 'court',
            });
        });

        const upcomingRows = [
            ...(Array.isArray(data.upcoming) ? data.upcoming.map((booking) => ({ type: 'booking', ...booking })) : []),
            ...(data.metrics?.open_play_sessions || [])
                .filter((session) => session.status !== 'active')
                .map((session) => ({ type: 'open_play', ...session })),
        ].sort((left, right) => Date.parse(left.starts_at || '') - Date.parse(right.starts_at || ''));
        renderRows(upcoming, upcomingRows, 'No upcoming bookings or open play.', (item) => {
            if (item.type === 'open_play') {
                const count = Math.max(0, Number(item.joining_count || 0));
                const joining = item.max_players === null
                    ? `${count} joining`
                    : `${count} / ${Number(item.max_players)} joining`;
                return buildRow(
                    item.title || 'Open play',
                    `${item.date_label || item.date} · ${item.time}`,
                    [item.court, joining].filter(Boolean).join(' · '),
                    {
                        url: bookingsUrl({
                            view: 'week',
                            date: item.date,
                            highlight_open_play: item.id,
                        }),
                        ariaLabel: `View ${item.title || 'Open play'} on ${item.date_label || item.date} in Bookings, ${joining}`,
                        icon: 'padel',
                        accent: 'joining',
                    },
                );
            }
            return buildRow(item.customer, item.time, [item.court, item.status].filter(Boolean).join(' · '));
        });
        renderOpenPlay(data.open_play);
        renderRows(equipmentPrep, data.equipment_prep, 'No equipment is reserved for today.', (item) =>
            buildRow(item.name, `${Number(item.quantity || 0)} reserved`, 'Prepare for today’s bookings'));
        window.SideHouseOverviewMetrics?.render(data.metrics);
        sync.textContent = 'Updated just now';
        sync.classList.remove('is-paused');
        error.hidden = true;
    };

    const schedule = () => {
        if (timer) window.clearTimeout(timer);
        timer = null;
        if (document.visibilityState === 'visible') timer = window.setTimeout(poll, 45_000);
    };

    const poll = async () => {
        if (document.visibilityState !== 'visible') {
            sync.textContent = 'Sync paused';
            sync.classList.add('is-paused');
            return schedule();
        }

        try {
            const response = await fetch(page.dataset.overviewUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error(`Overview request failed (${response.status})`);
            render(await response.json());
        } catch (_) {
            error.hidden = false;
            sync.textContent = 'Update failed';
            sync.classList.add('is-paused');
        }
        schedule();
    };

    render(current);
    retry.addEventListener('click', () => void poll());
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') void poll();
        else {
            if (timer) window.clearTimeout(timer);
            timer = null;
            sync.textContent = 'Sync paused';
            sync.classList.add('is-paused');
        }
    });
    schedule();
})();
