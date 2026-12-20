import { expect, test } from '@playwright/test';
import { expectAdminA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

type Sent = { proposal: number; package: number; start: string };
type Accepted = { proposal: number; organization: string };

const PROPOSALS = '/wp-admin/admin.php?page=aggr-proposals';

/*
 * The staff side of a proposal: an accepted offer shows the campaign it
 * became and prints its insertion order, and a new proposal is drafted,
 * saved and sent from the screen. The email links open a proposal by
 * `?proposal=ID`, so that address is the one used.
 */
test( 'staff draft and send a proposal, and print an accepted one', async ( {
	page,
} ) => {
	const sent: Sent = JSON.parse(
		wpPluginFile( 'tests/e2e/seed-proposal.php' ).trim()
	);
	const accepted: Accepted = JSON.parse(
		wpPluginFile( 'tests/e2e/seed-accept-proposal.php' ).trim()
	);

	expect( accepted.proposal, 'The seeded offer was not accepted.' ).toBe(
		sent.proposal
	);

	await signInToAdmin( page );
	await page.goto( PROPOSALS );

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Proposals' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'row', { name: new RegExp( accepted.organization ) } )
	).toContainText( 'Accepted' );
	await expectAdminA11y( page );

	// The accepted offer, as the staff email opens it.
	await page.goto( `${ PROPOSALS }&proposal=${ accepted.proposal }` );
	await expect(
		page.getByRole( 'heading', {
			level: 2,
			name: `Proposal #${ accepted.proposal } for ${ accepted.organization }`,
		} )
	).toBeVisible();
	await expect(
		page.getByRole( 'link', { name: 'Open campaign' } )
	).toBeVisible();
	await expect( page.getByText( '450.00' ).first() ).toBeVisible();
	await expectAdminA11y( page );

	await page.getByRole( 'link', { name: 'Insertion order' } ).click();
	await expect(
		page.getByRole( 'heading', {
			level: 1,
			name: `Insertion order #${ accepted.proposal }`,
		} )
	).toBeVisible();
	await expect(
		page.getByRole( 'table', { name: 'What was bought' } )
	).toContainText( 'E2E Proposal package' );
	await expectAdminA11y( page );

	// A new proposal for the same organization.
	await page.goto( PROPOSALS );
	await page
		.getByLabel( 'Organization', { exact: true } )
		.selectOption( { label: accepted.organization } );
	await page
		.getByRole( 'button', { name: 'Start proposal', exact: true } )
		.click();

	await expect(
		page.getByRole( 'heading', {
			level: 2,
			name: new RegExp(
				`^Proposal #\\d+ for ${ accepted.organization }$`
			),
		} )
	).toBeVisible();
	await expect( page ).toHaveURL( /[?&]proposal=\d+/ );

	// The first line is already there, and nobody has changed anything yet.
	const send = page.getByRole( 'button', { name: /send offer/i } );

	await expect( send ).toHaveText( 'Send offer' );
	await expect( send, 'There is nothing to send yet.' ).toBeDisabled();
	await page
		.getByLabel( 'Package', { exact: true } )
		.selectOption( String( sent.package ) );
	await page.getByLabel( 'Starts', { exact: true } ).fill( sent.start );
	await expect( page.getByLabel( 'Price (USD)' ) ).toHaveValue( '450.00' );
	await expect( page.getByText( 'Total 450.00 USD' ) ).toBeVisible();
	await expectAdminA11y( page );

	// Leaving asks first, and staying loses nothing.
	let asked = 0;
	page.on( 'dialog', ( dialog ) => {
		asked += 1;
		void dialog.dismiss();
	} );
	await page.getByRole( 'button', { name: '← All proposals' } ).click();
	expect( asked ).toBe( 1 );
	await expect( page.getByLabel( 'Starts', { exact: true } ) ).toHaveValue(
		sent.start
	);

	// The notice itself, not the screen-reader announcement that repeats it.
	const notice = page.locator( '.components-notice.is-success' );

	// Enter saves.
	await page.getByLabel( 'Price (USD)' ).press( 'Enter' );
	await expect( notice ).toContainText( 'Saved.' );
	await expect( send ).toHaveText( 'Send offer' );

	// A price below list is saved, and stops at the approval it needs.
	await page.getByLabel( 'Price (USD)' ).fill( '400.00' );
	await expect( send ).toHaveText( 'Save and send offer' );
	await expect( send ).toBeDisabled();
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect(
		page.getByRole( 'heading', { name: 'Discount approval' } )
	).toBeVisible();
	await expect( send ).toBeDisabled();

	// Back at list price, with a second line over the same dates, it is saved
	// and sent in one press.
	await page.getByLabel( 'Price (USD)' ).fill( '450.00' );
	await page.getByRole( 'button', { name: 'Add line', exact: true } ).click();

	const second = page.getByRole( 'group', { name: 'Line 2' } );

	await second
		.getByLabel( 'Package', { exact: true } )
		.selectOption( String( sent.package ) );
	await expect( second.getByLabel( 'Starts', { exact: true } ) ).toHaveValue(
		sent.start
	);
	await expect( page.getByText( 'Total 900.00 USD' ) ).toBeVisible();
	await send.click();
	await expect( notice ).toContainText(
		'Sent. The advertiser has been emailed.'
	);
	await expect( page.getByText( 'Sent', { exact: true } ) ).toBeVisible();

	// Found again by its number, and the search is still there on the way back.
	const id = new URL( page.url() ).searchParams.get( 'proposal' ) ?? '';
	const list = page.locator( '.dataviews-view-table tbody tr' );
	const box = page.getByRole( 'searchbox', {
		name: 'Search by organization or proposal number',
	} );

	await page.getByRole( 'button', { name: '← All proposals' } ).click();
	expect( asked, 'Nothing was unsaved, so nothing is asked.' ).toBe( 1 );
	await box.fill( `#${ id }` );
	await expect( list ).toHaveCount( 1 );
	await expectAdminA11y( page );
	await list.getByText( accepted.organization ).click();
	await expect(
		page.getByRole( 'heading', { name: new RegExp( `#${ id } for` ) } )
	).toBeVisible();
	await page.getByRole( 'button', { name: '← All proposals' } ).click();
	await expect( box ).toHaveValue( `#${ id }` );
	await expect( list ).toHaveCount( 1 );
	await box.fill( 'nobody at all' );
	await expect( page.getByText( 'No proposal matches.' ) ).toBeVisible();
} );

