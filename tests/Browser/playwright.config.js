import { defineConfig, devices } from '@playwright/test'
import { fileURLToPath } from 'node:url'
import { randomBytes } from 'node:crypto'

const root = fileURLToPath(new URL('../..', import.meta.url))
const baseURL = 'http://127.0.0.1:8123'

// One ephemeral verifier key per isolated browser run, inherited by the CLI fixture and both servers.
// Never source a production credential or change the application's verifier configuration.
if (process.env.OSK_BROWSER_E2E === '1') {
  process.env.INTERNAL_EXAM_STATION_VERIFIER_KEY_V1 ||= randomBytes(32).toString('hex')
  // Station list and readiness calculations require a positive freshness window
  // in both the HTTP server and standalone PHP fixtures.
  process.env.INTERNAL_EXAM_STATION_HEARTBEAT_FRESH_SECONDS ||= '90'
}

export default defineConfig({
  testDir: './specs',
  fullyParallel: true,
  workers: 2,
  retries: 0,
  forbidOnly: true,
  timeout: 45_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never' }], ['junit', { outputFile: 'test-results/junit.xml' }]],
  use: {
    baseURL,
    locale: 'pl-PL',
    timezoneId: 'Europe/Warsaw',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
  webServer: [
    {
      command: 'node tests/Browser/reset-mailbox.mjs',
      cwd: root,
      url: 'http://127.0.0.1:8125/health',
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: 'php artisan serve --no-reload --host=127.0.0.1 --port=8123',
      cwd: root,
      url: baseURL + '/login',
      reuseExistingServer: false,
      timeout: 60_000,
      env: {
        APP_ENV: 'local', APP_URL: baseURL, SAMPLE_DATA_ENABLED: 'true',
        LEARNER_BOOKING_ENABLED: 'true', CALENDAR_WORKTIME_ENABLED: 'true',
        PASSWORD_RESET_MAILER: 'smtp',
        PASSWORD_RESET_URL_TEMPLATE: baseURL + '/reset-password?token={token}',
        MAIL_SCHEME: 'smtp', MAIL_HOST: '127.0.0.1', MAIL_PORT: '2526',
        MAIL_URL: 'smtp://127.0.0.1:2526', MAIL_USERNAME: '', MAIL_PASSWORD: '',
        MAIL_FROM_ADDRESS: 'browser-no-reply@example.test', MAIL_EHLO_DOMAIN: 'localhost',
      },
    },
    {
      command: 'php artisan serve --host=127.0.0.1 --port=8124',
      cwd: root,
      url: 'http://127.0.0.1:8124/login',
      reuseExistingServer: false,
      timeout: 60_000,
      env: { APP_ENV: 'local', APP_URL: 'http://127.0.0.1:8124', SAMPLE_DATA_ENABLED: 'false', LEARNER_BOOKING_ENABLED: 'false' },
    },
  ],
})
