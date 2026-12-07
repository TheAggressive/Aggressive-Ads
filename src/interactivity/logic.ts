/**
 * Decidable portal logic. Imports nothing from @wordpress/interactivity
 * so Jest can exercise it without a runtime mock.
 *
 * Limits and copy are hydrated from PHP. This file only decides.
 */

const DISPLAY_STEPS = [ 'details', 'creative', 'review' ] as const;

export type WizardStep = ( typeof DISPLAY_STEPS )[ number ];

export type FileCheckCode = 'type' | 'size' | 'pixels' | 'dimensions' | 'empty';

export type FileCheck = { ok: true } | { ok: false; code: FileCheckCode };

export function isWizardStep( value: string ): value is WizardStep {
	return ( DISPLAY_STEPS as readonly string[] ).includes( value );
}

export function parsePixelSize(
	value: string
): { width: number; height: number } | null {
	const match = /^(\d+)\s*[x×]\s*(\d+)$/i.exec( value.trim() );
	if ( ! match ) {
		return null;
	}
	const width = Number( match[ 1 ] );
	const height = Number( match[ 2 ] );
	if ( ! Number.isInteger( width ) || ! Number.isInteger( height ) ) {
		return null;
	}
	if ( width < 1 || height < 1 ) {
		return null;
	}
	return { width, height };
}

export function checkCreativeFile( input: {
	mime: string;
	bytes: number;
	width: number;
	height: number;
	expectedWidth: number;
	expectedHeight: number;
	maxBytes: number;
	maxPixels: number;
	allowedMime: readonly string[];
} ): FileCheck {
	if ( input.bytes <= 0 ) {
		return { ok: false, code: 'empty' };
	}

	const mime = input.mime.toLowerCase().trim();
	if ( ! input.allowedMime.includes( mime ) ) {
		return { ok: false, code: 'type' };
	}

	if ( input.bytes > input.maxBytes ) {
		return { ok: false, code: 'size' };
	}

	if (
		input.width < 1 ||
		input.height < 1 ||
		input.width * input.height > input.maxPixels
	) {
		return { ok: false, code: 'pixels' };
	}

	if (
		input.width !== input.expectedWidth ||
		input.height !== input.expectedHeight
	) {
		return { ok: false, code: 'dimensions' };
	}

	return { ok: true };
}

/**
 * One placement a dropped file could go to.
 *
 * `open` is whether it is waiting for a file: active, and with no ad yet. A
 * placement that already has one is still listed, so a file of its size can
 * be told why it was not used rather than that nothing was that size.
 */
export interface SizeTarget {
	id: string;
	width: number;
	height: number;
	open: boolean;
}

/**
 * Where one dropped file goes.
 *
 * - `one`: exactly one open placement of its size; it goes there.
 * - `choose`: several are open; the advertiser picks, or picks all of them.
 * - `taken`: placements of its size exist, and each has an ad or a file.
 * - `none`: no placement is its size.
 */
export type FileMatch =
	| { kind: 'one'; target: string }
	| { kind: 'choose'; targets: string[] }
	| { kind: 'taken' }
	| { kind: 'none' };

/**
 * Matches dropped files to placements by their pixel dimensions.
 *
 * In order, and a placement a file has been matched to is not offered to the
 * next one: two 300×250 files on a package with two open 300×250 placements
 * would otherwise both be sent to the first. Files that have to ask claim
 * nothing yet, because what they will be given is not known until they are
 * answered — the caller re-runs this after each answer, passing the answers
 * as `claimed`.
 *
 * @param files   Each file's measured size.
 * @param targets The campaign's placements.
 * @param claimed Placements already spoken for.
 * @return One match per file, in the files' order.
 */
export function matchFilesToSizes(
	files: ReadonlyArray< { width: number; height: number } >,
	targets: readonly SizeTarget[],
	claimed: ReadonlySet< string > = new Set()
): FileMatch[] {
	const taken = new Set( claimed );

	return files.map( ( file ): FileMatch => {
		const sameSize = targets.filter(
			( target ) =>
				target.width === file.width && target.height === file.height
		);

		if ( sameSize.length === 0 ) {
			return { kind: 'none' };
		}

		const free = sameSize
			.filter( ( target ) => target.open && ! taken.has( target.id ) )
			.map( ( target ) => target.id );
		const [ only ] = free;

		if ( only === undefined ) {
			return { kind: 'taken' };
		}

		if ( free.length === 1 ) {
			taken.add( only );

			return { kind: 'one', target: only };
		}

		return { kind: 'choose', targets: free };
	} );
}

