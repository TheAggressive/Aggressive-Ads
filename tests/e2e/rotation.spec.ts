import { expect, test } from '@playwright/test';

/**
 * What the ad slot does after paint, watched in a real browser.
 *
 * Everything else proving this runs against jsdom and a mocked `fetch`, which
 * cannot see a store that never hydrates, a directive the Interactivity runtime
 * does not recognise, or an interval the browser throttles. That gap is not
 * hypothetical: the first version of this store used an `async function*`
 * callback, which the runtime silently never completes, and only a browser test
 * caught it.
 *
 * **Real time, not a faked clock.** `page.clock.install()` was the obvious way
 * to skip the wait, and it does not work here: it freezes timers, the view
 * module is deferred so it hydrates *after* the freeze, and the slot then never
 * fills at all. That reads as "rotation is broken" when it means "the test
 * stopped the page". Waiting is slower and true.
 *
 * The fixture rotates every two seconds, so waiting costs little. One page
 * still carries a rotating slot, a static slot on the same placement, and an
 * unsold one, because the three assertions are cheaper together than apart.
 */

const PLACEMENT = 'e2e-browser-placement';
const UNSOLD = '[data-aggr-slot="e2e-empty-placement"]';

/**
 * The fill sequence the client put on the wire.
 *
 * @param url Absolute fill URL.
 */
const sequenceOf = ( url: string ): string | null =>
	new URL( url ).searchParams.get( 'n' );

test( 'a rotating slot refetches while a static one beside it does not', async ( {
	page,
} ) => {
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		if ( request.url().includes( `/aggr/v1/fill/${ PLACEMENT }` ) ) {
			fills.push( request.url() );
		}
	} );

	await page.goto( '/e2e-rotation/' );

	/*
	 * A sentinel on `window`, which a reload would destroy.
	 *
	 * Counting `framenavigated` was the first attempt and it is not the same
	 * question: that event fires for subframes and for the initial blank
	 * document, so the count was never 1 and the test failed after the rotation
	 * it was meant to be proving had already succeeded.
	 */
	await page.evaluate( () => {
		( window as unknown as Record< string, unknown > ).aggrE2ESentinel = 1;
	} );

	const slots = page.locator( `[data-aggr-slot="${ PLACEMENT }"]` );

	await expect( slots ).toHaveCount( 2 );
	await expect( slots.first().locator( 'img' ) ).toBeVisible();
	await expect( slots.nth( 1 ).locator( 'img' ) ).toBeVisible();

	/*
	 * Two fills, one per slot. Asserted before the wait so the count after it
	 * means something: a page that fetched three times on load would satisfy
	 * the later assertion without anything having rotated.
	 */
	await expect.poll( () => fills.length ).toBe( 2 );

	/*
	 * Both first fills declare sequence zero. A rotation that omitted `n`
	 * would look identical on the wire to these, and the server would file
	 * it as supply — which is what shipped while every PHP test passed a
	 * sequence in by hand.
	 */
	expect( fills.map( sequenceOf ) ).toEqual( [ '0', '0' ] );

	/*
	 * Marks the rendered images, so the assertion after the interval is about
	 * a replaced element rather than a changed `src`. Selection is
	 * weighted-random per request and can legitimately return the same
	 * creative twice, which would make a URL comparison flaky by design.
	 */
	await slots
		.first()
		.locator( 'img' )
		.evaluate( ( node ) => node.setAttribute( 'data-e2e-first', '1' ) );
	await slots
		.nth( 1 )
		.locator( 'img' )
		.evaluate( ( node ) => node.setAttribute( 'data-e2e-static', '1' ) );

	/*
	 * One interval, in real seconds. Polled for `3` rather than "more than 2",
	 * so a slot rotating faster than it should fails here — the static slot
	 * beside it shares the URL, and a runaway timer on either would overshoot.
	 */
	await expect
		.poll( () => fills.length, { timeout: 15_000, intervals: [ 250 ] } )
		.toBe( 3 );

	// The rotating slot's image was replaced; the static slot's was not. Three
	// fills and exactly one lost marker is the whole proof.
	await expect( slots.first().locator( 'img[data-e2e-first]' ) ).toHaveCount(
		0
	);
	await expect(
		slots.nth( 1 ).locator( 'img[data-e2e-static]' )
	).toHaveCount( 1 );

	await expect( slots.first().locator( 'img' ) ).toBeVisible();

	const rotation = fills[ 2 ];

	expect( rotation ).toBeDefined();
	expect( sequenceOf( rotation ) ).toBe( '1' );

	// The sentinel survived, so this document was never replaced: the creative
	// changed in place, which is the whole claim.
	expect(
		await page.evaluate(
			() =>
				( window as unknown as Record< string, unknown > )
					.aggrE2ESentinel
		)
	).toBe( 1 );
} );

