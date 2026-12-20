import { expect, test } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/**
 * Staff hold a campaign's inventory from its review screen, and find and
 * release the hold from the Outlook.
 *
 * The lifecycle — approval confirming a hold, a rejection releasing it — is
 * the integration suite's. What only a browser shows is that the panel mounts
 * for someone who manages placements, that a hold reaches the ledger and comes
 * back drawn, and that the Outlook's list reads the same row.
 */
test( 'staff hold a campaign’s inventory and release it from the Outlook', async ( {
	page,
} ) => {
	const seeded = wpPluginFile( 'tests/e2e/seed-staff-booking.php' ).trim();
	const [ campaign ] = seeded.split( ' ' ).map( Number );

	expect(
		campaign,
		'the booking fixture could not be seeded'
	).toBeGreaterThan( 0 );

	await signInToAdmin( page );
	await page.goto(
		`/wp-admin/admin.php?page=aggr-review&campaign=${ campaign }`
	);

	const panel = page.getByRole( 'region', { name: 'Inventory' } );

	await expect(
		panel.getByRole( 'heading', { level: 3, name: 'E2E booking banner' } )
	).toBeVisible();

	await panel.getByLabel( 'Impressions to hold' ).fill( '1500' );
	await panel.getByRole( 'button', { name: 'Hold', exact: true } ).click();

	await expect(
		panel.getByText( '1,500 impressions — Held.' )
	).toBeVisible();
	// One hold per placement and window: the form is gone until it is released.
	await expect( panel.getByLabel( 'Impressions to hold' ) ).toHaveCount( 0 );
	await expectAdminA11y( page );

	await page.goto( '/wp-admin/admin.php?page=aggr-forecast' );

	const row = page.locator( '.dataviews-view-table__row', {
		hasText: 'E2E booking banner',
	} );

	const search = page.getByRole( 'searchbox', { name: 'Search placements' } );

	await search.fill( 'no placement is called this' );
	await expect( row ).toHaveCount( 0 );
	await search.fill( 'booking banner' );
	await expect( row ).toHaveCount( 1 );
	await row.getByRole( 'button', { name: 'Bookings' } ).click();

	const dialog = page.getByRole( 'dialog', {
		name: 'Bookings on E2E booking banner',
	} );
	const booking = dialog.getByRole( 'row', { name: /E2E staff booking/ } );

	await expect( booking ).toContainText( '1,500' );
	await expect( booking ).toContainText( 'Held' );
	await expect(
		booking.getByRole( 'link', { name: 'E2E staff booking' } )
	).toHaveAttribute( 'href', new RegExp( `campaign=${ campaign }$` ) );
	await expectModalA11y( page );

	await booking.getByRole( 'button', { name: 'Release' } ).click();

	await expect(
		dialog.getByText(
			'Nothing is held on this placement during the window.'
		)
	).toBeVisible();
} );
