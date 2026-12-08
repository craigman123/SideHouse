const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const paymentJs = fs.readFileSync(path.resolve(__dirname, '../../public/js/guest/payment.js'), 'utf8');
const bookJs = fs.readFileSync(path.resolve(__dirname, '../../public/js/config/book.js'), 'utf8');
const guestBookJs = fs.readFileSync(path.resolve(__dirname, '../../public/js/booking/guest-book.js'), 'utf8');

test('guest payment step displays duplicate open play message instead of redirecting when confirm returns open_play_already_booked', async () => {
    const dom = new JSDOM(`
        <!doctype html><html><body>
            <div id="paymentPage"
                 data-court-id="1"
                 data-court-block-id="42"
                 data-open-play-already-booked="0"
                 data-date="2030-05-15"
                 data-slots='["2030-05-15 14:00"]'
                 data-equipment="[]"
                 data-store-url="/guest-book"
                 data-waiting-url-template="/guest-book/__ID__/waiting"
                 data-receipt-url-template="/guest-book/__ID__/receipt"
                 data-landing-url="/"
                 data-credit-nonce-url="/guest/credit/nonce"
                 data-credit-verify-url="/guest/credit/verify"
                 data-credit-state-url="/guest/credit/state"
                 data-credit-switch-url="/guest/credit/switch">
                <input id="guestName" value="Guest Name">
                <input id="guestContact" value="09171234567">
                <input id="guestEmailSaved" value="guest@example.test">
                <div id="googleSignInBtn"></div>
                <div id="guestEmailConfirmed"></div>
                <span id="guestEmailConfirmedAddress"></span>
                <strong id="guestGoogleName"></strong>
                <img id="guestGooglePicture">
                <span id="guestGoogleInitials"></span>
                <button id="guestEmailChange"></button>
                <label id="guestEmailLabel"></label>
                <div class="guest-credit-overview"></div>
                <dialog id="guestEmailSwitchDialog"><p id="guestEmailSwitchMessage"></p><p id="guestEmailSwitchStatus"></p><div id="guestEmailSwitchGoogleButton"></div><button id="guestEmailSwitchRetry"></button><button id="guestEmailSwitchCancel"></button></dialog>
                <div id="paymentGrid"></div>
                <strong id="summaryPayment"></strong>
                <p id="openPlayDuplicateNotice" hidden></p>
                <strong id="summaryTotal">₱150.00</strong>
                <button id="backToEquipment2"></button>
                <button id="confirmBooking">Confirm Booking</button>
            </div>
            <div id="toastContainer"></div>
        </body></html>
    `, { url: 'http://localhost/guest-book/payment', runScripts: 'outside-only' });

    const { window } = dom;
    window.HTMLDialogElement = window.HTMLDialogElement || function () {};
    window.fetch = async (url, options) => {
        if (String(url).includes('/guest/credit/switch')) {
            return { ok: true, status: 200, json: async () => ({ cleared: true }) };
        }
        if (String(url).includes('/guest/credit/state')) {
            return { ok: true, status: 200, json: async () => ({ verified: true, email: 'guest@example.test' }) };
        }
        if (options && options.method === 'POST') {
            return {
                ok: false,
                status: 422,
                json: async () => ({
                    code: 'open_play_already_booked',
                    message: "You've already booked this open play session.",
                }),
            };
        }
        return { ok: true, status: 200, json: async () => ({}) };
    };

    window.eval(paymentJs);

    // Wait for /guest/credit/state hydration and click Confirm Booking.
    await new Promise((r) => setTimeout(r, 30));
    window.document.getElementById('confirmBooking').click();
    await new Promise((r) => setTimeout(r, 30));

    const notice = window.document.getElementById('openPlayDuplicateNotice');
    assert.equal(notice.hidden, false);
    assert.equal(notice.textContent, "You've already booked this open play session.");
    assert.ok(window.document.getElementById('toastContainer').textContent.includes("You've already booked this open play session."));

    dom.window.close();
});

test('user and guest booking scripts mark already_booked open play join buttons disabled with message', () => {
    for (const source of [bookJs, guestBookJs]) {
        assert.ok(source.includes('already_booked'));
        assert.ok(source.includes("You've already booked this open play session."));
        assert.ok(source.includes('toggle.disabled = true'));
    }
});
