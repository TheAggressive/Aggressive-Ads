#!/usr/bin/env node

/**
 * The PHP and WordPress versions the plugin claims to support.
 *
 * Each floor is written in several files, because each reader needs it in its
 * own syntax: WordPress reads the plugin header, the runtime guard reads the
 * constants, the analysers read their configs, people read the README. None of
 * them can derive it from another, so this module compares them instead.
 *
 * The suites' own pins are part of the comparison. A floor below the version
 * the tests run claims installs nobody has tested; a floor above it means the
 * tests run on a version the plugin refuses to load on. Either is a decision
 * somebody has to make on purpose, by moving both.
 */

import { readFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';

const MAJOR_MINOR = /^(\d+)\.(\d+)(?:\.\d+)?$/u;

function majorMinor( raw, label ) {
	const match = MAJOR_MINOR.exec( String( raw ).trim() );

	if ( ! match ) {
		throw new Error(
			`${ label } is not a version: ${ JSON.stringify( raw ) }.`
		);
	}

	return `${ match[ 1 ] }.${ match[ 2 ] }`;
}

function exactlyOne( source, pattern, label ) {
	const matches = [ ...source.matchAll( pattern ) ];

	if ( matches.length !== 1 ) {
		throw new Error(
			`${ label } must appear exactly once; found ${ matches.length }.`
		);
	}

	return matches[ 0 ][ 1 ];
}

function constant( name ) {
	return new RegExp( `define\\(\\s*'${ name }',\\s*'([^']+)'\\s*\\);`, 'gu' );
}

const fromText = ( pattern ) => ( source, label ) =>
	majorMinor( exactlyOne( source, pattern, label ), label );

// PHPStan writes 8.4 as 80400.
function fromPhpstanId( source, label ) {
	const id = Number(
		exactlyOne( source, /^\s*phpVersion:\s*(\d+)\s*$/gmu, label )
	);

	return majorMinor(
		`${ Math.floor( id / 10000 ) }.${ Math.floor( id / 100 ) % 100 }`,
		label
	);
}

function fromComposer( read ) {
	return ( source, label ) => {
		const value = read( JSON.parse( source ) );

		if ( typeof value !== 'string' ) {
			throw new Error( `${ label } is missing.` );
		}

		return majorMinor( value.replace( /^>=/u, '' ), label );
	};
}

const DECLARATIONS = Object.freeze( {
	wordpress: [
		[
			'plugin header Requires at least',
			'aggressive-ads.php',
			fromText( /^\s*\*\s*Requires at least:\s*(\S+)\s*$/gmu ),
		],
		[
			'AGGR_MIN_WP',
			'aggressive-ads.php',
			fromText( constant( 'AGGR_MIN_WP' ) ),
		],
		[
			'unit-test AGGR_MIN_WP',
			'tests/php/bootstrap-unit.php',
			fromText( constant( 'AGGR_MIN_WP' ) ),
		],
		[
			'PHPStan AGGR_MIN_WP',
			'tests/php/phpstan-bootstrap.php',
			fromText( constant( 'AGGR_MIN_WP' ) ),
		],
		[
			'PHPCS minimum_supported_wp_version',
			'phpcs.xml.dist',
			fromText(
				/<config name="minimum_supported_wp_version" value="([^"]+)"\s*\/>/gu
			),
		],
		[
			'README WordPress requirement',
			'README.md',
			fromText( /^\| WordPress \| (\S+)\+ /gmu ),
		],
		[
			'WordPress the suites run',
			'bin/local/wp-core.sh',
			fromText( /AGGR_TESTS_WP_VERSION:-([^}]+)\}/gu ),
		],
		[
			'WordPress the Compose suites run',
			'compose.yml',
			fromText( /wordpress:(\d+\.\d+)-php[\d.]+-apache@/gu ),
		],
		[
			'WordPress the test image builds from',
			'tests/docker/WordPress.Dockerfile',
			fromText( /wordpress:(\d+\.\d+)-php[\d.]+-apache@/gu ),
		],
		[
			'WordPress the PHP forward run uses',
			'bin/ci/php-forward.sh',
			fromText( /wordpress:(\d+\.\d+)-php[\d.]+-apache@/gu ),
		],
		[
			'WordPress test library',
			'tests/wp/composer.json',
			fromComposer(
				( json ) => json[ 'require-dev' ]?.[ 'wp-phpunit/wp-phpunit' ]
			),
		],
	],
	php: [
		[
			'plugin header Requires PHP',
			'aggressive-ads.php',
			fromText( /^\s*\*\s*Requires PHP:\s*(\S+)\s*$/gmu ),
		],
		[
			'AGGR_MIN_PHP',
			'aggressive-ads.php',
			fromText( constant( 'AGGR_MIN_PHP' ) ),
		],
		[
			'unit-test AGGR_MIN_PHP',
			'tests/php/bootstrap-unit.php',
			fromText( constant( 'AGGR_MIN_PHP' ) ),
		],
		[
			'PHPStan AGGR_MIN_PHP',
			'tests/php/phpstan-bootstrap.php',
			fromText( constant( 'AGGR_MIN_PHP' ) ),
		],
		[
			'composer.json require.php',
			'composer.json',
			fromComposer( ( json ) => json.require?.php ),
		],
		[
			'composer.json config.platform.php',
			'composer.json',
			fromComposer( ( json ) => json.config?.platform?.php ),
		],
		[
			'PHPCS testVersion',
			'phpcs.xml.dist',
			fromText( /<config name="testVersion" value="([^"]+)-"\s*\/>/gu ),
		],
		[ 'PHPStan phpVersion', 'phpstan.neon', fromPhpstanId ],
		[
			'README PHP requirement',
			'README.md',
			fromText( /^\| PHP {7}\| (\S+)\+ /gmu ),
		],
		[
			'PHP the Compose suites run',
			'compose.yml',
			fromText( /wordpress:\d+\.\d+-php([\d.]+)-apache@/gu ),
		],
		[
			'PHP the test image builds from',
			'tests/docker/WordPress.Dockerfile',
			fromText( /wordpress:\d+\.\d+-php([\d.]+)-apache@/gu ),
		],
		[
			'PHP the CI suites run',
			'.github/workflows/ci.yml',
			fromText( /^\s+PHP_VERSION:\s*'([^']+)'\s*$/gmu ),
		],
	],
} );

