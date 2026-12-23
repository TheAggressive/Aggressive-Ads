#!/usr/bin/env node

/**
 * Which WordPress releases the plugin supports, and moving the floor when that changes.
 *
 * Policy: the newest two WordPress release series. Today that is the current
 * release and the one before it; when WordPress ships a new series, the oldest
 * falls out and the floor moves up. No version is written down for this to go
 * stale — every answer is derived from wordpress.org when it is asked.
 *
 *   current          The newest release, its series and the matching Core test
 *                    library, as "series version library". wp-current.sh tests it.
 *   plan             The series the floor must move to, or nothing when the
 *                    floor is already inside the window.
 *   raise <series>   Rewrites every declaration of the floor and every pinned
 *                    image and test library that runs it. check-requirement-floors
 *                    then confirms nothing was missed.
 *   digest <tag>     The registry digest a wordpress image tag points at now.
 *
 * The version logic is pure and tested in wordpress-versions.test.mjs; the
 * network is only ever read here, at the edges.
 */

import { readFile, writeFile } from 'node:fs/promises';
import path from 'node:path';
import process from 'node:process';

import { assertRequirementFloors } from './check-requirement-floors.mjs';

/** How many release series are supported, counting the current one. */
export const SUPPORTED_SERIES = 2;

const ROOT = path.resolve( import.meta.dirname, '../..' );

const VERSION = /^(\d+)\.(\d+)(?:\.(\d+))?$/u;

function parts( version ) {
	const match = VERSION.exec( version );

	if ( ! match ) {
		throw new Error(
			`Not a WordPress version: ${ JSON.stringify( version ) }.`
		);
	}

	return [
		Number( match[ 1 ] ),
		Number( match[ 2 ] ),
		Number( match[ 3 ] ?? 0 ),
	];
}

export function compareVersions( a, b ) {
	const [ x, y ] = [ parts( a ), parts( b ) ];

	for ( let i = 0; i < 3; i++ ) {
		if ( x[ i ] !== y[ i ] ) {
			return x[ i ] - y[ i ];
		}
	}

	return 0;
}

export function seriesOf( version ) {
	const [ major, minor ] = parts( version );

	return `${ major }.${ minor }`;
}

/**
 * Every released series, newest first.
 *
 * @param {Record<string, string>} stableCheck api.wordpress.org/core/stable-check/1.0/.
 */
export function releasedSeries( stableCheck ) {
	const series = new Set(
		Object.keys( stableCheck )
			.filter( ( version ) => VERSION.test( version ) )
			.map( seriesOf )
	);

	return [ ...series ].sort( ( a, b ) => compareVersions( b, a ) );
}

/**
 * The newest release wordpress.org calls `latest`.
 *
 * @param {Record<string, string>} stableCheck api.wordpress.org/core/stable-check/1.0/.
 */
export function latestRelease( stableCheck ) {
	const latest = Object.entries( stableCheck )
		.filter( ( [ , status ] ) => status === 'latest' )
		.map( ( [ version ] ) => version );

	if ( latest.length !== 1 ) {
		throw new Error(
			`Expected one latest WordPress release; found ${ JSON.stringify(
				latest
			) }.`
		);
	}

	return latest[ 0 ];
}

/**
 * The floor the policy requires: the oldest series still inside the window.
 */
export function requiredFloor( stableCheck, window = SUPPORTED_SERIES ) {
	const series = releasedSeries( stableCheck );

	if ( series.length < window ) {
		throw new Error(
			`Only ${ series.length } WordPress series were listed.`
		);
	}

	return series[ window - 1 ];
}

/**
 * The series the floor has to move to, or null when it is inside the window.
 *
 * Never lowers the floor: a floor above the window was raised on purpose.
 */
export function floorToRaise(
	currentFloor,
	stableCheck,
	window = SUPPORTED_SERIES
) {
	const required = requiredFloor( stableCheck, window );

	return compareVersions( currentFloor, required ) < 0 ? required : null;
}

/**
 * The newest version in a series, from a list such as Packagist's.
 */
export function newestInSeries( versions, series ) {
	const matching = versions
		.filter(
			( version ) =>
				VERSION.test( version ) && seriesOf( version ) === series
		)
		.sort( ( a, b ) => compareVersions( b, a ) );

	if ( matching.length === 0 ) {
		throw new Error(
			`No ${ series }.x release of the WordPress test library is published yet.`
		);
	}

	return matching[ 0 ];
}

/**
 * Every floor-pinned file, as the repository paths `raise` rewrites.
 */
