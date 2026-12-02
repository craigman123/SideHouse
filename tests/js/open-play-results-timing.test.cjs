const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const test = require('node:test');

const source = fs.readFileSync('public/js/shared/open-play-results.js', 'utf8');
const timingSource = [
    source.match(/    function playTimeStatus\(schedule, serverTime\) \{[\s\S]*?\n    \}/)[0],
    source.match(/    function resultsActionFor\(timeStatus, resultStatus\) \{[\s\S]*?\n    \}/)[0],
    source.match(/    function resultsToastFor\(action\) \{[\s\S]*?\n    \}/)[0],
].join('\n');
const context = {};
vm.runInNewContext(`${timingSource}\nglobalThis.timing = { playTimeStatus, resultsActionFor, resultsToastFor };`, context);

function openOverlayHarness(serverNow, status = 'draft', renderFails = false) {
    const calls = [];
    const banner = {};
    const payload = {
        result: {
            open_play_date: '2026-12-02',
            start_time: '14:00',
            end_time: '17:00',
            status,
            server_now: serverNow,
        },
    };
    const harness = {
        busy: false,
        selectedBlockId: null,
        previousFocus: null,
        result: null,
        correctionMode: false,
        finalizeConfirmation: { hidden: false },
        overlay: {
            hidden: true,
            dataset: {},
            querySelector: () => banner,
        },
        workspace: {
            dataset: {
                openPlayResultsReadOnlyMessage: '',
            },
        },
        message: { textContent: '' },
        dialog: { focus() {} },
        writeDisabled: false,
        showUrl: '/open-play-results/__BLOCK__',
        url: (template, values) => template.replace('__BLOCK__', String(values.BLOCK)),
        requestJson: async () => payload,
        syncServerClock: () => true,
        setResult: (value) => {
            if (renderFails) throw new Error('Results panel render failed.');
            harness.result = value.result;
        },
        showToast: (text, type) => calls.push({ text, type }),
        showCountdownToast: (start) => calls.push({ countdownStart: start }),
        runRequest: (action, onSuccess) => {
            harness.request = (async () => {
                try {
                    onSuccess(await action());
                } catch (error) {
                    calls.push({ renderError: error.message });
                }
            })();
        },
    };
    const dateTimeSources = [
        source.match(/    function parseManilaDateTime\(date, time\) \{[\s\S]*?\n    \}/)[0],
        source.match(/    function playSchedule\(play = result\) \{[\s\S]*?\n    \}/)[0],
    ].join('\n');
    const openOverlaySource = source.match(/    function openOverlay\(blockId, trigger\) \{[\s\S]*?\n    \}\n\n    function closeOverlay/)[0]
        .replace(/\n\n    function closeOverlay$/, '');
    class RequestError extends Error {}
    vm.runInNewContext(
        `${dateTimeSources}\n${timingSource}\n${openOverlaySource}\nglobalThis.openOverlay = openOverlay;`,
        Object.assign(harness, { RequestError }),
    );
    return { harness, calls };
}

test('play status uses the server-time window for future, running, and ended events', () => {
    const schedule = { start: 1000, end: 2000 };
    assert.equal(context.timing.playTimeStatus(schedule, 999), 'future');
    assert.equal(context.timing.playTimeStatus(schedule, 1000), 'running');
    assert.equal(context.timing.playTimeStatus(schedule, 2000), 'ended');
});

test('finalized events always open standings without a timing toast', () => {
    for (const timeStatus of ['future', 'running', 'ended']) {
        const action = context.timing.resultsActionFor(timeStatus, 'finalized');
        assert.equal(action, 'standings');
        assert.equal(context.timing.resultsToastFor(action), null);
    }
});

test('draft events show the running or ended toast and suppress future toasts', () => {
    assert.equal(context.timing.resultsActionFor('future', 'draft'), 'future');
    assert.equal(context.timing.resultsToastFor('future'), null);
    assert.equal(
        context.timing.resultsToastFor(context.timing.resultsActionFor('running', 'draft')),
        'Open play is in progress. Results can be finalized after it ends.',
    );
    assert.equal(
        context.timing.resultsToastFor(context.timing.resultsActionFor('ended', 'draft')),
        'This open play has ended and is not finalized yet.',
    );
    assert.match(source, /timer = window\.setInterval\(update, 1000\)/);
    assert.match(source, /observer\.disconnect\(\)/);
});

test('running and ended timing toasts are sent before results rendering can fail', async () => {
    const scenarios = [
        {
            serverNow: '2026-12-02T15:00:00+08:00',
            message: 'Open play is in progress. Results can be finalized after it ends.',
        },
        {
            serverNow: '2026-12-02T18:00:00+08:00',
            message: 'This open play has ended and is not finalized yet.',
        },
    ];

    for (const scenario of scenarios) {
        const { harness, calls } = openOverlayHarness(scenario.serverNow, 'draft', true);
        harness.openOverlay(42, { dataset: {} });
        await harness.request;
        assert.ok(calls.some((call) => call.text === scenario.message && call.type === 'success'));
        assert.ok(calls.some((call) => call.renderError === 'Results panel render failed.'));
    }
});

test('the Results click flow covers future, running, ended, and finalized states', async () => {
    const scenarios = [
        {
            serverNow: '2026-12-02T13:00:00+08:00',
            status: 'draft',
            isOpen: false,
            toast: null,
            countdown: true,
        },
        {
            serverNow: '2026-12-02T15:00:00+08:00',
            status: 'draft',
            isOpen: true,
            toast: 'Open play is in progress. Results can be finalized after it ends.',
        },
        {
            serverNow: '2026-12-02T18:00:00+08:00',
            status: 'draft',
            isOpen: true,
            toast: 'This open play has ended and is not finalized yet.',
        },
        {
            serverNow: '2026-12-02T13:00:00+08:00',
            status: 'finalized',
            isOpen: true,
            toast: null,
        },
    ];

    for (const scenario of scenarios) {
        const { harness, calls } = openOverlayHarness(scenario.serverNow, scenario.status);
        harness.openOverlay(42, { dataset: {} });
        await harness.request;
        assert.equal(harness.overlay.hidden, !scenario.isOpen);
        assert.equal(calls.some((call) => call.countdownStart !== undefined), Boolean(scenario.countdown));
        if (scenario.toast) {
            assert.ok(calls.some((call) => call.text === scenario.toast && call.type === 'success'));
        } else {
            assert.equal(calls.some((call) => call.text), false);
        }
    }
});
