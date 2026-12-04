const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/shared/open-play-results.js', 'utf8');

function createPage({
    serverNow,
    status,
    includeWorkspace = true,
    leaderboardOverride,
    writeDisabled = false,
    role = 'staff',
}) {
    const showUrl = '/open-play-results/__BLOCK__';
    const workspaceMarkup = includeWorkspace
        ? `<div id="bookingsWorkspace"
                data-open-play-results-store-url-template="/open-play-results/__BLOCK__/store"
                data-open-play-results-show-url-template="${showUrl}"
                data-open-play-results-show-result-url-template="/open-play-results/__RESULT__"
                data-open-play-results-draft-url-template="/open-play-results/__RESULT__/draft"
                data-open-play-results-member-search-url="/open-play-results/members"
                data-open-play-results-account-url-template="/open-play-results/__RESULT__/players/__PLAYER__"
                data-open-play-results-guest-url-template="/open-play-results/__RESULT__/guests"
                data-open-play-results-adjustment-url-template="/open-play-results/__RESULT__/players/__PLAYER__/adjustments"
                data-open-play-results-ties-url-template="/open-play-results/__RESULT__/ties"
                data-open-play-results-finalize-url-template="/open-play-results/__RESULT__/finalize"
                data-open-play-results-correct-url-template="/open-play-results/__RESULT__/correct"
                data-open-play-results-guest-contact-url-template="/open-play-results/__RESULT__/players/__PLAYER__/guest-contact"
                data-results-role="${role}"
                data-open-play-results-staff-add-cutoff-minutes="60"
                data-open-play-results-guest-contact-cutoff-minutes="60"
                data-open-play-results-write-disabled="${writeDisabled}"
                data-open-play-results-read-only-message="">
                <div class="bookings-view-panel" id="courtMonthView"></div>
                <div class="bookings-view-panel" id="courtWeekView"></div>
            </div>`
        : '';
    const html = `<!doctype html>
        <html>
            <head><meta name="csrf-token" content="test-token"></head>
            <body>
                <main>
                    <div class="admin-bookings-page">
                        ${workspaceMarkup}
                        <div class="court-block-modal-overlay" id="courtBlockModal">
                            <section class="court-block-modal" role="dialog" aria-modal="true">
                                <div id="courtBlockDetailsPanel">
                                    <div class="court-block-record-results-row">
                                        <button type="button" id="courtBlockRecordResultsOpen"
                                            data-court-block-id="11" aria-label="Record Results">Record Results</button>
                                    </div>
                                    <div class="court-block-modal-actions">
                                        <button type="button" class="court-block-secondary" id="courtBlockDetailsClose">Close</button>
                                        <button type="button" class="court-block-primary" id="courtBlockResultsOpen"
                                            data-court-block-id="11">Results</button>
                                        <button type="button" class="court-block-secondary" id="courtBlockEditOpen">Edit event</button>
                                        <button type="button" class="court-block-danger" id="courtBlockDelete">Delete event</button>
                                    </div>
                                    <ol id="courtBlockPlayersList"><li>Player</li></ol>
                                </div>
                            </section>
                        </div>
                        <div class="open-play-results-overlay" data-open-play-results-overlay hidden>
                            <section class="open-play-results-dialog" role="dialog" aria-modal="true"
                                aria-labelledby="openPlayResultsTitle" tabindex="-1">
                                <header class="open-play-results-header">
                                    <h2 id="openPlayResultsTitle" data-results-title>Results</h2>
                                    <p data-results-meta></p>
                                    <button type="button" data-results-open-add-player aria-haspopup="dialog"
                                        aria-controls="openPlayAddPlayerDialog" hidden>Add Player</button>
                                </header>
                                <p data-results-read-only hidden></p>
                                <p data-results-review hidden></p>
                                <p data-results-add-cutoff-note role="status" hidden></p>
                                <p data-results-message></p>
                                <div data-results-players></div>
                                <div data-add-player-overlay hidden>
                                    <section id="openPlayAddPlayerDialog" role="dialog" aria-modal="true" tabindex="-1">
                                        <button type="button" data-add-player-close>Close Add Player</button>
                                        <p data-results-add-cutoff-note role="status" hidden></p>
                                        <div role="tablist">
                                            <button type="button" role="tab" data-add-player-tab="member" aria-selected="true">Member</button>
                                            <button type="button" role="tab" data-add-player-tab="guest" aria-selected="false" tabindex="-1">Guest</button>
                                        </div>
                                        <section role="tabpanel" data-add-player-panel="member">
                                            <form data-results-member-search>
                                                <input type="search" name="q">
                                                <button type="submit">Search</button>
                                            </form>
                                            <div data-results-member-options>
                                                <button type="button" data-add-member="44" aria-label="Add player Test Member">Add player</button>
                                            </div>
                                        </section>
                                        <section role="tabpanel" data-add-player-panel="guest" hidden>
                                            <form data-results-guest-form>
                                                <input type="text" name="name" maxlength="100" required>
                                                <input type="email" name="email" maxlength="255" required>
                                                <input type="tel" name="phone" maxlength="20"
                                                    pattern="\\+?[0-9\\s().-]{7,20}">
                                                <button type="submit">Add guest</button>
                                            </form>
                                        </section>
                                    </section>
                                </div>
                                <section data-results-ties hidden><div data-results-tie-groups></div></section>
                                <section data-results-correction hidden>
                                    <textarea name="correction_reason"></textarea>
                                    <p data-correction-error hidden></p>
                                </section>
                                <section data-results-finalize-confirm hidden>
                                    <ul data-results-finalize-summary></ul>
                                </section>
                                <p data-results-finalize-hint></p>
                                <footer class="court-block-modal-actions">
                                    <button type="button" class="court-block-secondary open-play-results-close" data-results-close>Close</button>
                                    <button type="button" data-results-save>Save draft</button>
                                    <button type="button" data-results-finalize>Finalize</button>
                                    <button type="button" data-results-submit-correction hidden>Submit correction</button>
                                    <button type="button" data-results-correct hidden>Correct</button>
                                </footer>
                            </section>
                        </div>
                        <div class="open-play-standings-overlay" data-open-play-standings-overlay hidden>
                            <section role="dialog" aria-modal="true" aria-labelledby="openPlayStandingsTitle" tabindex="-1">
                                <h2 id="openPlayStandingsTitle" data-standings-title></h2>
                                <p data-standings-meta></p>
                                <span data-standings-finalized></span>
                                <p data-standings-empty hidden>No players were recorded for this open play.</p>
                                <section data-standings-ranked-section>
                                    <div role="region" tabindex="0" aria-label="Ranked leaderboard table">
                                        <table><tbody data-standings-ranked></tbody></table>
                                    </div>
                                </section>
                                <section data-standings-also-section hidden>
                                    <div role="region" tabindex="0" aria-label="Also played table">
                                        <table><tbody data-standings-also></tbody></table>
                                    </div>
                                </section>
                                <button type="button" data-standings-close>Close</button>
                            </section>
                        </div>
                    </div>
                </main>
            </body>
        </html>`;
    const dom = new JSDOM(html, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.example/bookings',
    });
    const { window } = dom;
    const intervals = new Map();
    let intervalId = 0;
    const errors = [];
    const fetchCalls = [];
    const toastCalls = [];
    window.setInterval = (callback, delay) => {
        intervalId += 1;
        intervals.set(intervalId, { callback, delay });
        return intervalId;
    };
    window.clearInterval = (id) => intervals.delete(id);
    window.addEventListener('error', (event) => errors.push(event.error || event.message));
    window.fetch = async (url) => {
        fetchCalls.push(url);
        if (url === '/open-play-results/21/players/1/guest-contact') {
            return {
                ok: true,
                status: 200,
                json: async () => ({ contact: { email: 'guest@example.test', phone: '+639171234567' } }),
            };
        }
        if (url.startsWith('/open-play-results/members?')) {
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    members: [{ user_id: 44, name: 'Craig Frenan S.', skill_level: 'beginner' }],
                }),
            };
        }
        const result = {
            id: 21,
            court_block_id: 11,
            open_play_title: 'Open Play Today',
            open_play_date: '2026-12-02',
            start_time: '14:00:00',
            end_time: '17:00:00',
            court_label: 'Court A',
            tokens_per_win: 1,
            podiums_per_level: 1,
            minimum_tokens_for_placement: 0,
            status,
            finalized_at: status === 'finalized' ? serverNow : null,
            server_now: serverNow,
            level_order: ['beginner', 'intermediate', 'advanced', 'competitive'],
            live_standings: { players: [], unresolved_ties: [] },
            needs_manual_review: false,
            players: [{
                id: 1,
                player_type: 'guest',
                display_name: 'Test Player',
                payment_status: 'paid',
                is_active: true,
                wins: 2,
                losses: 1,
                adjustments: [],
            }],
        };
        if (url === '/open-play-results/11') {
            return {
                ok: true,
                status: 200,
                json: async () => ({
                    result,
                    is_preview: status === null,
                    write_disabled: writeDisabled,
                    read_only_message: writeDisabled
                        ? 'Admin view-as is read-only. Switch back to your admin view to record results.'
                        : null,
                }),
            };
        }
        assert.equal(url, '/open-play-results/21');
        return {
            ok: true,
            status: 200,
            json: async () => ({
                result: {
                    ...result,
                    leaderboard: leaderboardOverride || {
                        ranked: [{
                            id: 1,
                            display_name: 'Test Player',
                            player_type: 'guest',
                            is_member_at_entry: false,
                            is_active: true,
                            placement: 1,
                            effective_tokens: 2,
                            wins: 2,
                            losses: 1,
                        }],
                        also_played: [],
                    },
                },
            }),
        };
    };
    window.showToast = (message, type) => {
        toastCalls.push({ message, type });
        let container = window.document.querySelector('.toast-container');
        if (!container) {
            container = window.document.createElement('div');
            container.className = 'toast-container';
            window.document.body.append(container);
        }
        const toast = window.document.createElement('div');
        toast.className = `toast toast-${type}`;
        const toastMessage = window.document.createElement('span');
        toastMessage.className = 'toast-message';
        toastMessage.textContent = message;
        toast.append(toastMessage);
        container.append(toast);
        return toast;
    };
    window.eval(script);

    return {
        dom,
        window,
        intervals,
        errors,
        fetchCalls,
        fetch: window.fetch,
        toastCalls,
        resultsButton: window.document.getElementById('courtBlockResultsOpen'),
        addPlayerButton: window.document.getElementById('courtBlockRecordResultsOpen'),
        resultsOverlay: window.document.querySelector('[data-open-play-results-overlay]'),
        standingsOverlay: window.document.querySelector('[data-open-play-standings-overlay]'),
        workspace: window.document.getElementById('bookingsWorkspace'),
    };
}

