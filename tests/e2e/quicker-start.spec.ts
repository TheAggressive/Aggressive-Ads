import { expect, test, type Page } from '@playwright/test';
import { expectNoHorizontalOverflow, expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';
import { wpPluginFile } from './wp-cli';

/*
 * Starting a campaign with the package already decided. The first step asks
 * for dates, and the package is one line that opens when somebody wants it to.
 */

test.beforeEach( async ( { page } ) => {
	// A second package to change to, and a finished campaign to run again.
	wpPluginFile( 'tests/e2e/seed-renewal.php' );
	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
} );

test( 'a chosen package is one line until somebody changes it', async ( {
	page,
} ) => {
	await page
		.getByRole( 'region', { name: 'Start a campaign' } )
		.getByRole( 'button', { name: /Launch bundle/ } )
		.click();
	await expect(
		page.getByText( 'Campaign created. Now choose when it should run.' )
	).toBeVisible();
	await expect(
		page.locator( 'form[data-aggr-autosave][data-aggr-autosave-ready]' )
	).toBeAttached();

	const step = page.getByRole( 'group', { name: 'Your package' } );
	const line = step.locator( 'summary' );
	const cards = step.getByRole( 'radio' );

	await expect( line ).toContainText( 'Launch bundle' );
	await expect( cards ).toHaveCount( 0 );
	await expectPortalA11y( page );

	// From the keyboard, through the cards, with the fold left open behind it.
	await line.focus();
	await page.keyboard.press( 'Enter' );
	await expect(
		step.getByRole( 'radio', { name: /Launch bundle/ } )
	).toBeChecked();
	await expectPortalA11y( page );

	const saved = page.waitForResponse(
		( response ) => 'PATCH' === response.request().method() && response.ok()
	);

	await step.getByRole( 'radio', { name: /E2E Renewal/ } ).check();
	await expect( line ).toContainText( 'E2E Renewal' );
	await expect( line ).not.toContainText( 'Launch bundle' );
	await expect( cards.first() ).toBeVisible();
	await saved;

	// What the line said is what was saved.
	await page.reload();
	await expect( line ).toContainText( 'E2E Renewal' );
	await expect( cards ).toHaveCount( 0 );

	// The review step's "Change" link lands here, on the cards.
	await page.goto( `${ page.url().split( '#' )[ 0 ] }#aggr-packages` );
	await page.reload();
	await expect(
		step.getByRole( 'radio', { name: /E2E Renewal/ } )
	).toBeChecked();
} );

test( 'a past campaign runs again from the dashboard, asking only for dates', async ( {
	page,
} ) => {
	const past = page.getByRole( 'region', {
		name: 'Run a past campaign again',
	} );

	await page.reload();
	await expectPortalA11y( page );
	await page.setViewportSize( { width: 320, height: 800 } );
	await expectNoHorizontalOverflow( page );

	await past
		.getByRole( 'button', { name: /^E2E renewal flight.*Run again$/ } )
		.first()
		.click();

	await expect(
		page.getByText( 'Campaign copied. Choose new dates to continue.' )
	).toBeVisible();
	await expect(
		page.getByRole( 'group', { name: 'Your package' } ).locator( 'summary' )
	).toContainText( 'E2E Renewal' );
	await expect( page.getByLabel( 'Start date' ) ).toHaveValue( '' );
	await expectNoHorizontalOverflow( page );
} );

/**
 * A new draft on its Ads step, with the script that saves it ready.
 *
 * @param page The signed-in page.
 */
async function openAdsStep( page: Page ): Promise< void > {
	const ready = page.locator(
		'form[data-aggr-autosave][data-aggr-autosave-ready]'
	);

	await page.goto( '/advertiser/' );
	await page
		.getByRole( 'region', { name: 'Start a campaign' } )
		.getByRole( 'button', { name: /Launch bundle/ } )
		.click();
	await expect( ready ).toBeAttached();
	await page
		.getByLabel( 'Start date' )
		.fill(
			new Date( Date.now() + 12 * 24 * 60 * 60 * 1000 )
				.toISOString()
				.slice( 0, 10 )
		);
	await page
		.getByRole( 'button', { name: 'Continue to ads', exact: true } )
		.click();
	await expect( page ).toHaveURL( /step=creative/ );
	await expect( ready ).toBeAttached();
}

test( 'the last link is offered again, and tags go on it from one fold', async ( {
	page,
} ) => {
	const link = page.locator( '#aggr-campaign-link' );
	const offer = page.getByRole( 'button', { name: /^Use your last link/ } );
	const saved = () =>
		page.waitForResponse(
			( response ) =>
				'PATCH' === response.request().method() && response.ok()
		);

	await openAdsStep( page );

	let save = saved();

	await link.fill( 'https://www.example.com/season?utm_campaign=old&show=7' );
	await link.blur();
	await save;

	await openAdsStep( page );
	await expect( link ).toHaveValue( '' );
	await expect( offer ).toContainText(
		'https://www.example.com/season?show=7'
	);
	await expect( offer ).not.toContainText( 'utm_campaign' );
	await expectPortalA11y( page );

	save = saved();
	await offer.click();
	await expect( link ).toBeFocused();
	await expect( offer ).toBeHidden();
	await save;

	const tracking = page.locator( 'details.aggr-tracker' );

	await tracking.locator( '> summary' ).click();
	await expect( page.getByLabel( 'Tracking link' ) ).toBeVisible();
	await expectPortalA11y( page );

	save = saved();
	await page.getByRole( 'button', { name: 'Add tags to link' } ).click();
	await expect( tracking ).not.toHaveAttribute( 'open' );
	await expect( link ).toHaveValue(
		/^https:\/\/www\.example\.com\/season\?show=7&utm_source=/
	);
	await save;

	const tagged = await link.inputValue();

	await page.reload();
	await expect( link ).toHaveValue( tagged );
	await page.setViewportSize( { width: 320, height: 800 } );
	await expectNoHorizontalOverflow( page );
} );

test( 'review gives the total before the preview, and says Rename once', async ( {
	page,
} ) => {
	await openAdsStep( page );
	await page.goto( page.url().replace( /\?.*$/, '?step=review' ) );

	const total = page.locator( '.aggr-summary__total' );
	const top = async ( name: string ) =>
		(
			await page
				.getByRole( 'heading', { level: 3, name, exact: true } )
				.boundingBox()
		)?.y ?? 0;
	const totalTop = async () => ( await total.boundingBox() )?.y ?? 0;

	// Beside the check on a wide screen, between the two on a phone.
	expect( await totalTop() ).toBeLessThan(
		await top( 'See it on the page' )
	);
	await page.setViewportSize( { width: 390, height: 844 } );
	expect( await totalTop() ).toBeGreaterThan( await top( 'Ready check' ) );
	expect( await totalTop() ).toBeLessThan(
		await top( 'See it on the page' )
	);

	const fold = page.locator( '#aggr-rename' );

	await expect( fold ).toBeHidden();
	await page.getByRole( 'link', { name: /^Rename/ } ).click();
	await expect( fold ).toBeVisible();
	await fold.locator( 'summary' ).click();
	await page.getByLabel( 'Campaign name' ).fill( 'Named on review' );
	await fold.getByRole( 'button', { name: 'Save name' } ).click();
	await expect( page.locator( 'h1' ) ).toContainText( 'Named on review' );
	await expectPortalA11y( page );
	await page.setViewportSize( { width: 320, height: 800 } );
	await expectNoHorizontalOverflow( page );
} );
