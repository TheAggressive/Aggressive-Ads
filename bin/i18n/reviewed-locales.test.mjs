/**
 * The list of locales a release may carry.
 *
 * Run against a temporary checkout holding only the script and `languages/`,
 * because what matters is what the packager receives from the process.
 */
import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const SCRIPT = path.resolve( 'bin/i18n/reviewed-locales.sh' );

/**
 * Runs the script over a list and a set of catalogs.
 *
 * @param {string|null} list     Contents of reviewed-locales.txt, or null for none.
 * @param {string[]}    catalogs Locales with a .po.
 * @return {{status: number|null, locales: string[], err: string}} Result.
 */
function run( list, catalogs ) {
	const dir = fs.mkdtempSync( path.join( os.tmpdir(), 'aggr-reviewed-' ) );

	try {
		fs.mkdirSync( path.join( dir, 'bin/i18n' ), { recursive: true } );
		fs.mkdirSync( path.join( dir, 'languages' ) );
		fs.copyFileSync(
			SCRIPT,
			path.join( dir, 'bin/i18n/reviewed-locales.sh' )
		);

		if ( null !== list ) {
			fs.writeFileSync(
				path.join( dir, 'languages/reviewed-locales.txt' ),
				list
			);
		}

		for ( const locale of catalogs ) {
			fs.writeFileSync(
				path.join( dir, `languages/aggressive-ads-${ locale }.po` ),
				''
			);
		}

		const result = spawnSync(
			'bash',
			[ path.join( dir, 'bin/i18n/reviewed-locales.sh' ) ],
			{ encoding: 'utf8' }
		);

		return {
			status: result.status,
			locales: result.stdout.split( '\n' ).filter( Boolean ),
			err: result.stderr,
		};
	} finally {
		fs.rmSync( dir, { recursive: true, force: true } );
	}
}

test( 'only listed locales are printed, without their notes', () => {
	const { status, locales } = run(
		'# heading\n\nde_DE  # Name, 2027-01-15\n  pt_BR\n',
		[ 'de_DE', 'fr_FR', 'pt_BR' ]
	);

	assert.equal( status, 0 );
	assert.deepEqual( locales, [ 'de_DE', 'pt_BR' ] );
} );

test( 'a list of comments ships nothing and is not an error', () => {
	const { status, locales } = run( '# de_DE\n', [ 'de_DE' ] );

	assert.equal( status, 0 );
	assert.deepEqual( locales, [] );
} );

test( 'a last line with no newline is still read', () => {
	assert.deepEqual( run( 'de_DE', [ 'de_DE' ] ).locales, [ 'de_DE' ] );
} );

test( 'a listed locale with no catalog is refused by name', () => {
	const { status, err } = run( 'de_DR\n', [ 'de_DE' ] );

	assert.notEqual( status, 0 );
	assert.match( err, /de_DR/ );
} );

test( 'a missing list is refused rather than read as empty', () => {
	assert.notEqual( run( null, [ 'de_DE' ] ).status, 0 );
} );
