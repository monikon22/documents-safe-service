import { defineConfig, devices } from '@playwright/test';

// Environment (set by docker-compose.test.yml, see scripts/run-e2e.sh):
//   E2E_BASE_URL     application under test (default http://localhost:8080; in the runner
//                    http://documents-app:8000, because a bare `app` host is HSTS-preloaded)
//   E2E_MAILPIT_URL  Mailpit web UI / REST API (read by tests/e2e/support/mailpit.ts)
//   E2E_WORKERS      worker count or a percentage such as 50% (default 50% of the CPUs)
//   CI               set by GitHub Actions: two retries instead of none
const baseURL = process.env.E2E_BASE_URL ?? 'http://localhost:8080';
// Playwright wants a number or a percentage string; the environment only has strings.
const workersEnv = process.env.E2E_WORKERS;
const workers = workersEnv ? (/^\d+$/.test(workersEnv) ? Number(workersEnv) : workersEnv) : '50%';

export default defineConfig({
    testDir: 'tests/e2e/specs',
    outputDir: 'test-results',
    // The notification path (outbox relay every 10 s, RabbitMQ, mail) needs more than the default 30 s.
    timeout: 60_000,
    fullyParallel: true,
    forbidOnly: !!process.env.CI,
    retries: process.env.CI ? 2 : 0,
    workers,
    reporter: [
        ['list'],
        ['html', { outputFolder: 'playwright-report', open: 'never' }],
        ['junit', { outputFile: 'test-results/junit.xml' }],
    ],
    use: {
        baseURL,
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
    },
    projects: [
        { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
        { name: 'firefox', use: { ...devices['Desktop Firefox'] } },
        { name: 'webkit', use: { ...devices['Desktop Safari'] } },
        { name: 'mobile-chromium', use: { ...devices['Pixel 7'] } },
    ],
});
