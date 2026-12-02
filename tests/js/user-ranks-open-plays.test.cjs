const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/admin/user-ranks.js', 'utf8');

const plays = [
    {
        id: 40,
        court_block_id: 140,
        title: 'Finalized <img src=x>',
        formatted_date: 'Wed, Dec 2, 2026',
        start_time: '8:00 AM',
        end_time: '10:00 AM',
        start_at: '2026-12-02T08:00:00+08:00',
        court_label: 'Court 1',
        players_count: 2,
        state: 'finalized',
        winner_name: 'Winner <img src=x>',
    },
    {
        id: 41,
        court_block_id: 141,
        title: 'Running play',
        formatted_date: 'Wed, Dec 2, 2026',
        start_time: '10:00 AM',
        end_time: '12:00 PM',
        start_at: '2026-12-02T10:00:00+08:00',
        court_label: 'Court 2',
        players_count: 4,
        state: 'in_progress',
        winner_name: null,
    },
    {
        id: null,
        court_block_id: 142,
        title: 'Ended play',
        formatted_date: 'Wed, Dec 2, 2026',
        start_time: '6:00 AM',
        end_time: '8:00 AM',
        start_at: '2026-12-02T06:00:00+08:00',
        court_label: 'Any court',
        players_count: 1,
        state: 'ended_not_finalized',
        winner_name: null,
    },
    {
        id: null,
        court_block_id: 143,
        title: 'Future play',
        formatted_date: 'Wed, Dec 2, 2026',
        start_time: '11:00 AM',
        end_time: '1:00 PM',
        start_at: '2026-12-02T11:00:00+08:00',
        court_label: 'Court 3',
        players_count: 0,
        state: 'upcoming',
        winner_name: null,
    },
];

function createPage() {
    const html = `<!doctype html>
        <html>
            <head></head>
            <body>
                <main data-user-ranks
                    data-leaderboard-url="/admin/user-ranks/data"
                    data-open-play-cards-url="/admin/user-ranks/open-play-cards"
                    data-standings-url-template="/admin/user-ranks/open-plays/__RESULT__/standings"
                    data-player-url-template="/admin/user-ranks/players/__USER__"
                    data-change-level-url-template="/admin/membership-profiles/__PROFILE__/skill-level">
                    <button type="button" data-ranks-tab="leaderboard"></button>
                    <button type="button" data-ranks-tab="standings"></button>
                    <section data-ranks-panel="leaderboard">
                        <form data-leaderboard-form>
                            <input name="q">
                            <select name="level"><option value="">All levels</option></select>
                            <button type="submit">Search</button>
                        </form>
                        <p data-leaderboard-message></p>
                        <div data-leaderboard-pagination hidden>
                            <span data-leaderboard-page></span>
                            <button type="button" data-leaderboard-previous></button>
                            <button type="button" data-leaderboard-next></button>
                        </div>
                        <table><tbody data-leaderboard-rows></tbody></table>
                    </section>
                    <section data-ranks-panel="standings">
                        <div data-open-play-browser aria-busy="false">
                            <label>Filter by date<input type="date" data-open-play-date></label>
                            <button type="button" data-open-play-date-clear>Clear date</button>
                            <p data-open-play-list-message></p>
                            <div data-open-play-cards aria-label="Open plays"></div>
                            <div data-open-play-load-more-wrap hidden>
                                <button type="button" data-open-play-load-more>Load more</button>
                            </div>
                        </div>
                        <p data-standings-message></p>
                        <div data-open-play-summary hidden></div>
                        <table><tbody data-standings-rows></tbody></table>
                    </section>
                    <section data-player-detail hidden>
                        <h2 data-player-title></h2>
                        <p data-player-level></p>
                        <button type="button" data-player-close>Close</button>
                        <form data-change-level-form hidden>
                            <select name="skill_level"><option value="beginner">Beginner</option><option value="intermediate">Intermediate</option></select>
                            <textarea name="reason"></textarea>
                            <p data-change-level-message></p>
                            <button type="submit">Save</button>
                        </form>
                        <div data-player-history-pagination hidden>
                            <span data-player-history-page></span>
                            <button type="button" data-player-history-previous></button>
                            <button type="button" data-player-history-next></button>
                        </div>
                        <div data-player-open-plays-pagination hidden>
                            <span data-player-open-plays-page></span>
                            <button type="button" data-player-open-plays-previous></button>
                            <button type="button" data-player-open-plays-next></button>
                        </div>
                        <table><tbody data-player-level-rows></tbody></table>
                        <table><tbody data-player-open-play-rows></tbody></table>
                    </section>
                </main>
            </body>
        </html>`;
    const dom = new JSDOM(html, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.test/admin/user-ranks',
    });
    const { window } = dom;
    const fetchCalls = [];
    const toastCalls = [];
    const intervals = new Set();
    const realSetInterval = window.setInterval.bind(window);
    const realClearInterval = window.clearInterval.bind(window);
    let resolveStandings = null;

    window.setInterval = (callback, delay, ...args) => {
        const id = realSetInterval(callback, delay, ...args);
        intervals.add(id);
        return id;
    };
    window.clearInterval = (id) => {
        intervals.delete(id);
        realClearInterval(id);
    };
    window.showToast = (message, type) => {
        toastCalls.push({ message, type });
        const toast = window.document.createElement('div');
        toast.className = `toast toast-${type}`;
        toast.dataset.type = type;
        const text = window.document.createElement('span');
        text.className = 'toast-message';
        text.textContent = message;
        toast.append(text);
        window.document.body.append(toast);
        return toast;
    };
    window.fetch = async (url) => {
        const requestUrl = String(url);
        fetchCalls.push(requestUrl);
        if (requestUrl.includes('/data')) {
            return jsonResponse({ data: [], pagination: { current_page: 1, last_page: 1, total: 0 } });
        }
        if (requestUrl.includes('/open-play-cards')) {
            return jsonResponse({
                data: plays,
                server_now: '2026-12-02T10:00:00+08:00',
                pagination: { current_page: 1, last_page: 1, total: plays.length },
            });
        }
        if (requestUrl.includes('/standings')) {
            return new Promise((resolve) => { resolveStandings = resolve; });
        }
        throw new Error(`Unexpected request: ${requestUrl}`);
    };

    window.eval(script);
    return {
        dom,
        window,
        fetchCalls,
        toastCalls,
        intervals,
        get resolveStandings() { return resolveStandings; },
        browser: window.document.querySelector('[data-open-play-browser]'),
        cards: window.document.querySelector('[data-open-play-cards]'),
        date: window.document.querySelector('[data-open-play-date]'),
        clearDate: window.document.querySelector('[data-open-play-date-clear]'),
        loadMore: window.document.querySelector('[data-open-play-load-more]'),
        standingsRows: window.document.querySelector('[data-standings-rows]'),
    };
}

