const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/staff/staff-activity-logs.js', 'utf8');

test('staff activity pagination uses the shared list and keeps filters across page changes', async () => {
    const dom = new JSDOM(`<!doctype html>
        <main class="admin-activity-logs-page" data-staff-activity-logs
            data-data-url="/staff/activity-logs/data">
            <form data-activity-filters>
                <input name="user" value="">
                <input name="action" value="">
            </form>
            <table><tbody data-activity-rows></tbody></table>
            <p data-activity-count></p>
            <span data-activity-total></span>
            <div data-activity-error hidden></div>
            <button data-activity-retry></button>
            <div class="pagination-wrapper shared-pagination" data-activity-pagination></div>
        </main>`, {
        runScripts: 'outside-only',
        url: 'http://localhost/staff/activity-logs?user=Filter+Actor&action=booking.created&page=4',
    });
    const { window } = dom;
    const requests = [];

    window.fetch = async (input) => {
        const url = new URL(input, window.location.origin);
        requests.push(url);
        const page = Number(url.searchParams.get('page')) || 1;
        return {
            ok: true,
            json: async () => ({
                data: [],
                pagination: {
                    current_page: page,
                    last_page: 12,
                    per_page: 25,
                    total: 300,
                    from: (page - 1) * 25 + 1,
                    to: page * 25,
                },
            }),
        };
    };

    window.eval(script);
    await new Promise(setImmediate);

    const list = window.document.querySelector('[data-activity-pagination] nav > ul.pagination');
    assert.ok(list, `pagination missing after ${requests.length} fetches: ${window.document.querySelector('[data-activity-error]').textContent}`);
    assert.equal(list.querySelectorAll(':scope > li.page-item').length, 10);
    assert.equal(list.querySelector('.active .page-link').textContent, '4');
    assert.equal(list.querySelector('.page-item.disabled:not(:first-child):not(:last-child) .page-link').textContent, '...');
    assert.equal(list.querySelector(':scope > li:first-child .page-link').textContent, '« Previous');
    assert.equal(list.querySelector(':scope > li:last-child .page-link').textContent, 'Next »');
    assert.equal(requests[0].searchParams.get('user'), 'Filter Actor');
    assert.equal(requests[0].searchParams.get('action'), 'booking.created');
    assert.equal(requests[0].searchParams.get('page'), '4');

    list.querySelector('[data-page="5"]').click();
    await new Promise(setImmediate);

    assert.equal(requests[1].searchParams.get('user'), 'Filter Actor');
    assert.equal(requests[1].searchParams.get('action'), 'booking.created');
    assert.equal(requests[1].searchParams.get('page'), '5');
    assert.equal(window.location.search, '?user=Filter+Actor&action=booking.created&page=5');

    window.document.querySelector('[data-activity-pagination] [data-page="1"]').click();
    await new Promise(setImmediate);
    const firstItem = window.document.querySelector('[data-activity-pagination] .page-item');
    assert.ok(firstItem.classList.contains('disabled'));
    assert.equal(firstItem.querySelector('.page-link').getAttribute('aria-disabled'), 'true');
    assert.equal(requests[2].searchParams.get('user'), 'Filter Actor');
    assert.equal(requests[2].searchParams.get('action'), 'booking.created');
    assert.equal(requests[2].searchParams.get('page'), '1');

    window.close();
});
