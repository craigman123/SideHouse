const assert = require('node:assert/strict');
const fs = require('node:fs');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const source = fs.readFileSync('public/js/app.js', 'utf8');

test('warning and danger toasts have distinct icons and accessible roles', () => {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', {
        runScripts: 'outside-only',
    });
    const { window } = dom;
    const timeouts = [];
    window.setTimeout = (callback, delay) => {
        timeouts.push({ callback, delay });
        return timeouts.length;
    };

    try {
        window.eval(source);
        const warning = window.showToast('Running', 'warning');
        const danger = window.showToast('Ended', 'danger');

        assert.equal(warning.getAttribute('role'), 'status');
        assert.equal(danger.getAttribute('role'), 'alert');
        assert.notEqual(
            warning.querySelector('.toast-icon').innerHTML,
            danger.querySelector('.toast-icon').innerHTML,
        );
        assert.equal(warning.querySelector('.toast-close') !== null, true);
        assert.equal(danger.querySelector('.toast-close') !== null, true);
        assert.deepEqual(timeouts.map(({ delay }) => delay), [5000, 5000]);
    } finally {
        dom.window.close();
    }
});

test('existing success and error toast icons and roles remain unchanged', () => {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', {
        runScripts: 'outside-only',
    });
    const { window } = dom;
    window.setTimeout = () => 1;

    try {
        window.eval(source);
        const success = window.showToast('Saved', 'success');
        const error = window.showToast('Failed', 'error');

        assert.equal(success.getAttribute('role'), null);
        assert.equal(error.getAttribute('role'), null);
        assert.equal(success.querySelector('.toast-icon polyline') !== null, true);
        assert.equal(error.querySelector('.toast-icon circle') !== null, true);
        assert.equal(error.querySelector('.toast-icon line') !== null, true);
    } finally {
        dom.window.close();
    }
});
