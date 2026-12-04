// Settings for Mentora's e2e tests. How to start a safe test site: ../README.md
const { defineConfig, devices } = require('@playwright/test');

// The tests only run against a test site on this computer, on its own port (for example
// http://127.0.0.1:8000). XAMPP's normal address uses the real database, so it's refused.
function testSite() {
    const address = process.env.E2E_BASE_URL || '';
    if (!URL.canParse(address)) {
        throw new Error('Set E2E_BASE_URL to your test site first, for example http://127.0.0.1:8000 (see tests/README.md).');
    }
    const url = new URL(address);
    const onThisComputer = ['127.0.0.1', 'localhost'].includes(url.hostname);
    if (url.protocol !== 'http:' || !onThisComputer || url.port === '' || url.port === '80' || url.pathname !== '/') {
        throw new Error(`Stopped: ${address} isn't a safe test site. Use a separate test site such as http://127.0.0.1:8000 (see tests/README.md).`);
    }
    return url.origin;
}

module.exports = defineConfig({
    testDir: './specs',
    workers: 1, // one test at a time: they share one database
    forbidOnly: !!process.env.CI,
    reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
    use: {
        baseURL: testSite(),
        screenshot: 'only-on-failure',
        trace: 'retain-on-failure',
    },
    projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
