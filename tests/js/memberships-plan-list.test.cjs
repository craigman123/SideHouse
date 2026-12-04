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
    const expired = Boolean(expiryDate && expiryDate < manilaDate());

    return `
        <article class="membership-card" data-plan-id="${id}" data-name="${name}" data-title="${name}"
            data-type="${type}" data-status="${status}" data-discount-type="${discountType}"
            data-discount-value="${discountValue}" data-expiry-date="${expiryDate}"
            data-created="2026-01-01 00:00:0${created}.000000" data-price="500"
            data-players="1" data-expiry-status="active" data-expiry-label="Active"
            data-status-label="Active" data-members-count="0" data-members="[]"
            data-deactivate-url="/deactivate/${id}" data-delete-url="/delete/${id}">
            <button type="button" class="membership-card-details-trigger"></button>
            <button type="button" class="membership-card-giveaway-trigger"
                data-giveaway-preview-url="/preview" data-giveaway-url="/give"
                data-giveaway-suggestions-url="/suggestions" data-plan-type="card"
                data-card-name="${name}"></button>
            ${expired ? '<span class="membership-card-expired-overlay">EXPIRED</span>' : ''}
        </article>`;
}

async function setup(cards) {
    const cardGrid = cards.map(cardMarkup).join('');
    const dom = new JSDOM(`<!doctype html>
        <html><body>
            <section class="memberships-page"></section>
            <div id="membershipGiveawayModeBackdrop" hidden></div>
            <button id="openMembershipModal"></button>
            <div id="membershipModal"></div>
            <div id="membershipSummaryModal"></div>
            <div id="membershipDetailsModal" hidden>
                <button id="membershipDetailsClose"></button>
                <span id="membershipDetailsType"></span>
                <h3 id="membershipDetailsName"></h3>
                <p id="membershipDetailsDescription"></p>
                <span id="membershipDetailsDiscount"></span>
                <div id="membershipDetailsPriceRow"><span id="membershipDetailsPrice"></span></div>
                <span id="membershipDetailsPlayers"></span>
                <span id="membershipDetailsExpiry"></span>
                <div id="membershipDetailsStatus">
                    <span id="membershipDetailsStatusDot"></span>
                    <span id="membershipDetailsStatusLabel"></span>
                </div>
                <span id="membershipDetailsMembersCount"></span>
                <p id="membershipDetailsNoMembers"></p>
                <ul id="membershipDetailsMembers"></ul>
                <img id="membershipDetailsQr">
                <button type="button" id="membershipDetailsEdit"></button>
                <button type="button" id="membershipDetailsDelete">Delete</button>
                <form id="membershipDetailsDeactivateForm" class="membership-deactivate-form">
                    <button type="submit" id="membershipDetailsDeactivate">Deactivate</button>
                </form>
                <button type="button" id="membershipDetailsReactivate"></button>
            </div>
            <div id="membershipDeactivateConfirmModal" hidden>
                <section role="alertdialog" aria-modal="true" aria-labelledby="membershipDeactivateConfirmTitle"
                    aria-describedby="membershipDeactivateConfirmDescription" tabindex="-1">
                    <h2 id="membershipDeactivateConfirmTitle">Deactivate plan?</h2>
                    <p id="membershipDeactivateConfirmName"></p>
                    <p id="membershipDeactivateConfirmDescription">Existing member records will be kept.</p>
                    <button type="button" id="membershipDeactivateConfirmCancel" data-plan-confirm-cancel>Cancel</button>
                    <button type="button" id="membershipDeactivateConfirmAction">Deactivate</button>
                </section>
            </div>
            <div id="membershipDeleteConfirmModal" hidden>
                <section role="alertdialog" aria-modal="true" aria-labelledby="membershipDeleteConfirmTitle"
                    aria-describedby="membershipDeleteConfirmDescription" tabindex="-1">
                    <h2 id="membershipDeleteConfirmTitle">Delete plan permanently?</h2>
                    <p id="membershipDeleteConfirmName"></p>
                    <p id="membershipDeleteConfirmDescription">This cannot be undone.</p>
                    <p id="membershipDeleteConfirmError" role="alert" hidden></p>
                    <button type="button" id="membershipDeleteConfirmCancel" data-plan-confirm-cancel>Cancel</button>
                    <form id="membershipDetailsDeleteForm">
                        <input type="hidden" name="_token" value="token">
                        <input type="hidden" name="_method" value="DELETE">
                        <button type="submit" id="membershipDeleteConfirmAction">Delete</button>
                    </form>
                </section>
            </div>
            <div id="membershipGiveawayModal" hidden>
                <section tabindex="-1">
                    <h2 id="membershipGiveawayTitle"></h2>
                    <form id="membershipGiveawayForm" data-list-url="/memberships/giveaway/list"
                        data-multi-preview-url="/memberships/giveaway/multi/preview"
                        data-multi-give-url="/memberships/giveaway/multi">
                        <input type="hidden" name="_token" value="token">
                        <section id="membershipGiveawaySelectedPlanList" hidden>
                            <h3 id="membershipGiveawaySelectedPlanHeading">Selected plans</h3>
                            <ul id="membershipGiveawaySelectedPlans"></ul>
                        </section>
                        <div data-giveaway-inputs>
                            <label for="membershipGiveawayMode">Recipients</label>
                            <button type="button" id="membershipGiveawayListToggle" aria-expanded="false"
                                aria-controls="membershipGiveawayListPanel">Show list</button>
                            <select id="membershipGiveawayMode" name="mode">
                                <option value="selected" selected>Selected customers by email</option>
                                <option value="all">All customers</option>
                            </select>
                            <div data-giveaway-emails-field>
                                <section id="membershipGiveawayListPanel" hidden>
                                    <p id="membershipGiveawayListAsOf"></p>
                                    <p id="membershipGiveawayListStatus" role="status" aria-live="polite"></p>
                                    <p id="membershipGiveawayListLimit" role="alert" hidden></p>
                                    <div id="membershipGiveawayListCategories"></div>
                                </section>
                                <div id="membershipGiveawayEmailList">
                                    <div data-giveaway-email-row>
                                        <input data-giveaway-email-input name="emails[]" type="email">
                                        <ul role="listbox" hidden></ul>
                                        <p data-giveaway-email-error></p>
                                    </div>
                                </div>
                                <button type="button" id="membershipGiveawayAddEmail">Add email</button>
                            </div>
                            <input id="membershipGiveawayExpiry" name="expires_at" type="date">
                        </div>
                        <p id="membershipGiveawayError" hidden></p>
                        <section id="membershipGiveawayConfirmation" hidden>
                            <p id="membershipGiveawaySummary"></p>
                            <p id="membershipGiveawayPreflight"></p>
                            <ul id="membershipGiveawayReviewPairs" hidden></ul>
                        </section>
                        <p id="membershipGiveawayResult" hidden></p>
                        <button type="button" id="membershipGiveawayReview">Review giveaway</button>
                        <button type="button" id="membershipGiveawayConfirm" hidden>Confirm</button>
                        <button type="button" id="membershipGiveawayEdit" hidden>Change details</button>
                        <button type="button" id="membershipGiveawayCancel">Cancel</button>
                        <button type="button" id="membershipGiveawayClose">Close</button>
                    </form>
                </section>
            </div>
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
            <div class="memberships-header-actions">
                <button id="membershipGiveawayModeToggle" aria-pressed="false"
                    data-giveaway-suggestions-url="/suggestions">Giveaway Coupons</button>
                <div id="membershipGiveawayModePanel" hidden>
                    <p id="membershipGiveawayModeCount"></p>
                    <button id="membershipGiveawayModeCancel">Cancel</button>
                    <button id="membershipGiveawayModeConfirm" disabled>Give selected</button>
                </div>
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
            <p id="membershipNoGivePlans" hidden>
                No plans available to give.
                <button id="membershipNoGivePlansCancel">Cancel</button>
            </p>
            <div class="memberships-grid" id="membershipsPlanGrid">${cardGrid}</div>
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

test('giveaway mode hides expired plans, ignores the Expired filter, and restores normal visibility', async (t) => {
    const dom = await setup([
        { id: 1, name: 'Expired Card', expiryDate: manilaDate(-1) },
        { id: 2, name: 'Expires Today', expiryDate: manilaDate(0) },
        { id: 3, name: 'No Expiry' },
        { id: 4, name: 'Inactive Card', status: 'inactive' },
    ]);
    t.after(() => dom.window.close());
    const { document } = dom.window;
    const modeToggle = document.querySelector('#membershipGiveawayModeToggle');
    const expiredCard = document.querySelector('[data-plan-id="1"]');

    change(document, '#membershipFilterStatus', 'expired');
    assert.deepEqual(visiblePlanNames(document), ['Expired Card']);
    modeToggle.click();

    assert.equal(modeToggle.getAttribute('aria-pressed'), 'true');
    assert.equal(document.querySelector('#membershipFilterStatus option[value="expired"]').disabled, true);
    assert.equal(document.querySelector('#membershipFilterStatus').value, 'all');
    assert.deepEqual(visiblePlanNames(document).sort(), ['Expires Today', 'Inactive Card', 'No Expiry']);
    assert.equal(expiredCard.hidden, true);
    assert.equal(expiredCard.getAttribute('role'), 'button');
    assert.equal(expiredCard.querySelector('.membership-card-details-trigger').disabled, true);

    change(document, '#membershipFilterStatus', 'expired');
    assert.deepEqual(visiblePlanNames(document).sort(), ['Expires Today', 'Inactive Card', 'No Expiry']);
    change(document, '#membershipFilterStatus', 'all');
    document.querySelector('#membershipGiveawayModeCancel').click();

    assert.equal(modeToggle.getAttribute('aria-pressed'), 'false');
    assert.equal(document.querySelector('#membershipFilterStatus option[value="expired"]').disabled, false);
    assert.deepEqual(visiblePlanNames(document).sort(), ['Expired Card', 'Expires Today', 'Inactive Card', 'No Expiry']);
    assert.equal(expiredCard.querySelector('.membership-card-expired-overlay').textContent.trim(), 'EXPIRED');
    assert.equal(expiredCard.querySelector('.membership-card-details-trigger').disabled, false);
    assert.equal(expiredCard.hasAttribute('role'), false);
});

test('giveaway mode shows its empty state when all plans are expired', async (t) => {
    const dom = await setup([{ id: 1, name: 'Expired Only', expiryDate: manilaDate(-1) }]);
    t.after(() => dom.window.close());
    const { document } = dom.window;

    document.querySelector('#membershipGiveawayModeToggle').click();
    assert.equal(document.querySelector('#membershipNoGivePlans').hidden, false);
    assert.match(document.querySelector('#membershipNoGivePlans').textContent, /No plans available to give\./);
    assert.equal(document.querySelector('#membershipsPlanGrid').hidden, true);

    document.querySelector('#membershipNoGivePlansCancel').click();
    assert.equal(document.querySelector('#membershipNoGivePlans').hidden, true);
    assert.equal(document.querySelector('#membershipsPlanGrid').hidden, false);
    assert.deepEqual(visiblePlanNames(document), ['Expired Only']);
});

test('giveaway mode preserves selection through filters and confirms selected plans in the shared modal', async (t) => {
    const dom = await setup([
        { id: 1, name: 'Alpha & Card' },
        { id: 2, name: 'Coupon Plan', type: 'coupon' },
        { id: 3, name: 'Expired Plan', expiryDate: manilaDate(-1) },
    ]);
    t.after(() => dom.window.close());
    const { document } = dom.window;
    const selectedCard = document.querySelector('[data-plan-id="1"]');
    let previewRequest = null;
    let giveRequest = null;

    document.querySelector('#membershipGiveawayModeToggle').click();
    selectedCard.click();
    assert.equal(selectedCard.getAttribute('aria-pressed'), 'true');
    assert.equal(document.querySelector('#membershipGiveawayModeCount').textContent, '1 plan selected');
    assert.equal(document.querySelector('#membershipGiveawayModeConfirm').disabled, false);

    change(document, '#membershipFilterType', 'coupon');
    assert.equal(selectedCard.hidden, true);
    assert.equal(document.querySelector('#membershipGiveawayModeConfirm').disabled, false);
    change(document, '#membershipFilterType', 'all');
    change(document, '#membershipSort', 'name');

    document.querySelector('#membershipGiveawayModeConfirm').click();
    assert.equal(document.querySelector('#membershipGiveawayModal').hidden, false);
    assert.equal(document.querySelector('#membershipGiveawayTitle').textContent, 'Give 1 plan');
    assert.deepEqual(
        Array.from(document.querySelectorAll('#membershipGiveawaySelectedPlans li'), (item) => item.textContent),
        ['Alpha & Card'],
    );
    const recipientMode = document.querySelector('#membershipGiveawayMode');
    recipientMode.value = 'all';
    recipientMode.dispatchEvent(new dom.window.Event('change', { bubbles: true }));

    dom.window.fetch = async (url, options) => {
        const body = JSON.parse(options.body);
        if (url === '/memberships/giveaway/multi/preview') {
            previewRequest = { url, body };
            return {
                ok: true,
                json: async () => ({
                    confirmation_token: 'multi-token',
                    recipient_count: 1,
                    requested_grants: 1,
                    total_grants: 1,
                    preflight_skipped: {},
                    review_items: [{
                        plan_name: 'Alpha & Card',
                        recipient_name: '<Customer>',
                        status: 'grant',
                        reason: null,
                    }],
                }),
            };
        }

        giveRequest = { url, body };
        return { ok: true, json: async () => ({ given: 1, skipped: 0, skip_reasons: {} }) };
    };

    document.querySelector('#membershipGiveawayReview').click();
    await waitFor(() => document.querySelector('#membershipGiveawayConfirmation').hidden === false);
    assert.equal(previewRequest.url, '/memberships/giveaway/multi/preview');
    assert.deepEqual(previewRequest.body.plan_ids, ['1']);
    assert.match(document.querySelector('#membershipGiveawayReviewPairs').textContent, /Alpha & Card — <Customer>: Will give/);
    assert.equal(document.querySelector('#membershipGiveawayReviewPairs').querySelector('img'), null);

    document.querySelector('#membershipGiveawayConfirm').click();
    await waitFor(() => document.querySelector('#membershipGiveawayResult').hidden === false);
    assert.equal(giveRequest.url, '/memberships/giveaway/multi');
    assert.deepEqual(giveRequest.body, { confirmation_token: 'multi-token' });
    assert.equal(document.querySelector('.memberships-page').classList.contains('memberships-page--giveaway-mode'), false);
    assert.equal(document.querySelector('#membershipGiveawayModeToggle').getAttribute('aria-pressed'), 'false');
    assert.deepEqual(visiblePlanNames(document), ['Alpha & Card', 'Coupon Plan', 'Expired Plan']);
});

test('plan confirmation dialogs default to Cancel, preserve detail focus, and keep delete errors open', async (t) => {
    const dom = await setup([{ id: 1, name: 'Plan With & Symbols' }]);
    t.after(() => dom.window.close());
    const { document } = dom.window;
    let fetchCalls = 0;
    dom.window.confirm = () => {
        throw new Error('The browser confirm dialog must not be used.');
    };

    const card = document.querySelector('.membership-card');
    const detailTrigger = card.querySelector('.membership-card-details-trigger');
    detailTrigger.click();
    const detailsModal = document.querySelector('#membershipDetailsModal');
    assert.equal(detailsModal.hidden, false);

    const deactivateForm = document.querySelector('#membershipDetailsDeactivateForm');
    const deactivateButton = document.querySelector('#membershipDetailsDeactivate');
    const deactivateSubmit = new dom.window.Event('submit', { bubbles: true, cancelable: true });
    deactivateForm.dispatchEvent(deactivateSubmit);
    const deactivateModal = document.querySelector('#membershipDeactivateConfirmModal');
    const deactivateCancel = document.querySelector('#membershipDeactivateConfirmCancel');
    assert.equal(deactivateSubmit.defaultPrevented, true);
    assert.equal(deactivateModal.hidden, false);
    assert.equal(detailsModal.hidden, false);
    assert.equal(detailsModal.getAttribute('aria-hidden'), 'true');
    assert.equal(document.activeElement, deactivateCancel);
    assert.equal(document.querySelector('#membershipDeactivateConfirmName').textContent, 'Plan With & Symbols');
    assert.equal(document.querySelector('#membershipDeactivateConfirmDescription').textContent, 'Existing member records will be kept.');

    document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(deactivateModal.hidden, true);
    assert.equal(detailsModal.hidden, false);
    assert.equal(detailsModal.getAttribute('aria-hidden'), 'false');
    assert.equal(document.activeElement, deactivateButton);

    const deleteButton = document.querySelector('#membershipDetailsDelete');
    deleteButton.click();
    const deleteModal = document.querySelector('#membershipDeleteConfirmModal');
    const deleteCancel = document.querySelector('#membershipDeleteConfirmCancel');
    const deleteAction = document.querySelector('#membershipDeleteConfirmAction');
    assert.equal(deleteModal.hidden, false);
    assert.equal(document.activeElement, deleteCancel);
    assert.equal(deleteModal.querySelector('[role="alertdialog"]').getAttribute('aria-labelledby'), 'membershipDeleteConfirmTitle');
    assert.equal(document.querySelector('#membershipDeleteConfirmName').textContent, 'Plan With & Symbols');
    assert.equal(deleteAction.type, 'submit');

    deleteCancel.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
    assert.equal(fetchCalls, 0);
    assert.equal(deleteModal.hidden, false);

    dom.window.fetch = async (url, options) => {
        fetchCalls++;
        assert.match(url, /\/delete\/1$/);
        assert.equal(options.method, 'DELETE');
        assert.equal(options.credentials, 'same-origin');
        assert.equal(options.headers['X-CSRF-TOKEN'], 'token');
        return {
            ok: false,
            status: 422,
            json: async () => ({ message: "This plan has history and can't be deleted. Deactivate it instead." }),
        };
    };
    deleteAction.click();
    await waitFor(() => document.querySelector('#membershipDeleteConfirmError').hidden === false);

    assert.equal(fetchCalls, 1);
    assert.equal(deleteModal.hidden, false);
    assert.equal(detailsModal.hidden, false);
    assert.equal(document.querySelector('#membershipDeleteConfirmError').textContent, "This plan has history and can't be deleted. Deactivate it instead.");

    deleteCancel.click();
    assert.equal(deleteModal.hidden, true);
    assert.equal(detailsModal.hidden, false);
    assert.equal(detailsModal.getAttribute('aria-hidden'), 'false');
    assert.equal(document.activeElement, deleteButton);
});

function giveawayListPayload(customerEmail = 'top@example.test') {
    const customer = {
        id: 501,
        name: '<img src=x onerror=alert(1)>',
        email: customerEmail,
        value: '₱500.00 purchased',
    };

    return {
        as_of: '2026-12-04T22:30:00+08:00',
        categories: [
            { key: 'purchase', label: 'Highest purchase', rows: [customer] },
            { key: 'bookings', label: 'Highest bookings', rows: [] },
            { key: 'wins', label: 'Highest wins', rows: [{ ...customer, value: '5 wins' }] },
            { key: 'court_time', label: 'Booked court time', rows: [] },
        ],
    };
}

async function openGiveawayList(dom, payload) {
    const { document } = dom.window;
    dom.window.fetch = async (url) => {
        assert.equal(url, '/memberships/giveaway/list');
        return { ok: true, json: async () => payload };
    };

    document.querySelector('.membership-card-giveaway-trigger').click();
    const toggle = document.querySelector('#membershipGiveawayListToggle');
    toggle.click();
    await waitFor(() => document.querySelectorAll('[data-giveaway-list-checkbox]').length > 0);
    return { document, toggle };
}

async function waitFor(predicate) {
    for (let attempt = 0; attempt < 20; attempt++) {
        if (predicate()) return;
        await new Promise((resolve) => setTimeout(resolve, 0));
    }
    assert.fail('Timed out waiting for the giveaway list DOM to update.');
}

test('giveaway list toggles by recipient mode, safely adds and removes unique emails, and Escape closes it first', async (t) => {
    const dom = await setup([{ id: 1, name: 'Giveaway Plan' }]);
    t.after(() => dom.window.close());
    const { document, toggle } = await openGiveawayList(dom, giveawayListPayload());
    const panel = document.querySelector('#membershipGiveawayListPanel');

    assert.equal(toggle.hidden, false);
    assert.equal(toggle.getAttribute('aria-expanded'), 'true');
    assert.equal(panel.hidden, false);
    assert.equal(document.querySelectorAll('.memberships-giveaway-list-category').length, 4);
    assert.match(document.querySelector('#membershipGiveawayListAsOf').textContent, /Asia\/Manila/);
    assert.equal(panel.querySelector('img'), null);
    assert.match(panel.textContent, /<img src=x onerror=alert\(1\)>/);
    assert.doesNotMatch(panel.textContent, /top@example\.test/);

    const checkboxes = Array.from(panel.querySelectorAll('[data-giveaway-list-checkbox]'));
    const rowLabel = checkboxes[0].closest('.memberships-giveaway-list-row');
    assert.equal(rowLabel.tagName, 'LABEL');
    assert.equal(rowLabel.contains(checkboxes[0]), true);
    assert.equal(rowLabel.querySelector('.memberships-giveaway-list-name').textContent, '<img src=x onerror=alert(1)>');
    assert.equal(rowLabel.querySelector('.memberships-giveaway-list-value').textContent, '₱500.00 purchased');
    rowLabel.querySelector('.memberships-giveaway-list-name').click();
    assert.equal(checkboxes[0].checked, true);
    const emailInputs = Array.from(document.querySelectorAll('[data-giveaway-email-input]'));
    assert.equal(emailInputs.filter((input) => input.value.toLowerCase() === 'top@example.test').length, 1);
    assert.equal(checkboxes[1].checked, true);
    checkboxes[1].click();
    assert.equal(emailInputs[0].value, '');
    assert.equal(checkboxes[0].checked, false);

    emailInputs[0].value = 'top@example.test';
    emailInputs[0].dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    checkboxes[0].click();
    checkboxes[0].click();
    assert.equal(emailInputs[0].value, 'top@example.test');

    const mode = document.querySelector('#membershipGiveawayMode');
    mode.value = 'all';
    mode.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    assert.equal(toggle.hidden, true);
    assert.equal(panel.hidden, true);
    assert.equal(toggle.getAttribute('aria-expanded'), 'false');

    mode.value = 'selected';
    mode.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
    assert.equal(toggle.hidden, false);
    assert.equal(panel.hidden, true);

    toggle.click();
    document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(panel.hidden, true);
    assert.equal(document.querySelector('#membershipGiveawayModal').hidden, false);
    document.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(document.querySelector('#membershipGiveawayModal').hidden, true);
});

test('giveaway list refuses a 101st recipient without adding a duplicate or exceeding the cap', async (t) => {
    const dom = await setup([{ id: 1, name: 'Giveaway Plan' }]);
    t.after(() => dom.window.close());
    const { document } = await openGiveawayList(dom, giveawayListPayload('new-customer@example.test'));

    const addEmailButton = document.querySelector('#membershipGiveawayAddEmail');
    for (let index = 0; index < 99; index++) addEmailButton.click();
    const emailInputs = Array.from(document.querySelectorAll('[data-giveaway-email-input]'));
    assert.equal(emailInputs.length, 100);
    emailInputs.forEach((input, index) => {
        input.value = `existing-${index}@example.test`;
    });

    document.querySelector('[data-giveaway-list-checkbox]').click();
    assert.match(document.querySelector('#membershipGiveawayListLimit').textContent, /100-recipient limit/);
    assert.equal(document.querySelector('[data-giveaway-list-checkbox]').checked, false);
    assert.equal(emailInputs.some((input) => input.value === 'new-customer@example.test'), false);
});
