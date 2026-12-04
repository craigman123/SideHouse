const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/user/membership.js', 'utf8');

test('neglect confirmation traps focus, closes with Escape, locks duplicate confirms, and reports errors', async (t) => {
    let resolveFetch;
    const calls = [];
    const dom = new JSDOM(`<!doctype html>
        <html>
            <head><meta name="csrf-token" content="csrf-token"></head>
            <body>
                <button data-active-discounts-open>Active discount</button>
                <div id="activeDiscountsModal" aria-hidden="true" hidden>
                    <button data-active-discounts-close>Close</button>
                    <div data-active-cards-view="list">
                        <button data-active-card-open data-membership-id="42">Sample Card</button>
                    </div>
                    <section data-active-cards-view="details" data-membership-id="42" hidden>
                        <h2 data-active-card-heading tabindex="-1">Sample Card</h2>
                        <button data-active-card-back>Back</button>
                        <button data-active-card-neglect data-membership-id="42"
                                data-card-name="Sample Card" data-neglect-url="/cards/42/neglect">Neglect</button>
                    </section>
                </div>
                <div id="membershipNeglectModal" aria-hidden="true" hidden>
                    <section role="dialog">
                        <h2 id="membershipNeglectTitle" tabindex="-1">Remove Card?</h2>
                        <p id="membershipNeglectDescription"></p>
                        <p id="membershipNeglectError" hidden></p>
                        <button data-neglect-cancel>Cancel</button>
                        <button data-neglect-confirm>Confirm</button>
                    </section>
                </div>
            </body>
        </html>`, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.test/my-membership',
    });
    t.after(() => dom.window.close());
    dom.window.fetch = (url, options) => {
        calls.push({ url, options });
        return new Promise((resolve) => {
            resolveFetch = resolve;
        });
    };

    dom.window.eval(script);
    await new Promise((resolve) => dom.window.document.addEventListener('DOMContentLoaded', resolve, { once: true }));

    const document = dom.window.document;
    const openButton = document.querySelector('[data-active-discounts-open]');
    const listCard = document.querySelector('[data-active-card-open]');
    const neglectButton = document.querySelector('[data-active-card-neglect]');
    const activeModal = document.getElementById('activeDiscountsModal');
    const neglectModal = document.getElementById('membershipNeglectModal');
    const cancelButton = document.querySelector('[data-neglect-cancel]');
    const confirmButton = document.querySelector('[data-neglect-confirm]');
    const error = document.getElementById('membershipNeglectError');

    openButton.click();
    assert.equal(activeModal.hidden, false);
    assert.equal(document.body.style.overflow, 'hidden');
    listCard.click();
    neglectButton.click();

    assert.equal(neglectModal.hidden, false);
    assert.equal(neglectModal.getAttribute('aria-hidden'), 'false');
    assert.equal(activeModal.getAttribute('aria-hidden'), 'true');
    assert.equal(document.getElementById('membershipNeglectTitle').textContent, 'Remove Sample Card permanently?');
    assert.equal(document.activeElement, cancelButton);

    confirmButton.focus();
    const wrapForward = new dom.window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
    confirmButton.dispatchEvent(wrapForward);
    assert.equal(wrapForward.defaultPrevented, true);
    assert.equal(document.activeElement, cancelButton);
    const wrapBackward = new dom.window.KeyboardEvent('keydown', { key: 'Tab', shiftKey: true, bubbles: true, cancelable: true });
    cancelButton.dispatchEvent(wrapBackward);
    assert.equal(wrapBackward.defaultPrevented, true);
    assert.equal(document.activeElement, confirmButton);

    confirmButton.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
    assert.equal(neglectModal.hidden, true);
    assert.equal(document.body.style.overflow, 'hidden');
    assert.equal(activeModal.getAttribute('aria-hidden'), 'false');
    assert.equal(document.activeElement, neglectButton);

    neglectButton.click();
    confirmButton.click();
    assert.equal(confirmButton.disabled, true);
    assert.equal(cancelButton.disabled, true);
    assert.equal(calls.length, 1);
    confirmButton.click();
    assert.equal(calls.length, 1);
    assert.equal(calls[0].url, '/cards/42/neglect');
    assert.equal(calls[0].options.method, 'POST');
    assert.equal(calls[0].options.headers['X-CSRF-TOKEN'], 'csrf-token');

    resolveFetch({
        ok: false,
        json: async () => ({ message: 'Card removal is temporarily unavailable.' }),
    });
    await waitFor(() => !error.hidden);

    assert.equal(error.textContent, 'Card removal is temporarily unavailable.');
    assert.equal(confirmButton.disabled, false);
    assert.equal(cancelButton.disabled, false);
});

async function waitFor(predicate) {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (predicate()) return;
        await new Promise(resolve => setTimeout(resolve, 5));
    }
    assert.fail('Timed out waiting for the neglect modal request');
}
