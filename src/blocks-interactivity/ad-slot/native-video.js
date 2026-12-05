/** Native playback consumes only bounded, hash-verified same-origin resources. */

const MAX_MEDIA = 20 * 1024 * 1024;
const DEADLINE = 4000;

const localUrl = ( value ) => {
	if ( typeof value !== 'string' || ! value || value.length > 2048 ) {
		return null;
	}
	try {
		const url = new URL( value, window.location.href );
		return url.origin === window.location.origin &&
			! url.username &&
			! url.password &&
			! url.hash &&
			[ 'http:', 'https:' ].includes( url.protocol )
			? url.href
			: null;
	} catch {
		return null;
	}
};

/**
 * The caption track's name in the page's language: "English", not "en".
 *
 * Screen readers and the player's captions menu read `label` aloud. The
 * language code is the fallback where `Intl.DisplayNames` is missing or does
 * not recognise the code.
 *
 * @param {string} code BCP 47 language tag.
 * @return {string} Display name.
 */
export const captionLabel = ( code ) => {
	try {
		const locale = document.documentElement.lang || undefined;
		const name = new Intl.DisplayNames( locale ? [ locale ] : undefined, {
			type: 'language',
		} ).of( code );

		return name && name !== code ? name : code;
	} catch {
		return code;
	}
};

const checksum = async ( bytes ) =>
	Array.from(
		new Uint8Array( await window.crypto.subtle.digest( 'SHA-256', bytes ) )
	)
		.map( ( byte ) => byte.toString( 16 ).padStart( 2, '0' ) )
		.join( '' );

/** Refuse redirects, oversized bodies and mismatched bytes before decoder use. */
const resource = async ( url, length, hash, signal ) => {
	const response = await fetch( url, {
		credentials: 'omit',
		redirect: 'error',
		referrerPolicy: 'no-referrer',
		signal,
	} );
	if ( ! response.ok || ! response.body?.getReader ) {
		throw new Error( 'video_resource' );
	}
	const reader = response.body.getReader();
	const chunks = [];
	let size = 0;
	try {
		for (;;) {
			const { done, value } = await reader.read();
			if ( done ) {
				break;
			}
			size += value.byteLength;
			if ( size > length ) {
				throw new Error( 'video_resource' );
			}
			chunks.push( value );
		}
	} finally {
		await reader.cancel();
	}
	if ( size !== length ) {
		throw new Error( 'video_resource' );
	}
	const bytes = new Uint8Array( size );
	let offset = 0;
	for ( const chunk of chunks ) {
		bytes.set( chunk, offset );
		offset += chunk.byteLength;
	}
	if ( ( await checksum( bytes ) ) !== hash ) {
		throw new Error( 'video_integrity' );
	}
	return bytes;
};

/**
 * The poster is already painted and measured. Playback cannot add an impression.
 * Fetching is explicit; native controls remain responsible for starting audio.
 *
 * @param {Object} creative Reviewed descriptor.
 * @param {HTMLAnchorElement} poster Painted native fallback.
 * @param {HTMLElement} canvas Stable slot canvas.
 * @param {string} beacon Signed native measurement endpoint.
 */
