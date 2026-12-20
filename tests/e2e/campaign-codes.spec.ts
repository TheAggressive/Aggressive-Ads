import { expect, test } from '@playwright/test';
import {
	expectAdminA11y,
	expectModalA11y,
	expectPortalA11y,
} from './accessibility';
import { signInToAdmin } from './admin-login';
import { signIn } from './sign-in-helper';
import { wpPluginFile } from './wp-cli';

/*
 * Codes from the staff screen to a submitted campaign.
 *
 * Staff make a discount code, the advertiser enters it on the review step and sees what it
 * saves, can take it off again, and submits at the lower price. Both sides
 * then show it: the count on the Codes screen and the saving on the campaign.
 *
 * A prepaid code is shown to staff once. The advertiser who paid enters it on
 * its own package and sees that nothing is left to pay.
 *
 * A draft whose package's price moved shows both prices and is submitted at the
 * new one, by the button that names it.
 */

const CODES = '/wp-admin/admin.php?page=aggr-codes';

/** A day from now, as a date field takes it. */
function day( offset: number ): string {
	return new Date( Date.now() + offset * 86_400_000 )
		.toISOString()
		.slice( 0, 10 );
}

test( 'staff make a code and an advertiser submits a campaign with it', async ( {
	page,
	browser,
} ) => {
	const campaign = Number(
		wpPluginFile( 'tests/e2e/seed-code-draft.php' ).trim()
	);

	expect( campaign, 'The draft was not created.' ).toBeGreaterThan( 0 );

	const code = `E2E-${ Date.now() }`;

	await signInToAdmin( page );
	await page.goto( CODES );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Codes' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Add discount code' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Add a discount code' } );
	const save = dialog.getByRole( 'button', { name: 'Add code' } );

	await expect( save ).toBeDisabled();
	await dialog.getByLabel( 'Code', { exact: true } ).fill( code );
	await dialog.getByLabel( 'Percentage off' ).fill( '20' );
	await dialog.getByLabel( 'Last day' ).fill( day( -2 ) );

	// What most codes do not need is folded away, and said in a line.
	const packages = dialog.getByRole( 'checkbox', { name: 'E2E Code month' } );

	await expect( packages ).toBeHidden();
	await expect(
		dialog.getByText( /starts now and works on every package/ )
	).toBeVisible();
	await dialog.getByText( 'More options' ).click();
	await packages.check();
	await dialog.getByLabel( 'Note' ).fill( 'Spring offer' );
	await expectModalA11y( page );

	// A refusal is explained where the button is, and keeps what was typed.
	await save.click();
	await expect( dialog.getByText( /last day/i ).last() ).toBeVisible();
	await expect( dialog.getByLabel( 'Percentage off' ) ).toHaveValue( '20' );

	await dialog.getByLabel( 'Last day' ).fill( day( 30 ) );
	await save.click();
	await expect( dialog ).toBeHidden();

	const row = page.getByRole( 'row', { name: new RegExp( code ) } );

	await expect( row ).toContainText( '20%' );
	await expect( row ).toContainText( 'E2E Code month' );
	await expect( row ).toContainText( 'Active' );
	await expectAdminA11y( page );

	// Found by its note, with the notice still offering it to be copied.
	const list = page.getByRole( 'searchbox' );

	await list.fill( 'nobody has this' );
	await expect( page.getByText( 'No codes match.' ) ).toBeVisible();
	await list.fill( code );
	await expect( row ).toBeVisible();
	await page
		.context()
		.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await page
		.locator( '.components-notice' )
		.getByRole( 'button', { name: 'Copy code' } )
		.click();
	await expect(
		page.locator( '.components-notice' ).getByText( `${ code } copied.` )
	).toBeVisible();
	expect( await page.evaluate( () => navigator.clipboard.readText() ) ).toBe(
		code
	);

	// And from its row, whose status is not covered by the buttons beside it.
	await page.evaluate( () => navigator.clipboard.writeText( '' ) );
	await row.getByRole( 'button', { name: `Copy: ${ code }` } ).click();
	await expect
		.poll( () => page.evaluate( () => navigator.clipboard.readText() ) )
		.toBe( code );
	await expect( row.getByText( 'Active', { exact: true } ) ).toBeInViewport( {
		ratio: 1,
	} );

	// The advertiser, in a browser of their own.
	const context = await browser.newContext();
	const portal = await context.newPage();

	await portal.goto( '/advertiser/' );
	await signIn( portal, 'advertiser@example.test', 'advertiser' );
	await portal.goto( `/advertiser/campaigns/${ campaign }/?step=review` );

	const summary = portal.locator( '.aggr-summary' );
	const field = summary.getByLabel( 'Discount or prepaid code' );
	const apply = summary.getByRole( 'button', { name: 'Apply' } );

	await expect( summary ).toContainText( '450' );
	await summary.getByText( 'Have a code?' ).click();
	await field.fill( 'NOT-A-REAL-CODE' );
	await apply.click();

	// The refusal opens the field again and points at it.
	await expect(
		portal.getByRole( 'alert' ).filter( { hasText: 'cannot be used' } )
	).toBeVisible();
	await expect( field ).toBeVisible();
	await expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
	await expectPortalA11y( portal );

	// In any case, as somebody told it over the phone would type it.
	await field.fill( code.toLowerCase() );
	await apply.click();
	await expect( summary ).toContainText( `Code ${ code }` );
	await expect( summary ).toContainText( 'USD 90.00 off USD 450.00' );
	await expect( summary ).toContainText( 'USD 360.00' );
	await expectPortalA11y( portal );

	await summary.getByRole( 'button', { name: 'Remove code' } ).click();
	await expect( summary ).not.toContainText( code );
	await expect( summary ).not.toContainText( '360.00' );

	await summary.getByText( 'Have a code?' ).click();
	await field.fill( code );
	await apply.click();
	await expect( summary ).toContainText( 'USD 360.00' );

	await portal.getByRole( 'button', { name: 'Submit for review' } ).click();
	await expect(
		portal.getByRole( 'status' ).filter( { hasText: 'Campaign submitted' } )
	).toBeVisible();
	await expect( portal.getByText( `Code ${ code }` ) ).toBeVisible();
	await expectPortalA11y( portal );
	await context.close();

	// Counted once, and shown to the reviewer.
	await page.goto( CODES );
	await expect( row.getByRole( 'cell' ).nth( 4 ) ).toHaveText(
		/^1\s*1 per advertiser$/
	);
	await page.goto(
		`/wp-admin/admin.php?page=aggr-review&campaign=${ campaign }`
	);
	await expect( page.getByText( code ) ).toBeVisible();

	await page.goto( CODES );
	await row.getByRole( 'button', { name: 'End' } ).click();

	const ending = page.getByRole( 'dialog' );

	await expectModalA11y( page );
	await ending.getByRole( 'button', { name: 'End code' } ).click();
	await expect( ending ).toBeHidden();
	await expect( row ).toContainText( 'Ended' );

	await expect( row.getByRole( 'button', { name: /^Copy/ } ) ).toHaveCount(
		0
	);

	// An ended code cannot be restarted, but another is one name away.
	await row.getByRole( 'button', { name: 'Actions' } ).click();
	await page
		.getByRole( 'menuitem', { name: 'Make another like this' } )
		.click();
	await expect( dialog.getByLabel( 'Percentage off' ) ).toHaveValue( '20' );
	await expect( dialog.getByLabel( 'Code', { exact: true } ) ).toHaveValue(
		''
	);
	await expect( packages ).toBeChecked();
	await dialog.getByRole( 'button', { name: 'Suggest one' } ).click();

	const suggested = await dialog
		.getByLabel( 'Code', { exact: true } )
		.inputValue();

	expect( suggested ).toMatch( /^[0-9A-Z]{4}-[0-9A-Z]{4}$/ );
	await expectModalA11y( page );
	await dialog.getByLabel( 'Last day' ).fill( day( 30 ) );
	await dialog.getByLabel( 'Last day' ).press( 'Enter' );
	await expect( dialog ).toBeHidden();
	await expect(
		page.getByRole( 'row', { name: new RegExp( suggested ) } )
	).toContainText( 'E2E Code month' );
} );

