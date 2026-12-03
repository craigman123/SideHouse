const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/payment/qr-cache.js', 'utf8');

test('QR failure shows retry guidance and Try again sends another request', async () => {
    const dom = new JSDOM(`<!doctype html>
        <html>
            <head><meta name="csrf-token" content="csrf-token"></head>
            <body>
                <div id="waitingPage" data-booking-id="42" data-status-url="/status"
                     data-create-qr-url="/book/payment/qrph" data-landing-url="/my-bookings"></div>
                <div id="qrBox">
                    <div id="qrSkeleton"></div>
                    <div id="qrImageWrap" hidden><img id="qrImage"></div>
                    <div id="qrLoading"></div>
                    <div id="qrError" hidden>QR unavailable.<br>
                        <button id="qrRetryBtn" type="button">Try again</button>
                    </div>
                    <div id="qrStatusLine" hidden></div>
                </div>
            </body>
        </html>`, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.test/book/bookings/42/waiting',
    });

    let qrRequests = 0;
    dom.window.console.error = () => {};
    dom.window.fetch = async (url, options = {}) => {
        if (String(url).startsWith('/status')) {
            return jsonResponse(200, { status: 'pending' });
        }

        assert.equal(url, '/book/payment/qrph');
        assert.equal(options.credentials, 'same-origin');
        qrRequests++;
        if (qrRequests === 1) {
            return jsonResponse(403, { message: 'Forbidden' });
        }
        return jsonResponse(200, { qr_image_url: 'https://sidehouse.test/qr.png' });
    };

    dom.window.eval(script);

    await waitFor(() => qrRequests === 1);
    const error = dom.window.document.getElementById('qrError');
    const retry = dom.window.document.getElementById('qrRetryBtn');

    assert.equal(error.hidden, false);
    assert.match(error.textContent, /Couldn't load your QR code\. Please try again\./);
    assert.equal(retry.textContent.trim(), 'Try again');

    retry.click();
    await waitFor(() => qrRequests === 2);

    dom.window.close();
});

function jsonResponse(status, body) {
    return {
        ok: status >= 200 && status < 300,
        status,
        json: async () => body,
    };
}

async function waitFor(predicate) {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (predicate()) return;
        await new Promise(resolve => setTimeout(resolve, 5));
    }
    assert.fail('Timed out waiting for the QR request');
}
