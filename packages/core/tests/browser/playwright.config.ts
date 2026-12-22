import { defineConfig } from '@playwright/test';
import { PORT } from './secret';

export default defineConfig({
  testDir: '.',
  fullyParallel: false,
  // Serialize: the backend is a single-threaded `php -S`, so running spec files in
  // parallel makes one test's slow request (e.g. WebP variant generation) block
  // another's, causing action/expect timeouts. One worker = no cross-file
  // contention (the flake source for preview-zoom et al. under full-suite load).
  workers: 1,
  // In CI, stop after 5 failures: one broken shared path used to burn 17 minutes
  // failing every remaining spec. Locally the whole suite still runs.
  maxFailures: process.env.CI ? 5 : 0,
  globalSetup: './global-setup.ts',
  globalTeardown: './global-teardown.ts',
  // A failure in CI leaves a trace (DOM snapshots, network, console) to read afterwards: two flakes
  // (lazy-chunks trash, ai-test status 0) could not be reproduced locally. Off locally.
  use: { baseURL: `http://127.0.0.1:${PORT}`, trace: process.env.CI ? 'retain-on-failure' : 'off' },
  webServer: {
    command: `php -S 127.0.0.1:${PORT} router.php`,
    cwd: '../..',
    url: `http://127.0.0.1:${PORT}/public/`,
    reuseExistingServer: false,
    timeout: 30_000,
  },
  projects: [{ name: 'chromium', use: { browserName: 'chromium' } }],
});
