const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../../public/js/shared/motion.js'), 'utf8');
const motionModule = { exports: {} };
vm.runInNewContext(source, { module: motionModule });
const { formatMotionValue } = motionModule.exports;

test('motion formatter preserves currency, percent, decimals, suffixes, and grouping', () => {
    const cases = [
        ['₱1,234.50', 0.5, '₱617.25'],
        ['₱1,234.50', 1, '₱1,234.50'],
        ['14%', 0.5, '7%'],
        ['1,234 bookings', 0.5, '617 bookings'],
        ['2.50 hours', 0.5, '1.25 hours'],
        ['12.34 ms', 0.5, '6.17 ms'],
        ['$9,876.54', 0.25, '$2,469.14'],
        ['1,000.00', 0.75, '750.00'],
        ['0.00', 0.5, '0.00'],
        ['87.5%', 0.4, '35.0%'],
    ];

    for (const [target, progress, expected] of cases) {
        assert.equal(formatMotionValue(target, progress), expected);
    }
});
