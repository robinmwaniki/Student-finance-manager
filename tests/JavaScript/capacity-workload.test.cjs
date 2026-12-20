const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const workload = fs.readFileSync(
    path.resolve(__dirname, '../load/k6-capacity.js'),
    'utf8',
);
const legacyWorkload = fs.readFileSync(
    path.resolve(__dirname, '../load/k6-student-finance.js'),
    'utf8',
);

test('capacity workload reuses one authenticated session per virtual user', () => {
    assert.match(workload, /let authenticated = false;/);
    assert.match(workload, /if \(!authenticated\)\s*\{\s*login\(\);\s*\}/);
    assert.doesNotMatch(workload, /export default function \(\)\s*\{\s*login\(\);/);
    assert.match(workload, /authenticated = false;/);
    assert.match(workload, /Financial overview/);
});

test('capacity workload remains restricted to explicitly confirmed staging hosts', () => {
    assert.match(workload, /__ENV\.CONFIRM_STAGING !== 'true'/);
    assert.match(workload, /parsed\.hostname\.toLowerCase\(\) !== CONFIRMED_HOST/);
    assert.match(workload, /parsed\.protocol !== 'https:'/);
    assert.match(workload, /VUS > 1000/);
    assert.match(workload, /ALLOW_SYNTHETIC_WRITES !== 'true'/);
});

test('capacity workload rejects invalid or excessive run durations before starting', () => {
    assert.match(workload, /function durationMilliseconds\(value\)/);
    assert.match(workload, /MAX_DURATION_MS = 59\.5 \* 60 \* 1000/);
    assert.match(workload, /gracefulStop: '30s'/);
    assert.match(workload, /DURATION must be a valid positive k6 duration no longer than 59m30s/);
    assert.match(workload, /durationMs <= 0 \|\| durationMs > MAX_DURATION_MS/);
});

test('legacy workload requires an exact staging host and safe URL', () => {
    assert.match(legacyWorkload, /__ENV\.CONFIRM_STAGING !== 'true'/);
    assert.match(legacyWorkload, /parsed\.hostname\.toLowerCase\(\) !== CONFIRMED_HOST/);
    assert.match(legacyWorkload, /parsed\.protocol !== 'https:'/);
    assert.match(legacyWorkload, /parsed\.username \|\| parsed\.password \|\| parsed\.search \|\| parsed\.hash/);
});

test('legacy workload bounds VUs and duration before running', () => {
    assert.match(legacyWorkload, /VUS > 1000/);
    assert.match(legacyWorkload, /MAX_DURATION_MS = 59 \* 60 \* 1000/);
    assert.match(legacyWorkload, /staged ramp-up and ramp-down add another minute/);
    assert.match(legacyWorkload, /durationMs <= 0 \|\| durationMs > MAX_DURATION_MS/);
});

test('legacy mixed workload cannot write without explicit synthetic-write approval', () => {
    assert.match(legacyWorkload, /MODE === 'mixed' && __ENV\.ALLOW_SYNTHETIC_WRITES !== 'true'/);
});
