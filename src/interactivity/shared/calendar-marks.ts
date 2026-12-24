/**
 * The sold-out and limited days the schedule calendar draws.
 *
 * Bundled into `@aggr/calendar`, not a module of its own. The server decides
 * every mark (`Portal\Calendar_View_Data`); this only reads them.
 */

const DAY = /^\d{4}-\d{2}-\d{2}$/;

/** A day the chosen package is short on; see `Domain\Calendar_Marks`. */
export type Mark = 'sold' | 'limited';

/**
 * The marked days for the package chosen, from the server's
 * `data-aggr-marks`: package id, or `current` for the campaign's own
 * placements, to day to mark.
 *
 * A package the server sent no marks for falls back to `current`, which is
 * what a form without a package choice schedules. Anything malformed marks
 * nothing: an unmarked day claims nothing, a wrong mark claims something false.
 *
 * @param raw    The attribute's JSON.
 * @param chosen The checked package id, or empty.
 */
export function marksFor(
	raw: string,
	chosen: string
): Record< string, Mark > {
	let all: unknown;

	try {
		all = JSON.parse( raw );
	} catch {
		return {};
	}

	if ( null === all || 'object' !== typeof all ) {
		return {};
	}

	const sets = all as Record< string, unknown >;
	const set =
		'' !== chosen && Object.prototype.hasOwnProperty.call( sets, chosen )
			? sets[ chosen ]
			: sets.current;
	const out: Record< string, Mark > = {};

	if ( null === set || 'object' !== typeof set ) {
		return out;
	}

	for ( const [ day, mark ] of Object.entries( set ) ) {
		if ( DAY.test( day ) && ( 'sold' === mark || 'limited' === mark ) ) {
			out[ day ] = mark;
		}
	}

	return out;
}
