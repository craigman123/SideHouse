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
                data-results-role="staff"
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
                                            data-court-block-id="11">Record results</button>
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
                                    <button type="button" data-results-close>Close</button>
                                </header>
                                <p data-results-read-only hidden></p>
                                <p data-results-review hidden></p>
                                <p data-results-message></p>
                                <div data-results-players></div>
                                <section class="open-play-results-tools"></section>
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
                                    <button type="button" data-results-close>Close</button>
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
        toastCalls,
        resultsButton: window.document.getElementById('courtBlockResultsOpen'),
        recordResultsButton: window.document.getElementById('courtBlockRecordResultsOpen'),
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

test('Record results opens the editor for running, ended, and finalized plays', async (t) => {
    const scenarios = [
        { name: 'running', serverNow: '2026-12-02T15:00:00+08:00', status: 'draft' },
        { name: 'ended', serverNow: '2026-12-02T18:00:00+08:00', status: 'draft' },
        { name: 'finalized', serverNow: '2026-12-02T18:00:00+08:00', status: 'finalized' },
    ];
    for (const scenario of scenarios) {
        await t.test(scenario.name, async () => {
            const page = createPage(scenario);
            try {
                await clickButton(page, page.recordResultsButton);
                assert.equal(page.resultsOverlay.hidden, false);
                assert.equal(page.standingsOverlay.hidden, true);
                assert.equal(
                    page.resultsOverlay.querySelector('[data-results-meta]').textContent,
                    'Wed, Dec 2, 2026 · 2:00 PM - 5:00 PM · Court A',
                );
                assert.deepEqual(page.fetchCalls, ['/open-play-results/11']);
                assert.deepEqual(page.errors, []);
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
    }
});

test('a hidden Record results button is ignored', async () => {
    const page = createPage({
        serverNow: '2026-12-02T15:00:00+08:00',
        status: 'draft',
    });
    try {
        page.recordResultsButton.hidden = true;
        const event = new page.window.MouseEvent('click', { bubbles: true, cancelable: true });
        page.recordResultsButton.dispatchEvent(event);
        assert.equal(event.defaultPrevented, false);
        assert.equal(page.resultsOverlay.hidden, true);
        assert.deepEqual(page.fetchCalls, []);
    } finally {
        page.dom.window.close();
    }
});

test('Record results keeps admin Switch access read-only', async () => {
    const page = createPage({
        serverNow: '2026-12-02T18:00:00+08:00',
        status: 'draft',
        writeDisabled: true,
    });
    try {
        await clickButton(page, page.recordResultsButton);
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
