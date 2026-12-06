/**
 * Fetching one ad and putting it on the page.
 *
 * Separated from the Interactivity store so the part with the interesting
 * behaviour — what gets rendered, and what happens when a fill returns nothing
 * — is reachable from a unit test without a store, a directive, or a DOM
 * lifecycle. `view.js` owns *when* this runs; this owns *what* it does.
 */

import { viewportWidth } from './viewport.js';
import { observeViewability } from './viewability.js';
import { prepareStaticHtml5 } from './static-html5.js';
import { mountNativeVideo } from './native-video.js';

/**
 * How long to wait for a creative's pixels before giving up on the swap.
 *
 * Bounded because the rotation timer holds a `busy` flag across this await; an
 * image that never resolves would stall every later rotation, not just this
 * one. Four seconds is long enough for a slow connection to finish a banner and
 * short enough that a stuck one costs a single interval.
 */
const PRELOAD_TIMEOUT_MS = 4000;

/**
 * The answer when no advertisement went up.
 *
 * Frozen and shared because every early exit returns the same thing, and a
 * fresh object per exit invites one of them to drift into reporting an
 * alternative that is not there.
 *
 * @type {{rendered: boolean, servable: number}}
 */
const NOTHING = Object.freeze( { rendered: false, servable: 0 } );

/**
 * Resolves once an image can be painted, or false if it cannot.
 *
 * **This is what stops a rotation flashing an empty box.** Setting `src` starts
 * a download; putting the element straight into the document shows the space it
 * will occupy and nothing in it until the bytes arrive. Decoding first means
 * the swap happens when there is something to swap *to*.
 *
 * `decode()` is the direct question — "is this ready to paint" — and resolves
 * after download and decode both. The load/error fallback is for browsers
 * without it, where "downloaded" is the closest available answer.
 *
 * @param {HTMLImageElement} image     The image to prepare.
 * @param {number}           timeoutMs Milliseconds before giving up.
 * @return {Promise<boolean>} Whether the image is ready to paint.
 */
const readyToPaint = ( image, timeoutMs ) =>
	new Promise( ( resolve ) => {
		let settled = false;

		const settle = ( ok ) => {
			if ( ! settled ) {
				settled = true;
				resolve( ok );
			}
		};

		const timer = window.setTimeout( () => settle( false ), timeoutMs );

		const finish = ( ok ) => {
			window.clearTimeout( timer );
			settle( ok );
		};

		if ( 'function' === typeof image.decode ) {
			image.decode().then(
				() => finish( true ),
				() => finish( false )
			);

			return;
		}

		image.addEventListener( 'load', () => finish( true ), { once: true } );
		image.addEventListener( 'error', () => finish( false ), {
			once: true,
		} );
	} );

/**
 * Builds the anchor and image for one creative.
 *
 * @param {Object} creative Creative payload from the fill endpoint.
 * @return {HTMLAnchorElement} The link to insert.
 */
const buildAd = ( creative ) => {
	const link = document.createElement( 'a' );
	link.href = creative.click;

	/*
	 * An advertisement opens a new tab unless the publisher said otherwise
	 * about their own house advertisement, which `sameTab` carries.
	 *
	 * `rel` used to be set here unconditionally beside no `target` at all,
	 * which is the tell: `noopener` exists to sever `window.opener` on a new
	 * browsing context, so on a same-tab navigation it protects nothing. The
	 * pairing was written for behaviour that had never been connected — a
	 * per-creative "open in new window" setting that was stored, versioned
	 * across revisions, and read by nothing.
	 */
	if ( ! creative.sameTab ) {
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
	}

	link.style.display = 'block';
	link.style.width = '100%';

	const image = document.createElement( 'img' );
	image.src = creative.image;
	image.alt = creative.alt ?? '';
	image.decoding = 'async';
	image.style.display = 'block';
	image.style.width = '100%';
	image.style.height = 'auto';

	if ( Number.isInteger( creative.width ) && creative.width > 0 ) {
		image.width = creative.width;
	}

	if ( Number.isInteger( creative.height ) && creative.height > 0 ) {
		image.height = creative.height;
	}

	link.appendChild( image );

	return link;
};

/**
 * Fills one slot once, replacing whatever is in its canvas.
 *
 * **Replaces rather than appends**, which is what makes rotation possible at
 * all: the outer shell keeps its block supports — borders, spacing, alignment —
 * and only the ad inside changes, so nothing reflows around it when a rotation
 * swaps one creative for another.
 *
 * Returns whether an ad was rendered, so the caller can decide whether a
 * rotation is worth continuing. A slot that answered `no_fill` is a slot with
 * nothing to rotate to.
 *
 * The sequence is which fill this is within the page view, zero-based. The
 * server cannot infer it — the endpoint is stateless and sits behind a page
 * cache — so the client says. A request that omits it is a page opportunity,
 * which is what every fill from a cached page predating this parameter is.
 *
 * @param {HTMLElement} root     Slot wrapper.
 * @param {number}      sequence Fill number within the page view, zero-based.
 * @return {Promise<{rendered: boolean, servable: number}>} Whether an ad is now
 *   on the page, and how many distinct creatives could have taken the slot.
 *   `servable` is what decides whether rotating would show anything different:
 *   it is zero for a house advertisement and for a slot nobody sold, because
 *   neither has an alternative to rotate to.
 */
