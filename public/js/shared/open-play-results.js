(() => {
    'use strict';

    const workspace = document.getElementById('bookingsWorkspace');
    const overlay = document.querySelector('[data-open-play-results-overlay]');
    const standingsOverlay = document.querySelector('[data-open-play-standings-overlay]');
    if (!overlay || !standingsOverlay) return;

    const dialog = overlay.querySelector('[role="dialog"]');
    const addPlayerOverlay = overlay.querySelector('[data-add-player-overlay]');
    const addPlayerDialog = addPlayerOverlay.querySelector('[role="dialog"]');
    const standingsDialog = standingsOverlay.querySelector('[role="dialog"]');
    const playersHost = overlay.querySelector('[data-results-players]');
    const message = overlay.querySelector('[data-results-message]');
    const memberOptions = overlay.querySelector('[data-results-member-options]');
    const correctionPanel = overlay.querySelector('[data-results-correction]');
    const finalizeConfirmation = overlay.querySelector('[data-results-finalize-confirm]');
    const finalizeSummary = overlay.querySelector('[data-results-finalize-summary]');
    const addCutoffNotes = overlay.querySelectorAll('[data-results-add-cutoff-note]');
    const addCutoffMinutes = Number(workspace?.dataset.openPlayResultsStaffAddCutoffMinutes);
    const guestContactCutoffMinutes = Number(workspace?.dataset.openPlayResultsGuestContactCutoffMinutes);
    const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.content || '';
    const url = (template, values = {}) => Object.entries(values).reduce(
        (value, [key, replacement]) => value.replace(`__${key}__`, encodeURIComponent(String(replacement))),
        template,
    );
    const storeUrl = workspace?.dataset.openPlayResultsStoreUrlTemplate;
    const showUrl = workspace?.dataset.openPlayResultsShowUrlTemplate;
    const showResultUrl = workspace?.dataset.openPlayResultsShowResultUrlTemplate;
    const draftUrl = workspace?.dataset.openPlayResultsDraftUrlTemplate;
    const memberSearchUrl = workspace?.dataset.openPlayResultsMemberSearchUrl;
    const accountUrl = workspace?.dataset.openPlayResultsAccountUrlTemplate;
    const guestUrl = workspace?.dataset.openPlayResultsGuestUrlTemplate;
    const guestContactUrl = workspace?.dataset.openPlayResultsGuestContactUrlTemplate;
    const adjustmentUrl = workspace?.dataset.openPlayResultsAdjustmentUrlTemplate;
    const tiesUrl = workspace?.dataset.openPlayResultsTiesUrlTemplate;
    const finalizeUrl = workspace?.dataset.openPlayResultsFinalizeUrlTemplate;
    const correctUrl = workspace?.dataset.openPlayResultsCorrectUrlTemplate;
    const boardDataElement = document.getElementById('courtBoardData');
    let serverClockTime = Date.parse(
        JSON.parse(boardDataElement?.textContent || '{}')?.businessSettings?.server_time || '',
    );
    let serverClockPerfBase = performance.now();

    let result = null;
    let isPreview = false;
    let writeDisabled = workspace?.dataset.openPlayResultsWriteDisabled === 'true';
    let busy = false;
    let previousDisabled = [];
    let correctionMode = false;
    let selectedBlockId = null;
    let previousFocus = null;
    let addPlayerOpener = null;
    let addPlayerTab = 'member';
    let expandedPlayerIds = new Set();
    const pendingTieOrders = new Map();
    const pendingTieReasons = new Map();
    let standingsOpener = null;
    let checkingResults = false;
    let finalizeTimer = null;
    let addPlayerCutoffTimer = null;
    let guestContactLockTimer = null;

    class RequestError extends Error {
        constructor(messageText, errors = {}, status = 0) {
            super(messageText);
            this.errors = errors;
            this.status = status;
        }
    }

    function showToast(text, type = 'error') {
        if (typeof window.showToast === 'function') return window.showToast(text, type);
        return null;
    }

    function syncServerClock(serverTime) {
        const parsed = Date.parse(serverTime || '');
        if (!Number.isFinite(parsed)) return false;
        serverClockTime = parsed;
        serverClockPerfBase = performance.now();
        return true;
    }

    function currentServerTime() {
        if (!Number.isFinite(serverClockTime)) return Number.NaN;
        return serverClockTime + performance.now() - serverClockPerfBase;
    }

    function parseManilaDateTime(date, time) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(String(date || ''))) return Number.NaN;
        const hoursAndMinutes = String(time || '').slice(0, 5);
        if (!/^(?:[01]\d|2[0-3]):[0-5]\d$/.test(hoursAndMinutes)) return Number.NaN;
        return Date.parse(`${date}T${hoursAndMinutes}:00+08:00`);
    }

    function playSchedule(play = result) {
        if (!play?.open_play_date || !play?.start_time || !play?.end_time) return null;
        const start = parseManilaDateTime(play.open_play_date, play.start_time);
        let end = parseManilaDateTime(play.open_play_date, play.end_time);
        if (!Number.isFinite(start) || !Number.isFinite(end)) return null;
        if (end <= start) end += 24 * 60 * 60 * 1000;
        return { start, end };
    }

    function formatManilaDate(date) {
        const timestamp = parseManilaDateTime(date, '00:00');
        if (!Number.isFinite(timestamp)) return String(date || '');
        return new Intl.DateTimeFormat('en-US', {
            weekday: 'short',
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            timeZone: 'Asia/Manila',
        }).format(timestamp);
    }

    function formatManilaTime(date, time) {
        const timestamp = parseManilaDateTime(date, time);
        if (!Number.isFinite(timestamp)) return String(time || '').slice(0, 5);
        return new Intl.DateTimeFormat('en-US', {
            hour: 'numeric',
            minute: '2-digit',
            timeZone: 'Asia/Manila',
        }).format(timestamp);
    }

    function formatManilaClock(timestamp) {
        if (!Number.isFinite(timestamp)) return '';
        return new Intl.DateTimeFormat('en-US', {
            hour: 'numeric',
            minute: '2-digit',
            timeZone: 'Asia/Manila',
        }).format(timestamp);
    }

    function formatManilaTimestamp(value) {
        const timestamp = Date.parse(value || '');
        if (!Number.isFinite(timestamp)) return '';
        return new Intl.DateTimeFormat('en-US', {
            month: 'short',
            day: 'numeric',
            year: 'numeric',
            timeZone: 'Asia/Manila',
        }).format(timestamp);
    }

    function formatPlayMeta(play) {
        const court = String(play.court_label || '').trim() || 'Any court';
        return `${formatManilaDate(play.open_play_date)} · ${formatManilaTime(play.open_play_date, play.start_time)} - ${formatManilaTime(play.open_play_date, play.end_time)} · ${court}`;
    }

    function playTimeStatus(schedule, serverTime) {
        if (serverTime < schedule.start) return 'future';
        if (serverTime < schedule.end) return 'running';
        return 'ended';
    }

    function resultsActionFor(timeStatus, resultStatus) {
        return resultStatus === 'finalized' ? 'standings' : timeStatus;
    }

    function resultsToastFor(action) {
        if (action === 'running') {
            return {
                message: 'Open play is in progress. Results can be finalized after it ends.',
                type: 'warning',
            };
        }
        if (action === 'ended') {
            return {
                message: 'This open play has ended and is not finalized yet.',
                type: 'danger',
            };
        }
        return null;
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
            if (!toast.isConnected || toast.classList.contains('toast-out')) {
                stop();
            }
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

    function setBusy(value) {
        busy = value;
        if (value) {
            previousDisabled = Array.from(dialog.querySelectorAll('button, input, select, textarea'))
                .map((control) => [control, control.disabled]);
            dialog.querySelectorAll('button, input, select, textarea').forEach((control) => {
                control.disabled = true;
            });
            dialog.setAttribute('aria-busy', 'true');
            return;
        }

        dialog.removeAttribute('aria-busy');
        previousDisabled.forEach(([control, wasDisabled]) => {
            if (control.isConnected) control.disabled = wasDisabled;
        });
        previousDisabled = [];
        if (result) {
            updateAddPlayerControls();
            updateGuestContactControls();
        }
    }

    function staffAddWindowClosed() {
        if (workspace?.dataset.resultsRole !== 'staff' || writeDisabled) return false;
        const schedule = playSchedule();
        const serverTime = currentServerTime();
        if (
            !Number.isInteger(addCutoffMinutes)
            || addCutoffMinutes < 0
            || !schedule
            || !Number.isFinite(serverTime)
        ) {
            return true;
        }
        return serverTime >= schedule.start - addCutoffMinutes * 60 * 1000;
    }

    function cutoffDurationLabel() {
        if (addCutoffMinutes % 60 === 0) {
            const hours = addCutoffMinutes / 60;
            return `${hours} hour${hours === 1 ? '' : 's'}`;
        }
        return `${addCutoffMinutes} minute${addCutoffMinutes === 1 ? '' : 's'}`;
    }

    function updateAddPlayerControls() {
        const cutoffClosed = staffAddWindowClosed();
        const canAdd = Boolean(result)
            && !isPreview
            && result.status === 'draft'
            && !writeDisabled;
        const disabled = busy || writeDisabled || cutoffClosed || !canAdd;
        const openButton = overlay.querySelector('[data-results-open-add-player]');
        const searchForm = overlay.querySelector('[data-results-member-search]');
        const guestForm = overlay.querySelector('[data-results-guest-form]');
        openButton.hidden = !canAdd;
        openButton.disabled = disabled;
        searchForm?.querySelectorAll('input, button').forEach((control) => {
            control.disabled = disabled;
        });
        memberOptions.querySelectorAll('[data-add-member]').forEach((button) => {
            button.disabled = disabled;
        });
        guestForm?.querySelectorAll('input, button').forEach((control) => {
            control.disabled = disabled;
        });

        const showCutoffNote = cutoffClosed && workspace?.dataset.resultsRole === 'staff';
        const schedule = playSchedule();
        const validCutoff = Number.isInteger(addCutoffMinutes) && addCutoffMinutes >= 0;
        const noteText = schedule && validCutoff
            ? `Adding players closed ${cutoffDurationLabel()} before the start (${formatManilaClock(schedule.start - addCutoffMinutes * 60 * 1000)}).`
            : 'Adding players are closed because the cutoff could not be verified.';
        addCutoffNotes.forEach((note) => {
            const insideAddPlayerModal = Boolean(note.closest('[data-add-player-overlay]'));
            const activeNote = showCutoffNote
                && insideAddPlayerModal === !addPlayerOverlay.hidden;
            note.hidden = !activeNote;
            note.textContent = activeNote ? noteText : '';
        });
    }

    function guestContactWindowClosed() {
        const schedule = playSchedule();
        const serverTime = currentServerTime();
        if (
            !Number.isInteger(guestContactCutoffMinutes)
            || guestContactCutoffMinutes < 0
            || !schedule
            || !Number.isFinite(serverTime)
        ) {
            return true;
        }
        return serverTime >= schedule.start - guestContactCutoffMinutes * 60 * 1000;
    }

    function guestContactCutoffLabel() {
        if (guestContactCutoffMinutes % 60 === 0) {
            const hours = guestContactCutoffMinutes / 60;
            return `${hours} hour${hours === 1 ? '' : 's'}`;
        }
        return `${guestContactCutoffMinutes} minute${guestContactCutoffMinutes === 1 ? '' : 's'}`;
    }

    function updateGuestContactControls() {
        const locked = guestContactWindowClosed();
        overlay.querySelectorAll('[data-guest-contact-field]').forEach((field) => {
            const player = result?.players.find((item) => String(item.id) === field.dataset.playerId);
            const loaded = Boolean(player?.guest_contact_loaded);
            field.disabled = busy || writeDisabled || result?.status === 'finalized' && !correctionMode
                || locked || !loaded;
        });
        overlay.querySelectorAll('[data-guest-contact-lock-note]').forEach((note) => {
            note.hidden = !locked;
            note.textContent = locked
                ? `Contact details are locked ${guestContactCutoffLabel()} before the start (${formatManilaClock(playSchedule()?.start - guestContactCutoffMinutes * 60 * 1000)}).`
                : '';
        });
    }

    function syncAddPlayerCutoffTimer() {
        const shouldTrack = !overlay.hidden
            && result?.status === 'draft'
            && workspace?.dataset.resultsRole === 'staff'
            && !writeDisabled;
        if (shouldTrack && addPlayerCutoffTimer === null) {
            addPlayerCutoffTimer = window.setInterval(updateAddPlayerControls, 1000);
        } else if (!shouldTrack && addPlayerCutoffTimer !== null) {
            window.clearInterval(addPlayerCutoffTimer);
            addPlayerCutoffTimer = null;
        }
    }

    function syncGuestContactLockTimer() {
        const shouldTrack = !overlay.hidden && result !== null;
        if (shouldTrack && guestContactLockTimer === null) {
            guestContactLockTimer = window.setInterval(updateGuestContactControls, 1000);
        } else if (!shouldTrack && guestContactLockTimer !== null) {
            window.clearInterval(guestContactLockTimer);
            guestContactLockTimer = null;
        }
    }

    async function requestJson(requestUrl, options = {}) {
        const headers = { Accept: 'application/json' };
        if (options.body !== undefined) {
            headers['Content-Type'] = 'application/json';
            headers['X-CSRF-TOKEN'] = csrfToken();
        }
        const response = await fetch(requestUrl, {
            method: options.method || 'GET',
            credentials: 'same-origin',
            headers,
            ...(options.body !== undefined ? { body: JSON.stringify(options.body) } : {}),
        });
        let payload;
        try {
            payload = await response.json();
        } catch {
            throw new RequestError('The server returned an unreadable response. Please try again.', {}, response.status);
        }
        if (!response.ok) {
            throw new RequestError(
                payload.message || 'The request could not be completed.',
                payload.errors || {},
                response.status,
            );
        }
        return payload;
    }

    function clearErrors() {
        overlay.querySelectorAll('[data-results-field-error]').forEach((fieldError) => fieldError.remove());
        overlay.querySelectorAll('[aria-invalid="true"]').forEach((field) => field.removeAttribute('aria-invalid'));
        const correctionError = overlay.querySelector('[data-correction-error]');
        correctionError.hidden = true;
        correctionError.textContent = '';
        message.classList.remove('is-error');
    }

    function setFieldError(field, errorText) {
        if (!field) return;
        field.setAttribute('aria-invalid', 'true');
        let error = field.parentElement?.querySelector('[data-results-field-error]');
        if (!error) {
            error = document.createElement('small');
            error.className = 'calendar-field-error';
            error.dataset.resultsFieldError = '';
            error.setAttribute('role', 'alert');
            field.insertAdjacentElement('afterend', error);
        }
        error.textContent = errorText;
    }

    function renderServerErrors(errors) {
        Object.entries(errors || {}).forEach(([key, messages]) => {
            const first = Array.isArray(messages) ? messages[0] : String(messages);
            const playerMatch = key.match(/^players\.(\d+)\.(wins|losses|display_name|guest_email|guest_phone)$/);
            const adjustmentMatch = key.match(/^adjustments\.(\d+)\.(delta|reason)$/);
            let field = null;
            if (playerMatch) {
                const card = playersHost.querySelectorAll('[data-result-player]')[Number(playerMatch[1])];
                field = card?.querySelector(`[data-player-field="${playerMatch[2]}"]`);
            } else if (adjustmentMatch) {
                const card = playersHost.querySelectorAll('[data-result-player]')[Number(adjustmentMatch[1])];
                field = card?.querySelector(`[data-adjustment-field="${adjustmentMatch[2]}"]`);
            } else {
                field = Array.from(overlay.querySelectorAll('[name]')).find((candidate) => candidate.name === key);
            }
            if (field) setFieldError(field, first);
        });
    }

    async function runRequest(action, onSuccess, successMessage = '') {
        if (busy) return;
        clearErrors();
        const wasPreview = isPreview;
        setBusy(true);
        try {
            const payload = await action();
            setBusy(false);
            onSuccess(payload);
            if (successMessage) showToast(successMessage, 'success');
        } catch (error) {
            setBusy(false);
            if (wasPreview && !isPreview) render();
            else updateActions();
            renderServerErrors(error.errors);
            message.textContent = error.message || 'The request could not be completed.';
            message.classList.add('is-error');
            showToast(message.textContent, 'error');
        }
    }

    function identity(player) {
        return player.user_id !== null && player.user_id !== undefined
            ? `user:${player.user_id}`
            : `booking:${player.booking_id}`;
    }

    function escapeSafeText(tagName, className, value) {
        const element = document.createElement(tagName);
        if (className) element.className = className;
        element.textContent = value === null || value === undefined ? '' : String(value);
        return element;
    }

    function playerLabel(player) {
        if (player.player_type === 'guest') return 'Guest';
        return player.is_member_at_entry ? 'Member' : 'Non-member account';
    }

    function playerValues(player) {
        const card = Array.from(playersHost.querySelectorAll('[data-result-player]'))
            .find((item) => item.dataset.playerKey === String(player.id ?? player.preview_key));
        if (!card) return player;
        const wins = card.querySelector('[data-player-field="wins"]');
        const losses = card.querySelector('[data-player-field="losses"]');
        const active = card.querySelector('[data-attendance-toggle]')
            || card.querySelector('[data-player-field="active"]');
        const displayName = card.querySelector('[data-player-field="display_name"]');
        const guestEmail = card.querySelector('[data-player-field="guest_email"]');
        const guestPhone = card.querySelector('[data-player-field="guest_phone"]');
        if (wins) player.wins = wins.value;
        if (losses) player.losses = losses.value;
        if (active) player.is_active = active.checked;
        if (displayName) player.display_name = displayName.value;
        if (guestEmail) player.guest_email = guestEmail.value.trim() || null;
        if (guestPhone) player.guest_phone = guestPhone.value.trim() || null;
        return player;
    }

    function calculateLive() {
        if (!result) return { tokens: {}, placements: {}, unresolvedTies: [] };
        const allPlayers = result.players.map((original) => {
            const player = playerValues({ ...original });
            if (
                Number(player.wins) !== Number(original.wins)
                || Number(player.losses) !== Number(original.losses)
                || Boolean(player.is_active) !== Boolean(original.is_active)
            ) {
                player.manual_tie_order = null;
                player.tie_decision_reason = '';
            }
            return player;
        });
        const tokens = {};
        const placements = {};
        const scored = allPlayers.map((player) => {
            const id = String(player.id ?? player.preview_key);
            const wins = Number(player.wins) || 0;
            const adjustmentTotal = (player.adjustments || []).reduce((total, adjustment) => total + Number(adjustment.delta || 0), 0);
            const effectiveTokens = wins * Number(result.tokens_per_win || 0) + adjustmentTotal;
            tokens[id] = effectiveTokens;
            return { player, id, effectiveTokens, wins: Number(player.wins) || 0, losses: Number(player.losses) || 0 };
        });
        const eligible = scored
            .filter((entry) => entry.player.is_active
                && entry.effectiveTokens > 0
                && entry.effectiveTokens >= Number(result.minimum_tokens_for_placement || 0))
            .sort((left, right) => right.effectiveTokens - left.effectiveTokens
                || right.wins - left.wins
                || left.losses - right.losses);
        const unresolvedTies = [];
        let position = 1;
        for (let offset = 0; offset < eligible.length;) {
            const first = eligible[offset];
            const group = [];
            while (offset + group.length < eligible.length) {
                const current = eligible[offset + group.length];
                if (current.effectiveTokens !== first.effectiveTokens
                    || current.wins !== first.wins
                    || current.losses !== first.losses) break;
                group.push(current);
            }
            const orders = group.map((entry) => Number(entry.player.manual_tie_order) || 0);
            const resolved = group.length === 1
                || (group.every((entry) => String(entry.player.tie_decision_reason || '').trim() !== '')
                    && new Set(orders).size === group.length
                    && orders.every((order) => order >= 1 && order <= group.length));
            if (group.length > 1 && !resolved && position <= 3) {
                unresolvedTies.push({
                    entries: group,
                    places: Array.from({ length: group.length }, (_, index) => position + index),
                });
            }
            const ordered = resolved && group.length > 1
                ? [...group].sort((left, right) => Number(left.player.manual_tie_order) - Number(right.player.manual_tie_order))
                : group;
            ordered.forEach((entry, index) => {
                placements[entry.id] = resolved ? position + index : position;
            });
            position += group.length;
            offset += group.length;
        }
        return { tokens, placements, unresolvedTies };
    }

    function entriesFromForm({ correction = false } = {}) {
        const cards = Array.from(playersHost.querySelectorAll('[data-result-player]'));
        const entries = [];
        for (const [index, card] of cards.entries()) {
            const player = result.players.find((item) => String(item.id ?? item.preview_key) === card.dataset.playerKey);
            if (!player) continue;
            const wins = card.querySelector('[data-player-field="wins"]');
            const losses = card.querySelector('[data-player-field="losses"]');
            const active = card.querySelector('[data-attendance-toggle]')
                || card.querySelector('[data-player-field="active"]');
            const displayName = card.querySelector('[data-player-field="display_name"]');
            const guestEmail = card.querySelector('[data-player-field="guest_email"]');
            const guestPhone = card.querySelector('[data-player-field="guest_phone"]');
            for (const field of [wins, losses]) {
                if (!field || field.value.trim() === '' || !field.validity.valid || !Number.isInteger(Number(field.value))) {
                    setFieldError(field, 'Enter a whole number from 0 to 999.');
                    field?.focus();
                    return null;
                }
            }
            if (displayName && (!displayName.value.trim() || displayName.value.trim().length > 100)) {
                setFieldError(displayName, 'Name is required and must be 100 characters or fewer.');
                displayName.focus();
                return null;
            }
            for (const contact of [guestEmail, guestPhone].filter(Boolean)) {
                if (!contact.validity.valid) {
                    setFieldError(contact, contact.dataset.playerField === 'guest_email'
                        ? 'Enter a valid email address.'
                        : 'Enter a valid phone number.');
                    contact.focus();
                    return null;
                }
            }
            const entry = {
                id: Number(player.id),
                wins: Number(wins.value),
                losses: Number(losses.value),
                active: active ? active.checked : Boolean(player.is_active),
                display_name: displayName ? displayName.value.trim() : player.display_name,
            };
            if (player.player_type === 'guest' && guestEmail && guestPhone && player.guest_contact_loaded) {
                entry.guest_email = guestEmail.value.trim() || null;
                entry.guest_phone = guestPhone.value.trim() || null;
            }
            if (correction) entries.push(entry);
            else if (!isPreview) entries.push(entry);
            else entries.push({ ...entry, client_key: identity(player) });
            if (correction) {
                const tieOrder = card.dataset.tieOrder;
                if (tieOrder) entry.tie_order = Number(tieOrder);
                entries[index] = entry;
            }
        }
        return entries;
    }

    function saveDraftRequest() {
        const entries = entriesFromForm();
        if (!entries) throw new RequestError('Fix the highlighted player scores before saving.');
        if (isPreview) {
            return (async () => {
                const created = await requestJson(url(storeUrl, { BLOCK: selectedBlockId }), { method: 'POST', body: {} });
                result = created.result;
                isPreview = false;
                const enteredByKey = new Map(
                    (result.players || []).map((player) => [identity(player), entries.find((entry) => entry.client_key === identity(player))]),
                );
                const mappedEntries = result.players.map((player) => {
                    const entered = enteredByKey.get(identity(player));
                    const mapped = {
                        id: Number(player.id),
                        wins: entered?.wins ?? Number(player.wins || 0),
                        losses: entered?.losses ?? Number(player.losses || 0),
                        active: entered?.active ?? true,
                        display_name: entered?.display_name ?? player.display_name,
                    };
                    if (entered && Object.prototype.hasOwnProperty.call(entered, 'guest_email')) {
                        mapped.guest_email = entered.guest_email;
                        mapped.guest_phone = entered.guest_phone;
                    }
                    player.wins = mapped.wins;
                    player.losses = mapped.losses;
                    player.is_active = mapped.active;
                    player.display_name = mapped.display_name;
                    return mapped;
                });
                return requestJson(url(draftUrl, { RESULT: result.id }), {
                    method: 'PATCH',
                    body: { players: mappedEntries },
                });
            })();
        }
        return requestJson(url(draftUrl, { RESULT: result.id }), {
            method: 'PATCH',
            body: { players: entries },
        });
    }

    function setResult(payload) {
        result = payload.result;
        isPreview = Boolean(payload.is_preview);
        writeDisabled = Boolean(payload.write_disabled);
        pendingTieOrders.clear();
        pendingTieReasons.clear();
        overlay.dataset.readOnlyMessage = payload.read_only_message || overlay.dataset.readOnlyMessage || '';
        syncServerClock(result?.server_now);
        if (workspace && selectedBlockId !== null) {
            workspace.dispatchEvent(new CustomEvent('open-play-result-status-updated', {
                detail: {
                    courtBlockId: selectedBlockId,
                    status: isPreview ? null : result?.status || null,
                },
            }));
            if (Array.isArray(payload.calendar_participants)) {
                workspace.dispatchEvent(new CustomEvent('open-play-participants-updated', {
                    detail: {
                        courtBlockId: selectedBlockId,
                        participants: payload.calendar_participants,
                        participantCount: payload.calendar_participant_count,
                    },
                }));
            }
        }
        correctionMode = false;
        finalizeConfirmation.hidden = true;
        render();
    }

    function dateTimeEnd() {
        return playSchedule()?.end ?? Number.NaN;
    }

    function playHasEnded() {
        return currentServerTime() > dateTimeEnd();
    }

    function updateLive() {
        const live = calculateLive();
        playersHost.querySelectorAll('[data-result-player]').forEach((card) => {
            const player = result.players.find((item) => String(item.id ?? item.preview_key) === card.dataset.playerKey);
            if (!player) return;
            const id = String(player.id ?? player.preview_key);
            const token = card.querySelector('[data-live-tokens]');
            const placement = card.querySelector('[data-live-placement]');
            const wins = card.querySelector('[data-live-wins]');
            const losses = card.querySelector('[data-live-losses]');
            const scoreWins = card.querySelector('[data-player-field="wins"]');
            const scoreLosses = card.querySelector('[data-player-field="losses"]');
            const active = card.querySelector('[data-attendance-toggle]')
                || card.querySelector('[data-player-field="active"]');
            const isActive = active ? active.checked : Boolean(player.is_active);
            if (token) token.textContent = isActive ? String(live.tokens[id] ?? 0) : '—';
            if (placement) placement.textContent = isActive && live.placements[id]
                ? String(live.placements[id])
                : '-';
            if (wins) wins.textContent = scoreWins?.value || '0';
            if (losses) losses.textContent = scoreLosses?.value || '0';
        });
        renderTieGroupsInRows(live.unresolvedTies);
        updateActions(live);
    }

    function appendField(parent, labelText, name, value, options = {}) {
        const label = document.createElement('label');
        label.className = 'open-play-results-field';
        label.append(document.createTextNode(labelText));
        let input;
        if (options.multiline) {
            input = document.createElement('textarea');
            input.rows = options.rows || 2;
        } else {
            input = document.createElement('input');
            input.type = options.type || 'text';
        }
        input.name = name;
        input.value = value === null || value === undefined ? '' : String(value);
        if (options.min !== undefined) input.min = String(options.min);
        if (options.max !== undefined) input.max = String(options.max);
        if (options.maxLength !== undefined) input.maxLength = options.maxLength;
        if (options.step !== undefined) input.step = String(options.step);
        if (options.required) input.required = true;
        if (options.field) input.dataset[options.field] = options.fieldValue || '';
        if (options.disabled) input.disabled = true;
        label.append(input);
        parent.append(label);
        return input;
    }

    function syncAttendanceControls(group, checked) {
        if (!group) return;
        const attendance = group.querySelector('[data-attendance-toggle]');
        const expandedCheckbox = group.querySelector('[data-player-field="active"]');
        const isPresent = Boolean(checked ?? attendance?.checked ?? expandedCheckbox?.checked);
        const name = group.querySelector('[data-expand-player]')?.textContent || 'Player';
        const state = group.querySelector('[data-attendance-state]');
        if (attendance) {
            attendance.checked = isPresent;
            attendance.setAttribute('aria-label', `${name}: ${isPresent ? 'Present' : 'Absent'}`);
        }
        if (expandedCheckbox) expandedCheckbox.checked = isPresent;
        if (state) state.textContent = isPresent ? 'Present' : 'Absent';
    }

    function renderPlayerGroup(player, index, live) {
        const key = String(player.id ?? player.preview_key);
        const detailId = `open-play-player-details-${key.replace(/[^a-zA-Z0-9_-]/g, '-')}`;
        const group = document.createElement('tbody');
        group.dataset.resultPlayer = '';
        group.dataset.playerKey = key;
        group.dataset.playerIndex = String(index);

        const row = document.createElement('tr');
        row.className = 'open-play-results-player-row';
        const placementCell = document.createElement('td');
        const placement = escapeSafeText('span', 'open-play-results-placement',
            player.is_active && live.placements[key] ? String(live.placements[key]) : '-');
        placement.dataset.livePlacement = '';
        placementCell.append(placement);

        const nameCell = document.createElement('td');
        nameCell.className = 'open-play-results-name-cell';
        const nameButton = document.createElement('button');
        nameButton.type = 'button';
        nameButton.className = 'open-play-results-player-name-toggle';
        nameButton.dataset.expandPlayer = '';
        nameButton.textContent = player.display_name || 'Player';
        nameButton.setAttribute('aria-controls', detailId);
        nameButton.setAttribute('aria-expanded', expandedPlayerIds.has(key) ? 'true' : 'false');
        nameCell.append(nameButton);

        const badges = document.createElement('div');
        badges.className = 'open-play-results-badges';
        badges.append(escapeSafeText('span', 'open-play-results-badge', playerLabel(player)));
        if (player.payment_status !== null && player.payment_status !== undefined) {
            const paid = player.payment_status === 'paid';
            badges.append(escapeSafeText(
                'span',
                `open-play-results-badge ${paid ? 'open-play-results-badge--paid' : 'open-play-results-badge--unpaid'}`,
                paid ? 'PAID' : `UNPAID · ${player.payment_status || 'not paid'}`,
            ));
        }
        nameCell.append(badges);

        const winsCell = document.createElement('td');
        winsCell.className = 'col-num';
        winsCell.dataset.liveWins = '';
        winsCell.textContent = String(player.wins ?? 0);
        const lossesCell = document.createElement('td');
        lossesCell.className = 'col-num';
        lossesCell.dataset.liveLosses = '';
        lossesCell.textContent = String(player.losses ?? 0);
        const attendanceCell = document.createElement('td');
        attendanceCell.className = 'col-num';
        const attendanceLabel = document.createElement('label');
        const attendanceEditable = !writeDisabled && result.status === 'draft';
        attendanceLabel.className = 'open-play-results-attendance';
        if (!attendanceEditable || busy) {
            attendanceLabel.classList.add('open-play-results-attendance--disabled');
        }
        const attendance = document.createElement('input');
        attendance.type = 'checkbox';
        attendance.checked = Boolean(player.is_active);
        attendance.dataset.attendanceToggle = '';
        attendance.setAttribute(
            'aria-label',
            `${player.display_name || 'Player'}: ${attendance.checked ? 'Present' : 'Absent'}`,
        );
        attendance.disabled = !attendanceEditable || busy;
        const attendanceState = escapeSafeText(
            'span',
            'open-play-results-attendance-state',
            attendance.checked ? 'Present' : 'Absent',
        );
        attendanceState.dataset.attendanceState = '';
        attendanceLabel.append(attendance, attendanceState);
        attendanceCell.append(attendanceLabel);
        row.append(placementCell, nameCell, winsCell, lossesCell, attendanceCell);
        group.append(row);

        const detailRow = document.createElement('tr');
        detailRow.id = detailId;
        detailRow.className = 'open-play-results-expanded-row';
        detailRow.hidden = !expandedPlayerIds.has(key);
        const detailCell = document.createElement('td');
        detailCell.colSpan = 5;
        const details = document.createElement('div');
        details.className = 'open-play-results-expanded-content';
        details.dataset.expandedContent = '';
        const editable = !writeDisabled && (result.status === 'draft' || correctionMode);
        const fields = document.createElement('div');
        fields.className = 'open-play-results-player-fields';
        appendField(fields, 'Name', `players[${index}][display_name]`, player.display_name, {
            maxLength: 100,
            required: true,
            field: 'playerField',
            fieldValue: 'display_name',
            disabled: !editable || busy,
        });
        if (player.player_type !== 'guest') {
            fields.append(escapeSafeText(
                'p',
                'open-play-results-help open-play-results-account-name-help',
                'This changes only the display name snapshot for this result entry, not the user or profile.',
            ));
        }

        const scoreControl = (fieldName, labelText, value) => {
            const label = document.createElement('label');
            label.className = 'open-play-results-field open-play-score-field';
            label.append(document.createTextNode(labelText));
            const stepper = document.createElement('span');
            stepper.className = 'open-play-score-stepper';
            const minus = document.createElement('button');
            minus.type = 'button';
            minus.textContent = '-';
            minus.dataset.scoreAdjust = fieldName;
            minus.dataset.scoreDelta = '-1';
            minus.dataset.playerKey = key;
            minus.setAttribute('aria-label', `Decrease ${labelText.toLowerCase()} for ${player.display_name || 'player'}`);
            minus.disabled = !editable || busy;
            const input = document.createElement('input');
            input.type = 'number';
            input.name = `players[${index}][${fieldName}]`;
            input.min = '0';
            input.max = '999';
            input.step = '1';
            input.required = true;
            input.value = String(value ?? 0);
            input.dataset.playerField = fieldName;
            input.disabled = !editable || busy;
            const plus = document.createElement('button');
            plus.type = 'button';
            plus.textContent = '+';
            plus.dataset.scoreAdjust = fieldName;
            plus.dataset.scoreDelta = '1';
            plus.dataset.playerKey = key;
            plus.setAttribute('aria-label', `Increase ${labelText.toLowerCase()} for ${player.display_name || 'player'}`);
            plus.disabled = !editable || busy;
            stepper.append(minus, input, plus);
            label.append(stepper);
            return label;
        };
        fields.append(scoreControl('wins', 'Wins', player.wins), scoreControl('losses', 'Losses', player.losses));
        details.append(fields);

        if (player.player_type === 'guest') {
            const contacts = document.createElement('div');
            contacts.className = 'open-play-results-player-fields open-play-results-contact-fields';
            const email = appendField(contacts, 'Guest email', `players[${index}][guest_email]`, player.guest_email, {
                type: 'email',
                maxLength: 255,
                field: 'playerField',
                fieldValue: 'guest_email',
            });
            email.dataset.guestContactField = '';
            email.dataset.playerId = String(player.id);
            const phone = appendField(contacts, 'Guest phone', `players[${index}][guest_phone]`, player.guest_phone, {
                type: 'tel',
                maxLength: 20,
                field: 'playerField',
                fieldValue: 'guest_phone',
            });
            phone.pattern = '\\+?[0-9\\s\\(\\)\\.\\-]{7,20}';
            phone.dataset.guestContactField = '';
            phone.dataset.playerId = String(player.id);
            if (!player.guest_contact_loaded) {
                contacts.append(escapeSafeText('p', 'open-play-results-help', 'Contact details load when this row is expanded.'));
            }
            details.append(contacts);
            const lockNote = escapeSafeText('p', 'open-play-results-help', '');
            lockNote.dataset.guestContactLockNote = '';
            details.append(lockNote);
        }

        const presentLabel = document.createElement('label');
        presentLabel.className = 'open-play-results-field open-play-results-presence';
        presentLabel.append(document.createTextNode('Present / included'));
        const active = document.createElement('input');
        active.type = 'checkbox';
        active.checked = Boolean(player.is_active);
        active.dataset.playerField = 'active';
        active.disabled = !attendanceEditable || busy;
        presentLabel.append(active);
        details.append(presentLabel);

        const tokenField = document.createElement('div');
        tokenField.className = 'open-play-results-field open-play-results-token-field';
        const tokenValue = escapeSafeText('strong', '', String(live.tokens[key] ?? 0));
        tokenValue.dataset.liveTokens = '';
        tokenField.append(escapeSafeText('span', '', 'Tokens'), tokenValue);
        details.append(tokenField);

        if (Array.isArray(player.adjustments) && player.adjustments.length > 0) {
            const list = document.createElement('ul');
            list.className = 'open-play-results-adjustments';
            player.adjustments.forEach((adjustment) => {
                const sign = Number(adjustment.delta) > 0 ? '+' : '';
                list.append(escapeSafeText('li', '', `${sign}${adjustment.delta}: ${adjustment.reason}`));
            });
            details.append(list);
        }

        if (editable && !isPreview) {
            const form = document.createElement('form');
            form.className = 'open-play-results-adjustment-form';
            form.dataset.adjustmentForm = '';
            form.dataset.playerId = String(player.id);
            form.dataset.playerKey = key;
            appendField(form, 'Token adjustment', `adjustments[${index}][delta]`, '', {
                type: 'number', min: -999, max: 999, step: 1,
                field: 'adjustmentField', fieldValue: 'delta',
            });
            appendField(form, 'Required reason', `adjustments[${index}][reason]`, '', {
                type: 'text', max: 500,
                field: 'adjustmentField', fieldValue: 'reason',
            });
            if (correctionMode) {
                form.append(escapeSafeText('p', 'open-play-results-help', 'This adjustment will be included when you submit the correction.'));
            } else {
                const submit = document.createElement('button');
                submit.type = 'submit';
                submit.className = 'court-block-secondary';
                submit.textContent = 'Add adjustment';
                form.append(submit);
            }
            details.append(form);
        }

        if (editable) {
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'court-block-secondary open-play-results-remove-player';
            remove.dataset.removePlayer = '';
            remove.dataset.playerKey = key;
            remove.textContent = player.is_active ? 'Remove player' : 'Include player';
            remove.disabled = busy || !attendanceEditable;
            details.append(remove);
        }

        detailCell.append(details);
        detailRow.append(detailCell);
        group.append(detailRow);
        return group;
    }

    function renderRoster() {
        playersHost.replaceChildren();
        const tableWrap = document.createElement('div');
        tableWrap.className = 'open-play-results-roster-table-wrap';
        tableWrap.dataset.cardView = 'off';
        tableWrap.setAttribute('role', 'region');
        tableWrap.setAttribute('tabindex', '0');
        tableWrap.setAttribute('aria-label', 'Open-play roster table');
        const table = document.createElement('table');
        table.className = 'open-play-results-roster-table data-table';
        table.setAttribute('aria-label', 'Open-play roster');
        const head = document.createElement('thead');
        const headingRow = document.createElement('tr');
        ['Rank', 'Name', 'Wins', 'Losses', 'Attendance'].forEach((label, index) => {
            const heading = escapeSafeText('th', index >= 2 ? 'col-num' : '', label);
            headingRow.append(heading);
        });
        head.append(headingRow);
        table.append(head);
        const live = calculateLive();
        result.players.forEach((player, index) => table.append(renderPlayerGroup(player, index, live)));
        tableWrap.append(table);
        playersHost.append(tableWrap);
        renderTieGroupsInRows(live.unresolvedTies);
        updateGuestContactControls();
    }

    function renderTieGroupsInRows(groups) {
        playersHost.querySelectorAll('[data-tie-order]').forEach((select) => {
            pendingTieOrders.set(select.dataset.playerId, select.value);
        });
        playersHost.querySelectorAll('[data-tie-form]').forEach((form) => {
            const key = Array.from(form.querySelectorAll('[data-tie-order]'))
                .map((select) => select.dataset.playerId)
                .sort()
                .join(':');
            const reason = form.querySelector('[name="reason"]')?.value || '';
            if (reason) pendingTieReasons.set(key, reason);
        });
        playersHost.querySelectorAll('[data-tie-panel]').forEach((panel) => panel.remove());

        groups.forEach((group, groupIndex) => {
            const choices = group.entries.map((entry) => entry.player);
            const tieKey = choices.map((player) => String(player.id)).sort().join(':');
            const firstPlayerKey = String(choices[0]?.id ?? '');
            const firstPlayer = Array.from(playersHost.querySelectorAll('[data-result-player]'))
                .find((entry) => entry.dataset.playerKey === firstPlayerKey);
            const details = firstPlayer?.querySelector('[data-expanded-content]');
            if (!details) return;

            const panel = document.createElement('section');
            panel.className = 'open-play-results-tie-group';
            panel.dataset.tiePanel = '';
            const firstPlace = group.places[0];
            const lastPlace = group.places[group.places.length - 1];
            panel.append(escapeSafeText('p', '', `Tie affects places ${firstPlace}–${lastPlace}. Order every tied player and give a reason.`));
            const form = document.createElement('form');
            form.className = 'open-play-results-tie-form';
            form.dataset.tieForm = '';
            form.dataset.groupIndex = String(groupIndex);
            choices.forEach((player) => {
                const row = document.createElement('label');
                row.className = 'open-play-results-tie-player';
                row.append(escapeSafeText('span', '', player.display_name || 'Player'));
                const select = document.createElement('select');
                select.className = 'open-play-results-field';
                select.setAttribute('aria-label', `Tie order for ${player.display_name || 'player'}`);
                select.dataset.tieOrder = '';
                select.dataset.playerId = String(player.id);
                select.required = true;
                select.add(new Option('Choose place', ''));
                for (let order = 1; order <= choices.length; order += 1) {
                    select.add(new Option(`Place ${order} within tie`, String(order)));
                }
                const current = Number(player.manual_tie_order);
                const preservedOrder = pendingTieOrders.get(String(player.id));
                select.value = preservedOrder !== undefined
                    ? preservedOrder
                    : current >= 1 && current <= choices.length ? String(current) : '';
                row.append(select);
                form.append(row);
            });
            if (result.status === 'draft' && !writeDisabled) {
                const reason = document.createElement('label');
                reason.className = 'open-play-results-field';
                reason.textContent = 'Tie decision reason';
                const textarea = document.createElement('textarea');
                textarea.name = 'reason';
                textarea.rows = 2;
                textarea.maxLength = 500;
                textarea.required = true;
                textarea.value = pendingTieReasons.get(tieKey) || '';
                reason.append(textarea);
                form.append(reason);
                const submit = document.createElement('button');
                submit.type = 'submit';
                submit.className = 'court-block-secondary';
                submit.textContent = 'Save tie decision';
                form.append(submit);
            } else if (correctionMode && !writeDisabled) {
                form.append(escapeSafeText(
                    'p',
                    'open-play-results-help',
                    'This order will be recorded with the correction reason.',
                ));
            }
            panel.append(form);
            details.append(panel);
        });
    }

    function promotionSummary(player, place) {
        if (!player.is_member_at_entry || !player.membership_profile_id || !player.skill_level) return '';
        if (place < 1 || place > 3) return '';
        const levels = result.level_order || [];
        const currentIndex = levels.indexOf(player.skill_level);
        if (currentIndex < 0) return `${player.display_name}: needs manual review (unknown level).`;
        if (player.skill_level === 'competitive') return `${player.display_name}: stays Competitive (level cap).`;
        const nextProgress = Number(player.podium_progress || 0) + 1;
        if (nextProgress >= Number(result.podiums_per_level || 1)) {
            return `${player.display_name}: ${player.skill_level} → ${levels[currentIndex + 1] || player.skill_level}.`;
        }
        return `${player.display_name}: podium progress ${nextProgress}/${result.podiums_per_level}; level stays ${player.skill_level}.`;
    }

    function buildFinalizeSummary() {
        const live = calculateLive();
        finalizeSummary.replaceChildren();
        const ordered = result.players
            .map((player) => playerValues({ ...player }))
            .filter((player) => player.is_active)
            .sort((left, right) => {
            const leftKey = String(left.id ?? left.preview_key);
            const rightKey = String(right.id ?? right.preview_key);
            return (live.placements[leftKey] || Number.MAX_SAFE_INTEGER)
                - (live.placements[rightKey] || Number.MAX_SAFE_INTEGER)
                || String(left.display_name).localeCompare(String(right.display_name));
            });
        ordered.forEach((player) => {
            const key = String(player.id ?? player.preview_key);
            const place = live.placements[key];
            const text = `${player.display_name}: ${live.tokens[key] || 0} token${live.tokens[key] === 1 ? '' : 's'}${place ? ` · place #${place}` : ' · no placement'}`;
            finalizeSummary.append(escapeSafeText('li', '', text));
            const promotion = promotionSummary(player, place || 0);
            if (promotion) finalizeSummary.append(escapeSafeText('li', 'open-play-results-promotion', promotion));
        });
        if (ordered.length === 0) {
            finalizeSummary.append(escapeSafeText('li', '', 'No active players to record.'));
        }
    }

    function updateActions(live = calculateLive()) {
        const saveButton = overlay.querySelector('[data-results-save]');
        const finalizeButton = overlay.querySelector('[data-results-finalize]');
        const correctButton = overlay.querySelector('[data-results-correct]');
        const submitCorrection = overlay.querySelector('[data-results-submit-correction]');
        const readOnly = writeDisabled;
        const isDraft = result?.status === 'draft';
        const isFinalized = result?.status === 'finalized';
        saveButton.hidden = !isDraft || readOnly;
        finalizeButton.hidden = !isDraft || readOnly;
        correctButton.hidden = !isFinalized || readOnly || correctionMode
            || !['owner', 'admin'].includes(workspace?.dataset.resultsRole);
        submitCorrection.hidden = !isFinalized || readOnly || !correctionMode;
        saveButton.disabled = readOnly || busy;
        finalizeButton.disabled = readOnly || busy || !playHasEnded() || live.unresolvedTies.length > 0;
        correctButton.disabled = readOnly || busy;
        const hint = overlay.querySelector('[data-results-finalize-hint]');
        if (hint) {
            if (!isDraft) hint.textContent = '';
            else if (!playHasEnded()) hint.textContent = 'Finalize is available only after the open play ends (Asia/Manila).';
            else if (live.unresolvedTies.length > 0) hint.textContent = 'Resolve every tie affecting places 1–3 before finalizing.';
            else hint.textContent = 'Finalization is ready after the draft is saved.';
        }
    }

    function placementLabel(placement) {
        const number = Number(placement);
        const suffix = number % 100 >= 11 && number % 100 <= 13
            ? 'th'
            : number % 10 === 1 ? 'st' : number % 10 === 2 ? 'nd' : number % 10 === 3 ? 'rd' : 'th';
        return `${number}${suffix}`;
    }

    function playerTypeLabel(player) {
        if (player.is_member_at_entry) return 'Member';
        return player.player_type === 'guest' ? 'Guest' : 'Non-member account';
    }

    function playerLevelNote(player, levelOrder) {
        if (!player.is_member_at_entry || !player.level_before || !player.level_after
            || player.level_before === player.level_after) return '';
        const levelName = String(player.level_after)
            .replace(/_/g, ' ')
            .replace(/\b\w/g, (letter) => letter.toUpperCase());
        const beforeIndex = levelOrder.indexOf(player.level_before);
        const afterIndex = levelOrder.indexOf(player.level_after);
        return afterIndex > beforeIndex ? `Promoted to ${levelName}` : `Level changed to ${levelName}`;
    }

    function renderStandingsRow(player, ranked, levelOrder) {
        const row = document.createElement('tr');
        const placement = Number(player.placement);
        if (ranked && placement >= 1 && placement <= 3) {
            row.classList.add(`open-play-standings-row--${['first', 'second', 'third'][placement - 1]}`);
        }

        const placeCell = document.createElement('td');
        const placeLabel = document.createElement('span');
        placeLabel.className = 'open-play-standings-place';
        if (ranked && placement >= 1) {
            if (placement <= 3) {
                const medal = document.createElement('span');
                medal.className = 'open-play-standings-medal';
                medal.setAttribute('aria-hidden', 'true');
                medal.textContent = ['🏆', '🥈', '🥉'][placement - 1];
                placeLabel.append(medal);
            }
            placeLabel.append(document.createTextNode(placementLabel(placement)));
        } else {
            placeLabel.textContent = 'No placement';
        }
        placeCell.append(placeLabel);

        const playerCell = document.createElement('td');
        const name = document.createElement('span');
        name.className = 'open-play-standings-player-name';
        name.textContent = player.display_name || 'Player';
        playerCell.append(name);
        const levelNote = playerLevelNote(player, levelOrder);
        if (levelNote) {
            const promotion = document.createElement('span');
            promotion.className = 'open-play-standings-promotion';
            promotion.textContent = levelNote;
            playerCell.append(promotion);
        }

        const typeCell = document.createElement('td');
        typeCell.textContent = playerTypeLabel(player);
        const winsCell = document.createElement('td');
        winsCell.className = 'col-num';
        winsCell.textContent = String(Number(player.wins) || 0);
        const lossesCell = document.createElement('td');
        lossesCell.className = 'col-num';
        lossesCell.textContent = String(Number(player.losses) || 0);
        const tokensCell = document.createElement('td');
        tokensCell.className = 'col-num';
        tokensCell.textContent = String(Number(player.effective_tokens) || 0);
        row.append(placeCell, playerCell, typeCell, winsCell, lossesCell, tokensCell);
        return row;
    }

    function renderStandings(payload, trigger) {
        const standings = payload.result;
        if (standings.status !== 'finalized') {
            throw new RequestError('Finalized standings are not available for this open play.');
        }

        const leaderboard = standings.leaderboard || {};
        const ranked = Array.isArray(leaderboard.ranked) ? leaderboard.ranked : [];
        const alsoPlayed = Array.isArray(leaderboard.also_played) ? leaderboard.also_played : [];
        const hasPlayers = ranked.length + alsoPlayed.length > 0;
        const levelOrder = Array.isArray(standings.level_order) ? standings.level_order : [];
        standingsOverlay.querySelector('[data-standings-title]').textContent =
            standings.open_play_title || 'Open play leaderboard';
        standingsOverlay.querySelector('[data-standings-meta]').textContent = formatPlayMeta(standings);
        const finalizedDate = formatManilaTimestamp(standings.finalized_at);
        standingsOverlay.querySelector('[data-standings-finalized]').textContent =
            finalizedDate ? `Finalized · ${finalizedDate}` : 'Finalized';
        standingsOverlay.querySelector('[data-standings-empty]').hidden = hasPlayers;
        standingsOverlay.querySelector('[data-standings-ranked-section]').hidden = ranked.length === 0;
        standingsOverlay.querySelector('[data-standings-also-section]').hidden = alsoPlayed.length === 0;
        const rankedBody = standingsOverlay.querySelector('[data-standings-ranked]');
        const alsoBody = standingsOverlay.querySelector('[data-standings-also]');
        rankedBody.replaceChildren(...ranked.map((player) => renderStandingsRow(player, true, levelOrder)));
        alsoBody.replaceChildren(...alsoPlayed.map((player) => renderStandingsRow(player, false, levelOrder)));
        standingsOpener = trigger;
        standingsOverlay.hidden = false;
        standingsDialog.focus();
    }

    async function checkResults(blockId, trigger) {
        if (checkingResults) return;
        checkingResults = true;
        trigger.disabled = true;
        try {
            const payload = await requestJson(url(showUrl, { BLOCK: blockId }));
            const serverTime = Date.parse(payload.result?.server_now || '');
            const schedule = playSchedule(payload.result);
            if (!Number.isFinite(serverTime) || !schedule) {
                throw new RequestError('Open play time could not be verified. Please try again.', {}, 502);
            }
            syncServerClock(payload.result.server_now);
            const action = resultsActionFor(
                playTimeStatus(schedule, serverTime),
                payload.result.status,
            );

            if (action === 'future') {
                showCountdownToast(schedule.start);
                return;
            }
            const toast = resultsToastFor(action);
            if (toast) {
                showToast(toast.message, toast.type);
                return;
            }
            if (action !== 'standings') return;

            const finalized = await requestJson(url(showResultUrl, { RESULT: payload.result.id }));
            renderStandings(finalized, trigger);
        } catch (error) {
            showToast(error.message || 'Could not load open-play results.', 'error');
        } finally {
            trigger.disabled = false;
            checkingResults = false;
        }
    }

    function render() {
        if (!result) return;
        overlay.querySelector('[data-results-title]').textContent = result.open_play_title || 'Open play results';
        overlay.querySelector('[data-results-meta]').textContent = formatPlayMeta(result);
        const readOnlyBanner = overlay.querySelector('[data-results-read-only]');
        const serverMessage = overlay.dataset.readOnlyMessage || '';
        readOnlyBanner.hidden = !writeDisabled;
        readOnlyBanner.textContent = serverMessage || 'This view is read-only. Switch back to your admin view to record results.';
        const reviewBanner = overlay.querySelector('[data-results-review]');
        reviewBanner.hidden = !result.needs_manual_review && !result.players.some((player) => player.needs_manual_review);
        reviewBanner.textContent = 'Needs manual review: a prior level change could not be safely reversed. Review the affected player history before taking further action.';
        const isDraft = result.status === 'draft';
        const isFinalized = result.status === 'finalized';
        const statusText = isPreview
            ? 'Not saved yet. Your first Save draft creates the result snapshot and booking roster.'
            : isDraft ? 'Draft · editable until finalized.'
                : `Finalized${result.finalized_at ? ` · ${new Date(result.finalized_at).toLocaleString()}` : ''}${correctionMode ? ' · correction mode' : ' · read-only'}`;
        message.textContent = statusText;
        message.classList.remove('is-error');
        renderRoster();
        addPlayerOverlay.hidden = true;
        const expandedGuest = result.players.find((player) => player.player_type === 'guest'
            && expandedPlayerIds.has(String(player.id ?? player.preview_key))
            && !player.guest_contact_loaded);
        if (expandedGuest && result.id) loadGuestContact(expandedGuest);
        const correctionReason = correctionPanel.querySelector('[name="correction_reason"]');
        correctionPanel.hidden = !correctionMode;
        if (!correctionMode) correctionReason.value = '';
        const finalizeConfirm = finalizeConfirmation;
        if (result.status !== 'draft') finalizeConfirm.hidden = true;
        overlay.querySelectorAll('[data-results-close]').forEach((button) => {
            button.disabled = busy;
        });
        if (isFinalized && !correctionMode && workspace?.dataset.resultsRole === 'staff') {
            message.textContent = 'Finalized · read-only for staff.';
        }
        updateActions();
        updateFinalizeTimer();
        updateAddPlayerControls();
        syncAddPlayerCutoffTimer();
        syncGuestContactLockTimer();
    }

    function loadGuestContact(player) {
        if (busy || !result?.id || !player?.id || player.guest_contact_loaded) return;
        runRequest(
            () => requestJson(url(guestContactUrl, { RESULT: result.id, PLAYER: player.id })),
            (payload) => {
                player.guest_email = payload.contact?.email ?? null;
                player.guest_phone = payload.contact?.phone ?? null;
                player.guest_contact_loaded = true;
                renderRoster();
            },
        );
    }

    function updateFinalizeTimer() {
        if (!overlay.hidden) updateActions();
    }

    function validateScores() {
        let valid = true;
        playersHost.querySelectorAll('[data-player-field="wins"], [data-player-field="losses"]').forEach((field) => {
            if (field.value.trim() === '' || !field.validity.valid || !Number.isInteger(Number(field.value))) {
                setFieldError(field, 'Enter a whole number from 0 to 999.');
                valid = false;
            }
        });
        return valid;
    }

    function addNewAdjustmentEntries() {
        const adjustments = [];
        let valid = true;
        playersHost.querySelectorAll('[data-adjustment-form]').forEach((form) => {
            const delta = form.querySelector('[data-adjustment-field="delta"]');
            const reason = form.querySelector('[data-adjustment-field="reason"]');
            if (!delta.value.trim() && !reason.value.trim()) return;
            if (!delta.value.trim() || !delta.validity.valid || !Number.isInteger(Number(delta.value)) || Number(delta.value) === 0) {
                setFieldError(delta, 'Enter a non-zero whole number from -999 to 999.');
                valid = false;
            }
            if (!reason.value.trim() || reason.value.trim().length > 500) {
                setFieldError(reason, 'A reason of 1 to 500 characters is required.');
                valid = false;
            }
            const card = form.closest('[data-result-player]');
            if (valid && card) adjustments.push({
                player_id: Number(form.dataset.playerId),
                delta: Number(delta.value),
                reason: reason.value.trim(),
            });
        });
        return valid ? adjustments : null;
    }

    function selectAddPlayerTab(tab, focusTab = false) {
        addPlayerTab = tab === 'guest' ? 'guest' : 'member';
        overlay.querySelectorAll('[data-add-player-tab]').forEach((button) => {
            const selected = button.dataset.addPlayerTab === addPlayerTab;
            button.setAttribute('aria-selected', selected ? 'true' : 'false');
            button.tabIndex = selected ? 0 : -1;
        });
        overlay.querySelectorAll('[data-add-player-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.addPlayerPanel !== addPlayerTab;
        });
        if (focusTab) {
            overlay.querySelector(`[data-add-player-tab="${addPlayerTab}"]`)?.focus();
        }
    }

    function openAddPlayerModal(trigger) {
        if (busy || trigger.disabled || trigger.hidden || !result || result.status !== 'draft' || writeDisabled) return;
        addPlayerOpener = trigger;
        selectAddPlayerTab('member');
        addPlayerOverlay.hidden = false;
        updateAddPlayerControls();
        addPlayerDialog.focus();
        syncAddPlayerCutoffTimer();
    }

    function closeAddPlayerModal() {
        if (busy || addPlayerOverlay.hidden) return;
        addPlayerOverlay.hidden = true;
        updateAddPlayerControls();
        if (addPlayerOpener?.isConnected) addPlayerOpener.focus();
        addPlayerOpener = null;
    }

    function openOverlay(blockId, trigger) {
        if (busy) return;
        selectedBlockId = String(blockId);
        previousFocus = trigger;
        expandedPlayerIds = new Set();
        pendingTieOrders.clear();
        pendingTieReasons.clear();
        result = null;
        correctionMode = false;
        finalizeConfirmation.hidden = true;
        overlay.dataset.readOnlyMessage = workspace?.dataset.openPlayResultsReadOnlyMessage || '';
        const readOnlyBanner = overlay.querySelector('[data-results-read-only]');
        readOnlyBanner.hidden = !writeDisabled;
        readOnlyBanner.textContent = overlay.dataset.readOnlyMessage;
        message.textContent = 'Loading open-play results…';
        runRequest(
            async () => {
                const payload = await requestJson(url(showUrl, { BLOCK: selectedBlockId }));
                const serverTime = Date.parse(payload.result?.server_now || '');
                const schedule = playSchedule(payload.result);
                if (!Number.isFinite(serverTime) || !schedule) {
                    throw new RequestError('Open play time could not be verified. Please try again.', {}, 502);
                }
                syncServerClock(payload.result.server_now);
                return payload;
            },
            (payload) => {
                overlay.hidden = false;
                dialog.focus();
                setResult(payload);
                if (writeDisabled) showToast(overlay.dataset.readOnlyMessage, 'warning');
                dialog.focus();
            },
        );
    }

    function closeOverlay() {
        if (busy) return;
        if (!addPlayerOverlay.hidden) {
            addPlayerOverlay.hidden = true;
            addPlayerOpener = null;
        }
        overlay.hidden = true;
        finalizeConfirmation.hidden = true;
        correctionMode = false;
        result = null;
        selectedBlockId = null;
        if (finalizeTimer) {
            window.clearInterval(finalizeTimer);
            finalizeTimer = null;
        }
        if (addPlayerCutoffTimer !== null) {
            window.clearInterval(addPlayerCutoffTimer);
            addPlayerCutoffTimer = null;
        }
        if (guestContactLockTimer !== null) {
            window.clearInterval(guestContactLockTimer);
            guestContactLockTimer = null;
        }
        if (previousFocus?.isConnected) previousFocus.focus();
    }

    function closeStandings() {
        if (standingsOverlay.hidden) return;
        standingsOverlay.hidden = true;
        if (standingsOpener?.isConnected) standingsOpener.focus();
        standingsOpener = null;
    }

    function refreshResult() {
        return requestJson(url(showUrl, { BLOCK: selectedBlockId }));
    }

    function validTieOrders(form) {
        const selects = Array.from(form.querySelectorAll('[data-tie-order]'));
        const orders = selects.map((select) => Number(select.value));
        return selects.length >= 2 && new Set(orders).size === orders.length
            && orders.every((order) => order >= 1 && order <= selects.length);
    }

    function collectTieEntries() {
        const entries = [];
        for (const form of playersHost.querySelectorAll('[data-tie-form]')) {
            if (!validTieOrders(form)) {
                const first = form.querySelector('[data-tie-order]');
                setFieldError(first, 'Choose a unique order for each tied player.');
                first?.focus();
                return null;
            }
            const reason = form.querySelector('[name="reason"]')?.value.trim();
            if (result.status === 'draft' && !reason) {
                const field = form.querySelector('[name="reason"]');
                setFieldError(field, 'A reason is required for a tie decision.');
                field?.focus();
                return null;
            }
            Array.from(form.querySelectorAll('[data-tie-order]')).forEach((select) => {
                entries.push({
                    id: Number(select.dataset.playerId),
                    tie_order: Number(select.value),
                });
            });
        }
        return entries;
    }

    function collectCorrections() {
        if (!validateScores()) return null;
        const reasonField = correctionPanel.querySelector('[name="correction_reason"]');
        const reason = reasonField.value.trim();
        if (!reason || reason.length > 500) {
            setFieldError(reasonField, 'A correction reason of 1 to 500 characters is required.');
            reasonField.focus();
            return null;
        }
        const players = entriesFromForm({ correction: true });
        if (!players) return null;
        const tieEntries = collectTieEntries();
        if (!tieEntries) return null;
        const byPlayer = new Map(players.map((entry) => [entry.id, entry]));
        tieEntries.forEach((entry) => {
            if (byPlayer.has(entry.id)) byPlayer.get(entry.id).tie_order = entry.tie_order;
        });
        const adjustments = addNewAdjustmentEntries();
        if (!adjustments) return null;
        return { reason, players, adjustments };
    }

    document.addEventListener('click', (event) => {
        const target = event.target instanceof Element ? event.target : null;
        if (!target) return;
        const trigger = target.closest('#courtBlockResultsOpen, #courtBlockRecordResultsOpen');
        if (!trigger || trigger.hidden || trigger.disabled) return;
        event.preventDefault();
        event.stopPropagation();
        if (trigger.id === 'courtBlockRecordResultsOpen') {
            openOverlay(trigger.dataset.courtBlockId, trigger);
        } else {
            checkResults(trigger.dataset.courtBlockId, trigger);
        }
    });

    overlay.addEventListener('click', (event) => {
        if (event.target === overlay && !busy) closeOverlay();
        const close = event.target.closest('[data-results-close]');
        if (close && !busy) closeOverlay();

        const openAddPlayer = event.target.closest('[data-results-open-add-player]');
        if (openAddPlayer && !openAddPlayer.disabled) openAddPlayerModal(openAddPlayer);
        if (!busy && (event.target === addPlayerOverlay || event.target.closest('[data-add-player-close]'))) {
            closeAddPlayerModal();
        }

        const tab = event.target.closest('[data-add-player-tab]');
        if (tab && !busy) selectAddPlayerTab(tab.dataset.addPlayerTab);

        const expandButton = event.target.closest('[data-expand-player]');
        if (expandButton && !busy) {
            result.players = result.players.map((player) => playerValues({ ...player }));
            const group = expandButton.closest('[data-result-player]');
            const key = group?.dataset.playerKey;
            if (!key) return;
            if (expandedPlayerIds.has(key)) {
                expandedPlayerIds.delete(key);
            } else {
                expandedPlayerIds.add(key);
            }
            renderRoster();
            const player = result.players.find((item) => String(item.id ?? item.preview_key) === key);
            if (expandedPlayerIds.has(key) && player?.player_type === 'guest') loadGuestContact(player);
        }

        const scoreButton = event.target.closest('[data-score-adjust]');
        if (scoreButton && !scoreButton.disabled && !busy) {
            const group = scoreButton.closest('[data-result-player]');
            const field = group?.querySelector(`[data-player-field="${scoreButton.dataset.scoreAdjust}"]`);
            if (field) {
                const current = Number(field.value) || 0;
                const delta = Number(scoreButton.dataset.scoreDelta);
                field.value = String(Math.max(0, Math.min(999, current + delta)));
                field.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        const removeButton = event.target.closest('[data-remove-player]');
        if (removeButton && !removeButton.disabled && !busy) {
            const group = removeButton.closest('[data-result-player]');
            const active = group?.querySelector('[data-player-field="active"]');
            if (active) {
                active.checked = !active.checked;
                active.dispatchEvent(new Event('input', { bubbles: true }));
                removeButton.textContent = active.checked ? 'Remove player' : 'Include player';
            }
        }

        const memberButton = event.target.closest('[data-add-member]');
        if (memberButton && !busy && result?.id && !staffAddWindowClosed()) {
            runRequest(async () => {
                await saveDraftRequest();
                const added = await requestJson(url(accountUrl, {
                    RESULT: result.id,
                    PLAYER: memberButton.dataset.addMember,
                }), { method: 'POST', body: {} });
                return {
                    ...await refreshResult(),
                    calendar_participants: added.participants,
                    calendar_participant_count: added.participant_count,
                };
            }, (payload) => {
                closeAddPlayerModal();
                setResult(payload);
            }, 'Member added to the roster.');
        }

        const saveButton = event.target.closest('[data-results-save]');
        if (saveButton && !saveButton.disabled && !busy) {
            if (!validateScores()) return;
            runRequest(saveDraftRequest, setResult, 'Draft saved.');
        }

        const finalizeButton = event.target.closest('[data-results-finalize]');
        if (finalizeButton && !finalizeButton.disabled && !busy) {
            if (!validateScores()) return;
            runRequest(saveDraftRequest, (payload) => {
                setResult(payload);
                const live = calculateLive();
                if (!playHasEnded() || live.unresolvedTies.length > 0) {
                    message.textContent = !playHasEnded()
                        ? 'Finalization is available only after the open play ends (Asia/Manila).'
                        : 'Resolve every tie affecting places 1–3 before finalizing.';
                    message.classList.add('is-error');
                    return;
                }
                buildFinalizeSummary();
                finalizeConfirmation.hidden = false;
                finalizeConfirmation.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }, 'Draft saved.');
        }

        const confirmFinalize = event.target.closest('[data-results-confirm-finalize]');
        if (confirmFinalize && !busy && result?.id) {
            runRequest(
                () => requestJson(url(finalizeUrl, { RESULT: result.id }), { method: 'POST', body: {} }),
                (payload) => {
                    setResult({ result: payload.result, is_preview: false, write_disabled: false });
                    showToast('Open-play results finalized.', 'success');
                },
            );
        }

        const cancelFinalize = event.target.closest('[data-results-cancel-finalize]');
        if (cancelFinalize && !busy) finalizeConfirmation.hidden = true;

        const correctButton = event.target.closest('[data-results-correct]');
        if (correctButton && !correctButton.disabled && !busy) {
            correctionMode = true;
            render();
            correctionPanel.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }

        const cancelCorrection = event.target.closest('[data-results-cancel-correction]');
        if (cancelCorrection && !busy) {
            correctionMode = false;
            render();
        }

        const correctSubmit = event.target.closest('[data-results-submit-correction]');
        if (correctSubmit && !busy) {
            const payload = collectCorrections();
            if (!payload) return;
            runRequest(async () => {
                const response = await requestJson(url(correctUrl, { RESULT: result.id }), {
                    method: 'POST',
                    body: payload,
                });
                const refreshed = await refreshResult();
                refreshed.revision = response.revision;
                return refreshed;
            }, (response) => {
                setResult(response);
                if (response.revision?.needs_manual_review) {
                    result.needs_manual_review = true;
                    render();
                    showToast('Correction saved. Manual review is required.', 'warning');
                } else {
                    showToast('Correction saved.', 'success');
                }
            });
        }
    });

    overlay.addEventListener('input', (event) => {
        const attendanceInput = event.target.matches('[data-attendance-toggle], [data-player-field="active"]');
        const playerInput = event.target.matches('[data-player-field="wins"], [data-player-field="losses"], [data-player-field="display_name"]');
        if (!attendanceInput && !playerInput) return;

        const group = event.target.closest('[data-result-player]');
        if (attendanceInput) syncAttendanceControls(group, event.target.checked);
        const nameButton = group?.querySelector('[data-expand-player]');
        const nameField = group?.querySelector('[data-player-field="display_name"]');
        if (nameButton && nameField) nameButton.textContent = nameField.value || 'Player';
        if (nameField) syncAttendanceControls(group);
        updateLive();
    });

    overlay.addEventListener('submit', (event) => {
        const searchForm = event.target.closest('[data-results-member-search]');
        if (searchForm) {
            event.preventDefault();
            if (busy || !result?.id || writeDisabled || staffAddWindowClosed()) return;
            const query = new FormData(searchForm).get('q').toString().trim();
            if (query.length < 2) {
                setFieldError(searchForm.querySelector('[name="q"]'), 'Enter at least two characters.');
                return;
            }
            runRequest(
                () => requestJson(`${memberSearchUrl}?q=${encodeURIComponent(query)}`),
                (payload) => {
                    memberOptions.replaceChildren();
                    if (payload.members.length === 0) {
                        memberOptions.append(escapeSafeText('p', 'open-play-results-help', 'No registered members found.'));
                    }
                    payload.members.forEach((member) => {
                        const row = document.createElement('div');
                        row.className = 'open-play-results-search-result';
                        row.append(escapeSafeText('span', '', `${member.name} · ${member.skill_level}`));
                        const add = document.createElement('button');
                        add.type = 'button';
                        add.className = 'court-block-secondary';
                        add.dataset.addMember = String(member.user_id);
                        add.textContent = 'Add player';
                        add.setAttribute('aria-label', `Add player ${member.name}`);
                        row.append(add);
                        memberOptions.append(row);
                    });
                },
            );
            return;
        }

        const guestForm = event.target.closest('[data-results-guest-form]');
        if (guestForm) {
            event.preventDefault();
            if (busy || !result?.id || writeDisabled || staffAddWindowClosed()) return;
            const nameField = guestForm.querySelector('[name="name"]');
            const emailField = guestForm.querySelector('[name="email"]');
            const phoneField = guestForm.querySelector('[name="phone"]');
            const name = nameField.value.trim();
            if (!name || name.length > 100) {
                setFieldError(nameField, 'Enter a guest name from 1 to 100 characters.');
                return;
            }
            if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(name)) {
                setFieldError(nameField, 'Enter the guest name, not an email address.');
                return;
            }
            const email = emailField.value.trim();
            if (!email || !emailField.validity.valid) {
                setFieldError(emailField, 'Enter a valid email address.');
                return;
            }
            const phone = phoneField.value.trim();
            if (phone && (!phoneField.validity.valid || phone.length > 20)) {
                setFieldError(phoneField, 'Enter a valid phone number of 20 characters or fewer.');
                return;
            }
            runRequest(async () => {
                await saveDraftRequest();
                const added = await requestJson(url(guestUrl, { RESULT: result.id }), {
                    method: 'POST',
                    body: { name, email, phone: phone || null },
                });
                return {
                    ...await refreshResult(),
                    calendar_participants: added.participants,
                    calendar_participant_count: added.participant_count,
                };
            }, (payload) => {
                guestForm.reset();
                closeAddPlayerModal();
                setResult(payload);
            }, 'Guest added to the roster.');
            return;
        }

        const tieForm = event.target.closest('[data-tie-form]');
        if (tieForm) {
            event.preventDefault();
            if (correctionMode) return;
            if (busy || writeDisabled) return;
            if (!validTieOrders(tieForm)) {
                setFieldError(tieForm.querySelector('[data-tie-order]'), 'Choose a unique order for each tied player.');
                return;
            }
            const reasonField = tieForm.querySelector('[name="reason"]');
            const reason = reasonField?.value.trim();
            if (!reason) {
                setFieldError(reasonField, 'A reason is required for a tie decision.');
                reasonField?.focus();
                return;
            }
            const playerIds = Array.from(tieForm.querySelectorAll('[data-tie-order]'))
                .sort((left, right) => Number(left.value) - Number(right.value))
                .map((field) => Number(field.dataset.playerId));
            runRequest(async () => {
                await saveDraftRequest();
                await requestJson(url(tiesUrl, { RESULT: result.id }), {
                    method: 'POST',
                    body: { player_ids: playerIds, reason },
                });
                return refreshResult();
            }, setResult, 'Tie decision saved.');
            return;
        }

        const adjustmentForm = event.target.closest('[data-adjustment-form]');
        if (adjustmentForm) {
            event.preventDefault();
            if (busy || writeDisabled || !result?.id) return;
            const deltaField = adjustmentForm.querySelector('[data-adjustment-field="delta"]');
            const reasonField = adjustmentForm.querySelector('[data-adjustment-field="reason"]');
            const delta = Number(deltaField.value);
            const reason = reasonField.value.trim();
            if (!deltaField.value.trim() || !deltaField.validity.valid || !Number.isInteger(delta) || delta === 0) {
                setFieldError(deltaField, 'Enter a non-zero whole number from -999 to 999.');
                return;
            }
            if (!reason || reason.length > 500) {
                setFieldError(reasonField, 'A reason of 1 to 500 characters is required.');
                return;
            }
            if (correctionMode) {
                const payload = collectCorrections();
                if (!payload) return;
                runRequest(async () => {
                    const response = await requestJson(url(correctUrl, { RESULT: result.id }), {
                        method: 'POST',
                        body: payload,
                    });
                    const refreshed = await refreshResult();
                    refreshed.revision = response.revision;
                    return refreshed;
                }, (response) => {
                    setResult(response);
                    showToast(
                        response.revision?.needs_manual_review
                            ? 'Correction saved. Manual review is required.'
                            : 'Correction saved.',
                        response.revision?.needs_manual_review ? 'warning' : 'success',
                    );
                });
                return;
            }
            runRequest(async () => {
                await saveDraftRequest();
                const endpoint = url(adjustmentUrl, {
                    RESULT: result.id,
                    PLAYER: adjustmentForm.dataset.playerId,
                });
                await requestJson(endpoint, {
                    method: 'POST',
                    body: { delta, reason },
                });
                return refreshResult();
            }, setResult, 'Token adjustment added.');
            return;
        }
    });

    document.addEventListener('keydown', (event) => {
        if (overlay.hidden) return;
        if (!addPlayerOverlay.hidden) {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                if (!busy) closeAddPlayerModal();
                return;
            }
            if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
                const activeTab = event.target.closest?.('[data-add-player-tab]');
                if (activeTab) {
                    event.preventDefault();
                    selectAddPlayerTab(activeTab.dataset.addPlayerTab === 'member' ? 'guest' : 'member', true);
                }
                return;
            }
            if (event.key !== 'Tab') return;
            const addFocusable = Array.from(addPlayerDialog.querySelectorAll(
                'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
            )).filter((item) => !item.hidden && !item.closest('[hidden]'));
            if (addFocusable.length === 0) {
                event.preventDefault();
                addPlayerDialog.focus();
            } else if (event.shiftKey && document.activeElement === addFocusable[0]) {
                event.preventDefault();
                addFocusable[addFocusable.length - 1].focus();
            } else if (!event.shiftKey && document.activeElement === addFocusable[addFocusable.length - 1]) {
                event.preventDefault();
                addFocusable[0].focus();
            }
            return;
        }
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            if (!busy) {
                if (!finalizeConfirmation.hidden) finalizeConfirmation.hidden = true;
                else closeOverlay();
            }
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(dialog.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled])'))
            .filter((item) => !item.hidden && item.offsetParent !== null);
        if (focusable.length === 0) {
            event.preventDefault();
            dialog.focus();
        } else if (event.shiftKey && document.activeElement === focusable[0]) {
            event.preventDefault();
            focusable[focusable.length - 1].focus();
        } else if (!event.shiftKey && document.activeElement === focusable[focusable.length - 1]) {
            event.preventDefault();
            focusable[0].focus();
        }
    }, true);

    standingsOverlay.addEventListener('click', (event) => {
        if (event.target === standingsOverlay || event.target.closest('[data-standings-close]')) {
            closeStandings();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (standingsOverlay.hidden) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            event.stopPropagation();
            closeStandings();
            return;
        }
        if (event.key !== 'Tab') return;
        const focusable = Array.from(standingsDialog.querySelectorAll(
            'button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        )).filter((item) => !item.hidden && !item.closest('[hidden]'));
        if (focusable.length === 0) {
            event.preventDefault();
            standingsDialog.focus();
        } else if (event.shiftKey && document.activeElement === focusable[0]) {
            event.preventDefault();
            focusable[focusable.length - 1].focus();
        } else if (!event.shiftKey && document.activeElement === focusable[focusable.length - 1]) {
            event.preventDefault();
            focusable[0].focus();
        }
    }, true);

    finalizeTimer = window.setInterval(updateFinalizeTimer, 15000);
})();
