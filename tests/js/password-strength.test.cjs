const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const strengthModule = { exports: {} };
vm.runInNewContext(fs.readFileSync('public/js/auth/password-strength.js', 'utf8'), {
    module: strengthModule,
    globalThis: {},
});
const { initialize, scorePassword } = strengthModule.exports;

test('scores empty, minimum-length, variety, and length milestones', () => {
    assert.deepEqual(
        { score: scorePassword('').score, label: scorePassword('').label },
        { score: 0, label: '' },
    );
    assert.equal(scorePassword('Short1!').score, 1);
    assert.equal(scorePassword('mapleforests').score, 1);
    assert.equal(scorePassword('MapleforestX').score, 2);
    assert.equal(scorePassword('Mapleforest9').score, 3);
    assert.equal(scorePassword('MapleStoneRiverCobalt').score, 4);
    assert.equal(scorePassword('CobaltRiver123!X').score, 5);
    assert.equal(scorePassword('MapleStoneRiverCobalt47!').label, 'Unique');
});

test('penalizes repeated patterns, sequences, common words, and account identifiers', () => {
    assert.equal(scorePassword('AAAAAAAAAAAAAAAAAAAA').score, 1);
    assert.equal(scorePassword('MapleMaple123!').score, 2);
    assert.equal(scorePassword('MapleStone1234').score, 2);
    assert.equal(scorePassword('PasswordMaple97!').score, 3);
    assert.equal(scorePassword('CobaltRiver47!', ['cobalt@example.com']).score, 2);
    assert.notEqual(scorePassword('MapleStoneRiverCobalt47!', ['cobalt']).score, 5);
});

test('updates meters and confirmation hints, recalculates identity, and resets UI', () => {
    const dom = new JSDOM(`<!doctype html><html><body>
        <form>
            <input id="username"><input id="email">
            <input id="password">
            <div id="registerPasswordStrength" data-score="0" role="status" hidden>
                <div class="password-strength-bars">
                    <span class="password-strength-segment"></span><span class="password-strength-segment"></span>
                    <span class="password-strength-segment"></span><span class="password-strength-segment"></span>
                    <span class="password-strength-segment"></span>
                </div>
                <span class="password-strength-label"></span>
                <span class="password-strength-helper" hidden>Use at least 12 characters</span>
            </div>
            <input id="password_confirmation">
            <p id="registerPasswordMatch" hidden></p>
        </form>
        <div id="password-reset-modal" hidden>
            <button type="button" data-password-reset-close>Close</button>
            <input id="password-reset-email">
            <form>
                <input id="password-reset-new-password">
                <div id="passwordResetStrength" data-score="0" role="status" hidden>
                    <div class="password-strength-bars">
                        <span class="password-strength-segment"></span><span class="password-strength-segment"></span>
                        <span class="password-strength-segment"></span><span class="password-strength-segment"></span>
                        <span class="password-strength-segment"></span>
                    </div>
                    <span class="password-strength-label"></span>
                    <span class="password-strength-helper" hidden>Use at least 12 characters</span>
                </div>
                <input id="password-reset-confirmation">
                <p id="passwordResetMatch" hidden></p>
            </form>
        </div>
    </body></html>`);

    try {
        const { document, Event, MouseEvent } = dom.window;
        initialize(document);

        const password = document.getElementById('password');
        const username = document.getElementById('username');
        const meter = document.getElementById('registerPasswordStrength');
        const confirmation = document.getElementById('password_confirmation');
        const matchHint = document.getElementById('registerPasswordMatch');

        username.value = 'cobalt';
        password.value = 'CobaltRiver47!';
        password.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(meter.dataset.score, '2');

        username.value = 'guest';
        username.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(meter.dataset.score, '3');

        confirmation.value = 'different';
        confirmation.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(matchHint.textContent, "Passwords don't match");
        confirmation.value = password.value;
        confirmation.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(matchHint.textContent, 'Passwords match');

        password.value = '';
        password.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(meter.hidden, true);
        assert.equal(meter.querySelector('.password-strength-label').textContent, '');
        confirmation.value = '';
        confirmation.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(matchHint.hidden, true);

        const resetModal = document.getElementById('password-reset-modal');
        const resetPassword = document.getElementById('password-reset-new-password');
        const resetMeter = document.getElementById('passwordResetStrength');
        resetPassword.value = 'CobaltRiver47!';
        resetPassword.dispatchEvent(new Event('input', { bubbles: true }));
        assert.equal(resetMeter.hidden, false);
        resetModal.hidden = false;
        resetModal.querySelector('[data-password-reset-close]')
            .dispatchEvent(new MouseEvent('click', { bubbles: true }));
        assert.equal(resetMeter.hidden, true);
    } finally {
        dom.window.close();
    }
});