/**
 * Every declaration of each floor, as `{ label: 'x.y' }`.
 *
 * @param {string} root Repository root.
 */
export async function readRequirementFloors( root = process.cwd() ) {
	const cache = new Map();
	const read = ( file ) => {
		if ( ! cache.has( file ) ) {
			cache.set( file, readFile( path.join( root, file ), 'utf8' ) );
		}

		return cache.get( file );
	};

	const result = {};

	for ( const [ floor, declarations ] of Object.entries( DECLARATIONS ) ) {
		result[ floor ] = {};

		for ( const [ label, file, parse ] of declarations ) {
			result[ floor ][ label ] = parse(
				await read( file ),
				`${ label } (${ file })`
			);
		}
	}

	return result;
}

/**
 * Throws unless every declaration of each floor agrees.
 *
 * @param {string} root Repository root.
 * @return {Promise<{wordpress: string, php: string}>} The agreed floors.
 */
export async function assertRequirementFloors( root = process.cwd() ) {
	const floors = await readRequirementFloors( root );
	const agreed = {};

	for ( const [ floor, declared ] of Object.entries( floors ) ) {
		const distinct = new Set( Object.values( declared ) );

		if ( distinct.size !== 1 ) {
			throw new Error(
				`The ${ floor } floor disagrees with itself: ${ JSON.stringify(
					declared,
					null,
					1
				) }`
			);
		}

		agreed[ floor ] = [ ...distinct ][ 0 ];
	}

	return agreed;
}

if ( import.meta.main ) {
	try {
		const { wordpress, php } = await assertRequirementFloors();
		console.log(
			`check-requirement-floors: WordPress ${ wordpress }, PHP ${ php } ok`
		);
	} catch ( error ) {
		console.error(
			`check-requirement-floors: ${
				error instanceof Error ? error.message : String( error )
			}`
		);
		process.exitCode = 1;
	}
}
