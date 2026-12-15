import { expect, test } from '@playwright/test';
import { expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';
import { wpPluginFile } from './wp-cli';

/*
 * Renewing a finished campaign in one click.
 *
 * The panel names the package, the new dates and the price, and the button
 * says what it costs. Clicking it opens the new campaign; nothing changed,
 * so it is approved without review. The old one then links to it instead of
 * offering again.
 */
test( 'an advertiser renews a finished campaign in one click', async ( {
	page,
} ) => {
	const campaign = Number(
		wpPluginFile( 'tests/e2e/seed-renewal.php' ).trim()
	);

	expect( campaign, 'The renewal fixture was not created.' ).toBeGreaterThan(
		0
	);

	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page.goto( `/advertiser/campaigns/${ campaign }/` );

	const panel = page.getByRole( 'region', { name: 'Renew' } );

	await expect( panel ).toBeVisible();
	await expect(
		panel.getByText( 'E2E Renewal', { exact: true } )
	).toBeVisible();
	await expectPortalA11y( page );

	const renew = panel.getByRole( 'button', { name: /^Renew for / } );

	await expect( renew ).toContainText( '450' );
	await renew.click();

	await expect(
		page.getByText(
			'Renewed. Nothing changed, so it is approved without review and runs on its dates.'
		)
	).toBeVisible();
	await expect(
		page.getByRole( 'heading', {
			level: 1,
			name: 'E2E renewal flight (renewal)',
		} )
	).toBeVisible();

	await page.goto( `/advertiser/campaigns/${ campaign }/` );

	await expect(
		page
			.getByRole( 'region', { name: 'Renew' } )
			.getByRole( 'link', { name: 'E2E renewal flight (renewal)' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: /^Renew for / } )
	).toHaveCount( 0 );
} );
