import { expect, test } from '@playwright/test';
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
