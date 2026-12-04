const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/admin/memberships.js', 'utf8');

function manilaDate(offsetDays = 0) {
    const now = new Date();
    const parts = new Intl.DateTimeFormat('en', {
        timeZone: 'Asia/Manila',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).formatToParts(now);
    const values = Object.fromEntries(parts.map(({ type, value }) => [type, value]));
    const date = new Date(Date.UTC(Number(values.year), Number(values.month) - 1, Number(values.day) + offsetDays));
    return date.toISOString().slice(0, 10);
}

function cardMarkup({ id, name, type = 'card', status = 'active', discountType = 'percentage', discountValue = '10', expiryDate = '', created = id }) {
    return `
        <article class="membership-card" data-plan-id="${id}" data-name="${name}"
            data-type="${type}" data-status="${status}" data-discount-type="${discountType}"
            data-discount-value="${discountValue}" data-expiry-date="${expiryDate}"
            data-created="2026-01-01 00:00:0${created}.000000">
            <button type="button" class="membership-card-details-trigger"></button>
        </article>`;
}

async function setup(cards) {
    const cardGrid = cards.map(cardMarkup).join('');
    const dom = new JSDOM(`<!doctype html>
        <html><body>
            <button id="openMembershipModal"></button>
            <div id="membershipModal"></div>
            <div id="membershipSummaryModal"></div>
            <div id="membershipDetailsModal"></div>
            <div id="membershipGiveawayModal"></div>
            <button id="membershipModalClose"></button>
            <button id="cancelMembershipModal"></button>
            <form id="membershipForm">
                <select id="membershipType"><option value="card" selected>Card</option></select>
                <input id="membershipTitle" name="title">
                <textarea id="membershipDescription" name="description"></textarea>
                <input id="membershipPrice" name="price">
                <div id="membershipPriceField"></div>
                <input id="membershipDiscountValue" name="discount_value">
                <div id="membershipPlayersField"><input id="membershipPlayers" name="players"></div>
                <input id="membershipExpiry" data-min-date="${manilaDate()}">
                <span id="membershipExpiryHint"></span>
                <select id="membershipStatus"><option value="active" selected>Active</option></select>
                <input id="membershipEditingPlanId">
                <input id="membershipMethodOverride">
                <button id="previewMembershipButton" type="button"></button>
                <button id="confirmMembershipButton" type="button"></button>
            </form>
            <button id="membershipSummaryClose"></button>
            <button id="backToMembershipForm"></button>
            <img id="membershipSummaryQr">
            <form id="membershipGiveawayForm"></form>
            <div id="membershipGiveawayEmailList">
                <div data-giveaway-email-row>
                    <input data-giveaway-email-input>
                    <ul role="listbox" hidden></ul>
                    <p data-giveaway-email-error></p>
                </div>
            </div>
            <input id="membershipGiveawayExpiry">
            <span id="membershipGiveawayError"></span>
            <div id="membershipGiveawayConfirmation"></div>
            <p id="membershipGiveawaySummary"></p>
            <p id="membershipGiveawayPreflight"></p>
            <p id="membershipGiveawayResult"></p>
            <button id="membershipGiveawayReview"></button>
            <button id="membershipGiveawayConfirm"></button>
            <button id="membershipGiveawayEdit"></button>
            <button id="membershipGiveawayCancel"></button>
            <button id="membershipGiveawayClose"></button>
            <div class="memberships-header-actions">
                <button id="membershipFiltersToggle" aria-expanded="false"></button>
                <div id="membershipFiltersPanel" hidden>
                    <select id="membershipFilterType">
                        <option value="all">All</option><option value="card">Card</option><option value="coupon">Coupon</option>
                    </select>
                    <select id="membershipFilterStatus">
                        <option value="all">All</option><option value="active">Active</option>
                        <option value="inactive">Inactive</option><option value="expired">Expired</option>
                    </select>
                    <input id="membershipFilterTitle">
                    <button id="membershipFiltersClear"></button>
                </div>
                <select id="membershipSort">
                    <option value="newest">Newest first</option><option value="name">Name A-Z</option>
                    <option value="discount">Highest discount</option><option value="expiry">Expiry soonest</option>
                </select>
            </div>
            <span id="membershipFilterCount" hidden></span>
            <span id="membershipFilterResultsCount" aria-live="polite"></span>
            <p id="membershipNoMatches" hidden><button id="membershipNoMatchesClear"></button></p>
            <div class="memberships-grid">${cardGrid}</div>
            <div id="flash-data"></div>
            <div id="toastContainer"></div>
        </body></html>`, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.test/memberships',
    });
    const ready = new Promise((resolve) => {
        dom.window.document.addEventListener('DOMContentLoaded', resolve, { once: true });
    });
    dom.window.eval(script);
    await ready;
    return dom;
}

