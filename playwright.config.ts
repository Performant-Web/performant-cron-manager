import path from 'node:path';
import { defineConfig, devices } from '@playwright/test';

// The e2e tests run against wp-env's tests site (port 8889), so the dev site (8888) keeps its data.
process.env.WP_ARTIFACTS_PATH ??= path.join( process.cwd(), 'artifacts' );
process.env.STORAGE_STATE_PATH ??= path.join( process.env.WP_ARTIFACTS_PATH, 'storage-states/admin.json' );

const baseURL = process.env.WP_BASE_URL || 'http://localhost:8889';

export default defineConfig( {
	testDir: './tests/e2e',
	outputDir: path.join( process.env.WP_ARTIFACTS_PATH, 'test-results' ),
	reporter: process.env.CI
		? [ [ 'github' ], [ 'list' ], [ 'html', { open: 'never', outputFolder: path.join( process.env.WP_ARTIFACTS_PATH, 'playwright-report' ) } ] ]
		: [ [ 'list' ] ],
	forbidOnly: !! process.env.CI,
	workers: 1,
	retries: process.env.CI ? 1 : 0,
	timeout: 100_000,
	globalSetup: './tests/e2e/global-setup.ts',
	use: {
		baseURL,
		headless: true,
		locale: 'en-US',
		storageState: process.env.STORAGE_STATE_PATH,
		actionTimeout: 10_000,
		trace: 'on',
		screenshot: 'on',
		video: 'on',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );
