/**
 * Tests for the npm audit gate.
 *
 * The gate exists because `pnpm audit --ignore <id>` exited 0 without auditing,
 * and CI read the exit code. Each test is a report that must not pass, or the
 * one shape that must.
 */

import assert from 'node:assert/strict';
import test from 'node:test';

import { judgeAudit } from './check-npm-audit.mjs';

function report( advisories = {}, totalDependencies = 1877 ) {
	return { advisories, metadata: { totalDependencies } };
}

function advisory( severity, module_name = 'qs' ) {
	return {
		severity,
		module_name,
		github_advisory_id: 'GHSA-aaaa-bbbb-cccc',
		title: 'A flaw',
		findings: [ { version: '6.15.5' }, { version: '6.15.5' } ],
	};
}

test( 'a clean audit of a real tree passes', () => {
	assert.deepEqual( judgeAudit( report() ), [] );
} );

test( 'an audit that examined nothing fails, whatever its exit code was', () => {
	assert.match(
		judgeAudit( report( {}, 0 ) )[ 0 ],
		/examined no dependencies/
	);
	assert.match(
		judgeAudit( { advisories: {} } )[ 0 ],
		/examined no dependencies/
	);
} );

test( 'no report at all fails', () => {
	assert.match( judgeAudit( null )[ 0 ], /no report/ );
	assert.match(
		judgeAudit( 'No new vulnerabilities were ignored' )[ 0 ],
		/no report/
	);
} );

test( 'a registry error fails with its message', () => {
	assert.match(
		judgeAudit( {
			error: {
				code: 'ERR_PNPM_AUDIT_BAD_RESPONSE',
				message: 'timed out',
			},
		} )[ 0 ],
		/the audit failed: timed out/
	);
} );

test( 'every advisory at moderate or above fails, named once with its version', () => {
	const problems = judgeAudit(
		report( {
			1: advisory( 'moderate' ),
			2: advisory( 'high', 'undici' ),
			3: advisory( 'critical', 'shell-quote' ),
		} )
	);

	assert.equal( problems.length, 3 );
	assert.ok(
		problems.includes( 'moderate qs@6.15.5 GHSA-aaaa-bbbb-cccc: A flaw' )
	);
	assert.ok(
		problems.some( ( line ) => line.startsWith( 'critical shell-quote@' ) )
	);
} );

test( 'low and info advisories do not fail', () => {
	assert.deepEqual(
		judgeAudit( report( { 1: advisory( 'low' ), 2: advisory( 'info' ) } ) ),
		[]
	);
} );

test( 'a report without an advisory list fails', () => {
	assert.match(
		judgeAudit( { metadata: { totalDependencies: 10 } } )[ 0 ],
		/no advisory list/
	);
	assert.match(
		judgeAudit( {
			metadata: { totalDependencies: 10 },
			advisories: 'none',
		} )[ 0 ],
		/no advisory list/
	);
} );