test( 'an offer that ran out is sent again in one press, even after a failed try', async ( {
	page,
} ) => {
	const sent = JSON.parse(
		wpPluginFile( 'tests/e2e/seed-expired-proposal.php' ).trim()
	) as Sent;

	await signInToAdmin( page );
	await page.goto( `${ PROPOSALS }&proposal=${ sent.proposal }` );
	await expect(
		page.getByText( 'This offer ran out before it was accepted.', {
			exact: false,
		} )
	).toBeVisible();
	await expectAdminA11y( page );

	// Saving works and sending does not, once.
	let refusals = 0;
	await page.route(
		( url ) => /\/send($|[?&])/.test( decodeURIComponent( url.href ) ),
		( route ) => {
			refusals += 1;

			return route.fulfill( {
				status: 500,
				contentType: 'application/json',
				body: JSON.stringify( {
					code: 'aggr_proposal_not_sent',
					message: 'The proposal could not be sent.',
				} ),
			} );
		},
		{ times: 1 }
	);

	await page.getByRole( 'button', { name: 'Send again' } ).click();
	await expect( page.locator( '.components-notice.is-error' ) ).toContainText(
		'The proposal could not be sent.'
	);
	expect( refusals ).toBe( 1 );

	// The saved version is on screen, so the next press sends that one and is
	// not refused as out of date.
	await expect(
		page.getByText( 'Version 2', { exact: true } )
	).toBeVisible();
	await page
		.getByRole( 'button', { name: 'Send offer', exact: true } )
		.click();
	await expect(
		page.locator( '.components-notice.is-success' )
	).toContainText( 'Sent. The advertiser has been emailed.' );
	await expect(
		page.getByText( 'Version 2', { exact: true } )
	).toBeVisible();
} );