/** How a file nearly fits a size that is waiting for one. */
export type NearMiss =
	| { kind: 'scaled'; target: string; factor: number }
	| { kind: 'off'; target: string };

/**
 * The open size a file was almost certainly meant for, or null.
 *
 * Most files that match nothing are simply not for this campaign, and are
 * left out without a word. Two kinds are mistakes worth stopping for, because
 * the size they were meant for will otherwise sit empty while the advertiser
 * believes it is done:
 *
 * - `scaled`: exactly two to four times the size — a retina export.
 * - `off`: within two pixels on each side — a crop or canvas slip.
 *
 * Only open sizes are considered: nearly matching a size that already has an
 * ad is no reason to interrupt anyone.
 *
 * @param file    The file's measured size.
 * @param targets The campaign's placements.
 * @return The size it nearly fits, and how.
 */
export function nearMiss(
	file: { width: number; height: number },
	targets: readonly SizeTarget[]
): NearMiss | null {
	for ( const target of targets ) {
		if ( ! target.open ) {
			continue;
		}

		for ( let factor = 2; factor <= 4; factor++ ) {
			if (
				file.width === target.width * factor &&
				file.height === target.height * factor
			) {
				return { kind: 'scaled', target: target.id, factor };
			}
		}
	}

	for ( const target of targets ) {
		if (
			target.open &&
			Math.abs( file.width - target.width ) <= 2 &&
			Math.abs( file.height - target.height ) <= 2 &&
			( file.width !== target.width || file.height !== target.height )
		) {
			return { kind: 'off', target: target.id };
		}
	}

	return null;
}

/**
 * A destination link as it will be saved, or null when it cannot be one.
 *
 * People type `example.com/page`, which a URL input calls invalid and which
 * never left the browser: the field looked saved and was not. A missing scheme
 * becomes https. Empty stays empty, because empty clears the link.
 *
 * @param value What was typed.
 * @return The link to send, '' to clear it, or null when it is not a link.
 */
export function normaliseLink( value: string ): string | null {
	const trimmed = value.trim();

	if ( '' === trimmed ) {
		return '';
	}

	const candidate = /^[a-z][a-z0-9+.-]*:/i.test( trimmed )
		? trimmed
		: `https://${ trimmed }`;

	try {
		const url = new URL( candidate );

		if (
			( 'http:' !== url.protocol && 'https:' !== url.protocol ) ||
			'' === url.hostname ||
			'' !== url.username ||
			'' !== url.password
		) {
			return null;
		}
	} catch {
		return null;
	}

	return candidate;
}

export function debounce< T extends ( ...args: never[] ) => void >(
	fn: T,
	ms: number
): T & { cancel: () => void } {
	let timer: ReturnType< typeof setTimeout > | null = null;

	const wrapped = ( ( ...args: never[] ) => {
		if ( timer !== null ) {
			clearTimeout( timer );
		}
		timer = setTimeout( () => {
			timer = null;
			fn( ...args );
		}, ms );
	} ) as T & { cancel: () => void };

	wrapped.cancel = () => {
		if ( timer !== null ) {
			clearTimeout( timer );
			timer = null;
		}
	};

	return wrapped;
}

/**
 * A file's size as the upload limits are written, e.g. `205 KB`, `1.4 MB`.
 *
 * Base 1024 and whole kilobytes, like WordPress's `size_format()` that writes
 * the limit beside it, so the two numbers are comparable at a glance.
 *
 * @param bytes  File size in bytes.
 * @param locale Number formatting locale; the document's by default.
 */
export function fileSizeLabel( bytes: number, locale?: string ): string {
	const number = ( value: number, digits: number ): string =>
		new Intl.NumberFormat( locale, {
			maximumFractionDigits: digits,
		} ).format( value );

	if ( bytes < 1024 ) {
		return `${ number( bytes, 0 ) } B`;
	}

	if ( bytes < 1024 * 1024 ) {
		return `${ number( Math.round( bytes / 1024 ), 0 ) } KB`;
	}

	return `${ number( bytes / ( 1024 * 1024 ), 1 ) } MB`;
}

/**
 * A file-size refusal that says how big the file is, not only the limit.
 *
 * "Larger than 150 KB" left the advertiser guessing how much to cut.
 *
 * @param limit    The size's own sentence about its limit.
 * @param template `This file is %s.`, or nothing to say the limit alone.
 * @param bytes    The refused file's size.
 */
export function sizeRefusal(
	limit: string,
	template: string | undefined,
	bytes: number
): string {
	if ( ! template ) {
		return limit;
	}

	return `${ template.replace( '%s', fileSizeLabel( bytes ) ) } ${ limit }`;
}
