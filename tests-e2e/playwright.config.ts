import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
import dotenv from 'dotenv';

dotenv.config({ path: path.resolve(__dirname, '../.env') });
dotenv.config({ path: path.resolve(__dirname, '.env') });

export default defineConfig({
  testDir: './specs',
  fullyParallel: false,
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: 0,
  timeout: 3 * 60 * 1000,
  expect: { timeout: 20_000 },
  reporter: [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
  globalSetup: require.resolve('./src/global-setup.ts'),
  // OJO: este hook NO borra nada. Solo imprime credenciales y el guion de
  // verificación humana. La limpieza es un comando aparte: `npm run teardown`.
  globalTeardown: require.resolve('./src/global-report.ts'),
  use: {
    baseURL: process.env.MOODLE_URL ?? 'http://localhost:8080',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
    locale: 'es-ES',
    ...devices['Desktop Chrome'],
  },
});
