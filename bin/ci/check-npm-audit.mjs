#!/usr/bin/env node

/**
 * The npm half of `pnpm ci:security`, judged from the audit's own report.
 *
 * The exit code alone is not evidence. From August to December 2026 the gate
 * ran `pnpm audit --ignore <id>`, which pnpm 11 treats as "add this ID to the
 * exceptions" and then exits 0 without auditing anything, so 120 advisories
 * sat in the lockfile under a green check. This reads the JSON report instead:
 * it must show that dependencies were examined, and it must list no advisory
 * at moderate or above. Exceptions live in `auditConfig.ignoreGhsas` in
 * pnpm-workspace.yaml, where pnpm leaves them out of the report.
 */

import { spawnSync } from 'node:child_process';
import process from 'node:process';

const BLOCKING = new Set( [ 'moderate', 'high', 'critical' ] );

/**
 * Lists what is wrong with one audit report; empty means it passes.
 *
 * @param {unknown} report Parsed `pnpm audit --json` output.
 * @return {string[]} Problems, one per line of output.
 */
export function judgeAudit( report ) {
	if ( ! report || typeof report !== 'object' ) {
		return [ 'the audit returned no report' ];
	}

	if ( 'error' in report ) {
		const error = /** @type {{error: unknown}} */ ( report ).error;
		const message =
			error && typeof error === 'object' && 'message' in error
				? String( error.message )
				: JSON.stringify( error );

		return [ `the audit failed: ${ message }` ];
	}

	const { metadata, advisories } = /** @type {any} */ ( report );
	const examined = Number( metadata?.totalDependencies ?? 0 );

	if ( ! Number.isFinite( examined ) || examined <= 0 ) {
		return [ 'the audit examined no dependencies, so it proved nothing' ];
	}

	if ( ! advisories || typeof advisories !== 'object' ) {
		return [ 'the audit report has no advisory list' ];
	}

	return Object.values( advisories )
		.filter( ( advisory ) => BLOCKING.has( advisory?.severity ) )
		.map( ( advisory ) => {
			const versions = [
				...new Set(
					( advisory.findings ?? [] ).map(
						( finding ) => finding.version
					)
				),
			].join( ', ' );

			return `${ advisory.severity } ${ advisory.module_name }@${ versions } ${ advisory.github_advisory_id }: ${ advisory.title }`;
		} )
		.sort();
}

if ( import.meta.main ) {
	const run = spawnSync( 'pnpm', [ 'audit', '--json' ], {
		encoding: 'utf8',
		maxBuffer: 64 * 1024 * 1024,
	} );

	let report;

	try {
		report = JSON.parse( run.stdout );
	} catch {
		report = null;
		process.stderr.write( run.stderr ?? '' );
	}

	const problems = judgeAudit( report );

	if ( problems.length > 0 ) {
		for ( const problem of problems ) {
			console.error( `npm-audit: ${ problem }` );
		}
		process.exitCode = 1;
	} else {
		console.log(
			`npm-audit: ${ report.metadata.totalDependencies } packages examined, no advisory at moderate or above`
		);
	}
}