function jsonResponse(payload) {
    return {
        ok: true,
        status: 200,
        json: async () => payload,
    };
}

async function waitFor(predicate) {
    for (let attempt = 0; attempt < 30; attempt += 1) {
        if (predicate()) return;
        await new Promise((resolve) => setImmediate(resolve));
    }
    assert.fail('Timed out waiting for the User Ranks UI update.');
}

test('real open-play cards style each state and dispatch the correct toast or standings action', async () => {
    const page = createPage();
    try {
        await waitFor(() => page.cards.children.length === plays.length);
        const cardFor = (state) => page.cards.querySelector(`[data-open-play-state="${state}"]`);
        assert.ok(cardFor('finalized').classList.contains('user-ranks-open-play-card--finalized'));
        assert.ok(cardFor('in_progress').classList.contains('user-ranks-open-play-card--in-progress'));
        assert.ok(cardFor('ended_not_finalized').classList.contains('user-ranks-open-play-card--ended-not-finalized'));
        assert.ok(cardFor('upcoming').classList.contains('user-ranks-open-play-card--upcoming'));
        assert.match(cardFor('in_progress').getAttribute('aria-label'), /In progress/);
        assert.equal(cardFor('in_progress').getAttribute('aria-pressed'), 'false');
        assert.equal(cardFor('finalized').querySelector('img'), null);
        assert.match(cardFor('finalized').textContent, /Winner: Winner <img src=x>/);

        cardFor('in_progress').click();
        assert.deepEqual(page.toastCalls.at(-1), {
            message: 'Open play is in progress. Results can be finalized after it ends.',
            type: 'warning',
        });
        cardFor('ended_not_finalized').click();
        assert.deepEqual(page.toastCalls.at(-1), {
            message: 'This open play has ended and is not finalized yet.',
            type: 'danger',
        });
        assert.equal(page.fetchCalls.filter((url) => url.includes('/standings')).length, 0);

        cardFor('upcoming').click();
        assert.equal(page.toastCalls.at(-1).type, 'success');
        assert.match(page.toastCalls.at(-1).message, /^Open play starts in /);
        const countdownToast = page.window.document.querySelectorAll('.toast').item(2);
        countdownToast.classList.add('toast-out');
        countdownToast.remove();
        await new Promise((resolve) => setImmediate(resolve));
        assert.equal(page.intervals.size, 0);
        assert.equal(page.fetchCalls.filter((url) => url.includes('/standings')).length, 0);

        cardFor('finalized').click();
        await waitFor(() => page.resolveStandings !== null);
        assert.equal(page.browser.getAttribute('aria-busy'), 'true');
        assert.equal(page.date.disabled, true);
        assert.equal(page.clearDate.disabled, true);
        assert.equal(page.loadMore.disabled, true);
        assert.equal(cardFor('finalized').disabled, true);
        cardFor('finalized').click();
        assert.equal(page.fetchCalls.filter((url) => url.includes('/standings')).length, 1);
        page.resolveStandings(jsonResponse({
            open_play: {
                id: 40,
                title: 'Finalized open play',
                date: '2026-12-02',
                start_time: '08:00',
                end_time: '10:00',
                court_label: 'Court 1',
            },
            players: [{
                placement: 1,
                name: 'Winner',
                user_id: null,
                type: 'Guest',
                wins: 3,
                losses: 0,
                tokens: 3,
                adjustments: [],
            }],
        }));
        await waitFor(() => page.standingsRows.children.length === 1);
        assert.equal(page.browser.getAttribute('aria-busy'), 'false');
        assert.equal(cardFor('finalized').getAttribute('aria-pressed'), 'true');
        assert.equal(page.standingsRows.querySelector('td').textContent, '#1');
        assert.match(page.fetchCalls.at(-1), /open-plays\/40\/standings/);
    } finally {
        page.intervals.forEach((id) => page.window.clearInterval(id));
        page.dom.window.close();
    }
});
