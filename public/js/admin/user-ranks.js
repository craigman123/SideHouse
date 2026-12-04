(() => {
    'use strict';

    const root = document.querySelector('[data-user-ranks]');
    if (!root) return;

    const leaderboardForm = root.querySelector('[data-leaderboard-form]');
    const leaderboardRows = root.querySelector('[data-leaderboard-rows]');
    const leaderboardMessage = root.querySelector('[data-leaderboard-message]');
    const leaderboardPagination = root.querySelector('[data-leaderboard-pagination]');
    const leaderboardPageLabel = root.querySelector('[data-leaderboard-page]');
    const openPlayBrowser = root.querySelector('[data-open-play-browser]');
    const openPlayDate = root.querySelector('[data-open-play-date]');
    const openPlayDateClear = root.querySelector('[data-open-play-date-clear]');
    const openPlayCards = root.querySelector('[data-open-play-cards]');
    const openPlayListMessage = root.querySelector('[data-open-play-list-message]');
    const openPlayLoadMoreWrap = root.querySelector('[data-open-play-load-more-wrap]');
    const openPlayLoadMore = root.querySelector('[data-open-play-load-more]');
    const standingsRows = root.querySelector('[data-standings-rows]');
    const standingsMessage = root.querySelector('[data-standings-message]');
    const openPlaySummary = root.querySelector('[data-open-play-summary]');
    const detail = root.querySelector('[data-player-detail]');
    const detailTitle = root.querySelector('[data-player-title]');
    const detailLevel = root.querySelector('[data-player-level]');
    const detailHistoryRows = root.querySelector('[data-player-level-rows]');
    const detailOpenPlayRows = root.querySelector('[data-player-open-play-rows]');
    const detailHistoryPagination = root.querySelector('[data-player-history-pagination]');
    const detailOpenPlaysPagination = root.querySelector('[data-player-open-plays-pagination]');
    const levelChangeForm = root.querySelector('[data-change-level-form]');
    const levelChangeMessage = root.querySelector('[data-change-level-message]');

    let leaderboardPage = 1;
    let leaderboardLastPage = 1;
    let openPlayCardsPage = 1;
    let openPlayCardsLastPage = 1;
    let selectedOpenPlayId = null;
    let openPlayRequestBusy = false;
    let serverTime = null;
    let serverTimePerformanceStart = null;
    let currentPlayerId = null;
    let playerHistoryPage = 1;
    let playerHistoryLastPage = 1;
    let playerOpenPlaysPage = 1;
    let playerOpenPlaysLastPage = 1;

    function setMessage(element, message, isError = false) {
        element.textContent = message;
        element.classList.toggle('is-error', isError);
    }

    function cell(row, value, className = '') {
        const element = document.createElement('td');
        if (className) element.className = className;
        element.textContent = value === null || value === undefined || value === '' ? '—' : String(value);
        row.appendChild(element);
        return element;
    }

    function emptyRow(tbody, columnCount, message) {
        const row = document.createElement('tr');
        const value = document.createElement('td');
        value.colSpan = columnCount;
        value.textContent = message;
        row.appendChild(value);
        tbody.appendChild(row);
    }

    function setPagination(container, label, previous, next, current, last) {
        container.hidden = last <= 1;
        label.textContent = `Page ${current} of ${last}`;
        previous.disabled = current <= 1;
        next.disabled = current >= last;
    }

    async function getJson(url) {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        let payload;
        try {
            payload = await response.json();
        } catch {
            throw new Error('The server returned an unreadable response. Please refresh and try again.');
        }
        if (!response.ok) {
            throw new Error(payload.message || 'The request could not be completed.');
        }
        return payload;
    }

    async function patchJson(url, body) {
        const response = await fetch(url, {
            method: 'PATCH',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
            },
            body: JSON.stringify(body),
        });
        let payload;
        try {
            payload = await response.json();
        } catch {
            throw new Error('The server returned an unreadable response. Please refresh and try again.');
        }
        if (!response.ok) {
            const error = new Error(payload.message || 'The level could not be changed.');
            error.errors = payload.errors || {};
            throw error;
        }
        return payload;
    }

    function configureLevelForm(currentLevel) {
        const select = levelChangeForm.elements.skill_level;
        const options = Array.from(select.options);
        const currentIndex = options.findIndex((option) => option.value === currentLevel);
        const staff = root.dataset.effectiveRole === 'staff';
        options.forEach((option, index) => {
            option.disabled = staff && index !== currentIndex + 1;
        });
        levelChangeForm.hidden = root.dataset.writeDisabled === 'true'
            || (staff && currentIndex >= options.length - 1);
        if (staff && currentIndex >= 0 && currentIndex < options.length - 1) {
            select.value = options[currentIndex + 1].value;
        } else {
            select.value = currentLevel;
        }
    }

    function setLevelChangeError(field, message) {
        field.setAttribute('aria-invalid', 'true');
        let error = field.parentElement.querySelector('[data-level-field-error]');
        if (!error) {
            error = document.createElement('small');
            error.className = 'user-ranks-field-error';
            error.dataset.levelFieldError = '';
            error.setAttribute('role', 'alert');
            field.insertAdjacentElement('afterend', error);
        }
        error.textContent = message;
    }

    function showToast(message, type) {
        if (typeof window.showToast === 'function') return window.showToast(message, type);
        return null;
    }

    function requestUrl(base, parameters) {
        const url = new URL(base, window.location.origin);
        Object.entries(parameters).forEach(([key, value]) => {
            if (value !== '' && value !== null && value !== undefined) {
                url.searchParams.set(key, String(value));
            }
        });
        return url.toString();
    }

    function syncServerClock(value) {
        const parsed = Date.parse(value || '');
        if (!Number.isFinite(parsed)) return;
        serverTime = parsed;
        serverTimePerformanceStart = performance.now();
    }

    function currentServerTime() {
        if (!Number.isFinite(serverTime) || !Number.isFinite(serverTimePerformanceStart)) {
            return Date.now();
        }
        return serverTime + performance.now() - serverTimePerformanceStart;
    }

    function setOpenPlayBrowserBusy(busy) {
        openPlayRequestBusy = busy;
        openPlayBrowser.setAttribute('aria-busy', busy ? 'true' : 'false');
        openPlayDate.disabled = busy;
        openPlayDateClear.disabled = busy;
        openPlayLoadMore.disabled = busy;
        openPlayCards.querySelectorAll('button').forEach((card) => {
            card.disabled = busy;
        });
    }

    function clearSelectedStandings(message = 'Select a finalized open play to view its standings.') {
        selectedOpenPlayId = null;
        openPlayCards.querySelectorAll('[data-open-play-card]').forEach((card) => {
            card.setAttribute('aria-pressed', 'false');
        });
        standingsRows.replaceChildren();
        openPlaySummary.hidden = true;
        setMessage(standingsMessage, message);
    }

    function openPlayState(state) {
        const states = {
            finalized: { label: 'Finalized', icon: '✓', className: 'finalized' },
            in_progress: { label: 'In progress', icon: '●', className: 'in-progress' },
            ended_not_finalized: { label: 'Ended', icon: '!', className: 'ended-not-finalized' },
            upcoming: { label: 'Upcoming', icon: '◷', className: 'upcoming' },
        };
        return states[state] || states.ended_not_finalized;
    }

    function renderOpenPlayCard(play) {
        const state = openPlayState(play.state);
        const card = document.createElement('button');
        card.type = 'button';
        card.className = `user-ranks-open-play-card user-ranks-open-play-card--${state.className}`;
        card.dataset.openPlayCard = '';
        card.dataset.openPlayState = play.state;
        card.dataset.resultId = play.id === null ? '' : String(play.id);
        card.setAttribute('aria-pressed', play.id !== null && String(play.id) === selectedOpenPlayId ? 'true' : 'false');

        const playerCount = Number(play.players_count) || 0;
        const title = document.createElement('span');
        title.className = 'user-ranks-open-play-card__title';
        title.textContent = play.title;

        const heading = document.createElement('span');
        heading.className = 'user-ranks-open-play-card__heading';
        heading.append(title);

        const badge = document.createElement('span');
        badge.className = 'user-ranks-open-play-state';
        const icon = document.createElement('span');
        icon.className = 'user-ranks-open-play-state__icon';
        icon.setAttribute('aria-hidden', 'true');
        icon.textContent = state.icon;
        const stateLabel = document.createElement('span');
        stateLabel.textContent = state.label;
        badge.append(icon, stateLabel);
        heading.append(badge);

        const meta = document.createElement('span');
        meta.className = 'user-ranks-open-play-card__meta';
        meta.textContent = `${play.formatted_date} · ${play.start_time} - ${play.end_time} · ${play.court_label}`;

        const players = document.createElement('span');
        players.className = 'user-ranks-open-play-card__players';
        players.textContent = `${playerCount} player${playerCount === 1 ? '' : 's'}`;

        card.append(heading, meta, players);
        if (play.state === 'finalized' && play.winner_name) {
            const winner = document.createElement('span');
            winner.className = 'user-ranks-open-play-card__winner';
            winner.textContent = `Winner: ${play.winner_name}`;
            card.append(winner);
        }

        card.setAttribute(
            'aria-label',
            `${play.title}, ${play.formatted_date}, ${play.start_time} to ${play.end_time}, ${play.court_label}, ${playerCount} player${playerCount === 1 ? '' : 's'}, ${state.label}`,
        );
        card.disabled = openPlayRequestBusy;
        card.addEventListener('click', () => {
            if (openPlayRequestBusy) return;

            if (play.state === 'finalized' && play.id !== null) {
                selectedOpenPlayId = String(play.id);
                openPlayCards.querySelectorAll('[data-open-play-card]').forEach((item) => {
                    item.setAttribute('aria-pressed', item === card ? 'true' : 'false');
                });
                loadStandings(play.id);
                return;
            }

            clearSelectedStandings();
            if (play.state === 'in_progress') {
                showToast('Open play is in progress. Results can be finalized after it ends.', 'warning');
                return;
            }
            if (play.state === 'ended_not_finalized') {
                showToast('This open play has ended and is not finalized yet.', 'danger');
                return;
            }

            const start = Date.parse(play.start_at || '');
            if (Number.isFinite(start)) {
                showCountdownToast(start);
            } else {
                showToast('The open play start time could not be verified.', 'error');
            }
        });

        return card;
    }

    function countdownText(startTime) {
        const remaining = Math.max(0, Math.ceil((startTime - currentServerTime()) / 1000));
        if (remaining === 0) return 'Open play starts now.';
        const hours = Math.floor(remaining / 3600);
        const minutes = Math.floor((remaining % 3600) / 60);
        const seconds = remaining % 60;
        const parts = [];
        if (hours > 0) parts.push(`${hours}h`);
        if (hours > 0 || minutes > 0) parts.push(`${minutes}m`);
        parts.push(`${seconds}s`);
        return `Open play starts in ${parts.join(' ')}`;
    }

    function showCountdownToast(startTime) {
        const toast = showToast(countdownText(startTime), 'success');
        const toastMessage = toast?.querySelector('.toast-message');
        if (!toast || !toastMessage) return;

        let timer = null;
        const observer = new MutationObserver(() => {
            if (!toast.isConnected || toast.classList.contains('toast-out')) stop();
        });
        const stop = () => {
            if (timer !== null) {
                window.clearInterval(timer);
                timer = null;
            }
            observer.disconnect();
        };
        const update = () => {
            if (!toast.isConnected || toast.classList.contains('toast-out')) {
                stop();
                return;
            }
            toastMessage.textContent = countdownText(startTime);
            if (startTime <= currentServerTime()) stop();
        };

        observer.observe(toast, { attributes: true, attributeFilter: ['class'] });
        timer = window.setInterval(update, 1000);
        update();
    }

    async function loadLeaderboard(page = 1) {
        const formData = new FormData(leaderboardForm);
        const url = requestUrl(root.dataset.leaderboardUrl, {
            q: formData.get('q'),
            level: formData.get('level'),
            page,
        });
        leaderboardRows.replaceChildren();
        setMessage(leaderboardMessage, 'Loading leaderboard…');
        try {
            const payload = await getJson(url);
            leaderboardPage = payload.pagination.current_page;
            leaderboardLastPage = payload.pagination.last_page;
            if (payload.data.length === 0) {
                emptyRow(leaderboardRows, 8, 'No members have earned tokens in finalized open plays yet.');
            } else {
                payload.data.forEach((member) => {
                    const row = document.createElement('tr');
                    cell(row, `#${member.position}`);
                    const nameCell = document.createElement('td');
                    const nameButton = document.createElement('button');
                    nameButton.type = 'button';
                    nameButton.className = 'user-ranks-player-link';
                    nameButton.textContent = member.name;
                    nameButton.addEventListener('click', () => loadPlayer(member.user_id));
                    nameCell.appendChild(nameButton);
                    row.appendChild(nameCell);
                    const levelCell = document.createElement('td');
                    row.appendChild(levelCell);
                    const badge = document.createElement('span');
                    badge.className = 'user-ranks-level';
                    badge.textContent = member.skill_level.charAt(0).toUpperCase() + member.skill_level.slice(1);
                    levelCell.appendChild(badge);
                    cell(row, member.open_plays_played, 'col-num');
                    cell(row, member.wins, 'col-num');
                    cell(row, member.losses, 'col-num');
                    cell(row, member.podiums, 'col-num');
                    cell(row, member.total_tokens, 'col-num');
                    leaderboardRows.appendChild(row);
                });
            }
            setMessage(leaderboardMessage, `${payload.pagination.total} member${payload.pagination.total === 1 ? '' : 's'}`);
            setPagination(
                leaderboardPagination,
                leaderboardPageLabel,
                root.querySelector('[data-leaderboard-previous]'),
                root.querySelector('[data-leaderboard-next]'),
                leaderboardPage,
                leaderboardLastPage,
            );
        } catch (error) {
            setMessage(leaderboardMessage, error.message, true);
            emptyRow(leaderboardRows, 8, 'Leaderboard could not be loaded.');
        }
    }

    async function loadOpenPlayCards(page = 1, append = false) {
        if (openPlayRequestBusy) return;
        const date = openPlayDate.value;
        if (!append) {
            clearSelectedStandings();
            openPlayCards.replaceChildren();
        }
        setMessage(openPlayListMessage, append ? 'Loading more open plays…' : 'Loading open plays…');
        setOpenPlayBrowserBusy(true);
        try {
            const url = requestUrl(root.dataset.openPlayCardsUrl, { date, page });
            const payload = await getJson(url);
            syncServerClock(payload.server_now);
            openPlayCardsPage = payload.pagination.current_page;
            openPlayCardsLastPage = payload.pagination.last_page;
            if (!append) openPlayCards.replaceChildren();
            payload.data.forEach((play) => openPlayCards.append(renderOpenPlayCard(play)));
            openPlayLoadMoreWrap.hidden = openPlayCardsPage >= openPlayCardsLastPage;
            if (payload.pagination.total === 0) {
                setMessage(openPlayListMessage, date ? 'No open plays on this date.' : 'No open plays found.');
            } else {
                setMessage(
                    openPlayListMessage,
                    `${payload.pagination.total} open play${payload.pagination.total === 1 ? '' : 's'} found`,
                );
            }
        } catch (error) {
            if (!append) openPlayCards.replaceChildren();
            openPlayLoadMoreWrap.hidden = true;
            setMessage(openPlayListMessage, error.message, true);
        } finally {
            setOpenPlayBrowserBusy(false);
        }
    }

    async function loadStandings(resultId) {
        if (openPlayRequestBusy) return;
        const url = root.dataset.standingsUrlTemplate.replace('__RESULT__', encodeURIComponent(resultId));
        standingsRows.replaceChildren();
        setMessage(standingsMessage, 'Loading standings…');
        setOpenPlayBrowserBusy(true);
        try {
            const payload = await getJson(url);
            const event = payload.open_play;
            openPlaySummary.textContent = `${event.title} | ${event.date} | ${event.start_time}–${event.end_time} | ${event.court_label}`;
            openPlaySummary.hidden = false;
            if (payload.players.length === 0) {
                emptyRow(standingsRows, 7, 'No active players were recorded for this open play.');
            } else {
                payload.players.forEach((player) => {
                    const row = document.createElement('tr');
                    cell(row, player.placement === null ? '—' : `#${player.placement}`);
                    const nameCell = document.createElement('td');
                    if (player.user_id) {
                        const nameButton = document.createElement('button');
                        nameButton.type = 'button';
                        nameButton.className = 'user-ranks-player-link';
                        nameButton.textContent = player.name;
                        nameButton.addEventListener('click', () => loadPlayer(player.user_id));
                        nameCell.appendChild(nameButton);
                    } else {
                        nameCell.textContent = player.name;
                    }
                    row.appendChild(nameCell);
                    const typeCell = document.createElement('td');
                    row.appendChild(typeCell);
                    const typeBadge = document.createElement('span');
                    typeBadge.className = 'user-ranks-player-type';
                    typeBadge.textContent = player.type;
                    typeCell.appendChild(typeBadge);
                    cell(row, player.wins, 'col-num');
                    cell(row, player.losses, 'col-num');
                    cell(row, player.tokens, 'col-num');
                    cell(row, player.adjustments.map((adjustment) => `${adjustment.delta > 0 ? '+' : ''}${adjustment.delta}: ${adjustment.reason}`).join(' | '));
                    standingsRows.appendChild(row);
                });
            }
            setMessage(standingsMessage, `${payload.players.length} player${payload.players.length === 1 ? '' : 's'} in this result`);
        } catch (error) {
            setMessage(standingsMessage, error.message, true);
            openPlaySummary.hidden = true;
            emptyRow(standingsRows, 7, 'Standings could not be loaded.');
        } finally {
            setOpenPlayBrowserBusy(false);
        }
    }

    async function loadPlayer(userId, historyPage = 1, openPlaysPageNumber = 1) {
        currentPlayerId = userId;
        const url = requestUrl(
            root.dataset.playerUrlTemplate.replace('__USER__', encodeURIComponent(userId)),
            { history_page: historyPage, open_plays_page: openPlaysPageNumber },
        );
        detail.hidden = false;
        detail.setAttribute('aria-busy', 'true');
        detail.scrollIntoView({ behavior: 'smooth', block: 'start' });
        detailTitle.textContent = 'Loading player history…';
        detailLevel.textContent = '';
        detailHistoryRows.replaceChildren();
        detailOpenPlayRows.replaceChildren();
        try {
            const payload = await getJson(url);
            playerHistoryPage = payload.level_history.pagination.current_page;
            playerHistoryLastPage = payload.level_history.pagination.last_page;
            playerOpenPlaysPage = payload.open_plays.pagination.current_page;
            playerOpenPlaysLastPage = payload.open_plays.pagination.last_page;
            detailTitle.textContent = payload.player.name;
            detailLevel.textContent = `Current level: ${payload.player.skill_level}`;
            detail.dataset.profileId = String(payload.player.membership_profile_id);
            configureLevelForm(payload.player.skill_level);

            if (payload.level_history.data.length === 0) {
                emptyRow(detailHistoryRows, 3, 'No level changes recorded.');
            } else {
                payload.level_history.data.forEach((entry) => {
                    const row = document.createElement('tr');
                    cell(row, entry.date ? entry.date.slice(0, 10) : '—');
                    cell(row, `${entry.level_before} to ${entry.level_after}`);
                    cell(row, entry.reason);
                    detailHistoryRows.appendChild(row);
                });
            }

            if (payload.open_plays.data.length === 0) {
                emptyRow(detailOpenPlayRows, 5, 'No finalized open-play history.');
            } else {
                payload.open_plays.data.forEach((event) => {
                    const row = document.createElement('tr');
                    cell(row, `${event.date} | ${event.title} | ${event.court_label}`);
                    cell(row, event.placement === null ? '—' : `#${event.placement}`);
                    cell(row, `${event.wins}-${event.losses}`, 'col-num');
                    cell(row, event.tokens, 'col-num');
                    cell(row, event.adjustments.map((adjustment) => `${adjustment.delta > 0 ? '+' : ''}${adjustment.delta}: ${adjustment.reason}`).join(' | '));
                    detailOpenPlayRows.appendChild(row);
                });
            }

            setPagination(
                detailHistoryPagination,
                root.querySelector('[data-player-history-page]'),
                root.querySelector('[data-player-history-previous]'),
                root.querySelector('[data-player-history-next]'),
                playerHistoryPage,
                playerHistoryLastPage,
            );
            setPagination(
                detailOpenPlaysPagination,
                root.querySelector('[data-player-open-plays-page]'),
                root.querySelector('[data-player-open-plays-previous]'),
                root.querySelector('[data-player-open-plays-next]'),
                playerOpenPlaysPage,
                playerOpenPlaysLastPage,
            );
        } catch (error) {
            detailTitle.textContent = 'Player history unavailable';
            detailLevel.textContent = error.message;
            emptyRow(detailHistoryRows, 3, 'Level history could not be loaded.');
            emptyRow(detailOpenPlayRows, 5, 'Open-play history could not be loaded.');
        } finally {
            detail.removeAttribute('aria-busy');
        }
    }

    leaderboardForm.addEventListener('submit', (event) => {
        event.preventDefault();
        loadLeaderboard(1);
    });
    leaderboardForm.elements.level.addEventListener('change', () => loadLeaderboard(1));
    root.querySelector('[data-leaderboard-previous]').addEventListener('click', () => loadLeaderboard(leaderboardPage - 1));
    root.querySelector('[data-leaderboard-next]').addEventListener('click', () => loadLeaderboard(leaderboardPage + 1));

    openPlayDate.addEventListener('change', () => loadOpenPlayCards(1));
    openPlayDateClear.addEventListener('click', () => {
        if (openPlayRequestBusy) return;
        openPlayDate.value = '';
        loadOpenPlayCards(1);
    });
    openPlayLoadMore.addEventListener('click', () => {
        if (openPlayRequestBusy || openPlayCardsPage >= openPlayCardsLastPage) return;
        loadOpenPlayCards(openPlayCardsPage + 1, true);
    });
    root.querySelector('[data-player-close]').addEventListener('click', () => {
        detail.hidden = true;
        currentPlayerId = null;
    });
    levelChangeForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (levelChangeForm.dataset.busy === 'true' || !detail.dataset.profileId) return;
        levelChangeForm.querySelectorAll('[data-level-field-error]').forEach((error) => error.remove());
        levelChangeForm.querySelectorAll('[aria-invalid="true"]').forEach((field) => field.removeAttribute('aria-invalid'));
        setMessage(levelChangeMessage, 'Saving level change…');
        const controls = Array.from(levelChangeForm.querySelectorAll('button, input, select, textarea'));
        const disabledBefore = controls.map((control) => control.disabled);
        levelChangeForm.dataset.busy = 'true';
        levelChangeForm.setAttribute('aria-busy', 'true');
        controls.forEach((control) => { control.disabled = true; });
        let saved = false;
        try {
            const url = root.dataset.changeLevelUrlTemplate.replace(
                '__PROFILE__',
                encodeURIComponent(detail.dataset.profileId),
            );
            await patchJson(url, {
                skill_level: levelChangeForm.elements.skill_level.value,
                reason: levelChangeForm.elements.reason.value.trim(),
            });
            levelChangeForm.elements.reason.value = '';
            setMessage(levelChangeMessage, 'Level updated and recorded in the history.');
            showToast('Member skill level updated.', 'success');
            saved = true;
        } catch (error) {
            Object.entries(error.errors || {}).forEach(([key, messages]) => {
                const field = levelChangeForm.elements[key];
                if (field) setLevelChangeError(field, Array.isArray(messages) ? messages[0] : String(messages));
            });
            setMessage(levelChangeMessage, error.message, true);
            showToast(error.message, 'error');
        } finally {
            levelChangeForm.removeAttribute('aria-busy');
            levelChangeForm.dataset.busy = 'false';
            controls.forEach((control, index) => { control.disabled = disabledBefore[index]; });
        }
        if (saved && currentPlayerId) {
            await Promise.all([loadPlayer(currentPlayerId, playerHistoryPage, playerOpenPlaysPage), loadLeaderboard(leaderboardPage)]);
        }
    });
    root.querySelector('[data-player-history-previous]').addEventListener('click', () => {
        if (currentPlayerId) loadPlayer(currentPlayerId, playerHistoryPage - 1, playerOpenPlaysPage);
    });
    root.querySelector('[data-player-history-next]').addEventListener('click', () => {
        if (currentPlayerId) loadPlayer(currentPlayerId, playerHistoryPage + 1, playerOpenPlaysPage);
    });
    root.querySelector('[data-player-open-plays-previous]').addEventListener('click', () => {
        if (currentPlayerId) loadPlayer(currentPlayerId, playerHistoryPage, playerOpenPlaysPage - 1);
    });
    root.querySelector('[data-player-open-plays-next]').addEventListener('click', () => {
        if (currentPlayerId) loadPlayer(currentPlayerId, playerHistoryPage, playerOpenPlaysPage + 1);
    });

    root.querySelectorAll('[data-ranks-tab]').forEach((tab) => {
        tab.addEventListener('click', () => {
            root.querySelectorAll('[data-ranks-tab]').forEach((item) => {
                const active = item === tab;
                item.classList.toggle('is-active', active);
                item.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            root.querySelectorAll('[data-ranks-panel]').forEach((panel) => {
                panel.hidden = panel.dataset.ranksPanel !== tab.dataset.ranksTab;
            });
        });
    });

    loadLeaderboard();
    loadOpenPlayCards();
})();
