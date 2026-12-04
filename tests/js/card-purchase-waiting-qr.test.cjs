const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const vm = require('node:vm');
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

test('card waiting page exposes the PayMongo test authorization link in test mode', async (t) => {
    const testUrl = 'https://test.paymongo.com/qrph/authorize';
    const { dom, testPaymentLink } = await loadQr('https://paymongo.example/qr.png', {
        testMode: true,
        testUrl,
    });
    t.after(() => dom.window.close());

    assert.equal(testPaymentLink.hidden, false);
    assert.equal(testPaymentLink.href, testUrl);
    assert.equal(testPaymentLink.target, '_blank');
    assert.equal(testPaymentLink.rel, 'noopener noreferrer');
    assert.match(testPaymentLink.getAttribute('aria-label'), /Authorize this Card purchase/);
});

test('card waiting page hides the PayMongo test link in live mode and after hold expiry', async (t) => {
    const testUrl = 'https://test.paymongo.com/qrph/authorize';
    const live = await loadQr('https://paymongo.example/qr.png', { testUrl });
    t.after(() => live.dom.window.close());
    assert.equal(live.testPaymentLink.hidden, true);
    assert.equal(live.testPaymentLink.hasAttribute('href'), false);

    const expired = await loadQr('https://paymongo.example/qr.png', {
        testMode: true,
        testUrl,
        expiresAt: new Date(Date.now() - 1000).toISOString(),
    });
    t.after(() => expired.dom.window.close());
    assert.equal(expired.testPaymentLink.hidden, true);
    assert.equal(expired.testPaymentLink.hasAttribute('href'), false);
});

test('card waiting page hides and clears the test link when payment expires', async (t) => {
    const { dom, testPaymentLink, qrSection } = await loadQr('https://paymongo.example/qr.png', {
        testMode: true,
        testUrl: 'https://test.paymongo.com/qrph/authorize',
        status: 'expired',
    });
    t.after(() => dom.window.close());

    await waitFor(() => qrSection.hidden);
    assert.equal(testPaymentLink.hidden, true);
    assert.equal(testPaymentLink.hasAttribute('href'), false);
});

test('card waiting page redirects to confirmation when the status poll reports paid', async (t) => {
    let redirectedTo = null;
    const dom = new JSDOM(`<!doctype html>
        <html>
            <head><meta name="csrf-token" content="csrf-token"></head>
            <body>
                <main id="waitingPage" data-status-url="/status" data-qr-url="/qr"
                      data-confirmation-url="/confirmation" data-initial-status="pending"
                      data-paymongo-test-mode="false">
                    <h1 id="waitTitle"></h1>
                    <p id="waitStatus"></p>
                    <div id="waitCountdownRow"><span id="waitCountdown"></span></div>
                    <section class="wt-section">
                        <div id="qrBox">
                            <div id="qrLoading"></div>
                            <div id="qrImageWrap" hidden><img id="qrImage"></div>
                            <div id="qrError" hidden><span id="qrErrorMessage"></span></div>
                            <div id="qrStatusLine" hidden></div>
                            <a id="qrTestPaymentLink" hidden></a>
                        </div>
                    </section>
                    <button id="qrRetryBtn" type="button">Try again</button>
                </main>
            </body>
        </html>`, {
        url: 'https://sidehouse.test/card-purchase/waiting',
    });
    t.after(() => dom.window.close());

    const window = new Proxy(dom.window, {
        get(target, property) {
            if (property === 'location') {
                return { replace: (url) => { redirectedTo = url; } };
            }
            if (property === 'setInterval' || property === 'setTimeout') return () => 1;
            if (property === 'clearInterval' || property === 'clearTimeout') return () => {};
            const value = Reflect.get(target, property, target);
            return typeof value === 'function' ? value.bind(target) : value;
        },
    });
    const context = {
        window,
        document: dom.window.document,
        URL,
        URLSearchParams,
        Promise,
        Date,
        String,
        console,
        setTimeout: () => 1,
        setInterval: () => 1,
        clearTimeout: () => {},
        clearInterval: () => {},
        fetch: async (url) => url === '/status'
            ? jsonResponse(200, { status: 'paid' })
            : jsonResponse(200, { qr_image_url: 'https://paymongo.example/qr.png' }),
    };

    vm.runInNewContext(script, context);
    await waitFor(() => redirectedTo !== null);
    assert.equal(redirectedTo, '/confirmation');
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

test('card waiting page rejects unsafe PayMongo test URLs', async (t) => {
    for (const testUrl of [
        'http://test.paymongo.com/authorize',
        'https://paymongo.com.evil.example/authorize',
        'https://user@test.paymongo.com/authorize',
        'https://test.paymongo.com:444/authorize',
    ]) {
        await t.test(testUrl, async (subtest) => {
            const { dom, testPaymentLink } = await loadQr('https://paymongo.example/qr.png', {
                testMode: true,
                testUrl,
            });
            subtest.after(() => dom.window.close());

            assert.equal(testPaymentLink.hidden, true);
            assert.equal(testPaymentLink.hasAttribute('href'), false);
        });
    }
});

async function loadQr(qrImageUrl, options = {}) {
    const {
        testMode = false,
        testUrl = null,
        status = 'pending',
        expiresAt = null,
    } = options;
    const expiryAttribute = expiresAt ? `data-expires-at="${expiresAt}"` : '';
    const dom = new JSDOM(`<!doctype html>
        <html>
            <head><meta name="csrf-token" content="csrf-token"></head>
            <body>
                <main id="waitingPage" data-status-url="/status" data-qr-url="/qr"
                      data-initial-status="pending"
                      data-paymongo-test-mode="${testMode ? 'true' : 'false'}"
                      ${expiryAttribute}>
                    <h1 id="waitTitle"></h1>
                    <p id="waitStatus"></p>
                    <div id="waitCountdownRow"><span id="waitCountdown"></span></div>
                    <section class="wt-section">
                        <div id="qrBox">
                            <div id="qrLoading"></div>
                            <div id="qrImageWrap" hidden><img id="qrImage"></div>
                            <div id="qrError" hidden><span id="qrErrorMessage"></span></div>
                            <div id="qrStatusLine" hidden></div>
                            <a id="qrTestPaymentLink" hidden target="_blank" rel="noopener noreferrer"
                               aria-label="Authorize this Card purchase in PayMongo test mode">
                                Authorize payment (test mode)
                            </a>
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
        if (url === '/status') return jsonResponse(200, { status });
        assert.equal(url, '/qr');
        return jsonResponse(200, {
            qr_image_url: qrImageUrl,
            ...(testUrl === null ? {} : { test_url: testUrl }),
        });
    };
    dom.window.eval(script);

    const image = dom.window.document.getElementById('qrImage');
    const error = dom.window.document.getElementById('qrError');
    const testPaymentLink = dom.window.document.getElementById('qrTestPaymentLink');
    const qrSection = dom.window.document.querySelector('.wt-section');
    await waitFor(() => image.getAttribute('src') !== null || !error.hidden);

    return { dom, image, error, testPaymentLink, qrSection };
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