test( 'a slot decided by the page batch still rotates', async ( { page } ) => {
	/*
	 * **The route a real page actually takes.**
	 *
	 * `firstFill()` asks the page batch first and only falls back per slot,
	 * and `batchableSlugs()` excludes a slug that appears twice — which the
	 * rotation page above does on purpose. So every other assertion in this
	 * file is about the fallback, and the batch shipped without `servable` on
	 * its payload: `view.js` read `undefined`, took it for zero, and returned
	 * before starting the timer. Two live creatives and a rotation setting
	 * that was on, on every page a visitor loads.
	 */
	const batched: string[] = [];
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		const url = request.url();

		if ( url.includes( '/aggr/v1/decisions' ) ) {
			batched.push( url );
		}

		if ( url.includes( `/aggr/v1/fill/${ PLACEMENT }` ) ) {
			fills.push( url );
		}
	} );

	await page.goto( '/e2e-rotation-batch/' );

	const slot = page.locator( `[data-aggr-slot="${ PLACEMENT }"]` );

	await expect( slot ).toHaveCount( 1 );
	await expect( slot.locator( 'img' ) ).toBeVisible();

	// The neighbour is only there to make the page batchable; it must have
	// filled too, or the batch answered half a page and this proves less.
	await expect(
		page.locator( '[data-aggr-slot="e2e-lonely-placement"] img' )
	).toBeVisible();

	/*
	 * The batch answered and the per-slot route was not used for the first
	 * fill. Without this the test would pass over a page that quietly fell
	 * back, which is the same as not testing the batch at all.
	 */
	await expect.poll( () => batched.length ).toBe( 1 );
	expect( fills ).toEqual( [] );

	// Marked rather than compared by src: selection is weighted-random and can
	// legitimately return the same creative twice.
	await slot
		.locator( 'img' )
		.evaluate( ( node ) => node.setAttribute( 'data-e2e-batched', '1' ) );

	await expect
		.poll( () => fills.length, { timeout: 15_000, intervals: [ 250 ] } )
		.toBe( 1 );

	// A rotation, not a second first fill.
	expect( sequenceOf( fills[ 0 ] ) ).toBe( '1' );

	await expect( slot.locator( 'img[data-e2e-batched]' ) ).toHaveCount( 0 );
	await expect( slot.locator( 'img' ) ).toBeVisible();
} );

test( 'a slot with one creative stops instead of redrawing it', async ( {
	page,
} ) => {
	const LONELY = 'e2e-lonely-placement';
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		if ( request.url().includes( `/aggr/v1/fill/${ LONELY }` ) ) {
			fills.push( request.url() );
		}
	} );

	await page.goto( '/e2e-rotation/' );

	const slot = page.locator( `[data-aggr-slot="${ LONELY }"]` );

	await expect( slot ).toHaveCount( 1 );
	await expect( slot.locator( 'img' ) ).toBeVisible();

	/*
	 * **Zero per-slot fills, and the advertisement is on the page anyway.**
	 *
	 * The first fill for this slot now comes from the page decision, which asks
	 * about every slot at once, so it is not one of these requests. A rotation
	 * still goes down the per-slot route — page rules are about which ads share
	 * a page view, not about a refresh thirty seconds later — so this counter
	 * has become a pure count of rotations, which is what the test was always
	 * really asking about.
	 *
	 * The visible image above is what stops this being weaker than the `1` it
	 * replaced: without it, zero would also be the answer for a slot that never
	 * filled at all.
	 *
	 * Asserted before the wait or the wait proves nothing: a page that had
	 * already rotated would satisfy an assertion made after it.
	 */
	await expect.poll( () => fills.length ).toBe( 0 );

	/*
	 * This placement asks to rotate at two seconds and is permitted to, so a
	 * slot that ignored its own inventory would fetch several more times in
	 * this window. The wait is deliberately longer than the rotating slot's
	 * proof needs — the claim here is that nothing happens, and a short wait
	 * is a weak way to make it.
	 */
	await page.waitForTimeout( 8_000 );

	expect(
		fills.length,
		`The slot rotated ${ fills.length } times with one creative to show. Every one of those redraws the same image and fires another impression beacon for it, which at the one-second floor is the volume an exchange calls invalid traffic.`
	).toBe( 0 );

	// Still showing the advertisement it was given. Stopping the timer must not
	// be confused with taking the ad down.
	await expect( slot.locator( 'img' ) ).toBeVisible();
} );

