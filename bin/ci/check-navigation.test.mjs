import assert from 'node:assert/strict';
import { mkdtemp, mkdir, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { after, test } from 'node:test';

/**
 * The guard that keeps navigation sinks out of src/.
 *
 * Worth testing rather than trusting: a guard whose patterns stop matching goes
 * on reporting success, so its failure mode is silence. CodeQL found the
 * original js/xss-through-dom; this lane is what stops the next one reaching a
 * scan at all, and it only helps while its sink patterns still match.
 */

const roots = [];
const checker = path.resolve( import.meta.dirname, 'check-navigation.mjs' );

after( async () => {
	await Promise.all(
		roots.map( ( dir ) => rm( dir, { recursive: true, force: true } ) )
	);
} );

/**
 * A scan root containing a gateway plus whatever files a case needs.
 *
 * @param {Record<string,string>} files Relative path to contents.
 * @return {Promise<string>} Absolute scan root.
 */
async function fixture( files ) {
	const root = await mkdtemp( path.join( tmpdir(), 'aggr-nav-' ) );
	roots.push( root );

	for ( const [ relative, contents ] of Object.entries( files ) ) {
		const full = path.join( root, relative );
		await mkdir( path.dirname( full ), { recursive: true } );
		await writeFile( full, contents, 'utf8' );
	}

	return root;
}

/** The gateway the guard exempts. */
const GATEWAY = {
	'admin/shared/navigate.ts': 'window.location.href = href;\n',
};

function run( root ) {
	const env = { ...process.env, AGGR_NAVIGATION_SCAN_DIR: root };
	delete env.NODE_TEST_CONTEXT;

	return spawnSync( process.execPath, [ checker ], {
		env,
		encoding: 'utf8',
	} );
}

test( 'clean source passes', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/app.tsx': 'export const go = () => navigateSameOrigin( url );\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'a location.href assignment is refused', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/app.tsx':
			'export const go = ( u ) => { window.location.href = u; };\n',
	} );

	const result = run( root );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /location\.href assignment/ );
	assert.match( result.stderr, /admin\/app\.tsx:1/ );
} );

test( 'location.assign and location.replace are refused', async () => {
	for ( const call of [ 'assign', 'replace' ] ) {
		const root = await fixture( {
			...GATEWAY,
			'admin/app.tsx': `export const go = ( u ) => window.location.${ call }( u );\n`,
		} );

		const result = run( root );

		assert.equal( result.status, 1, `location.${ call }() must fail` );
		assert.match( result.stderr, new RegExp( `location\\.${ call }` ) );
	}
} );

test( 'reading location.href is allowed', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/app.tsx':
			'export const origin = new URL( window.location.href ).origin;\n',
	} );

	assert.equal(
		run( root ).status,
		0,
		'A read is not a navigation; flagging it would push people to work around the guard.'
	);
} );

test( 'an equality comparison is not an assignment', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/app.tsx':
			'export const here = ( u ) => window.location.href === u;\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'the gateway itself may navigate', async () => {
	const root = await fixture( GATEWAY );

	assert.equal( run( root ).status, 0 );
} );

test( 'a missing gateway fails rather than exempting nothing', async () => {
	const root = await fixture( {
		'admin/app.tsx': 'export const x = 1;\n',
	} );

	const result = run( root );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /does not exist/ );
} );

test( 'scanning nothing is refused rather than reported as clean', async () => {
	const root = await fixture( {} );

	const result = run( root );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /scanned no files/ );
} );

test( 'test fixtures under __tests__ are ignored', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/__tests__/app.test.tsx': 'window.location.href = "/x";\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'an href of a sameOriginUrl local is allowed', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx':
			'const href = target ? sameOriginUrl( target ) : null;\n' +
			'const link = href ? <a href={ href } /> : null;\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'an href of a stripePageUrl local is allowed', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx':
			'const href = stripePageUrl( invoice.url );\n' +
			'const link = href ? <a href={ href } /> : null;\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'an href of a sameOriginUrlWith local is allowed', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx':
			"const href = sameOriginUrlWith( base, 'placement', id );\nconst link = <a href={ href } />;\n",
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'an href to a place on the same page is allowed', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx': 'const link = <a href={ `#part-${ id }` } />;\n',
	} );

	assert.equal( run( root ).status, 0 );
} );

test( 'a template is only a fragment when # is what it starts with', async () => {
	for ( const expression of [
		'`${ base }#part`',
		'`${ scheme }:#x`',
		'` #${ id }`',
		'base + `#part`',
	] ) {
		const root = await fixture( {
			...GATEWAY,
			'admin/screen.tsx': `const link = <a href={ ${ expression } } />;\n`,
		} );

		assert.equal( run( root ).status, 1, expression );
	}
} );

test( 'a helper that only looks like a gate is refused', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx':
			'const href = sameOriginUrlOr( base );\nconst link = <a href={ href } />;\n',
	} );

	assert.equal( run( root ).status, 1 );
} );

test( 'an href of raw bootstrap text is refused', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx': 'const link = <a href={ placementsUrl } />;\n',
	} );

	const result = run( root );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /href of bootstrap text/ );
	assert.match( result.stderr, /admin\/screen\.tsx:1/ );
} );

test( 'a local that is not the sameOriginUrl result is refused', async () => {
	const root = await fixture( {
		...GATEWAY,
		'admin/screen.tsx':
			'const href = placementsUrl;\nconst link = <a href={ href } />;\n',
	} );

	const result = run( root );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /href of bootstrap text/ );
} );

test( 'the advertiser destination is the only ungated href', async () => {
	const allowed = await fixture( {
		...GATEWAY,
		'admin/review/creative.tsx':
			'const link = <a href={ creative.click_url } />;\n',
	} );

	assert.equal( run( allowed ).status, 0 );

	// The exemption names a file as well as an expression, so moving the
	// creative card moved it rather than widening it: the same href anywhere
	// else is still refused.
	const elsewhere = await fixture( {
		...GATEWAY,
		'admin/review/campaign.tsx':
			'const link = <a href={ creative.click_url } />;\n',
	} );

	assert.equal( run( elsewhere ).status, 1 );

	const besideIt = await fixture( {
		...GATEWAY,
		'admin/review/creative.tsx':
			'const link = <a href={ creative.click_url } />;\n' +
			'const other = <a href={ editUrl } />;\n',
	} );

	const result = run( besideIt );

	assert.equal( result.status, 1 );
	assert.match( result.stderr, /editUrl/ );
	assert.doesNotMatch( result.stderr, /creative\.click_url/ );
} );
