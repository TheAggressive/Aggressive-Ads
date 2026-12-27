/**
 * A release carries the reviewed translations, compiled, and no others.
 *
 * Run against a temporary checkout holding the two scripts, the catalogs and a
 * package's `languages/`, so the release build is not needed to test what the
 * release build is refused for.
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const SCRIPTS = [
	'bin/release/check-package-locales.sh',
	'bin/i18n/reviewed-locales.sh',
];

/**
 * Checks one package.
 *
 * @param {string|null}   list     Contents of reviewed-locales.txt, or null for none.
 * @param {string[]|null} packaged Files in the package's languages/, or null for no directory.
 * @return {{status: number|null, problems: string[]}} Result.
 */
function check( list, packaged ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'aggr-locales-' ) );

	try {
		for ( const script of SCRIPTS ) {
			const target = path.join( dir, script );
			fs.mkdirSync( path.dirname( target ), { recursive: true } );
			fs.copyFileSync( path.resolve( script ), target );
		}

		fs.mkdirSync( path.join( dir, 'languages' ) );

		for ( const locale of [ 'de_DE', 'fr_FR' ] ) {
			fs.writeFileSync(
				path.join( dir, `languages/aggressive-ads-${ locale }.po` ),
				''
			);
		}

		if ( null !== list ) {
			fs.writeFileSync(
				path.join( dir, 'languages/reviewed-locales.txt' ),
				list
			);
		}

		if ( null !== packaged ) {
			fs.mkdirSync( path.join( dir, 'package' ) );
		}

		for ( const file of packaged ?? [] ) {
			fs.writeFileSync( path.join( dir, 'package', file ), '' );
		}

		const result = spawnSync(
			'bash',
			[
				path.join( dir, SCRIPTS[ 0 ] ),
				path.join( dir, 'package' ),
				'aggressive-ads',
			],
			{ encoding: 'utf8' }
		);

		return {
			status: result.status,
			problems: result.stdout.split( '\n' ).filter( Boolean ),
		};
	} finally {
		fs.rmSync( dir, { recursive: true, force: true } );
	}
}

const POT = 'aggressive-ads.pot';

test( 'a package with exactly the reviewed locales passes', () => {
	assert.deepEqual( check( 'de_DE\n', [ POT, 'aggressive-ads-de_DE.mo' ] ), {
		status: 0,
		problems: [],
	} );
	assert.equal( check( '# none yet\n', [ POT ] ).status, 0 );
} );

for ( const file of [
	'aggressive-ads-fr_FR.mo',
	'aggressive-ads-fr_FR-0a1b2c.json',
] ) {
	test( `an unreviewed locale is refused by name: ${ file }`, () => {
		const { status, problems } = check( '# none yet\n', [ POT, file ] );

		assert.equal( status, 1 );
		assert.equal( problems.length, 1 );
		assert.match( problems[ 0 ], /fr_FR .*reviewed-locales/ );
	} );
}

test( 'a reviewed locale that was never compiled is refused', () => {
	const { status, problems } = check( 'de_DE\n', [ POT ] );

	assert.equal( status, 1 );
	assert.match( problems[ 0 ], /de_DE\.mo is missing/ );
} );

test( 'an unreadable list or a package with no languages is refused', () => {
	assert.equal( check( null, [ POT ] ).status, 1 );
	assert.equal( check( '# none yet\n', null ).status, 1 );
} );

test( 'package verification fails on each problem, and on a check that crashed', () => {
	const step = fs
		.readFileSync( 'bin/release/verify-package.sh', 'utf8' )
		.match( /^if ! problems=[\s\S]*?^fi$/m )?.[ 0 ];

	assert.ok( step, 'verify-package.sh no longer runs this check.' );

	/** What the step reports when the check behaves like `script`. */
	const reported = ( script ) => {
		const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'aggr-verify-' ) );

		try {
			fs.mkdirSync( path.join( dir, 'bin/release' ), {
				recursive: true,
			} );
			if ( null !== script ) {
				fs.writeFileSync( path.join( dir, SCRIPTS[ 0 ] ), script );
			}

			return spawnSync(
				'bash',
				[
					'-euo',
					'pipefail',
					'-c',
					`fail() { echo "FAIL $1"; }; root=x SLUG=y\n${ step }`,
				],
				{ cwd: dir, encoding: 'utf8' }
			).stdout;
		} finally {
			fs.rmSync( dir, { recursive: true, force: true } );
		}
	};

	assert.equal( reported( 'exit 0' ), '' );
	assert.equal(
		reported( 'echo one; echo two; exit 1' ),
		'FAIL one\nFAIL two\n'
	);
	assert.match( reported( null ), /^FAIL .*could not be checked/ );
} );
