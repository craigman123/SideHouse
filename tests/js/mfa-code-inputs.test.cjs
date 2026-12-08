const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const codeInputSource = fs.readFileSync('public/js/auth/six-digit-code-input.js', 'utf8');
const mfaInputSource = fs.readFileSync('public/js/auth/mfa-code-inputs.js', 'utf8');

test('MFA boxes sync the existing field and switch cleanly to recovery input', () => {
    const dom = new JSDOM(`<!doctype html><html><body>
        <form>
            <div class="mfa-code-entry" data-mfa-code-entry>
                <div data-mfa-code-boxes></div>
                <label data-mfa-recovery-label hidden>Recovery code</label>
                <input id="mfa-code" data-mfa-code-source name="code" maxlength="10" required>
                <button type="button" data-mfa-use-recovery>Use a recovery code instead</button>
                <button type="button" data-mfa-use-authenticator hidden>Use authenticator code</button>
            </div>
            <button type="submit" disabled>Verify</button>
        </form>
    </body></html>`, { runScripts: 'outside-only' });

    try {
        const { document, Event, KeyboardEvent, MouseEvent } = dom.window;
        dom.window.eval(codeInputSource);
        dom.window.eval(mfaInputSource);
        document.dispatchEvent(new Event('DOMContentLoaded'));

        const form = document.querySelector('form');
        const widget = document.querySelector('[data-mfa-code-entry]');
        const source = document.getElementById('mfa-code');
        const boxes = Array.from(document.querySelectorAll('[data-mfa-code-boxes] input'));
        const submit = form.querySelector('button[type="submit"]');
        let submitCount = 0;
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            submitCount += 1;
        });

        assert.equal(boxes.length, 6);
        assert.deepEqual(boxes.map((input) => input.getAttribute('aria-label')), [
            'Digit 1 of 6',
            'Digit 2 of 6',
            'Digit 3 of 6',
            'Digit 4 of 6',
            'Digit 5 of 6',
            'Digit 6 of 6',
        ]);
        assert.equal(boxes[0].inputMode, 'numeric');
        assert.equal(boxes[0].maxLength, 1);
        assert.equal(boxes[0].autocomplete, 'one-time-code');
        assert.equal(boxes[1].autocomplete, 'off');
        assert.equal(document.activeElement, boxes[0]);
        assert.equal(submit.disabled, true);

        boxes[0].value = '1';
        boxes[0].dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(document.activeElement, boxes[1]);
        for (let index = 1; index < boxes.length; index += 1) {
            boxes[index].value = String(index + 1);
            boxes[index].dispatchEvent(new Event('input', { bubbles: true }));
        }

        assert.equal(source.value, '123456');
        assert.equal(submit.disabled, false);
        assert.equal(submitCount, 0);

        boxes[5].dispatchEvent(new KeyboardEvent('keydown', { key: 'Backspace', bubbles: true, cancelable: true }));
        assert.equal(source.value, '12345');
        assert.equal(submit.disabled, true);

        widget.querySelector('[data-mfa-use-recovery]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));
        assert.equal(document.querySelector('[data-mfa-code-boxes]').hidden, true);
        assert.equal(source.classList.contains('mfa-code-source-visible'), true);
        assert.equal(source.value, '');
        assert.equal(document.activeElement, source);

        source.value = 'ABCD123456';
        source.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(submit.disabled, false);

        widget.querySelector('[data-mfa-use-authenticator]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));
        assert.equal(document.querySelector('[data-mfa-code-boxes]').hidden, false);
        assert.equal(source.classList.contains('mfa-code-source-visible'), false);
        assert.equal(source.value, '');
        assert.equal(submit.disabled, true);
        assert.equal(document.activeElement, boxes[0]);

        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', {
            value: { getData: () => '654321' },
        });
        boxes[0].dispatchEvent(paste);
        assert.equal(source.value, '654321');
        assert.equal(submit.disabled, false);

        widget.mfaCodeInput.setError(true);
        boxes[0].value = '9';
        boxes[0].dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(widget.dataset.error, undefined);
        assert.equal(source.value, '954321');
    } finally {
        dom.window.close();
    }
});

test('the shared helper keeps its password-reset API and distributes pasted digits', () => {
    const dom = new JSDOM('<!doctype html><html><body><div id="code-boxes"></div></body></html>', {
        runScripts: 'outside-only',
    });

    try {
        const { document, Event } = dom.window;
        dom.window.eval(codeInputSource);
        const helper = dom.window.createSixDigitCodeInput(document.getElementById('code-boxes'));
        const inputs = Array.from(document.querySelectorAll('#code-boxes input'));
        const paste = new Event('paste', { bubbles: true, cancelable: true });
        Object.defineProperty(paste, 'clipboardData', {
            value: { getData: () => '12 34-56' },
        });
        inputs[0].dispatchEvent(paste);

        assert.equal(helper.value(), '123456');
        helper.clear();
        assert.equal(helper.value(), '');
    } finally {
        dom.window.close();
    }
});
