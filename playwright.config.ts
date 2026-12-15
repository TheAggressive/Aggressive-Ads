import { defineConfig, devices } from '@playwright/test';

const baseURL = process.env.AGGR_E2E_BASE_URL ?? 'http://localhost:9960';
const outputDir = process.env.AGGR_E2E_OUTPUT_DIR ?? '.playwright-results';

/**
 * Whether to leave WebKit out of this run.
 *
 * Set only by the pull-request lane in CI. Unset everywhere else, so a local
 * run and a master run both exercise Safari.
 */
const skipWebKit = 'true' === process.env.AGGR_E2E_SKIP_WEBKIT;

/**
 * Whether this run is exercising an installed release archive.
 *
 * The artifact project is absent otherwise, because it targets a separate
 * WordPress on a different port. Left always-present it would fail every
 * ordinary run by looking for a plugin nothing had installed.
 */
const artifactRun = 'true' === process.env.AGGR_E2E_ARTIFACT;

/**
 * This runner's share of the suite, as `current/total`.
 *
 * Set only by CI, which gives each shard its own runner and its own
 * WordPress, so splitting never puts two tests on one site. Unset, the whole
 * suite runs. A malformed value fails the run instead of quietly running all
 * of it, or none.
 */
function shardFromEnv(
	value: string | undefined
): { current: number; total: number } | null {
	if ( undefined === value || '' === value ) {
		return null;
	}

	const match = /^(\d+)\/(\d+)$/.exec( value );
	const current = match ? Number( match[ 1 ] ) : 0;
	const total = match ? Number( match[ 2 ] ) : 0;

	if ( current < 1 || current > total ) {
		throw new Error(
			`AGGR_E2E_SHARD must be "current/total", got "${ value }".`
		);
	}

	return { current, total };
}

export default defineConfig( {
	testDir: './tests/e2e',
	fullyParallel: false,
	workers: 1,
	retries: 0,
	timeout: 60_000,
	expect: {
		timeout: 10_000,
	},
	forbidOnly: Boolean( process.env.CI ),
	shard: shardFromEnv( process.env.AGGR_E2E_SHARD ),
	globalSetup: './tests/e2e/global-setup.ts',
	globalTeardown: './tests/e2e/global-teardown.ts',
	/*
	 * `list` for the log, `html` for the artifact, and the custom one for the
	 * skip rule.
	 *
	 * The HTML report exists so a failed CI run leaves something a human can
	 * open. Without it `playwright-report/` was never created, and the job's
	 * upload step listed a path that could not exist — which is half of why a
	 * flake during the v1.4.0 release left nothing to diagnose.
	 *
	 * `open: 'never'` because CI has no browser to open it in, and a local run
	 * that pops a report server after every failure is a nuisance.
	 */
	reporter: [
		[ 'list' ],
		[ 'html', { open: 'never', outputFolder: 'playwright-report' } ],
		[ './tests/e2e/no-skipped-reporter.ts' ],
	],
	use: {
		baseURL,
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
		video: 'retain-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ] },
			testIgnore: [ /compatibility\//, /reflow\//, /artifact\// ],
		},
		// WebKit is opt-out rather than opt-in, so a local run and a master run
		// both get it and only the pull-request lane gives it up. Installing it
		// pulls in GStreamer and the rest of the multimedia stack — the packages
		// that were still downloading when this step timed out at twelve
		// minutes — while every Chromium project needs a fraction of that.
		//
		// The cost is real and bounded: a WebKit-only regression in the shared
		// dialog is caught at merge rather than in review. Still before release,
		// but after approval.
		...( skipWebKit
			? []
			: [
					{
						name: 'webkit-dialog',
						use: { ...devices[ 'Desktop Safari' ] },
						testMatch: /compatibility\/.*\.spec\.ts/,
					},
			  ] ),
		{
			name: 'chromium-reflow',
			use: {
				...devices[ 'Desktop Chrome' ],
				viewport: { width: 320, height: 800 },
			},
			testMatch: /reflow\/.*\.spec\.ts/,
		},
		...( artifactRun
			? [
					{
						name: 'artifact',
						use: { ...devices[ 'Desktop Chrome' ] },
						testMatch: /artifact\/.*\.spec\.ts/,
					},
			  ]
			: [] ),
	],
	outputDir,
} );
