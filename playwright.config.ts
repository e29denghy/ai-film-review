import { defineConfig } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { resolve } from 'node:path';
const url = 'http://127.0.0.1:8797';
const password = (process.env.REVIEW_TEST_PASS ??= randomBytes(20).toString('hex'));
const db = resolve('storage/framework/testing/browser-' + randomBytes(10).toString('hex') + '.sqlite');
export default defineConfig({
    testDir: 'tests/Browser',
    timeout: 320000,
    workers: 1,
    use: {
        baseURL: url,
        launchOptions: { executablePath: process.env.CHROMIUM_PATH },
        viewport: { width: 1360, height: 930 },
    },
    webServer: {
        command: 'php tests/Browser/prepare.php && php -S 127.0.0.1:8797 -t public',
        env: {
            APP_ENV: 'testing',
            APP_URL: url,
            APP_DEBUG: 'false',
            DB_CONNECTION: 'sqlite',
            DB_DATABASE: db,
            DB_URL: '',
            FILM_REVIEW_LIVE_ENABLED: 'false',
            OPENAI_API_KEY: '',
            REVIEW_TEST_PASS: password,
        },
        url: url + '/login',
        reuseExistingServer: false,
    },
});
