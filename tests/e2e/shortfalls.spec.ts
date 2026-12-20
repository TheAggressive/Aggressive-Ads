import { expect, test } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/**
 * The Under-delivery screen's three resolutions.
 *
 * What is asserted is the decision reaching the server and coming back: the
 * row leaves the attention list, reappears under its new state, and a
 * make-good links to the flight the server made. The credit is asked of a
 * flight with no invoice, so the dialog must say why there is nothing to
 * credit rather than offer an amount.
 */

const SHORTFALLS = '/wp-admin/admin.php?page=aggr-shortfalls';

test( 'an under-delivered flight is made good, credited only against an invoice, or waived with a reason', async ( {
	page,
} ) => {
	const seeded = wpPluginFile( 'tests/e2e/seed-shortfalls.php' ).trim();

	// Credit is offered only once there is an invoice to credit somewhere.
	// Seeded here, not left to another spec: the shards run in any order.
	// It belongs to another campaign, so these flights still have none.
	expect(
		wpPluginFile( 'tests/e2e/seed-paid-invoice.php' ).trim(),
		'The invoice that makes Credit available was not seeded.'
	).not.toBe( '0' );

	expect( seeded, 'The under-delivered flights were not seeded.' ).toMatch(
		/^[1-9]\d*,[1-9]\d*$/
	);

	await signInToAdmin( page );
	await page.goto( SHORTFALLS );

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Under-delivery' } )
	).toBeVisible();

	const makeGoodRow = page.getByRole( 'row', {
		name: /E2E short flight to make good/,
	} );
	const waiveRow = page.getByRole( 'row', {
		name: /E2E short flight to waive/,
	} );

	await expect( makeGoodRow ).toBeVisible();
	await expect( makeGoodRow ).toContainText( '400 of 1,000 impressions' );
	await expect( makeGoodRow ).toContainText( '600 impressions short' );
	await expect(
		makeGoodRow.getByText( 'Under-delivered', { exact: true } )
	).toBeVisible();
	await expectAdminA11y( page );

	// No invoice behind this flight: the credit says why, and offers nothing.
	await makeGoodRow.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Credit' } ).click();

	const dialog = page.getByRole( 'dialog' );

	await expect(
		dialog.getByText( /has no issued invoice to credit/ )
	).toBeVisible();
	await expect(
		dialog.getByRole( 'button', { name: /^Credit / } )
	).toHaveCount( 0 );
	await expectModalA11y( page );
	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeHidden();

	// A make-good names what it owes, then leaves the attention list.
	await makeGoodRow.getByRole( 'button', { name: 'Make good' } ).click();
	await expect( dialog ).toContainText( '600 impressions' );
	await expectModalA11y( page );
	await dialog
		.getByRole( 'button', { name: 'Create make-good flight' } )
		.click();
	await expect( dialog ).toBeHidden();
	// Scoped to the screen: the notice is also spoken, through a live region.
	const screen = page.locator( '#aggr-shortfalls-root' );

	await expect(
		screen.getByText( 'Make-good flight created.', { exact: false } )
	).toBeVisible();
	await expect( makeGoodRow ).toBeHidden();
	// Its row has gone, so the notice is the way to the flight just made.
	await expect(
		screen
			.locator( '.components-notice' )
			.getByRole( 'link', { name: 'Open the make-good flight' } )
	).toHaveAttribute( 'href', /page=aggr-review.*campaign=\d+/ );

	// Waiving needs a reason before it can be sent.
	await waiveRow.getByRole( 'button', { name: 'Actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Waive' } ).click();

	const waive = dialog.getByRole( 'button', { name: 'Waive shortfall' } );

	await expect( waive ).toBeDisabled();
	await dialog.getByLabel( 'Reason' ).fill( 'Agreed with the advertiser.' );
	await waive.click();
	await expect( dialog ).toBeHidden();
	await expect( screen.getByText( 'Shortfall waived.' ) ).toBeVisible();
	await expect( waiveRow ).toBeHidden();

	// Filtered to made good, the row links to the flight the server made.
	await page.goto( SHORTFALLS );
	await page.getByRole( 'button', { name: 'Add filter' } ).click();
	await page.getByRole( 'menuitem', { name: 'State' } ).click();
	await page.getByRole( 'option', { name: 'Made good' } ).click();
	await page.keyboard.press( 'Escape' );

	const madeGood = page.getByRole( 'row', {
		name: /E2E short flight to make good/,
	} );

	await expect(
		madeGood.getByRole( 'link', { name: 'Open the make-good flight' } )
	).toHaveAttribute( 'href', /page=aggr-review.*campaign=\d+/ );
	await expectAdminA11y( page );
} );
