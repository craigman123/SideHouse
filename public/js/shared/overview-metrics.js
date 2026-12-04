(() => {
    const root = document.querySelector('[data-overview-metrics]');
    if (!root) return;

    const payload = root.querySelector('[data-overview-metrics-payload]');
    const updated = root.querySelector('[data-overview-metrics-updated]');
    const sessions = root.querySelector('[data-overview-metrics-sessions]');
    const error = root.querySelector('[data-overview-metrics-error]');
    const retry = root.querySelector('[data-overview-metrics-retry]');
    const refreshUrl = root.dataset.refreshUrl;
    let timer = null;

    const count = (value) => Number(value || 0).toLocaleString();
    const setValue = (key, value) => {
        const target = root.querySelector(`[data-metric-value="${key}"]`);
        if (target) target.textContent = String(value);
    };
    const setDetail = (key, value) => {
        const target = root.querySelector(`[data-metric-detail="${key}"]`);
        if (target) target.textContent = value;
    };
    const sessionLabel = (session) => {
        const joined = Math.max(0, Number(session.joining_count || 0));
        const maximum = session.max_players === null ? null : Number(session.max_players);
        return maximum === null ? `${count(joined)} joining` : `${count(joined)} / ${count(maximum)} joining`;
    };

    const renderSessions = (rows) => {
        if (!sessions) return;
        sessions.replaceChildren();

        if (!Array.isArray(rows) || rows.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'overview-metrics-empty';
            empty.textContent = 'No open play sessions.';
            sessions.append(empty);
            return;
        }

        rows.forEach((session) => {
            const article = document.createElement('article');
            article.className = 'overview-metrics-session';
            const copy = document.createElement('div');
            copy.className = 'overview-metrics-session-copy';
            const title = document.createElement('h4');
            title.textContent = session.title || 'Open play';
            const schedule = document.createElement('p');
            schedule.textContent = `${session.date_label || session.date || ''} · ${session.time || ''}`;
            const court = document.createElement('p');
            court.textContent = session.court || 'All courts';
            const joining = document.createElement('span');
            joining.className = 'overview-metrics-joining';
            joining.textContent = sessionLabel(session);
            copy.append(title, schedule, court);
            article.append(copy, joining);
            sessions.append(article);
        });
    };

    const render = (metrics) => {
        if (!metrics || typeof metrics !== 'object') return;

        const periods = metrics.periods || {};
        setValue('today-bookings', count(periods.today?.bookings));
        setValue('today-pending', count(periods.today?.pending));
        setValue('week-bookings', count(periods.week?.bookings));
        setValue('month-bookings', count(periods.month?.bookings));
        setValue('total-bookings', count(periods.total?.bookings));
        setValue('month-cancelled', count(metrics.cancelled?.month));
        setValue('month-moves', count(metrics.moves_recorded?.month));
        setValue('month-open-plays', count(metrics.open_play_counts?.month));

        const busiestDay = metrics.busiest_day;
        setValue('busiest-day', busiestDay?.date
            ? new Date(`${busiestDay.date}T12:00:00+08:00`).toLocaleDateString('en-PH', {
                day: 'numeric',
                month: 'short',
                timeZone: 'Asia/Manila',
            })
            : '—');
        setDetail('busiest-day', busiestDay?.bookings
            ? `${count(busiestDay.bookings)} bookings`
            : '');

        const busiestHour = metrics.busiest_hour;
        setValue('busiest-hour', busiestHour?.hour || '—');
        setDetail('busiest-hour', busiestHour?.bookings
            ? `${count(busiestHour.bookings)} booking starts`
            : '');

        if (updated && metrics.as_of) {
            updated.textContent = `As of ${new Date(metrics.as_of).toLocaleString('en-PH', {
                dateStyle: 'medium',
                timeStyle: 'short',
                timeZone: 'Asia/Manila',
            })} Manila time`;
        }

        if (root.dataset.showOpenPlaySessions === 'true') {
            renderSessions(metrics.open_play_sessions);
        }
        if (error) error.hidden = true;
    };

    window.SideHouseOverviewMetrics = { render };

    try {
        render(JSON.parse(payload?.textContent || '{}'));
    } catch (exception) {
        if (error) error.hidden = false;
        console.error('Overview metrics payload could not be read.', exception);
    }

    const schedule = () => {
        if (timer) window.clearTimeout(timer);
        timer = null;
        if (refreshUrl && document.visibilityState === 'visible') {
            timer = window.setTimeout(poll, 45_000);
        }
    };

    const poll = async () => {
        if (!refreshUrl || document.visibilityState !== 'visible') {
            schedule();
            return;
        }

        try {
            const response = await fetch(refreshUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) throw new Error(`Overview metrics request failed (${response.status})`);
            render(await response.json());
        } catch (exception) {
            if (error) error.hidden = false;
            console.error('Overview metrics could not refresh.', exception);
        }
        schedule();
    };

    if (retry && refreshUrl) retry.addEventListener('click', () => void poll());

    if (refreshUrl) {
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') {
                void poll();
            } else {
                if (timer) window.clearTimeout(timer);
                timer = null;
            }
        });
        schedule();
    }
})();
