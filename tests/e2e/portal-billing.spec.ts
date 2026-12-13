import { expect, test } from '@playwright/test';
import { expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';
import { wpPluginFile } from './wp-cli';

/**
 * The advertiser's billing page: their organization's invoices, and Stripe's
 * page to pay an open one, named for the invoice it pays.
 */
test( 'an advertiser sees their invoice and the way to pay it', async ( {
	page,
} ) => {
	const invoiceId = wpPluginFile(
		'tests/e2e/seed-portal-invoice.php'
	).trim();

	expect( invoiceId, 'The fixture invoice was not recorded open.' ).not.toBe(
		'0'
	);

	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page.goto( '/advertiser/billing/' );

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Billing' } )
	).toBeVisible();

	const row = page.getByRole( 'row', { name: /E2E-0003/ } );

	await expect( row ).toBeVisible();
	await expect( row.getByText( 'To pay', { exact: true } ) ).toBeVisible();
	await expect(
		row.getByRole( 'link', { name: 'Pay E2E-0003' } )
	).toHaveAttribute( 'href', 'https://invoice.stripe.com/i/e2e' );
	await expectPortalA11y( page );
} );