test( 'a slot with no advertisement to show renders nothing at all', async ( {
	page,
} ) => {
	await page.goto( '/e2e-rotation/' );

	// The filled slots prove the page and the store are working, so the absence
	// below is a decision rather than a script that never ran.
	await expect(
		page
			.locator( `[data-aggr-slot="${ PLACEMENT }"]` )
			.first()
			.locator( 'img' )
	).toBeVisible();

	/*
	 * The whole wrapper, not just the canvas. Block supports put the border and
	 * the padding on the outer element, so a slot that only hid its inside
	 * would leave a bordered strip of nothing — which is the empty box this
	 * behaviour exists to remove.
	 */
	await expect( page.locator( UNSOLD ) ).toHaveCount( 0 );
} );

test( 'the unsold slot was rendered by the server before the page removed it', async ( {
	page,
	request,
} ) => {
	/*
	 * The negative above is only meaningful beside this one. A slot the server
	 * never rendered would also be absent from the DOM, and that test would
	 * pass while proving nothing about collapsing.
	 */
	const response = await request.get( '/e2e-rotation/' );

	expect( await response.text() ).toContain(
		'data-aggr-slot="e2e-empty-placement"'
	);

	await page.goto( '/e2e-rotation/' );
	await expect( page.locator( UNSOLD ) ).toHaveCount( 0 );
} );

/**
 * The publisher's rule, watched where it is actually applied.
 *
 * Everything else proving this runs server-side: the policy resolves the
 * block's request before the context leaves PHP, and unit tests cover the whole
 * matrix. What no PHP test can see is a timer — whether one starts, and whether
 * it stops at the publisher's number rather than the client's own.
 *
 * That gap has already cost this plugin twice in one slice. `maxRefreshes` left
 * the server and `view.js` never read it; `n` landed on the fill route and
 * `fillSlot` never sent it. Both halves existed, neither met, and the suite was
 * green throughout.
 */
test( 'a placement that forbids refresh never starts a timer', async ( {
	page,
} ) => {
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		if (
			request.url().includes( '/aggr/v1/fill/e2e-forbidden-placement' )
		) {
			fills.push( request.url() );
		}
	} );

	await page.goto( '/e2e-refresh-policy/' );

	const slot = page.locator( '[data-aggr-slot="e2e-forbidden-placement"]' );

	await expect( slot ).toHaveCount( 1 );

	/*
	 * The slot filled, which is what makes the silence below mean anything.
	 *
	 * An unsold placement never rotates whatever its policy says — the first
	 * fill returns nothing and no timer is scheduled — so a version of this test
	 * on an empty placement passed with the policy gate deleted. It was
	 * measuring the absence of inventory. This asserts there is an advertisement
	 * on the page first, so the timer that does not fire had something to fire
	 * for.
	 */
	await expect(
		slot.locator( 'img' ),
		'The slot served nothing, so a timer would not have started regardless of policy.'
	).toBeVisible();

	/*
	 * The block asked to rotate every two seconds. The placement says no, so the
	 * server resolved `rotate` to false and the store has nothing to schedule.
	 */
	await expect(
		slot,
		'The slot was told not to rotate and the context still says it should.'
	).toHaveAttribute( 'data-wp-context', /"rotate":false/ );

	// One fill, and it stays one across several intervals of the rate the block
	// asked for. Polled rather than slept once, so a timer that starts late still
	// fails this.
	await expect.poll( () => fills.length ).toBe( 1 );

	await page.waitForTimeout( 5000 );

	expect(
		fills.length,
		`A forbidden placement refetched ${ fills.length } times; the publisher's policy did not reach the timer.`
	).toBe( 1 );
} );

/**
 * Fill requests for the rotating fixture slot after its first fill.
 *
 * @param fills Every fill URL the page requested.
 */
