import { defineConfig } from '@playwright/test'

export default defineConfig({
  testMatch: '*.spec.js',
  outputDir: 'local/results',
  reporter: [['list'], ['html', { outputFolder: 'local/report', open: 'never' }]],
  // One site that goes from connected to disconnected, so one test at a time.
  workers: 1,
  timeout: 60_000,
  expect: { timeout: 15_000 },
  use: {
    baseURL: 'http://localhost:8096',
    viewport: { width: 1280, height: 900 },
    locale: 'en-GB',
    timezoneId: 'Europe/Amsterdam',
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    // The widget's fonts only make every page wait.
    launchOptions: { args: ['--host-resolver-rules=MAP *.typekit.net ~NOTFOUND'] },
  },
  webServer: { command: 'node serve-widget.js', url: 'http://localhost:8097/version.json' },
})
