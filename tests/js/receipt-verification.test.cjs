const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');

const script = fs.readFileSync('public/js/shared/receipt-verification.js', 'utf8');
const partial = fs.readFileSync('resources/views/partials/bookings-board.blade.php', 'utf8');

class FakeElement {
    constructor(document, tagName = 'div', dataset = {}) {
        this.document = document;
        this.tagName = tagName.toUpperCase();
        this.dataset = dataset;
        this.listeners = {};
        this.attributes = {};
        this.queries = new Map();
        this.collections = new Map();
        this.hidden = false;
        this.disabled = false;
        this.value = '';
        this.textContent = '';
        this.children = [];
        this.matchesList = new Set();
    }

    addEventListener(type, handler) {
        this.listeners[type] = handler;
    }

    querySelector(selector) {
        return this.queries.get(selector) || null;
    }

    querySelectorAll(selector) {
        return this.collections.get(selector) || [];
    }

    setAttribute(name, value) {
        this.attributes[name] = value;
    }

    removeAttribute(name) {
        delete this.attributes[name];
    }

    getAttribute(name) {
        return this.attributes[name] || null;
    }

    matches(selector) {
        return this.matchesList.has(selector);
    }

    closest(selector) {
        if (selector === 'button' && this.tagName === 'BUTTON') return this;
        if (selector === '[hidden]' && this.hidden) return this;
        return null;
    }

    focus() {
        this.document.activeElement = this;
    }

    append(...elements) {
        this.children.push(...elements);
    }

    replaceChildren(...elements) {
        this.children = elements;
    }
}