export const FLOOR_FILES = Object.freeze( [
	'aggressive-ads.php',
	'tests/php/bootstrap-unit.php',
	'tests/php/phpstan-bootstrap.php',
	'phpcs.xml.dist',
	'README.md',
	'bin/local/wp-core.sh',
	'compose.yml',
	'tests/docker/WordPress.Dockerfile',
	'bin/ci/php-forward.sh',
	'tests/wp/composer.json',
] );

const IMAGE = /wordpress:\d+\.\d+-(php\d+\.\d+)-apache@sha256:[a-f0-9]{64}/gu;

/**
 * The image tags a raise to `series` will pin, so their digests can be fetched first.
 *
 * @param {Record<string, string>} files Repository path to contents.
 * @param {string}                 series Target series.
 */
export function imageTagsFor( files, series ) {
	const tags = new Set();

	for ( const contents of Object.values( files ) ) {
		for ( const match of contents.matchAll( IMAGE ) ) {
			tags.add( `wordpress:${ series }-${ match[ 1 ] }-apache` );
		}
	}

	return [ ...tags ].sort();
}

function replaceExactlyOnce( contents, pattern, replacement, label ) {
	const count = [ ...contents.matchAll( pattern ) ].length;

	if ( count !== 1 ) {
		throw new Error( `${ label }: expected one match, found ${ count }.` );
	}

	return contents.replace( pattern, replacement );
}

/**
 * Rewrites every floor pin to `series`. Pure: files in, files out.
 *
 * @param {Record<string, string>} files   Repository path to contents, for FLOOR_FILES.
 * @param {object}                 target
 * @param {string}                 target.series  New floor series, e.g. "7.2".
 * @param {string}                 target.library wp-phpunit version, e.g. "7.2.1".
 * @param {Record<string, string>} target.digests Image tag to sha256 digest.
 */
export function rewriteFloor( files, { series, library, digests } ) {
	if ( seriesOf( library ) !== series ) {
		throw new Error(
			`Test library ${ library } is not in the ${ series } series.`
		);
	}

	const constant = /define\( 'AGGR_MIN_WP', '[^']+' \);/gu;
	const out = { ...files };
	const edit = ( file, pattern, replacement ) => {
		out[ file ] = replaceExactlyOnce(
			out[ file ],
			pattern,
			replacement,
			file
		);
	};

	edit(
		'aggressive-ads.php',
		/^( \* Requires at least: )\S+$/gmu,
		`$1${ series }`
	);
	edit(
		'aggressive-ads.php',
		constant,
		`define( 'AGGR_MIN_WP', '${ series }' );`
	);
	edit(
		'tests/php/bootstrap-unit.php',
		constant,
		`define( 'AGGR_MIN_WP', '${ series }' );`
	);
	edit(
		'tests/php/phpstan-bootstrap.php',
		constant,
		`define( 'AGGR_MIN_WP', '${ series }' );`
	);
	edit(
		'phpcs.xml.dist',
		/(<config name="minimum_supported_wp_version" value=")[^"]+("\s*\/>)/gu,
		`$1${ series }$2`
	);
	// WordPress versions are always one digit, a dot and one digit, so the README
	// table keeps its width and needs no re-padding.
	edit( 'README.md', /^(\| WordPress \| )\S+\+/gmu, `$1${ series }+` );
	edit(
		'bin/local/wp-core.sh',
		/(AGGR_TESTS_WP_VERSION:-)[^}]+(\})/gu,
		`$1${ series }$2`
	);
	edit(
		'tests/wp/composer.json',
		/("wp-phpunit\/wp-phpunit": ")[^"]+(")/gu,
		`$1${ library }$2`
	);

	for ( const file of [
		'compose.yml',
		'tests/docker/WordPress.Dockerfile',
		'bin/ci/php-forward.sh',
	] ) {
		const before = out[ file ];
		out[ file ] = before.replace( IMAGE, ( _, php ) => {
			const tag = `wordpress:${ series }-${ php }-apache`;
			const digest = digests[ tag ];

			if ( ! /^sha256:[a-f0-9]{64}$/u.test( digest ?? '' ) ) {
				throw new Error( `No digest was resolved for ${ tag }.` );
			}

			return `${ tag }@${ digest }`;
		} );

		if (
			out[ file ] === before &&
			! before.includes( `wordpress:${ series }-` )
		) {
			throw new Error(
				`${ file }: no pinned WordPress image was found to move.`
			);
		}
	}

	return out;
}

// ---------------------------------------------------------------------------
// The network, read only from here down.