const rotationsIn = ( fills: string[] ): string[] =>
	fills.filter( ( url ) => sequenceOf( url ) !== '0' );

test( 'a rotating slot can be paused, and waits while keyboard focus is on its ad', async ( {
	page,
} ) => {
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		if ( request.url().includes( `/aggr/v1/fill/${ PLACEMENT }` ) ) {
			fills.push( request.url() );
		}
	} );

	await page.goto( '/e2e-rotation/' );

	const slot = page.locator( `[data-aggr-slot="${ PLACEMENT }"]` ).first();
	const ad = slot.locator( '.aggr-slot__canvas a' );
	const toggle = slot.getByRole( 'button', { name: 'Pause ad rotation' } );

	await expect( ad ).toBeVisible();
	await expect( toggle ).toBeVisible();
	await expect( slot.locator( '.aggr-slot__label' ) ).toHaveText(
		'Advertisement'
	);

	/*
	 * The control sits over the ad's bottom-right corner and the slot is no
	 * taller than the ad. It used to reserve a row of its own, which stayed
	 * as an empty gap under every slot that had only one advertiser.
	 */
	const canvas = await slot.locator( '.aggr-slot__canvas' ).boundingBox();
	const control = await toggle.boundingBox();
	const whole = await slot.boundingBox();

	expect( canvas && control && whole ).toBeTruthy();

	if ( canvas && control && whole ) {
		expect( control.x + control.width ).toBeLessThanOrEqual(
			canvas.x + canvas.width
		);
		expect( control.y + control.height ).toBeLessThanOrEqual(
			canvas.y + canvas.height
		);
		expect(
			canvas.x + canvas.width - ( control.x + control.width )
		).toBeLessThan( 8 );
		expect(
			canvas.y + canvas.height - ( control.y + control.height )
		).toBeLessThan( 8 );
		expect( Math.abs( whole.height - canvas.height ) ).toBeLessThanOrEqual(
			1
		);
	}

	/*
	 * WCAG 2.4.3. The fixture rotates every two seconds, so three intervals
	 * on a focused link would have replaced it — and sent focus to <body> —
	 * if the gate did not hold.
	 */
	await ad.focus();
	const before = rotationsIn( fills ).length;
	await page.waitForTimeout( 6_000 );
	expect( rotationsIn( fills ) ).toHaveLength( before );
	await expect( ad ).toBeFocused();

	// WCAG 2.2.2. Paused from the control, rotation stays stopped after focus
	// leaves the slot, and resumes when asked.
	await toggle.click();
	await expect(
		slot.getByRole( 'button', { name: 'Resume ad rotation' } )
	).toBeVisible();
	await page.evaluate(
		() => ( document.activeElement as HTMLElement | null )?.blur()
	);
	await page.mouse.move( 0, 0 );
	const paused = rotationsIn( fills ).length;
	await page.waitForTimeout( 6_000 );
	expect( rotationsIn( fills ) ).toHaveLength( paused );

	await slot.getByRole( 'button', { name: 'Resume ad rotation' } ).click();
	await page.evaluate(
		() => ( document.activeElement as HTMLElement | null )?.blur()
	);
	await page.mouse.move( 0, 0 );
	await expect
		.poll( () => rotationsIn( fills ).length, {
			timeout: 15_000,
			intervals: [ 250 ],
		} )
		.toBeGreaterThan( paused );
} );

test( 'a visitor who asked for reduced motion is shown one ad that stays', async ( {
	page,
} ) => {
	const fills: string[] = [];

	page.on( 'request', ( request ) => {
		if ( request.url().includes( `/aggr/v1/fill/${ PLACEMENT }` ) ) {
			fills.push( request.url() );
		}
	} );

	await page.emulateMedia( { reducedMotion: 'reduce' } );
	await page.goto( '/e2e-rotation/' );

	const slot = page.locator( `[data-aggr-slot="${ PLACEMENT }"]` ).first();

	await expect( slot.locator( 'img' ) ).toBeVisible();
	await page.waitForTimeout( 6_000 );

	expect( rotationsIn( fills ) ).toHaveLength( 0 );
	// Nothing rotates, so there is nothing to pause: the control is not offered.
	await expect(
		slot.getByRole( 'button', { name: 'Pause ad rotation' } )
	).toBeHidden();
} );
