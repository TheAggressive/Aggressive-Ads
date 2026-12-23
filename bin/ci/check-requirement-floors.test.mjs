/**
 * Tests for the requirement-floor gate.
 *
 * The gate exists because the WordPress floor said 6.7 in six files while every
 * suite ran 7.1, and nothing compared them. Each test below is a way that drift
 * could come back without the gate noticing.
 */

import assert from 'node:assert/strict';
import { mkdtemp, mkdir, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { assertRequirementFloors } from './check-requirement-floors.mjs';

const REPO = path.resolve( import.meta.dirname, '../..' );

function files( {
	wp = '7.1',
	php = '8.4',
	testedWp = wp,
	ciPhp = php,
	phpstanId = '80400',
} = {} ) {
	return {
		'aggressive-ads.php': `<?php\n/**\n * Requires at least: ${ wp }\n * Requires PHP:      ${ php }\n */\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'tests/php/bootstrap-unit.php': `<?php\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'tests/php/phpstan-bootstrap.php': `<?php\ndefine( 'AGGR_MIN_PHP', '${ php }' );\ndefine( 'AGGR_MIN_WP', '${ wp }' );\n`,
		'phpcs.xml.dist': `<ruleset>\n\t<config name="testVersion" value="${ php }-"/>\n\t<config name="minimum_supported_wp_version" value="${ wp }"/>\n</ruleset>\n`,
		'README.md': `| PHP       | ${ php }+                                 |\n| WordPress | ${ wp }+                                 |\n`,
		'bin/local/wp-core.sh': `WP_VERSION="\${AGGR_TESTS_WP_VERSION:-${ testedWp }}"\n`,
		'composer.json': JSON.stringify( {
			require: { php: `>=${ php }` },
			config: { platform: { php: `${ php }.1` } },
		} ),
		'phpstan.neon': `parameters:\n\tphpVersion: ${ phpstanId }\n`,
		'.github/workflows/ci.yml': `env:\n  NODE_VERSION: '24.18.1'\n  PHP_VERSION: '${ ciPhp }'\n`,
	};
}

async function fixture( t, contents ) {
	const root = await mkdtemp( path.join( os.tmpdir(), 'aggr-floors-' ) );
	t.after( () => rm( root, { recursive: true, force: true } ) );

	for ( const [ file, body ] of Object.entries( contents ) ) {
		await mkdir( path.dirname( path.join( root, file ) ), {
			recursive: true,
		} );
		await writeFile( path.join( root, file ), body );
	}

	return root;
}

test( 'the repository agrees with itself', async () => {
	const floors = await assertRequirementFloors( REPO );
	assert.match( floors.wordpress, /^\d+\.\d+$/u );
	assert.match( floors.php, /^\d+\.\d+$/u );
} );

test( 'accepts every declaration naming the same floors', async ( t ) => {
	const root = await fixture( t, files() );
	assert.deepEqual( await assertRequirementFloors( root ), {
		wordpress: '7.1',
		php: '8.4',
	} );
} );

// The gap that was actually found.
test( 'rejects a WordPress floor below the version the suites run', async ( t ) => {
	const root = await fixture( t, files( { wp: '6.7', testedWp: '7.1' } ) );
	await assert.rejects(
		assertRequirementFloors( root ),
		/wordpress floor disagrees[\s\S]*"WordPress the suites run": "7\.1"/u
	);
} );

test( 'rejects one copy of the WordPress floor moved alone', async ( t ) => {
	const contents = files();
	contents[ 'aggressive-ads.php' ] = contents[ 'aggressive-ads.php' ].replace(
		'Requires at least: 7.1',
		'Requires at least: 7.2'
	);
	const root = await fixture( t, contents );
	await assert.rejects(
		assertRequirementFloors( root ),
		/"plugin header Requires at least": "7\.2"/u
	);
} );

test( 'rejects CI running a PHP the floor does not name', async ( t ) => {
	const root = await fixture( t, files( { ciPhp: '8.5' } ) );
	await assert.rejects(
		assertRequirementFloors( root ),
		/php floor disagrees[\s\S]*"PHP the CI suites run": "8\.5"/u
	);
} );

test( 'reads PHPStan’s numeric version as major.minor', async ( t ) => {
	const root = await fixture( t, files( { phpstanId: '80500' } ) );
	await assert.rejects(
		assertRequirementFloors( root ),
		/"PHPStan phpVersion": "8\.5"/u
	);
} );

test( 'treats a patch release as its minor series', async ( t ) => {
	const root = await fixture( t, files( { testedWp: '7.1.0' } ) );
	assert.deepEqual( await assertRequirementFloors( root ), {
		wordpress: '7.1',
		php: '8.4',
	} );
} );

// A declaration the gate stops finding must fail, not drop out of the comparison.
test( 'rejects a declaration it can no longer find', async ( t ) => {
	const contents = files();
	contents[ 'phpcs.xml.dist' ] = '<ruleset/>\n';
	const root = await fixture( t, contents );
	await assert.rejects(
		assertRequirementFloors( root ),
		/minimum_supported_wp_version.*must appear exactly once; found 0/u
	);
} );