test( 'staff make a code for a payment they already have, and it is used once', async ( {
	page,
	browser,
} ) => {
	const campaign = Number(
		wpPluginFile( 'tests/e2e/seed-code-draft.php' ).trim()
	);
	const reference = `Check ${ Date.now() }`;

	await signInToAdmin( page );
	await page.goto( CODES );
	await page.getByRole( 'button', { name: 'Add prepaid code' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Add a prepaid code' } );
	const save = dialog.getByRole( 'button', { name: 'Add prepaid code' } );
	const amount = dialog.getByLabel( /^Amount paid/ );

	// The package's price is filled in, to be corrected to what was paid.
	await expect( save ).toBeDisabled();
	await dialog
		.getByLabel( 'Package' )
		.selectOption( { label: 'E2E Code month' } );
	await expect( amount ).toHaveValue( '450.00' );
	await amount.fill( '400' );
	await dialog.getByLabel( 'How it was paid' ).fill( reference );
	await dialog.getByLabel( 'Last day' ).fill( day( 30 ) );
	await expectModalA11y( page );
	await save.click();

	// Shown once, and not lost to a stray Escape.
	const shown = page.getByRole( 'dialog', {
		name: 'Give this code to the advertiser',
	} );
	const secret = shown.locator( '.aggr-code-secret' );

	await expect( secret ).toHaveText( /^[0-9A-Z]{4}(-[0-9A-Z]{4}){3}$/ );
	await page.keyboard.press( 'Escape' );
	await expect( secret ).toBeVisible();
	await expectModalA11y( page );

	const code = ( await secret.textContent() ) ?? '';
	const ending = code.slice( -4 );

	await shown.getByRole( 'button', { name: 'Done' } ).click();
	await expect( shown ).toBeHidden();

	const row = page.getByRole( 'row', { name: new RegExp( reference ) } );

	await expect( row ).toContainText( `****-${ ending }` );
	await expect( row ).toContainText( 'USD 400.00 already paid' );
	await expect( page.getByText( code ) ).toHaveCount( 0 );
	await expectAdminA11y( page );

	const context = await browser.newContext();
	const portal = await context.newPage();

	await portal.goto( '/advertiser/' );
	await signIn( portal, 'advertiser@example.test', 'advertiser' );
	await portal.goto( `/advertiser/campaigns/${ campaign }/?step=review` );

	const summary = portal.locator( '.aggr-summary' );

	await summary.getByText( 'Have a code?' ).click();
	await summary
		.getByLabel( 'Discount or prepaid code' )
		.fill( code.toLowerCase().replaceAll( '-', ' ' ) );
	await summary.getByRole( 'button', { name: 'Apply' } ).click();
	await expect( summary ).toContainText( 'Already paid' );
	await expect( summary ).toContainText( `Code ending ${ ending }` );
	await expect( summary ).toContainText( 'USD 400.00' );
	await expectPortalA11y( portal );

	await portal.getByRole( 'button', { name: 'Submit for review' } ).click();
	await expect(
		portal.getByRole( 'status' ).filter( { hasText: 'Campaign submitted' } )
	).toBeVisible();
	await expect( portal.getByText( 'Already paid' ) ).toBeVisible();
	await context.close();

	// Spent, with a way to the campaign it paid for.
	await page.goto( CODES );
	await expect( row ).toContainText( 'Used up' );
	await row.getByRole( 'link', { name: 'Open campaign' } ).click();
	await expect(
		page.getByText( 'USD 400.00 already paid directly' )
	).toBeVisible();
} );

test( 'a price that moved is shown on the draft and agreed by submitting', async ( {
	page,
} ) => {
	const campaign = Number(
		wpPluginFile( 'tests/e2e/seed-code-draft.php' ).trim()
	);

	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page.goto( `/advertiser/campaigns/${ campaign }/?step=review` );

	const summary = page.locator( '.aggr-summary' );
	const notice = page.getByRole( 'region', {
		name: 'This package’s price went up',
	} );

	await expect( summary ).toContainText( 'USD 450.00' );
	await expect( notice ).toHaveCount( 0 );

	// The price goes up while the page is open, and the old total is submitted.
	wpPluginFile( 'tests/e2e/raise-code-package.php' );
	await page.getByRole( 'button', { name: 'Submit for review' } ).click();
	await expect(
		page.getByRole( 'alert' ).filter( { hasText: 'Check the new total' } )
	).toBeVisible();

	// Both prices, in words for somebody who cannot see the line through one.
	await expect( notice ).toContainText( 'It was USD 450.00' );
	await expect( notice ).toContainText( 'is USD 600.00 now' );
	await expect( summary.locator( 'del' ) ).toHaveText( 'USD 450.00' );
	await expect( summary.locator( '.aggr-summary__price' ) ).toHaveText(
		'USD 600.00'
	);
	await expectPortalA11y( page );

	// Said on the first step too, before any more work goes into the draft.
	await notice.getByRole( 'link', { name: 'Compare packages' } ).click();
	await expect( page ).toHaveURL( /step=details/ );
	await expect( notice ).toBeVisible();
	await expectPortalA11y( page );

	await page.goto( `/advertiser/campaigns/${ campaign }/?step=review` );
	await page
		.getByRole( 'button', { name: 'Accept USD 600.00 and submit' } )
		.click();
	await expect(
		page.getByRole( 'status' ).filter( { hasText: 'Campaign submitted' } )
	).toBeVisible();
	await expect( summary.locator( '.aggr-summary__price' ) ).toHaveText(
		'USD 600.00'
	);
	await expect( notice ).toHaveCount( 0 );
} );