function createFixture({
    camera = false,
    detectCode = true,
    permissionDenied = false,
    deferResponse = false,
} = {}) {
    const document = {
        hidden: false,
        activeElement: null,
        listeners: {},
        addEventListener(type, handler) {
            this.listeners[type] = handler;
        },
        createElement(tagName) {
            return new FakeElement(this, tagName);
        },
        querySelector(selector) {
            return selector === 'meta[name="csrf-token"]' ? { content: 'csrf-token' } : null;
        },
    };

    const element = (tagName = 'div', dataset = {}) => new FakeElement(document, tagName, dataset);
    const workspace = element();
    workspace.dataset.receiptVerifyUrl = '/receipts/verify';
    const openButton = element('button');

    const overlay = element();
    overlay.hidden = true;
    const dialog = element('section');
    const choiceScreen = element('section', { receiptScreen: 'choice' });
    const scanScreen = element('section', { receiptScreen: 'scan' });
    const typeScreen = element('section', { receiptScreen: 'type' });
    const resultScreen = element('section', { receiptScreen: 'result' });
    scanScreen.hidden = true;
    typeScreen.hidden = true;
    resultScreen.hidden = true;

    const scanForm = element('form', { receiptForm: 'scan' });
    const typeForm = element('form', { receiptForm: 'type' });
    const scanInput = element('input');
    const typeInput = element('input');
    scanForm.queries.set('input[name="code"]', scanInput);
    typeForm.queries.set('input[name="code"]', typeInput);
    const scanMessage = element('p');
    const cameraPanel = element();
    const cameraActions = element();
    const video = element('video');
    video.play = async () => {};
    const resultPanel = element();
    const detailsPanel = element();
    const scanError = element('p');
    const typeError = element('p');
    const scanMethod = element('button');
    const typeMethod = element('button');
    const backButton = element('button');
    const anotherButton = element('button');
    const closeButton = element('button');
    scanMethod.matchesList.add('[data-receipt-method="scan"]');
    typeMethod.matchesList.add('[data-receipt-method="type"]');
    backButton.matchesList.add('[data-receipt-back]');
    anotherButton.matchesList.add('[data-receipt-another]');
    closeButton.matchesList.add('[data-receipt-close]');
    const controls = [
        openButton, scanMethod, typeMethod, backButton, anotherButton, closeButton,
        scanInput, typeInput, element('button'), element('button'),
    ];

    dialog.queries.set('[data-receipt-screen]', choiceScreen);
    dialog.queries.set('[data-receipt-method="scan"]', scanMethod);
    dialog.queries.set('[data-receipt-method="type"]', typeMethod);
    dialog.queries.set('[data-receipt-form="scan"]', scanForm);
    dialog.queries.set('[data-receipt-form="type"]', typeForm);
    dialog.queries.set('[data-receipt-scan-message]', scanMessage);
    dialog.queries.set('[data-receipt-camera]', cameraPanel);
    dialog.queries.set('[data-receipt-camera-actions]', cameraActions);
    dialog.queries.set('[data-receipt-video]', video);
    dialog.queries.set('[data-receipt-result]', resultPanel);
    dialog.queries.set('[data-receipt-details]', detailsPanel);
    dialog.queries.set('[data-receipt-error="scan"]', scanError);
    dialog.queries.set('[data-receipt-error="type"]', typeError);
    dialog.queries.set('[data-receipt-back]', backButton);
    dialog.queries.set('[data-receipt-another]', anotherButton);
    dialog.queries.set('[role="dialog"]', dialog);
    dialog.collections.set('[data-receipt-screen]', [choiceScreen, scanScreen, typeScreen, resultScreen]);
    dialog.collections.set('button, input', controls);
    overlay.queries.set('[role="dialog"]', dialog);

    const fetchCalls = [];
    let resolveResponse;
    const stream = {
        stopped: false,
        getTracks() {
            return [{ stop: () => { this.stopped = true; } }];
        },
    };
    class TestBarcodeDetector {
        static async getSupportedFormats() {
            return ['qr_code'];
        }

        async detect() {
            return detectCode ? [{ rawValue: 'scanned-receipt-token' }] : [];
        }
    }
    const window = {
        BarcodeDetector: camera ? TestBarcodeDetector : undefined,
        clearTimeout() {},
        setTimeout() { return 1; },
        showToast() {},
    };
    const navigator = camera
        ? {
            mediaDevices: {
                getUserMedia: async () => {
                    if (permissionDenied) throw Object.assign(new Error('Permission denied'), { name: 'NotAllowedError' });
                    return stream;
                },
            },
        }
        : {};
    const context = {
        document,
        window,
        navigator,
        fetch: async (url, options) => {
            fetchCalls.push([url, options]);
            const response = {
                ok: true,
                async json() {
                    return { state: 'not_found', label: 'Not found', message: 'No receipt found.' };
                },
            };
            return deferResponse ? new Promise((resolve) => { resolveResponse = resolve; }) : response;
        },
        Date,
        String,
        Array,
        Promise,
    };
    document.getElementById = (id) => id === 'bookingsWorkspace' ? workspace : null;
    document.querySelector = (selector) => {
        if (selector === '[data-receipt-check-overlay]') return overlay;
        if (selector === '[data-receipt-check-open]') return openButton;
        if (selector === 'meta[name="csrf-token"]') return { content: 'csrf-token' };
        return null;
    };

    return {
        context, document, workspace, overlay, dialog, openButton, scanMethod, typeMethod,
        scanForm, typeForm, scanInput, typeInput, scanMessage, cameraPanel, stream, fetchCalls,
        controls, choiceScreen, scanScreen, typeScreen, resultScreen, backButton, closeButton,
        resolveResponse: (response) => resolveResponse(response),
    };
}

const openAndChoose = (fixture, methodButton) => {
    vm.runInNewContext(script, fixture.context);
    fixture.openButton.listeners.click();
    fixture.dialog.listeners.click({ target: methodButton });
};

test('the modal contains a choice screen with separate scan and type methods', () => {
    assert.match(partial, /data-receipt-screen="choice"/);
    assert.match(partial, /data-receipt-method="scan"[^>]*>[\s\S]*?Scan QR/);
    assert.match(partial, /data-receipt-method="type"[^>]*>[\s\S]*?Type receipt number/);
});