export const fillSlot = async ( root, sequence = 0 ) => {
	const url = root.dataset.aggrFill;

	if ( ! url ) {
		return NOTHING;
	}

	const declared = Number( sequence );
	const n =
		Number.isFinite( declared ) && declared > 0
			? Math.floor( declared )
			: 0;

	const endpoint = new URL( url, window.location.href );
	endpoint.searchParams.set( 'n', String( n ) );

	/*
	 * The viewport the slot is actually being rendered into.
	 *
	 * A responsive placement serves several sizes and the server cannot know
	 * which applies: the page is cached, and the viewport is a fact only the
	 * browser has. Without this every responsive placement resolves to its base
	 * — the narrowest size — on every screen, which is a desktop reader served
	 * a mobile banner and a publisher's widest inventory never sold.
	 *
	 * `documentElement.clientWidth` rather than `innerWidth`, because the
	 * former excludes the scrollbar and so matches what CSS media queries and
	 * the slot's own layout actually see. A pixel of disagreement here puts the
	 * decision on the other side of a breakpoint from the box it fills.
	 *
	 * Sent on every fill rather than once, because a rotation can happen after
	 * the reader has resized or turned their phone.
	 */
	endpoint.searchParams.set( 'w', String( viewportWidth() ) );

	try {
		const response = await fetch( endpoint.href, {
			credentials: 'omit',
			headers: { Accept: 'application/json' },
		} );

		if ( ! response.ok ) {
			return NOTHING;
		}

		return await renderPayload( root, await response.json() );
	} catch {
		return NOTHING;
	}
};

/**
 * Paints one decided payload into one slot, and measures it.
 *
 * Shared by both request shapes on purpose. The per-slot route and the page
 * batch differ only in *how many slots the server was asked about*; what comes
 * back is the same payload and must be rendered, beaconed and observed the same
 * way. A second copy of this would be where the two paths silently diverged —
 * an impression counted differently, or viewability observed on one path and
 * not the other.
 *
 * @param {HTMLElement} root    Slot wrapper.
 * @param {object}      payload One slot's decision from either route.
 * @return {Promise<{rendered: boolean, servable: number}>} What was rendered.
 */
export const renderPayload = async ( root, payload ) => {
	const creative = payload?.creative ?? payload?.house;
	if (
		creative &&
		( creative.format !== undefined ||
			creative.formatVersion !== undefined ) &&
		( ! [ 'image', 'html5-static', 'video-native' ].includes(
			creative.format
		) ||
			creative.formatVersion !== 1 )
	) {
		return NOTHING;
	}

	if ( ! creative?.image || ! creative.click ) {
		return NOTHING;
	}

	const canvas = root.querySelector( ':scope > .aggr-slot__canvas' ) ?? root;

	/*
	 * The previous ad's observer is dropped with the element it watched.
	 * `observeViewability` disconnects on its own once it has reported, and
	 * an observer whose target has left the document reports nothing — so a
	 * rotation cannot let one creative's dwell time count toward the next.
	 */
	const ad = buildAd( creative );
	const image = ad.querySelector( 'img' );
	const started = window.performance.now();

	/*
	 * **Nothing is removed until the replacement can be painted.**
	 *
	 * A rotation that swaps first shows an empty box for as long as the new
	 * creative takes to arrive — the gap this fixes. Waiting here means the
	 * old ad stays up for those same milliseconds instead, which is the
	 * behaviour the rotation timer already chose for a failed request:
	 * blanking a slot is worse than showing the previous creative a moment
	 * longer.
	 *
	 * A creative that cannot be painted is not rendered and not counted.
	 * Before this, the beacon fired the instant the element was inserted —
	 * so an impression was recorded for bytes that had not arrived and, on
	 * a broken image, never would.
	 */
	if ( image && ! ( await readyToPaint( image, PRELOAD_TIMEOUT_MS ) ) ) {
		return NOTHING;
	}
	if ( ! root.isConnected ) {
		return NOTHING;
	}

	const rich =
		creative.format === 'html5-static' &&
		( await prepareStaticHtml5(
			creative,
			ad,
			canvas,
			PRELOAD_TIMEOUT_MS - ( window.performance.now() - started )
		) );
	if ( ! root.isConnected ) {
		return NOTHING;
	}

	/*
	 * Rotation waits while focus is in the slot, but focus can arrive while a
	 * request is in flight. Removing the focused link would send keyboard
	 * focus to the top of the document, so it moves to the new ad instead.
	 */
	const hadFocus = canvas.contains( document.activeElement );
	if ( rich ) {
		image?.remove();
		ad.setAttribute( 'aria-label', creative.alt ?? '' );
		for ( const node of Array.from( canvas.childNodes ) ) {
			if ( node !== ad ) {
				node.remove();
			}
		}
	} else {
		canvas.replaceChildren( ad );
	}

	if ( creative.format === 'video-native' ) {
		mountNativeVideo( creative, ad, canvas, payload.beacon );
	}

	if ( hadFocus && ! canvas.contains( document.activeElement ) ) {
		canvas
			.querySelector( 'a[href], button, video' )
			?.focus( { preventScroll: true } );
	}

	if ( payload.beacon && creative.token ) {
		window.navigator.sendBeacon?.(
			payload.beacon,
			new URLSearchParams( { token: creative.token } )
		);
		// Observation starts after the ad is in the document, so the first
		// measurement describes something a person could actually see.
		if ( payload.viewability ) {
			observeViewability( canvas, {
				ratio: payload.viewability.ratio,
				dwellMs: payload.viewability.dwell_ms,
				beacon: payload.beacon,
				token: creative.token,
			} );
		}
	}

	return {
		rendered: true,
		servable: Number.isInteger( creative.servable ) ? creative.servable : 0,
	};
};
