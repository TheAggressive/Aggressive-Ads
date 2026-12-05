import { expect, test } from '@playwright/test';
import { signInToAdmin } from './admin-login';
import { solidPng } from './png';
import { wp, wpPluginFile } from './wp-cli';
import { expectNoHorizontalOverflow, expectPortalA11y } from './accessibility';

export function nativeVideoCases(): void {
	for ( const format of [ 'mp4', 'webm' ] ) {
		for ( const javaScriptEnabled of [ true, false ] ) {
			test( `native ${ format } import, review and playback with form JavaScript ${ javaScriptEnabled }`, async ( {
				browser,
			} ) => {
				const fixture = JSON.parse(
					wpPluginFile( 'tests/e2e/seed-native-video.php' )
				)[ format ];
				const context = await browser.newContext( {
					javaScriptEnabled,
				} );
				const page = await context.newPage();
				await signInToAdmin( page );
				await page.goto(
					`/advertiser/campaigns/${ fixture.campaign }/?step=creative`
				);
				const form = page.locator(
					`form[data-aggr-upload="${ fixture.placement }"]`
				);
				await expect( form ).toBeVisible();
				await form
					.getByLabel( 'Destination URL', { exact: true } )
					.fill( 'https://example.com/video-ad' );
				await form
					.getByLabel( 'Ad creative file', { exact: true } )
					.setInputFiles( {
						name: 'creative.xml',
						mimeType: 'application/xml',
						buffer: Buffer.from( fixture.xml ),
					} );
				await form
					.getByLabel( 'Raster fallback', { exact: true } )
					.setInputFiles( {
						name: 'poster.png',
						mimeType: 'image/png',
						buffer: solidPng( 280, 160 ),
					} );
				await page.setViewportSize( { width: 320, height: 800 } );
				await expectNoHorizontalOverflow( page );
				if ( javaScriptEnabled ) {
					await expectPortalA11y( page );
				}
				await form
					.getByRole( 'button', {
						name: 'Upload creative',
						exact: true,
					} )
					.click();
				await expect(
					page
						.getByRole( 'status' )
						.filter( { hasText: 'Creative uploaded' } )
				).toBeVisible();
				const ids = JSON.parse(
					wp(
						'eval',
						`echo wp_json_encode((new \\Aggressive\\Ads\\Repository\\Creative_Repository())->ids_for_campaign(${ Number(
							fixture.campaign
						) }));`
					)
				);
				expect( ids ).toHaveLength( 1 );
				wp(
					'eval',
					`(new \\Aggressive\\Ads\\Repository\\Campaign_Repository())->update_status(${ Number(
						fixture.campaign
					) }, \\Aggressive\\Ads\\Core\\Post_Statuses::LIVE);`
				);
				const reviewer = await browser.newContext();
				const staff = await reviewer.newPage();
				await signInToAdmin( staff );
				await staff.goto(
					`/wp-admin/admin.php?page=aggr-review&campaign=${ fixture.campaign }`
				);
				const frame = staff.locator( 'iframe.aggr-device__frame' );
				await expect( frame ).toHaveAttribute( 'sandbox', '' );
				const privateVideo = staff
					.frameLocator( 'iframe.aggr-device__frame' )
					.locator( 'video' );
				await expect( privateVideo ).toBeVisible();
				await expect( privateVideo ).toHaveAttribute(
					'src',
					new RegExp( `^data:video/${ format };base64,` )
				);
				await expect( privateVideo.locator( 'track' ) ).toHaveAttribute(
					'src',
					/^data:text\/vtt;base64,/
				);
				const direct = await reviewer.request.get(
					( await frame.getAttribute( 'src' ) )!
				);
				expect(
					direct.headers()[ 'content-security-policy' ]
				).toContain( 'media-src data:' );
				expect(
					direct.headers()[ 'content-security-policy' ]
				).toContain( 'sandbox;' );
				expect( await direct.text() ).not.toContain( '<script' );
				await staff
					.getByRole( 'button', {
						name: 'Publish this advertisement',
						exact: true,
					} )
					.click();
				await expect(
					staff.getByRole( 'button', {
						name: 'Publish this advertisement',
						exact: true,
					} )
				).toHaveCount( 0 );
				const visitor = await browser.newContext( {
					viewport: { width: 1024, height: 800 },
				} );
				const publicPage = await visitor.newPage();
				const events: string[] = [];
				const outside: string[] = [];
				let mediaRequests = 0;
				publicPage.on( 'request', ( request ) => {
					if (
						new URL( request.url() ).origin !==
							new URL( fixture.page ).origin &&
						/^https?:/.test( request.url() )
					) {
						outside.push( request.url() );
					}
					if (
						/\.(mp4|webm|vtt)$/.test(
							new URL( request.url() ).pathname
						)
					) {
						mediaRequests++;
					}
					if ( /\/aggr\/v1\/i(?:[?]|$)/.test( request.url() ) ) {
						events.push(
							new URLSearchParams( request.postData() ?? '' ).get(
								'event'
							) ?? 'served'
						);
					}
				} );
				await publicPage.goto( fixture.page );
				const canvas = publicPage.locator( '.aggr-slot__canvas' );
				await expect( canvas.locator( 'img' ) ).toBeVisible();
				await expect(
					canvas.getByRole( 'button', { name: 'Load video' } )
				).toBeVisible();
				expect( mediaRequests ).toBe( 0 );
				await canvas
					.getByRole( 'button', { name: 'Load video' } )
					.click();
				const video = canvas.locator( 'video' );
				await expect( video ).toBeVisible();
				expect(
					await video.evaluate(
						( node ) => ( node as HTMLVideoElement ).controls
					)
				).toBe( true );
				expect(
					await video.evaluate(
						( node ) => ( node as HTMLVideoElement ).paused
					)
				).toBe( true );
				// Select captions explicitly; a browser preference can override the track's default attribute.
				await video.evaluate( ( node ) => {
					( node as HTMLVideoElement ).textTracks[ 0 ].mode =
						'showing';
				} );
				await video.press( 'Tab' );
				await publicPage.keyboard.press( 'Space' );
				await expect
					.poll( () => events.includes( 'native_vid_start' ) )
					.toBe( true );
				await expect
					.poll( () =>
						video.evaluate(
							( node ) =>
								( node as HTMLVideoElement ).textTracks[ 0 ]
									?.cues?.length ?? 0
						)
					)
					.toBe( 1 );
				expect(
					await video.evaluate(
						( node ) =>
							(
								( node as HTMLVideoElement ).textTracks[ 0 ]
									.cues?.[ 0 ] as VTTCue
							 )?.text
					)
				).toBe( 'Native video test' );
				await expect
					.poll( () => events.includes( 'native_vid_end' ) )
					.toBe( true );
				expect(
					events.filter( ( event ) => event === 'served' )
				).toHaveLength( 1 );
				expect( mediaRequests ).toBe( 2 );
				expect( outside ).toEqual( [] );
				await publicPage.setViewportSize( { width: 320, height: 800 } );
				await expectNoHorizontalOverflow( publicPage );
				await publicPage.emulateMedia( { reducedMotion: 'reduce' } );
				mediaRequests = 0;
				await publicPage.goto( fixture.page );
				await expect( canvas.locator( 'img' ) ).toBeVisible();
				await expect(
					canvas.getByRole( 'button', { name: 'Load video' } )
				).toHaveCount( 0 );
				expect( mediaRequests ).toBe( 0 );
				await visitor.close();
				await reviewer.close();
				await context.close();
			} );
		}
	}
}
