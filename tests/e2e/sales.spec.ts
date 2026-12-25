import { expect, test } from '@playwright/test';
import { expectAdminA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/**
 * The Sales screen reads the billing tables on the site's own database, which
 * for Studio is SQLite: every query it makes has to work there too. A paid
 * invoice is seeded so there is something sold this month; the other specs on
 * this site add their own sales, so amounts are checked by shape, not total.
 */

const SALES = '/wp-admin/admin.php?page=aggr-sales';

test( 'the sales screen shows this month, who bought it, and links to their invoices', async ( {
	page,
} ) => {
	expect(
		wpPluginFile( 'tests/e2e/seed-paid-invoice.php' ).trim(),
		'The paid invoice was not seeded.'
	).not.toBe( '0' );

	await signInToAdmin( page );
	await page.goto( SALES );

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Sales' } )
	).toBeVisible();
	await expect(
		page.getByText( 'The sales figures could not be read.' )
	).toHaveCount( 0 );

	const root = page.locator( '#aggr-sales-root' );

	// This month's sale, as one line per currency.
	await expect(
		root
			.locator( '.aggr-sales__tile' )
			.filter( { hasText: 'Sold this month' } )
	).toContainText( /\d+\.\d{2} USD/ );

	const months = page.getByRole( 'region', { name: 'Sales by month' } );
	const thisMonth = new Date().toLocaleDateString( undefined, {
		month: 'long',
		year: 'numeric',
	} );

	await expect(
		months.getByRole( 'row', { name: new RegExp( thisMonth ) } ).first()
	).toContainText( 'USD' );

	// Each advertiser leads to their own invoices on Billing.
	const advertisers = page.getByRole( 'region', { name: 'Top advertisers' } );

	await expect( advertisers.getByRole( 'link' ).first() ).toHaveAttribute(
		'href',
		/page=aggr-billing&search=/
	);

	// The parts this administrator may open are all there.
	for ( const heading of [
		'By month',
		'Top advertisers',
		'Top packages',
		'Ending in the next 30 days',
		'Under-delivery',
		'Inventory to sell',
	] ) {
		await expect(
			page.getByRole( 'heading', { level: 2, name: heading } )
		).toBeVisible();
	}

	await expectAdminA11y( page );
} );
