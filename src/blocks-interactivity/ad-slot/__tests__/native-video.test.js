/* global afterEach, beforeEach, describe, expect, it, jest */

import { webcrypto, createHash } from 'node:crypto';
import { TextEncoder } from 'node:util';
import { renderPayload } from '../fill.js';
import { captionLabel } from '../native-video.js';

const media = new TextEncoder().encode( 'Reviewed media bytes' );
const hash = createHash( 'sha256' ).update( media ).digest( 'hex' );
let player;

const response = ( body ) => ( {
	ok: true,
	body: {
		getReader: () => ( {
			read: jest
				.fn()
				.mockResolvedValueOnce( { done: false, value: body } )
				.mockResolvedValue( { done: true } ),
			cancel: jest.fn().mockResolvedValue( undefined ),
		} ),
	},
} );

const payload = () => ( {
	creative: {
		format: 'video-native',
		formatVersion: 1,
		image: '/poster.png',
		click: '/native-click',
		token: 'signed-token',
		width: 280,
		height: 160,
		alt: 'Reviewed video advertisement',
		media: '/reviewed.mp4',
		mediaMime: 'video/mp4',
		mediaBytes: media.byteLength,
		mediaHash: hash,
		durationMs: 5568,
		captions: '',
		captionBytes: 0,
		captionHash: '',
		captionLanguage: '',
		videoLoadLabel: 'Load video',
		videoVisitLabel: 'Visit advertiser',
		videoLoadingLabel: 'Loading video',
		videoUnavailableLabel: 'Video unavailable',
	},
	beacon: '/native-beacon',
} );

const settled = async () => {
	for ( let attempt = 0; attempt < 40 && ! player; attempt++ ) {
		await new Promise( ( resolve ) => window.setTimeout( resolve, 5 ) );
	}
	await Promise.resolve();
};

