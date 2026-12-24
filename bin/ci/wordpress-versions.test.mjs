/**
 * Tests for the WordPress support window and the floor raise.
 *
 * Nothing here reaches the network: the version logic is pure, and the raise is
 * tested on the repository's real files in memory, so a format change in any of
 * them fails here rather than in the weekly job that opens the pull request.
 */

import assert from 'node:assert/strict';
import { mkdtemp, mkdir, readFile, rm, writeFile } from 'node:fs/promises';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

import { assertRequirementFloors } from './check-requirement-floors.mjs';
import { floorFiles } from './requirement-floors.fixture.mjs';
import {
	FLOOR_FILES,
	compareVersions,
	floorToRaise,
	imageTagsFor,
	latestRelease,
	newestInSeries,
	releasedSeries,
	requiredFloor,
	rewriteFloor,
} from './wordpress-versions.mjs';

const REPO = path.resolve( import.meta.dirname, '../..' );

// The shape api.wordpress.org/core/stable-check/1.0/ answers with.
const STABLE = {
	'6.9.4': 'outdated',
	'7.0': 'outdated',
	'7.0.9': 'outdated',
	7.1: 'outdated',
	'7.1.5': 'outdated',
	7.2: 'latest',
};

const AFTER_NEXT = {
	...STABLE,
	7.2: 'outdated',
	'7.2.1': 'outdated',
	7.3: 'latest',
};

const digest = ( seed ) => `sha256:${ seed.repeat( 64 ).slice( 0, 64 ) }`;

function digestsFor( files, series ) {
	return Object.fromEntries(
		imageTagsFor( files, series ).map( ( tag, i ) => [
			tag,
			digest( String( i + 1 ) ),
		] )
	);
}

async function onDisk( t, files ) {
	const root = await mkdtemp( path.join( os.tmpdir(), 'aggr-wp-window-' ) );
	t.after( () => rm( root, { recursive: true, force: true } ) );

	for ( const [ file, body ] of Object.entries( files ) ) {
		await mkdir( path.dirname( path.join( root, file ) ), {
			recursive: true,
		} );
		await writeFile( path.join( root, file ), body );
	}

	return root;
}

test( 'compares versions numerically, with a missing patch as zero', () => {
	assert.ok( compareVersions( '7.10', '7.9' ) > 0 );
	assert.equal( compareVersions( '7.2', '7.2.0' ), 0 );
	assert.ok( compareVersions( '6.9.4', '7.0' ) < 0 );
} );

test( 'lists released series newest first, across a major boundary', () => {
	assert.deepEqual( releasedSeries( STABLE ), [
		'7.2',
		'7.1',
		'7.0',
		'6.9',
	] );
} );

test( 'finds the one release wordpress.org calls latest', () => {
	assert.equal( latestRelease( STABLE ), '7.2' );
	assert.throws( () => latestRelease( { 7.1: 'outdated' } ), /one latest/u );
} );

test( 'the window is the newest two series', () => {
	assert.equal( requiredFloor( STABLE ), '7.1' );
	assert.equal( requiredFloor( AFTER_NEXT ), '7.2' );
} );

test( 'the floor stays while it is inside the window', () => {
	assert.equal( floorToRaise( '7.1', STABLE ), null );
} );

test( 'a new series moves the floor up to the older of the two', () => {
	assert.equal( floorToRaise( '7.1', AFTER_NEXT ), '7.2' );
} );

// A floor somebody raised by hand is a decision, not drift.
test( 'never lowers a floor that is above the window', () => {
	assert.equal( floorToRaise( '7.2', STABLE ), null );
} );

test( 'picks the newest test library in the series', () => {
	assert.equal(
		newestInSeries(
			[ '7.2.0', '7.1.5', '7.1.10', '7.1.9', 'dev-master' ],
			'7.1'
		),
		'7.1.10'
	);
	assert.throws(
		() => newestInSeries( [ '7.1.5' ], '7.3' ),
		/No 7\.3\.x release/u
	);
} );

test( 'a raise moves every declaration, and the gate agrees afterwards', async ( t ) => {
	const files = floorFiles();
	const rewritten = rewriteFloor( files, {
		series: '7.2',
		library: '7.2.1',
		digests: digestsFor( files, '7.2' ),
	} );

	assert.deepEqual(
		await assertRequirementFloors( await onDisk( t, rewritten ) ),
		{ wordpress: '7.2', php: '8.4' }
	);
	assert.match(
		rewritten[ 'compose.yml' ],
		/wordpress:7\.2-php8\.4-apache@sha256:1{64}/u
	);
	assert.match(
		rewritten[ 'bin/ci/php-forward.sh' ],
		/wordpress:7\.2-php8\.5-apache@sha256:2{64}/u
	);
	// The WP-CLI image is not a WordPress release and keeps its pin.
	assert.match(
		rewritten[ 'compose.yml' ],
		/wordpress:cli-2\.12\.0-php8\.4@sha256:b{64}/u
	);
} );

test( 'a raise refuses an image whose digest was not resolved', () => {
	assert.throws(
		() =>
			rewriteFloor( floorFiles(), {
				series: '7.2',
				library: '7.2.1',
				digests: {},
			} ),
		/No digest was resolved/u
	);
} );

test( 'a raise refuses a test library from another series', () => {
	assert.throws(
		() =>
			rewriteFloor( floorFiles(), {
				series: '7.2',
				library: '7.1.5',
				digests: {},
			} ),
		/not in the 7\.2 series/u
	);
} );

// The real files, not the fixture: this is what the weekly job will rewrite.
test( 'the repository files can be raised and still pass the gate', async ( t ) => {
	const gateFiles = [
		...new Set( [
			...FLOOR_FILES,
			'composer.json',
			'phpstan.neon',
			'.github/workflows/ci.yml',
		] ),
	];
	const files = Object.fromEntries(
		await Promise.all(
			gateFiles.map( async ( file ) => [
				file,
				await readFile( path.join( REPO, file ), 'utf8' ),
			] )
		)
	);
	const { wordpress } = await assertRequirementFloors( REPO );
	const [ major, minor ] = wordpress.split( '.' ).map( Number );
	const next = `${ major }.${ minor + 1 }`;

	const rewritten = rewriteFloor( files, {
		series: next,
		library: `${ next }.0`,
		digests: digestsFor( files, next ),
	} );

	assert.equal(
		( await assertRequirementFloors( await onDisk( t, rewritten ) ) )
			.wordpress,
		next
	);
	assert.deepEqual(
		FLOOR_FILES.filter( ( file ) => rewritten[ file ] === files[ file ] ),
		[],
		'every floor file must change in a raise'
	);
} );
