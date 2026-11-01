const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
    testDir: '.',
    testMatch: '*.spec.js',
    workers: 1,
    timeout: 15 * 60 * 1000,
    expect: { timeout: 15000 },
    reporter: [['list']],
    use: {
        baseURL: 'http://127.0.0.1:8080',
        locale: 'fr-FR',
        timezoneId: 'Africa/Abidjan',
        actionTimeout: 15000,
        navigationTimeout: 30000,
        trace: 'retain-on-failure',
    },
    projects: [
        { name: 'ordinateur', use: { ...devices['Desktop Chrome'], viewport: { width: 1280, height: 800 } } },
        { name: 'telephone', use: { ...devices['Pixel 7'] } },
    ],
});