function visiblePlanNames(document) {
    return Array.from(document.querySelectorAll('.membership-card'))
        .filter((card) => !card.hidden)
        .map((card) => card.dataset.name);
}

function change(document, selector, value) {
    const element = document.querySelector(selector);
    element.value = value;
    element.dispatchEvent(new document.defaultView.Event('change', { bubbles: true }));
}

test('filters plans by type, displayed status and case-insensitive title; Clear restores all', async (t) => {
    const dom = await setup([
        { id: 1, name: 'Alpha Card', type: 'card', created: 1 },
        { id: 2, name: 'Bravo Coupon', type: 'coupon', created: 2 },
        { id: 3, name: 'Inactive Card', status: 'inactive', created: 3 },
        { id: 4, name: 'Night Coupon', type: 'coupon', status: 'inactive', created: 4 },
        { id: 5, name: 'Expired Card', expiryDate: manilaDate(-1), created: 5 },
    ]);
    t.after(() => dom.window.close());
    const { document } = dom.window;

    assert.equal(document.querySelector('#membershipFilterResultsCount').textContent, '');
    change(document, '#membershipFilterType', 'coupon');
    assert.deepEqual(visiblePlanNames(document), ['Night Coupon', 'Bravo Coupon']);
    change(document, '#membershipFilterStatus', 'inactive');
    document.querySelector('#membershipFilterTitle').value = 'nIgHt';
    document.querySelector('#membershipFilterTitle').dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    assert.deepEqual(visiblePlanNames(document), ['Night Coupon']);
    assert.equal(document.querySelector('#membershipFilterCount').textContent, '3');

    document.querySelector('#membershipFiltersClear').click();
    assert.equal(visiblePlanNames(document).length, 5);
    assert.equal(document.querySelector('#membershipFilterResultsCount').textContent, '5 plans');
});

test('status filter treats an expiry date of today as valid and older dates as expired', async (t) => {
    const dom = await setup([
        { id: 1, name: 'Expires Today', expiryDate: manilaDate(0) },
        { id: 2, name: 'Expired Yesterday', expiryDate: manilaDate(-1) },
        { id: 3, name: 'No Expiry' },
    ]);
    t.after(() => dom.window.close());
    const { document } = dom.window;

    change(document, '#membershipFilterStatus', 'active');
    assert.deepEqual(visiblePlanNames(document), ['No Expiry', 'Expires Today']);
    change(document, '#membershipFilterStatus', 'expired');
    assert.deepEqual(visiblePlanNames(document), ['Expired Yesterday']);
});

test('sorts by name, by discount within explicit units, and expiry with no-expiry plans last', async (t) => {
    const dom = await setup([
        { id: 1, name: 'Zulu', discountType: 'fixed', discountValue: '400', expiryDate: '' },
        { id: 2, name: 'Alpha', discountType: 'percentage', discountValue: '25', expiryDate: manilaDate(2) },
        { id: 3, name: 'Bravo', discountType: 'fixed', discountValue: '100', expiryDate: manilaDate(-1) },
        { id: 4, name: 'Charlie', discountType: 'percentage', discountValue: '70', expiryDate: manilaDate(0) },
    ]);
    t.after(() => dom.window.close());
    const { document } = dom.window;

    change(document, '#membershipSort', 'name');
    assert.deepEqual(visiblePlanNames(document), ['Alpha', 'Bravo', 'Charlie', 'Zulu']);
    change(document, '#membershipSort', 'discount');
    assert.deepEqual(visiblePlanNames(document), ['Charlie', 'Alpha', 'Zulu', 'Bravo']);
    change(document, '#membershipSort', 'expiry');
    assert.deepEqual(visiblePlanNames(document), ['Bravo', 'Charlie', 'Alpha', 'Zulu']);
});

test('shows an empty state and announces result count; Escape closes the panel and restores focus', async (t) => {
    const dom = await setup([{ id: 1, name: 'One Plan' }]);
    t.after(() => dom.window.close());
    const { document } = dom.window;
    const toggle = document.querySelector('#membershipFiltersToggle');

    toggle.click();
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(document.activeElement, document.querySelector('#membershipFilterType'));
    document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');
    assert.equal(document.activeElement, toggle);

    document.querySelector('#membershipFilterTitle').value = 'missing';
    document.querySelector('#membershipFilterTitle').dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    assert.equal(document.querySelector('#membershipNoMatches').hidden, false);
    assert.equal(document.querySelector('#membershipFilterResultsCount').textContent, '0 plans');
    document.querySelector('#membershipNoMatchesClear').click();
    assert.equal(document.querySelector('#membershipNoMatches').hidden, true);
    assert.deepEqual(visiblePlanNames(document), ['One Plan']);
});