export const mountNativeVideo = ( creative, poster, canvas, beacon ) => {
	const hash = /^[0-9a-f]{64}$/;
	const mediaUrl = localUrl( creative.media );
	const captionUrl = creative.captionBytes
		? localUrl( creative.captions )
		: '';
	if (
		! mediaUrl ||
		! [ 'video/mp4', 'video/webm' ].includes( creative.mediaMime ) ||
		! Number.isInteger( creative.mediaBytes ) ||
		creative.mediaBytes < 1 ||
		creative.mediaBytes > MAX_MEDIA ||
		! hash.test( creative.mediaHash ) ||
		! Number.isInteger( creative.durationMs ) ||
		creative.durationMs < 1 ||
		creative.durationMs > 60000 ||
		! Number.isInteger( creative.captionBytes ) ||
		creative.captionBytes < 0 ||
		creative.captionBytes > 65536 ||
		( creative.captionBytes &&
			( ! captionUrl ||
				! hash.test( creative.captionHash ) ||
				! /^[a-z]{2,3}(?:-[A-Z]{2})?$/.test(
					creative.captionLanguage
				) ) ) ||
		! [
			creative.videoLoadLabel,
			creative.videoVisitLabel,
			creative.videoLoadingLabel,
			creative.videoUnavailableLabel,
		].every( ( value ) => typeof value === 'string' && value.length > 0 ) ||
		! globalThis.crypto?.subtle ||
		! URL.createObjectURL ||
		window.matchMedia?.( '(prefers-reduced-motion: reduce)' ).matches
	) {
		return;
	}

	const wrapper = document.createElement( 'div' );
	const button = document.createElement( 'button' );
	const status = document.createElement( 'p' );
	status.setAttribute( 'role', 'status' );
	button.type = 'button';
	button.className = 'wp-element-button';
	button.textContent = creative.videoLoadLabel;
	wrapper.append( poster, button, status );
	canvas.replaceChildren( wrapper );

	let controller;
	let video;
	let disposed = false;
	let prepareTimer;
	let stallTimer;
	let started = false;
	let completed = false;
	let generation = 0;
	const urls = [];
	const clearMedia = () => {
		generation++;
		controller?.abort();
		window.clearTimeout( prepareTimer );
		window.clearTimeout( stallTimer );
		if ( video ) {
			const previous = video;
			video = undefined;
			previous.pause();
			previous.removeAttribute( 'src' );
			previous.load();
		}
		for ( const url of urls.splice( 0 ) ) {
			URL.revokeObjectURL( url );
		}
	};
	const fallback = () => {
		const hadFocus = wrapper.contains( document.activeElement );
		clearMedia();
		if ( ! disposed ) {
			button.disabled = false;
			status.textContent = creative.videoUnavailableLabel;
			wrapper.replaceChildren( poster, button, status );
			if ( hadFocus ) {
				button.focus();
			}
		}
	};
	const observer = new window.MutationObserver( () => {
		if ( ! canvas.isConnected || ! canvas.contains( wrapper ) ) {
			disposed = true;
			clearMedia();
			observer.disconnect();
		}
	} );
	observer.observe( document.documentElement, {
		childList: true,
		subtree: true,
	} );
	const report = ( event ) => {
		if ( beacon && creative.token && ! disposed ) {
			window.navigator.sendBeacon?.(
				beacon,
				new URLSearchParams( { token: creative.token, event } )
			);
		}
	};
	button.addEventListener( 'click', async () => {
		if ( button.disabled || disposed ) {
			return;
		}
		button.disabled = true;
		status.textContent = creative.videoLoadingLabel;
		const attempt = ++generation;
		controller = new window.AbortController();
		prepareTimer = window.setTimeout( () => {
			if ( attempt === generation ) {
				fallback();
			}
		}, DEADLINE );
		try {
			const signal = controller.signal;
			const media = await resource(
				mediaUrl,
				creative.mediaBytes,
				creative.mediaHash,
				signal
			);
			const captions = captionUrl
				? await resource(
						captionUrl,
						creative.captionBytes,
						creative.captionHash,
						signal
				  )
				: null;
			if ( disposed || signal.aborted || attempt !== generation ) {
				return;
			}
			const player = document.createElement( 'video' );
			video = player;
			video.tabIndex = 0;
			video.controls = true;
			video.disableRemotePlayback = true;
			video.playsInline = true;
			video.preload = 'metadata';
			video.poster = creative.image;
			video.setAttribute( 'aria-label', creative.alt ?? '' );
			video.style.width = '100%';
			video.style.aspectRatio = `${ creative.width } / ${ creative.height }`;
			video.style.objectFit = 'contain';
			const mediaBlob = URL.createObjectURL(
				new window.Blob( [ media ], { type: creative.mediaMime } )
			);
			urls.push( mediaBlob );
			video.src = mediaBlob;
			if ( captions ) {
				const track = document.createElement( 'track' );
				const captionBlob = URL.createObjectURL(
					new window.Blob( [ captions ], { type: 'text/vtt' } )
				);
				urls.push( captionBlob );
				track.kind = 'captions';
				track.srclang = creative.captionLanguage;
				track.label = captionLabel( creative.captionLanguage );
				track.default = true;
				track.src = captionBlob;
				video.append( track );
			}
			const visit = document.createElement( 'a' );
			visit.href = creative.click;
			visit.target = '_blank';
			visit.rel = 'noopener noreferrer';
			visit.textContent = creative.videoVisitLabel;
			video.addEventListener(
				'loadedmetadata',
				() => {
					if (
						attempt !== generation ||
						video !== player ||
						disposed
					) {
						return;
					}
					if (
						! Number.isFinite( player.duration ) ||
						player.duration <= 0 ||
						player.duration > 60 ||
						Math.abs(
							player.duration * 1000 - creative.durationMs
						) > 250 ||
						player.videoWidth * creative.height !==
							player.videoHeight * creative.width
					) {
						fallback();
						return;
					}
					window.clearTimeout( prepareTimer );
					if ( video && ! disposed ) {
						status.textContent = '';
						wrapper.replaceChildren( video, visit, status );
						video.focus();
					}
				},
				{ once: true }
			);
			const watchdog = ( event ) => {
				if ( event.type !== 'play' && player.paused ) {
					return;
				}
				if ( attempt !== generation || disposed || video !== player ) {
					return;
				}
				window.clearTimeout( stallTimer );
				stallTimer = window.setTimeout( () => {
					if ( attempt === generation ) {
						fallback();
					}
				}, DEADLINE );
			};
			video.addEventListener( 'play', watchdog );
			video.addEventListener( 'waiting', watchdog );
			video.addEventListener( 'stalled', watchdog );
			video.addEventListener( 'playing', () => {
				if ( attempt !== generation || disposed || video !== player ) {
					return;
				}
				window.clearTimeout( stallTimer );
				if ( ! started ) {
					started = true;
					report( 'native_vid_start' );
				}
			} );
			video.addEventListener( 'pause', () => {
				if ( attempt === generation ) {
					window.clearTimeout( stallTimer );
				}
			} );
			video.addEventListener( 'ended', () => {
				if ( attempt !== generation || disposed || video !== player ) {
					return;
				}
				window.clearTimeout( stallTimer );
				if ( started && ! completed ) {
					completed = true;
					report( 'native_vid_end' );
				}
			} );
			video.addEventListener(
				'error',
				() => {
					if ( attempt === generation ) {
						fallback();
					}
				},
				{ once: true }
			);
			video.load();
		} catch {
			if ( attempt === generation ) {
				fallback();
			}
		}
	} );
};
