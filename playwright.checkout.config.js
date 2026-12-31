const { defineConfig, devices } = require('@playwright/test');

module.exports = defineConfig({
  testDir: './tests/e2e/regression',
  testMatch: [
    'checkout-review.spec.js', 'inline-cart.spec.js', 'checkout-analytics.spec.js',
    'consent-commerce.spec.js', 'checkout-autofill.spec.js', 'checkout-phone.spec.js',
    'wompi-mobile-open.spec.js', 'offer-window.spec.js',
  ],
  workers: 1,
  retries: 0,
  timeout: 60000,
  expect: { timeout: 10000 },
  reporter: process.env.CI ? [['list'], ['./tests/ci/checkout-reporter.cjs']] : 'list',
  forbidOnly: true,
  use: {
    baseURL: 'https://bsc.local',
    timezoneId: 'America/Bogota',
    locale: 'es-CO',
    reducedMotion: 'reduce',
    ignoreHTTPSErrors: true,
    serviceWorkers: 'block',
    navigationTimeout: 45000,
    actionTimeout: 15000,
  },
  projects: [
    { name: 'mobile', use: { browserName: 'chromium', isMobile: true, hasTouch: true, viewport: { width: 390, height: 844 } } },
    { name: 'webkit-iphone', use: { ...devices['iPhone 13'], browserName: 'webkit' } },
  ],
});
