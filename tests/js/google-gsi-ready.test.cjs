const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { JSDOM } = require('jsdom');

const helperSource = fs.readFileSync(
    path.resolve(__dirname, '../../public/js/auth/google-gsi-ready.js'),
    'utf8'
);

function createHelperDom({ includeScript = true, scriptBeforeHelper = true, useId = true } = {}) {
    const scriptTag = includeScript
        ? `<script ${useId ? 'id="googleIdentityServicesScript" ' : ''}src="https://accounts.google.com/gsi/client" async defer></script>`
        : '';

    const dom = new JSDOM(
        `<!doctype html><html><head>${scriptBeforeHelper ? scriptTag : ''}</head><body>${!scriptBeforeHelper ? scriptTag : ''}</body></html>`,
        {
            url: 'http://localhost/guest-book/payment',
            runScripts: 'outside-only',
        }
    );

    dom.window.eval(helperSource);
    return dom;
}

test('SideHouseGoogleReady resolves immediately when google.accounts.id is already available', async () => {
    const dom = createHelperDom();
    const gsiId = { initialize() {}, renderButton() {} };
    dom.window.google = { accounts: { id: gsiId } };

    const result = await dom.window.SideHouseGoogleReady();
    assert.equal(result, gsiId);
    dom.window.close();
});

test('SideHouseGoogleReady resolves when google.accounts.id arrives late via load/poll and finds script dynamically', async () => {
    const dom = createHelperDom({ includeScript: false });

    const script = dom.window.document.createElement('script');
    script.id = 'googleIdentityServicesScript';
    script.src = 'https://accounts.google.com/gsi/client';
    dom.window.document.head.appendChild(script);

    const gsiId = { initialize() {}, renderButton() {} };
    const promise = dom.window.SideHouseGoogleReady({ pollMs: 25, timeoutMs: 2000 });

    setTimeout(() => {
        dom.window.google = { accounts: { id: gsiId } };
        script.dispatchEvent(new dom.window.Event('load'));
    }, 30);

    const result = await promise;
    assert.equal(result, gsiId);
    dom.window.close();
});

test('SideHouseGoogleReady resolves via polling even without load event when script lacks explicit id', async () => {
    const dom = createHelperDom({ useId: false });
    const gsiId = { initialize() {}, renderButton() {} };

    const promise = dom.window.SideHouseGoogleReady({ pollMs: 20, timeoutMs: 2000 });

    setTimeout(() => {
        dom.window.google = { accounts: { id: gsiId } };
    }, 35);

    const result = await promise;
    assert.equal(result, gsiId);
    dom.window.close();
});

test('SideHouseGoogleReady rejects after timeout when google.accounts.id never becomes ready', async () => {
    const dom = createHelperDom();

    await assert.rejects(
        () => dom.window.SideHouseGoogleReady({ pollMs: 15, timeoutMs: 70 }),
        (error) => error && error.code === 'google-script-timeout'
    );
    dom.window.close();
});

test('SideHouseGoogleReady rejects on script error event and allows a fresh retry attempt afterward', async () => {
    const dom = createHelperDom();
    const script = dom.window.document.getElementById('googleIdentityServicesScript');

    const firstAttempt = dom.window.SideHouseGoogleReady({ pollMs: 20, timeoutMs: 2000 });
    setTimeout(() => {
        script.dispatchEvent(new dom.window.Event('error'));
    }, 15);

    await assert.rejects(
        () => firstAttempt,
        (error) => error && error.code === 'google-script-unavailable'
    );

    const gsiId = { initialize() {}, renderButton() {} };
    const secondAttempt = dom.window.SideHouseGoogleReady({ pollMs: 20, timeoutMs: 2000 });
    setTimeout(() => {
        dom.window.google = { accounts: { id: gsiId } };
        script.dispatchEvent(new dom.window.Event('load'));
    }, 20);

    const result = await secondAttempt;
    assert.equal(result, gsiId);
    dom.window.close();
});