async function fetchOk( url, init = {}, attempts = 3 ) {
	for ( let attempt = 1; ; attempt++ ) {
		try {
			const response = await fetch( url, {
				...init,
				signal: AbortSignal.timeout( 20_000 ),
			} );

			if ( response.ok ) {
				return response;
			}

			throw new Error( `${ url } answered ${ response.status }.` );
		} catch ( error ) {
			if ( attempt >= attempts ) {
				throw error;
			}

			await new Promise( ( resolve ) =>
				setTimeout( resolve, attempt * 5_000 )
			);
		}
	}
}

const stableCheck = async () =>
	(
		await fetchOk( 'https://api.wordpress.org/core/stable-check/1.0/' )
	).json();

async function libraryVersions() {
	const json = await (
		await fetchOk(
			'https://repo.packagist.org/p2/wp-phpunit/wp-phpunit.json'
		)
	).json();

	return ( json.packages?.[ 'wp-phpunit/wp-phpunit' ] ?? [] ).map(
		( entry ) => entry.version
	);
}

/**
 * The digest of the multi-platform index a tag points at, as Docker resolves it.
 */
export async function imageDigest( tag ) {
	const match = /^wordpress:([\w.-]+)$/u.exec( tag );

	if ( ! match ) {
		throw new Error(
			`Only official wordpress image tags are resolved, not ${ tag }.`
		);
	}

	const { token } = await (
		await fetchOk(
			'https://auth.docker.io/token?service=registry.docker.io&scope=repository:library/wordpress:pull'
		)
	).json();
	const response = await fetchOk(
		`https://registry-1.docker.io/v2/library/wordpress/manifests/${ match[ 1 ] }`,
		{
			method: 'HEAD',
			headers: {
				Authorization: `Bearer ${ token }`,
				Accept: 'application/vnd.oci.image.index.v1+json, application/vnd.docker.distribution.manifest.list.v2+json',
			},
		}
	);
	const digest = response.headers.get( 'docker-content-digest' ) ?? '';

	if ( ! /^sha256:[a-f0-9]{64}$/u.test( digest ) ) {
		throw new Error( `Docker Hub returned no digest for ${ tag }.` );
	}

	return digest;
}

async function current() {
	const check = await stableCheck();
	const version = latestRelease( check );
	const series = seriesOf( version );

	return {
		series,
		version,
		library: newestInSeries( await libraryVersions(), series ),
	};
}

async function raise( series, root = ROOT ) {
	const files = Object.fromEntries(
		await Promise.all(
			FLOOR_FILES.map( async ( file ) => [
				file,
				await readFile( path.join( root, file ), 'utf8' ),
			] )
		)
	);
	const tags = imageTagsFor( files, series );
	const digests = Object.fromEntries(
		await Promise.all(
			tags.map( async ( tag ) => [ tag, await imageDigest( tag ) ] )
		)
	);
	const library = newestInSeries( await libraryVersions(), series );
	const rewritten = rewriteFloor( files, { series, library, digests } );

	await Promise.all(
		Object.entries( rewritten )
			.filter( ( [ file, contents ] ) => contents !== files[ file ] )
			.map( ( [ file, contents ] ) =>
				writeFile( path.join( root, file ), contents )
			)
	);

	return { library, digests };
}

if ( import.meta.main ) {
	const [ command, argument ] = process.argv.slice( 2 );

	try {
		switch ( command ) {
			case 'current': {
				const { series, version, library } = await current();
				console.log( `${ series } ${ version } ${ library }` );
				break;
			}
			case 'plan': {
				const floor = ( await assertRequirementFloors( ROOT ) )
					.wordpress;
				console.log( floorToRaise( floor, await stableCheck() ) ?? '' );
				break;
			}
			case 'raise': {
				if ( ! argument || ! /^\d+\.\d+$/u.test( argument ) ) {
					throw new Error(
						'Usage: wordpress-versions.mjs raise <major.minor>'
					);
				}

				const { library, digests } = await raise( argument );
				console.error(
					`wordpress-versions: floor ${ argument }, test library ${ library }`
				);

				for ( const [ tag, digest ] of Object.entries( digests ) ) {
					console.error( `wordpress-versions: ${ tag }@${ digest }` );
				}
				break;
			}
			case 'digest':
				console.log( await imageDigest( argument ?? '' ) );
				break;
			default:
				throw new Error(
					'Usage: wordpress-versions.mjs current | plan | raise <series> | digest <tag>'
				);
		}
	} catch ( error ) {
		console.error(
			`wordpress-versions: ${
				error instanceof Error ? error.message : String( error )
			}`
		);
		process.exitCode = 1;
	}
}
