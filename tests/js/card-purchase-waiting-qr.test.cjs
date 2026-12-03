const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const script = fs.readFileSync('public/js/payment/card-purchase-waiting.js', 'utf8');

test('card waiting page renders an HTTPS QR image URL', async (t) => {
    const { dom, image } = await loadQr('https://paymongo.example/qr.png');
    t.after(() => dom.window.close());

    assert.equal(image.getAttribute('src'), 'https://paymongo.example/qr.png');
});

test('card waiting page renders a valid PNG data URI', async (t) => {
    const dataUri = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/lE8AAAAASUVORK5CYII=';
    const { dom, image } = await loadQr(dataUri);
    t.after(() => dom.window.close());

    assert.equal(image.getAttribute('src'), dataUri);
});

test('card waiting page rejects non-HTTPS URLs and non-PNG data URIs', async (t) => {
    for (const value of [
        'http://paymongo.example/qr.png',
        'javascript:alert(1)',
        'data:image/svg+xml;base64,PHN2Zz4=',
        'data:image/png;base64,not-base64',
        '/qr.png',
    ]) {
        await t.test(value, async (subtest) => {
            const { dom, image, error } = await loadQr(value);
            subtest.after(() => dom.window.close());

            assert.equal(image.getAttribute('src'), null);
            assert.equal(error.hidden, false);
            assert.equal(
                dom.window.document.getElementById('qrErrorMessage').textContent,
                'The payment QR could not be displayed. Please retry.',
            );
        });
    }
});

async function loadQr(qrImageUrl) {
    const dom = new JSDOM(`<!doctype html>
        <html>
            <head><meta name="csrf-token" content="csrf-token"></head>
            <body>
                <main id="waitingPage" data-status-url="/status" data-qr-url="/qr"
                      data-initial-status="pending">
                    <h1 id="waitTitle"></h1>
                    <p id="waitStatus"></p>
                    <div id="waitCountdownRow"><span id="waitCountdown"></span></div>
                    <section class="wt-section">
                        <div id="qrBox">
                            <div id="qrLoading"></div>
                            <div id="qrImageWrap" hidden><img id="qrImage"></div>
                            <div id="qrError" hidden><span id="qrErrorMessage"></span></div>
                            <div id="qrStatusLine" hidden></div>
                        </div>
                    </section>
                    <button id="qrRetryBtn" type="button">Try again</button>
                </main>
            </body>
        </html>`, {
        runScripts: 'outside-only',
        url: 'https://sidehouse.test/card-purchase/waiting',
    });

    dom.window.fetch = async (url) => {
        if (url === '/status') return jsonResponse(200, { status: 'pending' });
        assert.equal(url, '/qr');
        return jsonResponse(200, { qr_image_url: qrImageUrl });
    };
    dom.window.eval(script);

    const image = dom.window.document.getElementById('qrImage');
    const error = dom.window.document.getElementById('qrError');
    await waitFor(() => image.getAttribute('src') !== null || !error.hidden);

    return { dom, image, error };
}

function jsonResponse(status, body) {
    return {
        ok: status >= 200 && status < 300,
        headers: { get: () => 'application/json' },
        json: async () => body,
    };
}

async function waitFor(predicate) {
    for (let attempt = 0; attempt < 100; attempt++) {
        if (predicate()) return;
        await new Promise(resolve => setTimeout(resolve, 5));
    }
    assert.fail('Timed out waiting for the QR image handling');
}
