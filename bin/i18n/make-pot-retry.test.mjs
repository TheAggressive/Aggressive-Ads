/**
 * The make-pot retry in `aggr_i18n_make_pot()`.
 *
 * WP-CLI 2.12 fails the whole run when `develop.svn.wordpress.org` times out,
 * so the POT step retries that one error. These run the real shell function
 * with `aggr_i18n_wp` replaced by a stand-in that fails a set number of times,
 * because what CI reads is the exit status and how often the extractor ran.
 *
 * The cases are the ways the retry could be wrong: not retrying the outage,
 * retrying forever, and retrying an unrelated failure that should stop at once.
 */

import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const LIB = fileURLToPath( new URL( './lib.sh', import.meta.url ) );

const OUTAGE =
	"Error: Failed to get url 'https://develop.svn.wordpress.org/trunk/src/wp-includes/block-i18n.json': cURL error 28: Operation timed out after 10002 milliseconds with 0 bytes received.";

/**
 * Runs `aggr_i18n_make_pot()` against a stand-in extractor.
 *
 * @param {number} failures How many runs fail before one succeeds.
 * @param {string} error    What a failing run prints to stderr.
 * @return {{ status: number|null, runs: number, stdout: string, stderr: string }}
 */
function run( failures, error = OUTAGE ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'aggr-make-pot-' ) );
	const count = path.join( dir, 'runs' );
	fs.writeFileSync( count, '0' );

	const script = `
		source "$LIB"
		sleep() { :; }
		aggr_i18n_wp() {
			local runs=$(( $(< "$COUNT") + 1 ))
			printf '%s' "$runs" > "$COUNT"
			if (( runs <= FAILURES )); then
				printf '%s\\n' "$ERROR" >&2
				return 1
			fi
			printf 'ok\\n' > "$OUT"
		}
		aggr_i18n_make_pot "$OUT"
	`;

	try {
		const result = spawnSync( 'bash', [ '-c', script ], {
			encoding: 'utf8',
			env: {
				...process.env,
				LIB,
				COUNT: count,
				OUT: path.join( dir, 'out.pot' ),
				FAILURES: String( failures ),
				ERROR: error,
			},
		} );

		return {
			status: result.status,
			runs: Number( fs.readFileSync( count, 'utf8' ) ),
			stdout: result.stdout,
			stderr: result.stderr,
		};
	} finally {
		fs.rmSync( dir, { recursive: true, force: true } );
	}
}

test( 'a run that works first time runs once', () => {
	const result = run( 0 );

	assert.equal( result.status, 0 );
	assert.equal( result.runs, 1 );
} );

test( 'a wordpress.org timeout is retried until make-pot succeeds', () => {
	const result = run( 2 );

	assert.equal( result.status, 0 );
	assert.equal( result.runs, 3 );
} );

test( 'a timeout that outlasts three attempts fails the gate', () => {
	const result = run( 5 );

	assert.notEqual( result.status, 0 );
	assert.equal( result.runs, 3 );
	assert.match( result.stderr, /develop\.svn\.wordpress\.org/ );
	assert.doesNotMatch(
		result.stdout,
		/attempt 4/,
		'The last attempt announced a retry that never runs.'
	);
} );

test( 'any other failure stops at once rather than being retried', () => {
	const result = run( 5, 'Error: Could not parse inc/broken.php.' );

	assert.notEqual( result.status, 0 );
	assert.equal( result.runs, 1 );
	assert.match( result.stderr, /Could not parse/ );
} );
