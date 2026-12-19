/**
 * Waiting for the autosave before the page is replaced.
 *
 * The autosave and the uploads are separate modules, and the page an upload
 * ends on is drawn with the campaign's revision at that moment. A save still
 * on its way then moves the revision on, and the next form posted from that
 * page is refused as changed in another window. So whoever replaces the page
 * asks first, and the autosave answers with what it is still waiting for.
 *
 * Bundled into both modules: they share the event's name, not any state.
 */

const EVENT = 'aggr:settle-saves';

/**
 * How long to wait for a save that does not answer. Long enough for a slow
 * server, short enough that a finished upload never looks stuck.
 */
export const SAVE_WAIT_MS = 10_000;

/**
 * Answers `savesSettled()` with the save still on its way, if there is one.
 *
 * @param pending The save to wait for, or null.
 */
export function reportPendingSaves(
	pending: () => Promise< unknown > | null
): void {
	document.addEventListener( EVENT, ( event ) => {
		const save = pending();

		if ( save ) {
			( event as CustomEvent< Promise< unknown >[] > ).detail.push(
				save
			);
		}
	} );
}

/** Resolves once no save is on its way, or when one takes too long. */
export async function savesSettled(): Promise< void > {
	const saves: Promise< unknown >[] = [];

	document.dispatchEvent( new CustomEvent( EVENT, { detail: saves } ) );

	if ( 0 === saves.length ) {
		return;
	}

	let timer: ReturnType< typeof setTimeout > | undefined;

	await Promise.race( [
		Promise.allSettled( saves ),
		new Promise( ( resolve ) => {
			timer = setTimeout( resolve, SAVE_WAIT_MS );
		} ),
	] );
	clearTimeout( timer );
}
