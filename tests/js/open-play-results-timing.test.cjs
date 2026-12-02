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
