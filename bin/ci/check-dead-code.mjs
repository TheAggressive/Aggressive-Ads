#!/usr/bin/env node
/**
 * Find public PHP methods without a production caller or registered callback.
 * Test-only uses are review candidates, not evidence of production reachability.
 * Tokenization excludes prose, declarations and incidental strings. Same-named
 * instance calls are conservative candidates, not a whole-program call graph.
 */
import { spawnSync } from 'node:child_process';
import { readdir, readFile } from 'node:fs/promises';
import path from 'node:path';

const ROOT = path.resolve( import.meta.dirname, '../..' );
const SCAN_ROOT = process.env.AGGR_DEAD_CODE_SCAN_DIR ?? ROOT;

async function walk( dir ) {
	let entries;
	try {
		entries = await readdir( dir, { withFileTypes: true } );
	} catch ( error ) {
		if ( error.code === 'ENOENT' ) {
			return [];
		}
		throw error;
	}
	const files = [];
	for ( const entry of entries ) {
		if ( entry.name === 'vendor' ) {
			continue;
		}
		const full = path.join( dir, entry.name );
		if ( entry.isDirectory() ) {
			files.push( ...( await walk( full ) ) );
		} else if ( entry.name.endsWith( '.php' ) ) {
			files.push( full );
		}
	}
	return files;
}

const production = [
	...( await walk( path.join( SCAN_ROOT, 'inc' ) ) ),
	...( await walk( path.join( SCAN_ROOT, 'templates' ) ) ),
	...( await readdir( SCAN_ROOT ) )
		.filter( ( name ) => name.endsWith( '.php' ) )
		.map( ( name ) => path.join( SCAN_ROOT, name ) ),
];
const tests = await walk( path.join( SCAN_ROOT, 'tests' ) );
const sources = Object.fromEntries(
	await Promise.all(
		[ ...production, ...tests ].map( async ( file ) => [
			file,
			await readFile( file, 'utf8' ),
		] )
	)
);
const result = spawnSync(
	'php',
	[ path.join( ROOT, 'bin/ci/php-method-references.php' ) ],
	{
		input: JSON.stringify( sources ),
		encoding: 'utf8',
		maxBuffer: 32 * 1024 * 1024,
	}
);
if ( result.error || result.status !== 0 ) {
	throw new Error( result.error?.message ?? result.stderr );
}
const records = JSON.parse( result.stdout );
const calls = new Set(
	production.flatMap( ( file ) => records[ file ].calls )
);
const testCalls = new Set( tests.flatMap( ( file ) => records[ file ].calls ) );
let scanned = 0;
let problems = 0;
let review = 0;
for ( const file of production.filter( ( name ) =>
	name.startsWith( path.join( SCAN_ROOT, 'inc' ) + path.sep )
) ) {
	for ( const { name, line } of records[ file ].methods ) {
		if ( name.startsWith( '__' ) ) {
			continue;
		}
		scanned++;
		if ( calls.has( name ) ) {
			continue;
		}
		const location = `${ path.relative(
			SCAN_ROOT,
			file
		) }:${ line } ${ name }()`;
		if ( testCalls.has( name ) ) {
			console.warn(
				`check-dead-code: review test-only API ${ location }`
			);
			review++;
		} else {
			console.error(
				`check-dead-code: no candidate caller for ${ location }`
			);
			problems++;
		}
	}
}
if ( scanned < 200 ) {
	console.error(
		`check-dead-code: only ${ scanned } public methods; protecting nothing`
	);
	problems++;
}
if ( problems ) {
	process.exitCode = 1;
} else {
	console.log(
		`check-dead-code: ok (${ scanned } public methods, ${ production.length } production files, ${ review } test-only APIs to review)`
	);
}
