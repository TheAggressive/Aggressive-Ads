import { expect, test, type Page } from '@playwright/test';
import { signIn } from './sign-in-helper';
import { solidPng } from './png';

/*
 * A save still on its way when the advertiser moves on. Nothing that draws or
 * posts the campaign may overtake it: the revision it carries would be old.
 */

/** A date some days ahead, as a date input holds it. */
function futureDate( days: number ): string {
	return new Date( Date.now() + days * 24 * 60 * 60 * 1000 )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * Holds every autosave back before the server sees it.
 *
 * Not the response, as `campaign-wizard.spec.ts` does: here the save is the slow one, and
 * whatever the page does next overtakes it unless it waits.
 *
 * @param page The page whose autosave to hold.
 * @return Whether the server has applied the save yet, for `expect.poll`.
 */
async function holdAutosaveRequest( page: Page ): Promise< () => boolean > {
	let applied = false;

	await page.route( '**/wp-json/aggr/v1/campaigns/*', async ( route ) => {
		if ( 'PATCH' !== route.request().method() ) {
			await route.continue();
			return;
		}

		await new Promise( ( resolve ) => setTimeout( resolve, 3000 ) );

		// Fetched here, so it lands even if the page that sent it has gone.
		const response = await route.fetch();

		applied = true;
		await route.fulfill( { response } ).catch( () => undefined );
	} );

	return () => applied;
}

test( 'files dropped before the link do not outrun the link being saved', async ( {
	page,
} ) => {
	/*
	 * The files wait for the link, so committing it starts the uploads and its
	 * save together. The page used to reload when the uploads ended: it was
	 * drawn with the revision the save was about to replace, and Continue came
	 * back as "changed in another window" with one window open.
	 */
	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page
		.getByRole( 'region', { name: 'Start a campaign' } )
		.getByRole( 'button', { name: /Launch bundle/ } )
		.click();
	await expect(
		page.locator( 'form[data-aggr-autosave][data-aggr-autosave-ready]' )
	).toBeAttached();
	await page.getByLabel( 'Start date' ).fill( futureDate( 12 ) );
	await page
		.getByRole( 'button', { name: 'Continue to ads', exact: true } )
		.click();
	await expect( page ).toHaveURL( /step=creative/ );
	await expect(
		page.locator( 'form[data-aggr-autosave][data-aggr-autosave-ready]' )
	).toBeAttached();

	const saveApplied = await holdAutosaveRequest( page );

	await page.locator( '[data-aggr-bulk] input[type="file"]' ).setInputFiles( [
		{
			name: 'leaderboard.png',
			mimeType: 'image/png',
			buffer: solidPng( 728, 90 ),
		},
		{
			name: 'sidebar.png',
			mimeType: 'image/png',
			buffer: solidPng( 300, 250 ),
		},
	] );
	await expect( page.getByText( /once the link is added/ ) ).toHaveCount( 2 );

	const link = page.locator( '#aggr-campaign-link' );

	await link.fill( 'https://www.example.com/season' );
	await link.blur();

	await expect( page.locator( '.aggr-summary' ) ).toContainText(
		'2 of 2 ready',
		{ timeout: 20_000 }
	);
	await expect.poll( saveApplied, { timeout: 10_000 } ).toBe( true );
	await expect( link ).toHaveValue( 'https://www.example.com/season' );
	await page.getByRole( 'button', { name: 'Continue to review' } ).click();
	await expect( page ).toHaveURL( /step=review/, { timeout: 15_000 } );
	await expect(
		page.getByRole( 'heading', { level: 3, name: 'Ready check' } )
	).toBeVisible();
} );

test( 'pressing Continue waits for a new name still being saved', async ( {
	page,
} ) => {
	// Leaving the heading saves the name, and the move that leaves it is
	// usually the click on Continue.
	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page
		.getByRole( 'region', { name: 'Start a campaign' } )
		.getByRole( 'button', { name: /Launch bundle/ } )
		.click();
	await expect(
		page.locator( 'form[data-aggr-autosave][data-aggr-autosave-ready]' )
	).toBeAttached();
	await page.getByLabel( 'Start date' ).fill( futureDate( 12 ) );
	await expect( page.locator( '[id^="aggr-autosave-status-"]' ) ).toHaveText(
		'Draft saved.'
	);

	await holdAutosaveRequest( page );
	await page.locator( 'h1.aggr-title' ).getByRole( 'button' ).click();

	const name = `E2E renamed on the way ${ Date.now() }`;

	await page.getByRole( 'textbox', { name: 'Campaign name' } ).fill( name );
	await page
		.getByRole( 'button', { name: 'Continue to ads', exact: true } )
		.click();
	await expect( page ).toHaveURL( /step=creative/, { timeout: 15_000 } );
	await expect( page.locator( 'h1.aggr-title' ) ).toHaveText( name );
	await expect( page.locator( '.aggr-toast' ) ).not.toContainText(
		'changed in another window'
	);
} );
