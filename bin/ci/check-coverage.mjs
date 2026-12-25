import { readFile } from 'node:fs/promises';

/*
 * Unit and WordPress coverage are separate because PHPUnit allows one
 * bootstrap per configuration. Their executable statement lines are unioned
 * here: a statement covered by either suite counts once, even when different
 * runners name the same inc/ file from different checkout roots.
 *
 * The floor is a ratchet just below what CI's PCOV measured: 86.89% on
 * 2026-12-25. PCOV reports `global` declarations as executable but never marks
 * them hit, so Xdebug reads a little higher for the same tests; the floor is
 * calibrated to the CI driver. When coverage climbs more than a point above it,
 * the run says so, so the floor is raised rather than left behind.
 */
const MIN_LINE_PERCENT = 86.5;
const RAISE_AFTER = 1;
const reportPaths = process.argv.slice( 2 );

if ( reportPaths.length === 0 ) {
	throw new Error(
		'Usage: node bin/ci/check-coverage.mjs <clover.xml> [clover.xml...]'
	);
}

const statementsByLocation = new Map();

for ( const reportPath of reportPaths ) {
	const xml = await readFile( reportPath, 'utf8' );
	let reportStatements = 0;

	for ( const file of xml.matchAll(
		/<file name="([^"]+)">([\s\S]*?)<\/file>/g
	) ) {
		const normalizedPath = file[ 1 ].replaceAll( '\\', '/' );
		const incMarker = '/inc/';
		const incIndex = normalizedPath.lastIndexOf( incMarker );

		if ( incIndex < 0 ) {
			throw new Error(
				`ci:coverage: ${ reportPath } contains a file outside inc/: ${ file[ 1 ] }`
			);
		}

		const sourcePath = normalizedPath.slice( incIndex + 1 );

		for ( const line of file[ 2 ].matchAll( /<line\b([^>]*)\/>/g ) ) {
			const attributes = Object.fromEntries(
				[ ...line[ 1 ].matchAll( /(\w+)="([^"]*)"/g ) ].map(
					( match ) => [ match[ 1 ], match[ 2 ] ]
				)
			);

			if ( attributes.type !== 'stmt' ) {
				continue;
			}

			reportStatements += 1;
			const location = `${ sourcePath }:${ attributes.num }`;
			const covered = Number( attributes.count ) > 0;
			statementsByLocation.set(
				location,
				( statementsByLocation.get( location ) ?? false ) || covered
			);
		}
	}

	if ( reportStatements === 0 ) {
		throw new Error(
			`ci:coverage: ${ reportPath } contains no executable statements`
		);
	}
}

const statements = statementsByLocation.size;
const coveredStatements = [ ...statementsByLocation.values() ].filter(
	Boolean
).length;

const percent = ( coveredStatements / statements ) * 100;
console.log(
	`ci:coverage: ${ coveredStatements }/${ statements } statements across ${
		reportPaths.length
	} reports (${ percent.toFixed( 2 ) }%; minimum ${ MIN_LINE_PERCENT.toFixed(
		2
	) }%)`
);

if ( percent < MIN_LINE_PERCENT ) {
	process.exitCode = 1;
} else if ( percent - MIN_LINE_PERCENT > RAISE_AFTER ) {
	console.log(
		`::notice title=Raise the coverage floor::Coverage is ${ percent.toFixed(
			2
		) }%. Raise MIN_LINE_PERCENT in bin/ci/check-coverage.mjs to just below it.`
	);
}