describe( 'native video byte binding and lifecycle', () => {
	beforeEach( () => {
		player = undefined;
		document.body.innerHTML =
			'<div id="slot"><div class="aggr-slot__canvas"></div></div>';
		window.HTMLImageElement.prototype.decode = () => Promise.resolve();
		Object.defineProperty( window.crypto, 'subtle', {
			configurable: true,
			value: webcrypto.subtle,
		} );
		window.matchMedia = () => ( { matches: false } );
		window.navigator.sendBeacon = jest.fn();
		window.fetch = jest.fn().mockResolvedValue( response( media ) );
		URL.createObjectURL = jest
			.fn()
			.mockReturnValue( 'blob:reviewed-media' );
		URL.revokeObjectURL = jest.fn();
		jest.spyOn(
			window.HTMLMediaElement.prototype,
			'pause'
		).mockImplementation( () => {} );
		jest.spyOn(
			window.HTMLMediaElement.prototype,
			'load'
		).mockImplementation( function () {
			if ( ! this.getAttribute( 'src' ) ) {
				return;
			}
			player = this;
			Object.defineProperties( this, {
				duration: { configurable: true, value: 5.568 },
				videoWidth: { configurable: true, value: 560 },
				videoHeight: { configurable: true, value: 320 },
			} );
			this.dispatchEvent( new window.Event( 'loadedmetadata' ) );
		} );
	} );

	afterEach( async () => {
		document.body.replaceChildren();
		await Promise.resolve();
		jest.useRealTimers();
		jest.restoreAllMocks();
	} );

	it( 'paints one measured poster, fetches only on request and never autoplays', async () => {
		const root = document.getElementById( 'slot' );
		expect( ( await renderPayload( root, payload() ) ).rendered ).toBe(
			true
		);
		expect( window.fetch ).not.toHaveBeenCalled();
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
		root.querySelector( 'button' ).click();
		await settled();
		expect( root.querySelector( 'video' ) ).toBe( player );
		expect( player.controls ).toBe( true );
		expect( player.autoplay ).toBe( false );
		expect( window.fetch.mock.calls[ 0 ][ 1 ] ).toMatchObject( {
			credentials: 'omit',
			redirect: 'error',
			referrerPolicy: 'no-referrer',
		} );
		expect( document.activeElement ).toBe( player );
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
		player.dispatchEvent( new window.Event( 'playing' ) );
		player.dispatchEvent( new window.Event( 'playing' ) );
		player.dispatchEvent( new window.Event( 'ended' ) );
		player.dispatchEvent( new window.Event( 'ended' ) );
		expect(
			window.navigator.sendBeacon.mock.calls.map( ( call ) =>
				call[ 1 ].get( 'event' )
			)
		).toEqual( [ null, 'native_vid_start', 'native_vid_end' ] );
	} );

	it( 'rejects changed bytes before passing any resource to the decoder', async () => {
		window.fetch.mockResolvedValue(
			response( new Uint8Array( media.byteLength ).fill( 120 ) )
		);
		const root = document.getElementById( 'slot' );
		await renderPayload( root, payload() );
		root.querySelector( 'button' ).click();
		await settled();
		expect( player ).toBeUndefined();
		expect( URL.createObjectURL ).not.toHaveBeenCalled();
		expect( root.querySelector( 'img' ) ).not.toBeNull();
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps the static fallback for reduced motion and makes no media request', async () => {
		window.matchMedia = () => ( { matches: true } );
		const root = document.getElementById( 'slot' );
		await renderPayload( root, payload() );
		expect( root.querySelector( 'button' ) ).toBeNull();
		expect( window.fetch ).not.toHaveBeenCalled();
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
	} );

	it.each( [
		'https://vendor.test/ad.mp4',
		'data:video/mp4,unsafe',
		'javascript:alert(1)',
	] )( 'refuses unreviewed media origin %s', async ( url ) => {
		const data = payload();
		data.creative.media = url;
		const root = document.getElementById( 'slot' );
		await renderPayload( root, data );
		expect( root.querySelector( 'button' ) ).toBeNull();
		expect( window.fetch ).not.toHaveBeenCalled();
	} );

	it( 'aborts a stalled load and restores focus without another impression', async () => {
		jest.useFakeTimers();
		window.fetch.mockImplementation( () => new Promise( () => {} ) );
		const root = document.getElementById( 'slot' );
		await renderPayload( root, payload() );
		const button = root.querySelector( 'button' );
		button.focus();
		button.click();
		await jest.advanceTimersByTimeAsync( 4100 );
		expect( window.fetch.mock.calls[ 0 ][ 1 ].signal.aborted ).toBe( true );
		expect( button.disabled ).toBe( false );
		expect( document.activeElement ).toBe( button );
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'revokes resources and refuses late playback reports after rotation', async () => {
		const root = document.getElementById( 'slot' );
		await renderPayload( root, payload() );
		root.querySelector( 'button' ).click();
		await settled();
		const previous = player;
		root.querySelector( '.aggr-slot__canvas' ).replaceChildren();
		await Promise.resolve();
		previous.dispatchEvent( new window.Event( 'playing' ) );
		expect( URL.revokeObjectURL ).toHaveBeenCalledWith(
			'blob:reviewed-media'
		);
		expect( window.navigator.sendBeacon ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'restores the reviewed poster after playback stalls without measuring it twice', async () => {
		const root = document.getElementById( 'slot' );
		await renderPayload( root, payload() );
		root.querySelector( 'button' ).click();
		await settled();
		Object.defineProperty( player, 'paused', {
			configurable: true,
			value: false,
		} );
		player.dispatchEvent( new window.Event( 'playing' ) );
		jest.useFakeTimers();
		player.dispatchEvent( new window.Event( 'waiting' ) );
		await jest.advanceTimersByTimeAsync( 4100 );
		expect( root.querySelector( 'video' ) ).toBeNull();
		expect( root.querySelector( 'img' ) ).not.toBeNull();
		expect( URL.revokeObjectURL ).toHaveBeenCalledWith(
			'blob:reviewed-media'
		);
		expect(
			window.navigator.sendBeacon.mock.calls.map( ( call ) =>
				call[ 1 ].get( 'event' )
			)
		).toEqual( [ null, 'native_vid_start' ] );
	} );

	it( 'names the captions track in the page language rather than by its code', () => {
		document.documentElement.lang = 'en-US';
		expect( captionLabel( 'en' ) ).toBe( 'English' );
		expect( captionLabel( 'fr-CA' ) ).toBe( 'Canadian French' );
		document.documentElement.lang = 'de-DE';
		expect( captionLabel( 'en' ) ).toBe( 'Englisch' );
		document.documentElement.lang = '';
		expect( captionLabel( 'zz' ) ).toBe( 'zz' );
	} );
} );
