import { expect, test } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/**
 * The Opportunities screen: each suggestion shows the facts it stands on and
 * leads to the screen that does the work, and one set aside stays away.
 */

const OPPORTUNITIES = '/wp-admin/admin.php?page=aggr-opportunities';

test( 'a suggestion shows its facts, leads to the work, and can be set aside with a reason', async ( {
	page,
} ) => {
	const seeded = wpPluginFile( 'tests/e2e/seed-opportunities.php' ).trim();

	expect( seeded, 'The opportunities were not seeded.' ).toMatch(
		/^[1-9]\d*,[1-9]\d*$/
	);

	const lapsedOrg = seeded.split( ',' )[ 1 ];

	await signInToAdmin( page );

	// Filtered to one kind: the other fixtures on this site have their own
	// suggestions, and the whole list may run past a page.
	const filterTo = async ( kind: string ): Promise< void > => {
		await page.goto( OPPORTUNITIES );
		await expect(
			page.getByRole( 'heading', { level: 1, name: 'Opportunities' } )
		).toBeVisible();
		await page.getByRole( 'button', { name: 'Add filter' } ).click();
		await page.getByRole( 'menuitem', { name: 'Follow up' } ).click();
		await page.getByRole( 'option', { name: kind } ).click();
		await page.keyboard.press( 'Escape' );
	};

	await filterTo( 'Ending soon' );

	const ending = page.getByRole( 'row', {
		name: /E2E campaign about to end/,
	} );

	await expect( ending ).toBeVisible();
	await expect( ending ).toContainText( 'ends within 14 days' );
	await expect( ending ).toContainText( 'USD 450.00' );
	await expect( ending ).toContainText( 'Same placements then:' );
	await expect(
		ending.getByRole( 'link', { name: 'Open campaign' } )
	).toHaveAttribute( 'href', /page=aggr-review.*campaign=\d+/ );
	await expectAdminA11y( page );

	// Setting one aside needs a reason before it can be sent.
	await ending.getByRole( 'button', { name: 'Dismiss' } ).click();

	const dialog = page.getByRole( 'dialog' );
	const confirm = dialog.getByRole( 'button', {
		name: 'Dismiss suggestion',
	} );

	await expect( confirm ).toBeDisabled();
	await expectModalA11y( page );
	await dialog.getByLabel( 'Reason' ).fill( 'Seasonal. Call in March.' );
	await confirm.click();
	await expect( dialog ).toBeHidden();
	// Scoped to the screen: the notice is also spoken, through a live region.
	await expect(
		page
			.locator( '#aggr-opportunities-root' )
			.getByText( 'Suggestion dismissed.' )
	).toBeVisible();
	await expect( ending ).toBeHidden();

	// An advertiser with nothing booked leads to a proposal for them.
	await filterTo( 'Not rebooked' );

	const lapsed = page.getByRole( 'row', { name: /E2E LAPSED ORG/i } );

	await expect( lapsed ).toContainText( '45 days ago' );
	await lapsed.getByRole( 'link', { name: 'Write a proposal' } ).click();
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Proposals' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'combobox', { name: 'Organization' } )
	).toHaveValue( String( lapsedOrg ) );
	await expect(
		page.getByRole( 'button', { name: 'Start proposal' } )
	).toBeEnabled();
} );
