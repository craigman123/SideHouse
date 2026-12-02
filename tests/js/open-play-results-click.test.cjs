const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/shared/open-play-results.js', 'utf8');

function createPage({ serverNow, status, includeWorkspace = true }) {
    const showUrl = '/open-play-results/__BLOCK__';
    const workspaceMarkup = includeWorkspace
        ? `<div id="bookingsWorkspace"
                data-open-play-results-store-url-template="/open-play-results/__BLOCK__/store"
                data-open-play-results-show-url-template="${showUrl}"
                data-open-play-results-draft-url-template="/open-play-results/__RESULT__/draft"
                data-open-play-results-member-search-url="/open-play-results/members"
                data-open-play-results-account-url-template="/open-play-results/__RESULT__/players/__PLAYER__"
                data-open-play-results-guest-url-template="/open-play-results/__RESULT__/guests"
                data-open-play-results-adjustment-url-template="/open-play-results/__RESULT__/players/__PLAYER__/adjustments"
                data-open-play-results-ties-url-template="/open-play-results/__RESULT__/ties"
                data-open-play-results-finalize-url-template="/open-play-results/__RESULT__/finalize"
                data-open-play-results-correct-url-template="/open-play-results/__RESULT__/correct"
                data-results-role="staff"
                data-open-play-results-write-disabled="false"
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
    window.setInterval = (callback, delay) => {
        intervalId += 1;
        intervals.set(intervalId, { callback, delay });
        return intervalId;
    };
    window.clearInterval = (id) => intervals.delete(id);
    window.addEventListener('error', (event) => errors.push(event.error || event.message));
    window.fetch = async (url) => {
        assert.equal(url, '/open-play-results/11');
        return {
            ok: true,
            status: 200,
            json: async () => ({
                result: {
                    id: 21,
                    court_block_id: 11,
                    open_play_title: 'Open Play Today',
                    open_play_date: '2026-12-02',
                    start_time: '14:00',
                    end_time: '17:00',
                    court_label: 'Court A',
                    tokens_per_win: 1,
                    podiums_per_level: 1,
                    minimum_tokens_for_placement: 0,
                    status,
                    finalized_at: status === 'finalized' ? serverNow : null,
                    server_now: serverNow,
                    level_order: [],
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
                },
                is_preview: false,
                write_disabled: false,
            }),
        };
    };
    window.showToast = (message, type) => {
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
        resultsButton: window.document.getElementById('courtBlockResultsOpen'),
        resultsOverlay: window.document.querySelector('[data-open-play-results-overlay]'),
        workspace: window.document.getElementById('bookingsWorkspace'),
    };
}

async function clickResults(page) {
    if (page.workspace) assert.equal(page.workspace.contains(page.resultsButton), false);
    assert.equal(page.resultsButton.closest('#courtBlockModal') !== null, true);
    const event = new page.window.MouseEvent('click', { bubbles: true, cancelable: true });
    let bubbledToWindow = false;
    page.window.addEventListener('click', () => { bubbledToWindow = true; }, { once: true });
    page.resultsButton.dispatchEvent(event);
    assert.equal(event.defaultPrevented, true);
    assert.equal(bubbledToWindow, false);
    await new Promise((resolve) => setImmediate(resolve));
    await new Promise((resolve) => setImmediate(resolve));
    return page;
}

test('real modal click opens Results for running, ended, and finalized plays, but not future plays', async (t) => {
    const scenarios = [
        {
            name: 'future',
            serverNow: '2026-12-02T13:00:00+08:00',
            status: 'draft',
            toast: /^Open play starts in /,
            opens: false,
        },
        {
            name: 'running',
            serverNow: '2026-12-02T15:00:00+08:00',
            status: 'draft',
            toast: 'Open play is in progress. Results can be finalized after it ends.',
            opens: true,
        },
        {
            name: 'ended',
            serverNow: '2026-12-02T18:00:00+08:00',
            status: 'draft',
            toast: 'This open play has ended and is not finalized yet.',
            opens: true,
        },
        {
            name: 'finalized',
            serverNow: '2026-12-02T18:00:00+08:00',
            status: 'finalized',
            toast: null,
            opens: true,
        },
    ];

    for (const scenario of scenarios) {
        await t.test(scenario.name, async () => {
            const page = createPage(scenario);
            try {
                await clickResults(page);
                assert.equal(page.resultsOverlay.hidden, !scenario.opens);
                assert.deepEqual(page.errors, []);
                if (scenario.toast instanceof RegExp) {
                    assert.match(
                        page.window.document.querySelector('.toast-message')?.textContent || '',
                        scenario.toast,
                    );
                } else if (scenario.toast) {
                    assert.equal(
                        page.window.document.querySelector('.toast-message')?.textContent,
                        scenario.toast,
                    );
                } else {
                    assert.equal(page.window.document.querySelector('.toast-container'), null);
                }
                if (scenario.status === 'finalized') {
                    assert.equal(
                        page.window.document.querySelector('[data-results-message]').textContent,
                        'Finalized · read-only for staff.',
                    );
                    assert.equal(
                        page.window.document.querySelector('[data-results-players] .open-play-results-player-card h3').textContent,
                        'Test Player',
                    );
                }
            } finally {
                page.intervals.forEach((_, id) => page.window.clearInterval(id));
                page.dom.window.close();
            }
        });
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
