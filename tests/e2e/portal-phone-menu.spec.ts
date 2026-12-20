import { expect, test } from '@playwright/test';
import { expectNoHorizontalOverflow, expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';

/*
 * The portal's navigation on a phone.
 *
 * Eight links used to wrap over three rows above every page. They are in a
 * panel behind "Menu" now, and the risk in that is losing one: the test reads
 * the links a desktop shows and expects the same ones in the panel, with who
 * is signed in and the way out still on the page itself.
 */

test( 'a phone keeps every link behind one button and starts the page sooner', async ( {
	page,
} ) => {
	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );

	const nav = page.getByRole( 'navigation', { name: 'Portal', exact: true } );
	const open = page.getByRole( 'button', { name: 'Menu', exact: true } );
	const close = nav.getByRole( 'button', { name: 'Close' } );

	// A desktop has the rail, and no button for it.
	const links = await nav.getByRole( 'link' ).allInnerTexts();

	expect( links.length ).toBeGreaterThan( 5 );
	await expect( open ).toBeHidden();
	await expect( close ).toBeHidden();

	for ( const width of [ 390, 320 ] ) {
		await page.setViewportSize( { width, height: 800 } );
		await expect( nav ).toBeHidden();

		const top = ( await page.getByRole( 'main' ).boundingBox() )?.y ?? 999;

		expect( top, `Chrome above the page at ${ width }px.` ).toBeLessThan(
			150
		);
		await expect(
			page.getByRole( 'link', { name: 'Sign out' } )
		).toBeVisible();
		await expect(
			page
				.getByRole( 'complementary', { name: 'Advertising portal' } )
				.getByRole( 'button', { name: 'New campaign' } )
		).toBeVisible();
		await expectNoHorizontalOverflow( page );
		await expectPortalA11y( page );
	}

	// From the keyboard: open, every link, and Escape back to the button.
	await open.focus();
	await page.keyboard.press( 'Enter' );
	await expect( nav ).toBeVisible();
	expect( await nav.getByRole( 'link' ).allInnerTexts() ).toEqual( links );
	await expect(
		nav.getByRole( 'link', { name: 'Dashboard' } )
	).toHaveAttribute( 'aria-current', 'page' );
	await expectPortalA11y( page );
	await page.keyboard.press( 'Escape' );
	await expect( nav ).toBeHidden();
	await expect( open ).toBeFocused();

	// By touch: its own button, a tap beside it, and a link.
	await open.click();
	await close.click();
	await expect( nav ).toBeHidden();
	await open.click();
	await page.mouse.click( 10, 400 );
	await expect( nav ).toBeHidden();
	await open.click();
	await nav.getByRole( 'link', { name: 'Help' } ).click();
	await expect( page ).toHaveURL( /\/help\/$/ );
	await expect( nav ).toBeHidden();
} );