test('scan mode falls back to one scanner field when native camera APIs are missing', () => {
    const fixture = createFixture();
    openAndChoose(fixture, fixture.scanMethod);

    assert.equal(fixture.scanScreen.hidden, false);
    assert.equal(fixture.scanForm.hidden, false);
    assert.equal(fixture.cameraPanel.hidden, true);
    assert.match(fixture.scanMessage.textContent, /not available/i);
    assert.equal(fixture.document.activeElement, fixture.scanInput);
});

test('scan mode falls back to the scanner field with a clear camera permission error', async () => {
    const fixture = createFixture({ camera: true, permissionDenied: true });
    openAndChoose(fixture, fixture.scanMethod);
    await new Promise(setImmediate);
    await new Promise(setImmediate);

    assert.equal(fixture.scanForm.hidden, false);
    assert.match(fixture.scanMessage.textContent, /permission was denied/i);
    assert.equal(fixture.document.activeElement, fixture.scanInput);
});

test('typed receipt numbers and scanned tokens use the same POST endpoint and code field', async () => {
    const typed = createFixture();
    openAndChoose(typed, typed.typeMethod);
    typed.typeInput.value = ' SH-TEST-0001 ';
    typed.typeForm.listeners.submit({ preventDefault() {} });
    await new Promise(setImmediate);

    const scanned = createFixture({ camera: true });
    openAndChoose(scanned, scanned.scanMethod);
    await new Promise(setImmediate);
    await new Promise(setImmediate);

    assert.deepEqual(typed.fetchCalls.map(([url, options]) => [url, options.method, JSON.parse(options.body)]), [
        ['/receipts/verify', 'POST', { code: 'SH-TEST-0001' }],
    ]);
    assert.deepEqual(scanned.fetchCalls.map(([url, options]) => [url, options.method, JSON.parse(options.body)]), [
        ['/receipts/verify', 'POST', { code: 'scanned-receipt-token' }],
    ]);
    assert.equal(scanned.stream.stopped, true);
});

test('an in-flight check disables controls, blocks dismissal and duplicate submits, then clears the code', async () => {
    const fixture = createFixture({ deferResponse: true });
    openAndChoose(fixture, fixture.typeMethod);
    fixture.typeInput.value = 'SH-TEST-0001';
    fixture.typeForm.listeners.submit({ preventDefault() {} });
    fixture.typeForm.listeners.submit({ preventDefault() {} });

    assert.equal(fixture.dialog.attributes['aria-busy'], 'true');
    assert.equal(fixture.controls.every((control) => control.disabled), true);
    assert.equal(fixture.fetchCalls.length, 1);
    fixture.overlay.listeners.click({ target: fixture.overlay });
    assert.equal(fixture.overlay.hidden, false);

    fixture.resolveResponse({
        ok: true,
        async json() {
            return { state: 'not_found', label: 'Not found', message: 'No receipt found.' };
        },
    });
    await new Promise(setImmediate);

    assert.equal(fixture.dialog.attributes['aria-busy'], 'false');
    assert.equal(fixture.typeInput.value, '');
    assert.equal(fixture.resultScreen.hidden, false);
});

test('camera stops on Back, Close, Escape, and when the page is hidden', async () => {
    const startPreview = async () => {
        const fixture = createFixture({ camera: true, detectCode: false });
        openAndChoose(fixture, fixture.scanMethod);
        await new Promise(setImmediate);
        await new Promise(setImmediate);
        return fixture;
    };

    const back = await startPreview();
    assert.equal(back.document.activeElement, back.backButton);
    back.dialog.listeners.click({ target: back.backButton });
    assert.equal(back.stream.stopped, true);

    const close = await startPreview();
    close.dialog.listeners.click({ target: close.closeButton });
    assert.equal(close.stream.stopped, true);

    const escape = await startPreview();
    escape.document.listeners.keydown({ key: 'Escape', preventDefault() {} });
    assert.equal(escape.stream.stopped, true);
    assert.equal(escape.overlay.hidden, true);

    const hidden = await startPreview();
    hidden.document.hidden = true;
    hidden.document.listeners.visibilitychange();
    assert.equal(hidden.stream.stopped, true);
    assert.match(hidden.scanMessage.textContent, /page was hidden/i);
});
