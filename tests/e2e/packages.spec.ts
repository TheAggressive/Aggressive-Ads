import { expect, test, type Page } from '@playwright/test';
import { expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/**
 * The staff Packages screen: presets and delivery defaults (#281).
 *
 * A preset fills an ordinary form, and only the parts it can know: the run
 * length and the delivery defaults. These assert that the form really is
 * filled, that what is saved comes back on the card, and that the one preset
 * which leaves a number for the publisher refuses to save without it.
 */

const SCREEN = '/wp-admin/admin.php?page=aggr-packages';

let placementName = '';

test.beforeAll( () => {
	const seeded = JSON.parse(
		wpPluginFile( 'tests/e2e/seed-inventory.php' ).trim()
	) as { placement: number };

	expect( seeded.placement ).toBeGreaterThan( 0 );
	placementName = 'E2E inventory banner';
} );

/** Opens a new package dialog from a preset. */
async function startFrom( page: Page, preset: string ) {
	await signInToAdmin( page );
	await page.goto( SCREEN );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Packages' } )
	).toBeVisible();

	await page.getByRole( 'button', { name: 'New package' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'New package' } );

	await expect( dialog ).toBeVisible();
	await dialog.getByLabel( 'Start from' ).selectOption( { label: preset } );

	return dialog;
}

test( 'a preset fills a new package, and its delivery defaults are saved and shown', async ( {
	page,
} ) => {
	const dialog = await startFrom( page, 'Homepage takeover' );
	const name = `Takeover ${ Date.now() }`;

	await expect( dialog.getByLabel( 'Name', { exact: true } ) ).toHaveValue(
		'Homepage takeover'
	);
	await expect( dialog.getByLabel( 'Duration (days)' ) ).toHaveValue( '7' );
	await expect( dialog.getByLabel( 'Set delivery defaults' ) ).toBeChecked();
	await expect(
		dialog.getByLabel( 'Priority', { exact: true } )
	).toHaveValue( '1' );
	await expect( dialog.getByLabel( 'Pacing' ) ).toHaveValue( 'asap' );

	await expectModalA11y( page );

	await dialog.getByLabel( 'Name', { exact: true } ).fill( name );
	await dialog
		.getByRole( 'checkbox', { name: new RegExp( placementName ) } )
		.first()
		.check();
	await dialog.getByLabel( 'Price' ).fill( '900.00' );
	await dialog.getByLabel( 'Currency' ).selectOption( 'USD' );
	await dialog.getByLabel( 'Active', { exact: true } ).check();
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();

	// The notice, not the screen-reader announcement that repeats it.
	await expect(
		page.locator( '.components-notice' ).getByText( 'Package created.' )
	).toBeVisible();
	await expect( page.getByRole( 'article', { name } ) ).toContainText(
		'Priority 1 · As fast as the caps allow'
	);
} );

test( 'the fixed-impression preset will not save until the impressions sold are entered', async ( {
	page,
} ) => {
	const dialog = await startFrom( page, 'Fixed-impression package' );

	await expect(
		dialog.getByLabel( 'Lifetime impression limit' )
	).toHaveValue( '' );

	await dialog
		.getByLabel( 'Name', { exact: true } )
		.fill( `Fixed ${ Date.now() }` );
	await dialog.getByLabel( 'Price' ).fill( '500.00' );
	await dialog.getByLabel( 'Currency' ).selectOption( 'USD' );
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();

	// Refused inside the dialog, where the reader is, and nothing was created.
	await expect(
		dialog.getByText( 'Use a non-negative whole number.' )
	).toBeVisible();
	await expect( dialog ).toBeVisible();

	/*
	 * The impressions sold are typed once. They are where delivery stops and
	 * what the campaign's reports measure progress against, so the goal
	 * follows the limit, and the card states the goal the package sells.
	 */
	await expect( dialog.getByLabel( 'Delivery goal' ) ).toHaveValue(
		'impressions'
	);
	await dialog.getByLabel( 'Lifetime impression limit' ).fill( '10000' );
	await expect( dialog.getByLabel( 'Goal amount' ) ).toHaveValue( '10000' );
	await expectModalA11y( page );
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();

	await expect( dialog ).toBeHidden();
	await expect(
		page.locator( '.aggr-package-card' ).filter( { hasText: 'Fixed ' } )
	).toContainText( 'Impressions goal: 10,000' );
} );

test( 'a package presets who its campaigns are shown to, and keeps it', async ( {
	page,
} ) => {
	const dialog = await startFrom( page, 'Monthly local-business package' );
	const name = `Local ${ Date.now() }`;
	const targeting = dialog.getByRole( 'group', { name: 'Who can see it' } );

	await dialog.getByLabel( 'Name', { exact: true } ).fill( name );
	await dialog
		.getByRole( 'checkbox', { name: new RegExp( placementName ) } )
		.first()
		.check();
	await dialog.getByLabel( 'Price' ).fill( '150.00' );
	await dialog.getByLabel( 'Currency' ).selectOption( 'USD' );

	await targeting.getByRole( 'button', { name: 'Add a condition' } ).click();
	await targeting
		.getByRole( 'combobox', { name: 'Who can see it' } )
		.selectOption( 'categories' );
	await expectModalA11y( page );

	// A condition with nothing to match is refused beside it, not sent.
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();
	await expect( targeting.getByRole( 'alert' ) ).toHaveText(
		'Each condition needs a value.'
	);
	await expect( dialog ).toBeVisible();

	await targeting.getByRole( 'textbox' ).fill( 'local' );
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();
	await expect(
		page.locator( '.components-notice' ).getByText( 'Package created.' )
	).toBeVisible();

	// Opened again, the condition is the one saved.
	await page
		.getByRole( 'article', { name } )
		.getByRole( 'button', { name: 'Edit' } )
		.click();

	const reopened = page
		.getByRole( 'dialog', { name: 'Edit package' } )
		.getByRole( 'group', { name: 'Who can see it' } );

	await expect(
		reopened.getByRole( 'combobox', { name: 'Who can see it' } )
	).toHaveValue( 'categories' );
	await expect(
		reopened.getByRole( 'combobox', { name: 'is' } )
	).toHaveValue( 'yes' );
	await expect( reopened.getByRole( 'textbox' ) ).toHaveValue( 'local' );
} );

test( 'a yen package is priced in yen, which has no decimals', async ( {
	page,
} ) => {
	const dialog = await startFrom( page, 'Sidebar campaign' );
	const name = `Yen ${ Date.now() }`;

	await dialog.getByLabel( 'Name', { exact: true } ).fill( name );
	await dialog
		.getByRole( 'checkbox', { name: new RegExp( placementName ) } )
		.first()
		.check();
	await dialog.getByLabel( 'Currency' ).selectOption( 'JPY' );
	await dialog.getByLabel( 'Price' ).fill( '50000' );
	await dialog.getByRole( 'button', { name: 'Create package' } ).click();
	await expect(
		page.locator( '.components-notice' ).getByText( 'Package created.' )
	).toBeVisible();

	// Stored as 50000 yen, not 5,000,000 "cents", and shown without decimals.
	const card = page.getByRole( 'article', { name } );

	await expect( card.locator( '.aggr-package-card__price' ) ).toHaveText(
		'JPY 50000'
	);
	await card.getByRole( 'button', { name: 'Edit' } ).click();
	await expect(
		page
			.getByRole( 'dialog', { name: 'Edit package' } )
			.getByLabel( 'Price' )
	).toHaveValue( '50000' );
} );
