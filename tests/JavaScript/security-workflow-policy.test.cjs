const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const workflow = fs.readFileSync(
    path.resolve(__dirname, '../../.github/workflows/security.yml'),
    'utf8',
);

test('security workflow pins a current Trivy engine and SARIF uploader', () => {
    assert.match(workflow, /uses: aquasecurity\/trivy-action@v0\.36\.0/);
    assert.match(workflow, /version: v0\.77\.0/);
    assert.match(workflow, /uses: github\/codeql-action\/upload-sarif@v4/);
    assert.match(workflow, /uses: actions\/checkout@v5/);
});

test('security workflow retains all three scanners and SARIF upload', () => {
    assert.match(workflow, /scanners: vuln,misconfig,secret/);
    assert.match(workflow, /format: sarif/);
    assert.match(workflow, /output: trivy-results\.sarif/);
    assert.match(workflow, /security-events: write/);
});

test('security workflow does not hide findings with an ignore-unfixed policy', () => {
    assert.doesNotMatch(workflow, /ignore-unfixed:\s*true/);
    assert.doesNotMatch(workflow, /trivyignores:/);
});