async function clickButton(page, button) {
    if (page.workspace) assert.equal(page.workspace.contains(button), false);
    assert.equal(button.closest('#courtBlockModal') !== null, true);
    const event = new page.window.MouseEvent('click', { bubbles: true, cancelable: true });
    let bubbledToWindow = false;
    page.window.addEventListener('click', () => { bubbledToWindow = true; }, { once: true });
    button.dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(bubbledToWindow, false);
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    return page;
}

async function clickModalButton(page, button) {
    button.dispatchEvent(new page.window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    return page;
}

test('real Results click gates the editor and opens standings only for finalized plays', async (t) => {
    const scenarios = [
        {
            name: 'future',
            serverNow: '2026-12-02T13:00:00+08:00',
            status: 'draft',
            toast: /^Open play starts in /,
            toastType: 'success',
            opensStandings: false,
        },
        {
            name: 'running',
            serverNow: '2026-12-02T15:00:00+08:00',
            status: 'draft',
            toast: 'Open play is in progress. Results can be finalized after it ends.',
            toastType: 'warning',
            opensStandings: false,
        },
        {
            name: 'ended',
            serverNow: '2026-12-02T18:00:00+08:00',
            status: 'draft',
            toast: 'This open play has ended and is not finalized yet.',
            toastType: 'danger',
            opensStandings: false,
        },
        {
            name: 'ended without a result record',
            serverNow: '2026-12-02T18:00:00+08:00',
            status: null,
            toast: 'This open play has ended and is not finalized yet.',
            toastType: 'danger',
            opensStandings: false,
        },
        {
            name: 'finalized',
            serverNow: '2026-12-02T18:00:00+08:00',
            status: 'finalized',
            toast: null,
            toastType: null,
            opensStandings: true,
        },
    ];

    for (const scenario of scenarios) {
        await t.test(scenario.name, async () => {
            const page = createPage(scenario);
            try {
                await clickButton(page, page.resultsButton);
                assert.equal(page.resultsOverlay.hidden, true);
                assert.equal(page.standingsOverlay.hidden, !scenario.opensStandings);
                assert.deepEqual(page.errors, []);
                if (scenario.toast instanceof RegExp) {
                    assert.match(
                        page.window.document.querySelector('.toast-message')?.textContent || '',
                        scenario.toast,
                    );
                    assert.equal(page.toastCalls[0]?.type, scenario.toastType);
                } else if (scenario.toast) {
                    assert.equal(
                        page.window.document.querySelector('.toast-message')?.textContent,
                        scenario.toast,
                    );
                    assert.deepEqual(page.toastCalls, [{
                        message: scenario.toast,
                        type: scenario.toastType,
                    }]);
                } else {
                    assert.equal(page.window.document.querySelector('.toast-container'), null);
                    assert.deepEqual(page.toastCalls, []);
                }
                if (scenario.status === 'finalized') {
                    assert.deepEqual(page.fetchCalls, ['/open-play-results/11', '/open-play-results/21']);
                    assert.equal(
                        page.standingsOverlay.querySelector('[data-standings-title]').textContent,
                        'Open Play Today',
                    );
                    assert.equal(
                        page.standingsOverlay.querySelector('[data-standings-meta]').textContent,
                        'Wed, Dec 2, 2026 · 2:00 PM - 5:00 PM · Court A',
                    );
                    assert.equal(page.standingsOverlay.querySelector('[data-standings-ranked] td').textContent, '🏆1st');
                    page.standingsOverlay.querySelector('[data-standings-close]').click();
                    assert.equal(page.standingsOverlay.hidden, true);
                    assert.equal(page.window.document.activeElement, page.resultsButton);
                } else {
                    assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);
                }
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('Record Results opens the editor for running, ended, and finalized plays', async (t) => {
    const scenarios = [
        { name: 'running', serverNow: '2026-12-02T15:00:00+08:00', status: 'draft' },
        { name: 'ended', serverNow: '2026-12-02T18:00:00+08:00', status: 'draft' },
        { name: 'finalized', serverNow: '2026-12-02T18:00:00+08:00', status: 'finalized' },
    ];
    for (const scenario of scenarios) {
        await t.test(scenario.name, async () => {
            const page = createPage(scenario);
            try {
                await clickButton(page, page.addPlayerButton);
                assert.equal(page.addPlayerButton.textContent.trim(), 'Record Results');
                assert.equal(page.addPlayerButton.getAttribute('aria-label'), 'Record Results');
                assert.equal(page.resultsOverlay.hidden, false);
                assert.equal(page.standingsOverlay.hidden, true);
                const dialog = page.resultsOverlay.querySelector('[role="dialog"]');
                const header = dialog.querySelector('header');
                assert.equal(dialog.getAttribute('aria-labelledby'), 'openPlayResultsTitle');
                assert.equal(page.window.document.activeElement, dialog);
                assert.equal(header.querySelector('[data-results-close]'), null);
                assert.ok(header.querySelector('[data-results-open-add-player]'));
                const footerClose = dialog.querySelector('footer [data-results-close]');
                assert.ok(footerClose.classList.contains('open-play-results-close'));
                assert.ok(footerClose.classList.contains('court-block-secondary'));
                assert.equal(
                    page.resultsOverlay.querySelector('[data-results-meta]').textContent,
                    'Wed, Dec 2, 2026 · 2:00 PM - 5:00 PM · Court A',
                );
                assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);
                assert.deepEqual(page.errors, []);
                await clickModalButton(page, footerClose);
                assert.equal(page.resultsOverlay.hidden, true);
                assert.equal(page.window.document.activeElement, page.addPlayerButton);
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('attendance column stays synced with the expanded checkbox and is read-only when finalized or view-as', async (t) => {
    const editablePage = createPage({
        serverNow: '2026-12-02T12:00:00+08:00',
        status: 'draft',
    });
    try {
        await clickButton(editablePage, editablePage.addPlayerButton);
        const table = editablePage.resultsOverlay.querySelector('.open-play-results-roster-table');
        assert.deepEqual(
            Array.from(table.querySelectorAll('thead th')).map((header) => header.textContent),
            ['Rank', 'Name', 'Wins', 'Losses', 'Attendance'],
        );
        assert.equal(table.classList.contains('data-table'), true);
        assert.deepEqual(
            Array.from(table.querySelectorAll('thead th.col-num')).map((header) => header.textContent),
            ['Wins', 'Losses', 'Attendance'],
        );
        let group = table.querySelector('[data-result-player]');
        let attendance = group.querySelector('[data-attendance-toggle]');
        assert.equal(attendance.checked, true);
        assert.equal(attendance.getAttribute('aria-label'), 'Test Player: Present');
        assert.equal(group.querySelector('[data-attendance-state]').textContent, 'Present');

        await clickModalButton(editablePage, group.querySelector('[data-expand-player]'));
        group = editablePage.resultsOverlay.querySelector('[data-result-player]');
        attendance = group.querySelector('[data-attendance-toggle]');
        const expandedCheckbox = group.querySelector('[data-player-field="active"]');
        assert.equal(expandedCheckbox.checked, true);
        expandedCheckbox.checked = false;
        expandedCheckbox.dispatchEvent(new editablePage.window.Event('input', { bubbles: true }));
        assert.equal(attendance.checked, false);
        assert.equal(attendance.getAttribute('aria-label'), 'Test Player: Absent');
        assert.equal(group.querySelector('[data-attendance-state]').textContent, 'Absent');
        assert.equal(group.querySelector('[data-live-placement]').textContent, '-');

        attendance.checked = true;
        attendance.dispatchEvent(new editablePage.window.Event('input', { bubbles: true }));
        assert.equal(expandedCheckbox.checked, true);
        assert.equal(group.querySelector('[data-attendance-state]').textContent, 'Present');
        assert.equal(group.querySelector('[data-live-placement]').textContent, '1');
    } finally {
        editablePage.intervals.forEach((_, id) => editablePage.window.clearInterval(id));
        editablePage.dom.window.close();
    }

    for (const scenario of [
        { name: 'finalized', status: 'finalized', writeDisabled: false },
        { name: 'view-as admin', status: 'draft', writeDisabled: true },
    ]) {
        await t.test(scenario.name, async () => {
            const page = createPage({
                serverNow: '2026-12-02T12:00:00+08:00',
                ...scenario,
            });
            try {
                await clickButton(page, page.addPlayerButton);
                const group = page.resultsOverlay.querySelector('[data-result-player]');
                assert.equal(group.querySelector('[data-attendance-toggle]').disabled, true);
                await clickModalButton(page, group.querySelector('[data-expand-player]'));
                assert.equal(group.querySelector('[data-player-field="active"]').disabled, true);
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('staff add controls close at 61, 60, and 59 minutes before start using server time', async (t) => {
    const scenarios = [
        { name: '61 minutes', serverNow: '2026-12-02T12:59:00+08:00', closed: false },
        { name: '60 minutes', serverNow: '2026-12-02T13:00:00+08:00', closed: true },
        { name: '59 minutes', serverNow: '2026-12-02T13:01:00+08:00', closed: true },
    ];
    for (const scenario of scenarios) {
        await t.test(scenario.name, async () => {
            const page = createPage({ ...scenario, status: 'draft' });
            try {
                await clickButton(page, page.addPlayerButton);
                const addPlayerTrigger = page.resultsOverlay.querySelector('[data-results-open-add-player]');
                if (!scenario.closed) await clickModalButton(page, addPlayerTrigger);
                const searchForm = page.resultsOverlay.querySelector('[data-results-member-search]');
                const guestForm = page.resultsOverlay.querySelector('[data-results-guest-form]');
                const controls = [
                    searchForm.querySelector('input'),
                    searchForm.querySelector('button'),
                    page.resultsOverlay.querySelector('[data-add-member]'),
                    ...guestForm.querySelectorAll('input'),
                    guestForm.querySelector('button'),
                ];
                assert.deepEqual(controls.map((control) => control.disabled), controls.map(() => scenario.closed));
                assert.equal(addPlayerTrigger.disabled, scenario.closed);
                const note = page.resultsOverlay.querySelector('[data-results-add-cutoff-note]');
                assert.equal(note.hidden, !scenario.closed);
                if (scenario.closed) {
                    assert.equal(note.textContent, 'Adding players closed 1 hour before the start (1:00 PM).');
                }
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('staff add controls lock while the editor remains open', async () => {
    const page = createPage({
        serverNow: '2026-12-02T12:59:00+08:00',
        status: 'draft',
    });
    try {
        await clickButton(page, page.addPlayerButton);
        await clickModalButton(page, page.resultsOverlay.querySelector('[data-results-open-add-player]'));
        const searchField = page.resultsOverlay.querySelector('[data-results-member-search] input');
        const note = page.resultsOverlay.querySelector('[data-add-player-overlay] [data-results-add-cutoff-note]');
        assert.equal(searchField.disabled, false);
        const performanceBase = page.window.performance.now();
        Object.defineProperty(page.window.performance, 'now', {
            configurable: true,
            value: () => performanceBase + 60_000,
        });
        const cutoffTimer = Array.from(page.intervals.values()).find(({ delay }) => delay === 1000);
        assert.ok(cutoffTimer);
        cutoffTimer.callback();
        assert.equal(searchField.disabled, true);
        assert.equal(note.hidden, false);
    } finally {
        page.intervals.forEach((_, id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});

test('owner and admin add controls stay enabled after the staff cutoff', async (t) => {
    for (const role of ['owner', 'admin']) {
        await t.test(role, async () => {
            const page = createPage({
                serverNow: '2026-12-02T14:01:00+08:00',
                status: 'draft',
                role,
            });
            try {
                await clickButton(page, page.addPlayerButton);
                await clickModalButton(page, page.resultsOverlay.querySelector('[data-results-open-add-player]'));
                assert.equal(page.resultsOverlay.querySelector('[data-results-member-search] input').disabled, false);
                assert.equal(page.resultsOverlay.querySelector('[data-results-guest-form] input').disabled, false);
                assert.equal(page.resultsOverlay.querySelector('[data-results-add-cutoff-note]').hidden, true);
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('member search results use the Add player label and accessible name', async () => {
    const page = createPage({
        serverNow: '2026-12-02T12:00:00+08:00',
        status: 'draft',
    });
    try {
        await clickButton(page, page.addPlayerButton);
        await clickModalButton(page, page.resultsOverlay.querySelector('[data-results-open-add-player]'));
        const searchForm = page.resultsOverlay.querySelector('[data-results-member-search]');
        searchForm.querySelector('input').value = 'Craig';
        searchForm.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
        await new Promise((resolve) => setImmediate(resolve));
        await new Promise((resolve) => setImmediate(resolve));
        const addButton = page.resultsOverlay.querySelector('[data-add-member]');
        assert.equal(addButton.textContent, 'Add player');
        assert.equal(addButton.getAttribute('aria-label'), 'Add player Craig Frenan S.');
    } finally {
        page.intervals.forEach((_, id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});

test('guest form requires a name and valid email, allows optional phone, and shows all roster columns', async () => {
    const page = createPage({
        serverNow: '2026-12-02T12:00:00+08:00',
        status: 'draft',
    });
    const currentResult = {
        id: 21,
        court_block_id: 11,
        open_play_title: 'Open Play Today',
        open_play_date: '2026-12-02',
        start_time: '14:00:00',
        end_time: '17:00:00',
        court_label: 'Court A',
        tokens_per_win: 1,
        podiums_per_level: 1,
        minimum_tokens_for_placement: 0,
        status: 'draft',
        finalized_at: null,
        server_now: '2026-12-02T12:00:00+08:00',
        level_order: ['beginner', 'intermediate', 'advanced', 'competitive'],
        live_standings: { players: [], unresolved_ties: [] },
        needs_manual_review: false,
        players: [{
            id: 1,
            user_id: 44,
            player_type: 'account',
            display_name: 'Existing member',
            payment_status: 'paid',
            is_active: true,
            wins: 0,
            losses: 0,
            adjustments: [],
        }],
    };
    const response = (body) => ({
        ok: true,
        status: 200,
        json: async () => body,
    });
    try {
        await clickButton(page, page.addPlayerButton);
        const table = page.resultsOverlay.querySelector('[data-results-players] table');
        assert.deepEqual(
            Array.from(table.querySelectorAll('thead th'), (cell) => cell.textContent),
            ['Rank', 'Name', 'Wins', 'Losses', 'Attendance'],
        );
        await clickModalButton(page, page.resultsOverlay.querySelector('[data-results-open-add-player]'));
        await clickModalButton(page, page.resultsOverlay.querySelector('[data-add-player-tab="guest"]'));

        const form = page.resultsOverlay.querySelector('[data-results-guest-form]');
        const name = form.querySelector('[name="name"]');
        const email = form.querySelector('[name="email"]');
        const phone = form.querySelector('[name="phone"]');
        assert.equal(name.required, true);
        assert.equal(email.required, true);
        assert.equal(email.type, 'email');
        assert.equal(phone.required, false);
        assert.deepEqual(Array.from(form.querySelectorAll('input'), (field) => field.name), ['name', 'email', 'phone']);

        form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
        assert.equal(form.querySelector('[name="name"] + [data-results-field-error]')?.textContent, 'Enter a guest name from 1 to 100 characters.');
        assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);

        name.value = 'Walk-in guest';
        form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
        assert.equal(email.parentElement.querySelector('[data-results-field-error]')?.textContent, 'Enter a valid email address.');
        assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);

        email.value = 'not-an-email';
        form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
        assert.equal(email.parentElement.querySelector('[data-results-field-error]')?.textContent, 'Enter a valid email address.');
        assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);

        page.window.fetch = async (url, options = {}) => {
            page.fetchCalls.push(url);
            if (url === '/open-play-results/21/draft') return response({ result: currentResult });
            if (url === '/open-play-results/21/guests') {
                const requestBody = JSON.parse(options.body);
                assert.deepEqual(requestBody, {
                    name: 'Walk-in guest',
                    email: 'walk-in@example.test',
                    phone: null,
                });
                currentResult.players.push({
                    id: 2,
                    player_type: 'guest',
                    display_name: requestBody.name,
                    payment_status: null,
                    is_active: true,
                    wins: 0,
                    losses: 0,
                    adjustments: [],
                });
                return {
                    ok: true,
                    status: 201,
                    json: async () => ({
                        participants: [
                            { name: 'Existing member', status: 'Paid' },
                            { name: 'Walk-in guest', status: 'Walk-in' },
                        ],
                        participant_count: 2,
                    }),
                };
            }
            if (url === '/open-play-results/11') {
                return response({ result: currentResult, is_preview: false, write_disabled: false });
            }
            throw new Error(`Unexpected request: ${url}`);
        };
        let calendarUpdate = null;
        page.workspace.addEventListener('open-play-participants-updated', (event) => {
            calendarUpdate = event.detail;
        });
        email.value = 'walk-in@example.test';
        form.dispatchEvent(new page.window.Event('submit', { bubbles: true, cancelable: true }));
        await new Promise((resolve) => setImmediate(resolve));
        await new Promise((resolve) => setImmediate(resolve));
        await new Promise((resolve) => setImmediate(resolve));

        assert.equal(page.resultsOverlay.querySelectorAll('[data-result-player]').length, 2);
        assert.match(page.resultsOverlay.querySelector('[data-results-players]').textContent, /Walk-in guest/);
        assert.equal(calendarUpdate.participantCount, 2);
        assert.deepEqual(calendarUpdate.participants.map((participant) => participant.name), [
            'Existing member',
            'Walk-in guest',
        ]);
        assert.deepEqual(page.errors, []);
    } finally {
        page.intervals.forEach((_, id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});

test('a hidden Add Player button is ignored', async () => {
    const page = createPage({
        serverNow: '2026-12-02T15:00:00+08:00',
        status: 'draft',
    });
    try {
        page.addPlayerButton.hidden = true;
        const event = new page.window.MouseEvent('click', { bubbles: true, cancelable: true });
        page.addPlayerButton.dispatchEvent(event);
        assert.equal(event.defaultPrevented, false);
        assert.equal(page.resultsOverlay.hidden, true);
        assert.deepEqual(page.fetchCalls, []);
    } finally {
        page.dom.window.close();
    }
});

test('roster table expands guest details and locks contacts at the cutoff while requests are busy', async () => {
    const page = createPage({
        serverNow: '2026-12-02T13:00:00+08:00',
        status: 'draft',
    });
    let releaseContactRequest;
    try {
        await clickButton(page, page.addPlayerButton);
        const table = page.resultsOverlay.querySelector('[data-results-players] table');
        assert.deepEqual(
            Array.from(table.querySelectorAll('thead th'), (cell) => cell.textContent),
            ['Rank', 'Name', 'Wins', 'Losses', 'Attendance'],
        );

        page.window.fetch = async (url, options) => {
            if (url.endsWith('/players/1/guest-contact')) {
                return new Promise((resolve) => {
                    releaseContactRequest = () => resolve({
                        ok: true,
                        status: 200,
                        json: async () => ({ contact: { email: 'guest@example.test', phone: '+639171234567' } }),
                    });
                });
            }
            return page.fetch(url, options);
        };

        const nameToggle = page.resultsOverlay.querySelector('[data-expand-player]');
        nameToggle.dispatchEvent(new page.window.MouseEvent('click', { bubbles: true }));
        await new Promise((resolve) => setImmediate(resolve));
        const dialog = page.resultsOverlay.querySelector('[role="dialog"]');
        assert.equal(dialog.getAttribute('aria-busy'), 'true');
        assert.equal(Array.from(dialog.querySelectorAll('button')).every((button) => button.disabled), true);

        releaseContactRequest();
        await new Promise((resolve) => setImmediate(resolve));
        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(dialog.hasAttribute('aria-busy'), false);

        const expandedRow = page.resultsOverlay.querySelector('.open-play-results-expanded-row');
        assert.equal(expandedRow.hidden, false);
        assert.equal(expandedRow.querySelector('[data-player-field="display_name"]').disabled, false);
        assert.equal(expandedRow.querySelector('[data-score-adjust="wins"]').disabled, false);
        assert.equal(expandedRow.querySelector('[data-score-adjust="losses"]').disabled, false);
        const contactFields = expandedRow.querySelectorAll('[data-guest-contact-field]');
        assert.equal(contactFields.length, 2);
        assert.deepEqual(Array.from(contactFields, (field) => field.disabled), [true, true]);
        assert.equal(
            expandedRow.querySelector('[data-guest-contact-lock-note]').textContent,
            'Contact details are locked 1 hour before the start (1:00 PM).',
        );
    } finally {
        page.intervals.forEach((_, id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});

test('Add Player keeps admin Switch access read-only', async () => {
    const page = createPage({
        serverNow: '2026-12-02T18:00:00+08:00',
        status: 'draft',
        writeDisabled: true,
    });
    try {
        await clickButton(page, page.addPlayerButton);
        const banner = page.resultsOverlay.querySelector('[data-results-read-only]');
        assert.equal(page.resultsOverlay.hidden, false);
        assert.equal(banner.hidden, false);
        assert.equal(
            banner.textContent,
            'Admin view-as is read-only. Switch back to your admin view to record results.',
        );
        assert.equal(page.resultsOverlay.querySelector('[data-results-save]').hidden, true);
    } finally {
        page.dom.window.close();
    }
});

test('future countdown updates every second and stops when its toast is dismissed', async () => {
    const page = createPage({
        serverNow: '2026-12-02T13:00:00+08:00',
        status: 'draft',
    });
    try {
        await clickButton(page, page.resultsButton);
        const toastMessage = page.window.document.querySelector('.toast-message');
        const countdown = Array.from(page.intervals.entries()).find(([, timer]) => timer.delay === 1000);
        assert.ok(countdown);
        const [timerId, timer] = countdown;
        const firstText = toastMessage.textContent;
        const initialNow = page.window.performance.now();
        Object.defineProperty(page.window.performance, 'now', {
            configurable: true,
            value: () => initialNow + 4000,
        });
        timer.callback();
        assert.notEqual(toastMessage.textContent, firstText);
        page.window.document.querySelector('.toast').classList.add('toast-out');
        await new Promise((resolve) => page.window.setTimeout(resolve, 0));
        assert.equal(page.intervals.has(timerId), false);
    } finally {
        page.intervals.forEach((_, id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});

test('leaderboard safely renders promoted members and players without placement', async () => {
    const page = createPage({
        serverNow: '2026-12-02T18:00:00+08:00',
        status: 'finalized',
        leaderboardOverride: {
            ranked: [{
                id: 2,
                display_name: '<img src=x onerror=alert(1)>',
                player_type: 'account',
                is_member_at_entry: true,
                is_active: true,
                placement: 1,
                effective_tokens: 8,
                wins: 8,
                losses: 1,
                level_before: 'beginner',
                level_after: 'intermediate',
            }],
            also_played: [{
                id: 3,
                display_name: 'Guest Zero',
                player_type: 'guest',
                is_member_at_entry: false,
                is_active: true,
                placement: null,
                effective_tokens: 0,
                wins: 0,
                losses: 2,
            }],
        },
    });
    try {
        await clickButton(page, page.resultsButton);
        const dialog = page.standingsOverlay;
        assert.equal(dialog.querySelector('img'), null);
        assert.equal(dialog.querySelector('[data-standings-ranked]').textContent.includes('<img src=x onerror=alert(1)>'), true);
        assert.equal(dialog.querySelector('[data-standings-ranked]').textContent.includes('Member'), true);
        assert.equal(dialog.querySelector('[data-standings-ranked]').textContent.includes('Promoted to Intermediate'), true);
        assert.equal(dialog.querySelector('[data-standings-also]').textContent.includes('No placement'), true);
        assert.equal(dialog.querySelector('[data-standings-also]').textContent.includes('Guest'), true);
    } finally {
        page.dom.window.close();
    }
});

test('leaderboard has a clear empty state', async () => {
    const page = createPage({
        serverNow: '2026-12-02T18:00:00+08:00',
        status: 'finalized',
        leaderboardOverride: { ranked: [], also_played: [] },
    });
    try {
        await clickButton(page, page.resultsButton);
        assert.equal(page.standingsOverlay.querySelector('[data-standings-empty]').hidden, false);
        assert.equal(
            page.standingsOverlay.querySelector('[data-standings-empty]').textContent.trim(),
            'No players were recorded for this open play.',
        );
    } finally {
        page.dom.window.close();
    }
});

test('Escape closes the leaderboard and restores focus to Results', async () => {
    const page = createPage({
        serverNow: '2026-12-02T18:00:00+08:00',
        status: 'finalized',
    });
    try {
        await clickButton(page, page.resultsButton);
        const event = new page.window.KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        });
        page.standingsOverlay.querySelector('[role="dialog"]').dispatchEvent(event);
        assert.equal(event.defaultPrevented, true);
        assert.equal(page.standingsOverlay.hidden, true);
        assert.equal(page.window.document.activeElement, page.resultsButton);
    } finally {
        page.dom.window.close();
    }
});

test('an absent bookings workspace does not prevent the modal listener from initializing', async () => {
    const page = createPage({
        serverNow: '2026-12-02T15:00:00+08:00',
        status: 'draft',
        includeWorkspace: false,
    });
    try {
        assert.equal(page.workspace, null);
        assert.equal(page.errors.length, 0);
        page.resultsOverlay.hidden = false;
        page.resultsOverlay.dispatchEvent(new page.window.KeyboardEvent('keydown', {
            key: 'Escape',
            bubbles: true,
            cancelable: true,
        }));
        assert.equal(page.resultsOverlay.hidden, true);
    } finally {
        page.dom.window.close();
    }
});
