/* global afterEach, beforeEach, describe, expect, it, jest */

import { fillSlot } from '../fill.js';

/**
 * Makes every image report itself paintable, or not.
 *
 * jsdom loads nothing and implements no `decode()`, so without this every fill
 * waits out its preload timeout and swaps nothing. A real browser answers this
 * question for us; here the test has to say which answer it is assuming, which
 * is also what lets the failure case be tested at all.
 *
 * @param {boolean} paintable Whether images should resolve as ready.
 */
const imagesPaint = ( paintable ) => {
	window.HTMLImageElement.prototype.decode = paintable
		? () => Promise.resolve()
		: () => Promise.reject( new Error( 'decode failed' ) );
};

describe( 'ad slot fill', () => {
	beforeEach( () => {
		imagesPaint( true );
	} );

	it.each( [
		{ format: 'html5', formatVersion: 1 },
		{ format: 'image', formatVersion: 2 },
		{ format: 'image' },
		{ formatVersion: 1 },
	] )(
		'refuses unsupported descriptors without painting or beaconing: %o',
		async ( descriptor ) => {
			document.body.innerHTML =
				'<div data-aggr-fill="/fill"><span>Current ad</span></div>';
			const root = document.querySelector( '[data-aggr-fill]' );
			window.navigator.sendBeacon = jest.fn();
			window.fetch = jest.fn().mockResolvedValue( {
				ok: true,
				json: async () => ( {
					creative: {
						...descriptor,
						image: '/unreviewed.png',
						click: '/click',
						token: 'test-token',
					},
					beacon: '/beacon',
				} ),
			} );
			expect( await fillSlot( root ) ).toEqual( {
				rendered: false,
				servable: 0,
			} );
			expect( root.textContent ).toBe( 'Current ad' );
			expect( root.querySelector( 'img' ) ).toBeNull();
			expect( window.navigator.sendBeacon ).not.toHaveBeenCalled();
		}
	);

	afterEach( () => {
		delete window.HTMLImageElement.prototype.decode;
		document.body.replaceChildren();
		delete window.fetch;
		jest.restoreAllMocks();
	} );

	it( 'renders the creative inside the native-size canvas', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas" style="width:728px;max-width:100%;aspect-ratio:728/90"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );
		const canvas = root.querySelector( '.aggr-slot__canvas' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				creative: {
					image: 'https://example.test/leaderboard.png',
					click: 'https://example.test/destination',
					alt: 'Season announcement',
					width: 728,
					height: 90,
				},
			} ),
		} );

		await fillSlot( root );

		const image = canvas.querySelector( 'img' );
		expect( image ).not.toBeNull();
		expect( image.width ).toBe( 728 );
		expect( image.height ).toBe( 90 );
		expect( image.style.width ).toBe( '100%' );
		expect( image.style.height ).toBe( 'auto' );
		expect( root.querySelector( ':scope > a' ) ).toBeNull();
	} );

	it( 'keeps the current ad on screen until the next one can be painted', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );
		const canvas = root.querySelector( '.aggr-slot__canvas' );

		let nth = 0;

		window.fetch = jest.fn().mockImplementation( async () => ( {
			ok: true,
			json: async () => {
				nth += 1;

				return {
					creative: {
						image: `https://example.test/${ nth }.png`,
						click: 'https://example.test/destination',
					},
				};
			},
		} ) );

		await fillSlot( root );
		expect( canvas.querySelector( 'img' ).src ).toContain( '1.png' );

		/*
		 * The second creative is held mid-decode. This is the moment the bug
		 * lived in: the old ad used to be removed here and the box sat empty
		 * until the new bytes arrived.
		 */
		let release;
		window.HTMLImageElement.prototype.decode = () =>
			new Promise( ( resolve ) => {
				release = resolve;
			} );

		const rotation = fillSlot( root, 1 );

		// Let the fetch and its JSON settle so the fill reaches the decode it
		// is now waiting on. Polling rather than counting microtasks, so this
		// does not depend on how many awaits sit before it.
		while ( undefined === release ) {
			await new Promise( ( resolve ) => window.setTimeout( resolve, 0 ) );
		}

		expect( canvas.querySelector( 'img' ).src ).toContain( '1.png' );
		expect( canvas.querySelector( 'img' ) ).not.toBeNull();

		release();
		await rotation;

		expect( canvas.querySelector( 'img' ).src ).toContain( '2.png' );
	} );

	it( 'does not swap in, or count, a creative that cannot be painted', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );
		const canvas = root.querySelector( '.aggr-slot__canvas' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				creative: {
					image: 'https://example.test/broken.png',
					click: 'https://example.test/destination',
					token: 'tok',
				},
				beacon: 'https://example.test/beacon',
			} ),
		} );
		window.navigator.sendBeacon = jest.fn();

		imagesPaint( false );

		expect( ( await fillSlot( root ) ).rendered ).toBe( false );
		expect( canvas.querySelector( 'img' ) ).toBeNull();

		/*
		 * The impression is the half that used to be wrong in the other
		 * direction: the beacon fired the instant the element was inserted, so
		 * bytes that never arrived were still counted as seen.
		 */
		expect( window.navigator.sendBeacon ).not.toHaveBeenCalled();
	} );

	it( 'reports how many creatives could have taken the slot', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				creative: {
					image: 'https://example.test/ad.png',
					click: 'https://example.test/destination',
					servable: 4,
				},
			} ),
		} );

		expect( await fillSlot( root ) ).toEqual( {
			rendered: true,
			servable: 4,
		} );
	} );

	it( 'reports nothing to rotate to when the server did not say', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );

		// A house advertisement carries no count, because there is never a
		// second one. Rotating it would redraw the same image and fire another
		// beacon for it.
		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				house: {
					image: 'https://example.test/house.png',
					click: 'https://example.test/destination',
				},
			} ),
		} );

		expect( await fillSlot( root ) ).toEqual( {
			rendered: true,
			servable: 0,
		} );
	} );

	it( 'refuses a servable count that is not a whole number', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( {
				creative: {
					image: 'https://example.test/ad.png',
					click: 'https://example.test/destination',
					servable: '9',
				},
			} ),
		} );

		/*
		 * A string nine is truthy and greater than one after coercion, so a
		 * loose check would keep a timer running on a value the server never
		 * meant as a count. Rotation is the thing that mints impressions, so
		 * the safe reading is the one that stops.
		 */
		expect( ( await fillSlot( root ) ).servable ).toBe( 0 );
	} );

	it( 'replaces the previous ad instead of stacking a second one', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );
		const canvas = root.querySelector( '.aggr-slot__canvas' );

		let nth = 0;

		window.fetch = jest.fn().mockImplementation( async () => ( {
			ok: true,
			json: async () => {
				nth += 1;

				return {
					creative: {
						image: `https://example.test/ad-${ nth }.png`,
						click: 'https://example.test/destination',
						alt: `Ad ${ nth }`,
					},
				};
			},
		} ) );

		expect( ( await fillSlot( root ) ).rendered ).toBe( true );
		expect( ( await fillSlot( root ) ).rendered ).toBe( true );

		// Rotation swaps the ad; it must never stack them, or the slot grows
		// taller on every interval and the page reflows under the reader.
		expect( canvas.querySelectorAll( 'img' ) ).toHaveLength( 1 );
		expect( canvas.querySelector( 'img' ).alt ).toBe( 'Ad 2' );
	} );

	it( 'moves keyboard focus to the new ad instead of dropping it', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );
		const canvas = root.querySelector( '.aggr-slot__canvas' );
		let nth = 0;

		window.fetch = jest.fn().mockImplementation( async () => ( {
			ok: true,
			json: async () => {
				nth += 1;

				return {
					creative: {
						image: `https://example.test/ad-${ nth }.png`,
						click: 'https://example.test/destination',
						alt: `Ad ${ nth }`,
					},
				};
			},
		} ) );

		await fillSlot( root );
		canvas.querySelector( 'a' ).focus();
		await fillSlot( root );

		expect( canvas.querySelector( 'img' ).alt ).toBe( 'Ad 2' );
		expect( document.activeElement ).toBe( canvas.querySelector( 'a' ) );
	} );

	it( 'reports no fill when the slot has nothing to show', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( { creative: null, house: null } ),
		} );

		// The store uses this to decide not to start rotating a slot that has
		// nothing to rotate to.
		expect( ( await fillSlot( root ) ).rendered ).toBe( false );
	} );

	it( 'declares which fill this is so a rotation is not a page opportunity', async () => {
		document.body.innerHTML = `
			<div data-aggr-slot="leaderboard" data-aggr-fill="/fill">
				<div class="aggr-slot__canvas"></div>
			</div>
		`;
		const root = document.querySelector( '[data-aggr-slot]' );

		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( { creative: null, house: null } ),
		} );

		await fillSlot( root );
		await fillSlot( root, 1 );
		await fillSlot( root, 6 );

		const requested = window.fetch.mock.calls.map( ( [ url ] ) => url );

		expect( requested[ 0 ] ).toContain( 'n=0' );
		expect( requested[ 1 ] ).toContain( 'n=1' );
		expect( requested[ 2 ] ).toContain( 'n=6' );
	} );
} );
