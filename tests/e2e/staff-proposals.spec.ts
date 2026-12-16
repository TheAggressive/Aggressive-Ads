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

	await page.getByRole( 'button', { name: 'Add line', exact: true } ).click();
	await page
		.getByLabel( 'Package', { exact: true } )
		.selectOption( String( sent.package ) );
	await page.getByLabel( 'Starts', { exact: true } ).fill( sent.start );
	await expect( page.getByLabel( 'Price (USD)' ) ).toHaveValue( '450.00' );
	await expectAdminA11y( page );

	const send = page.getByRole( 'button', {
		name: 'Send offer',
		exact: true,
	} );
	await expect( send, 'Unsaved changes cannot be sent.' ).toBeDisabled();

	// The notice itself, not the screen-reader announcement that repeats it.
	const notice = page.locator( '.components-notice.is-success' );

	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	await expect( notice ).toContainText( 'Saved.' );

	await send.click();
	await expect( notice ).toContainText(
		'Sent. The advertiser has been emailed.'
	);
	await expect( page.getByText( 'Sent', { exact: true } ) ).toBeVisible();
} );
