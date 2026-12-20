import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wpPluginFile } from './wp-cli';

/*
 * Deciding campaigns one after another.
 *
 * An approval took two presses with a reload between them, and the next
 * campaign was back in the queue. These hold the short way through: one press
 * decides, the next campaign is one press further, and a refusal asks for its
 * reason only once somebody refuses.
 */

const seed = (): { approve: number; reject: number; asked: number } =>
	JSON.parse( wpPluginFile( 'tests/e2e/seed-direct-decision.php' ).trim() );

const open = async ( page: Page, campaign: number ): Promise< void > => {
	await page.goto(
		`/wp-admin/admin.php?page=aggr-review&campaign=${ campaign }`
	);
};

const statusOf = ( page: Page ) =>
	page.locator( '.aggr-admin-head .aggr-pill' );

test( 'a waiting campaign is approved in one press, and the next is one more', async ( {
	page,
} ) => {
	const { approve, reject } = seed();

	await signInToAdmin( page );
	await open( page, approve );

	const bar = page.getByRole( 'region', { name: 'Review actions' } );
	const heading = page.getByRole( 'heading', { level: 1 } );

	// Claiming it without deciding is still offered.
	await expect(
		bar.getByRole( 'button', { name: 'Start review' } )
	).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: /^Next: .+waiting\)$/ } )
	).toHaveCount( 1 );
	await expectAdminA11y( page );

	await bar.getByRole( 'button', { name: 'Approve and publish' } ).click();
	await expect( statusOf( page ) ).toHaveText( /scheduled/i );

	// The way on is where the decision was taken, and lands on the heading.
	await bar.getByRole( 'button', { name: /^Next: / } ).click();
	await expect( heading ).not.toHaveText( 'E2E approve at once' );
	await expect( heading ).toBeFocused();
	expect( page.url() ).not.toContain( `campaign=${ approve }&` );

	// Rejecting one asks why, and cannot go through without an answer.
	await open( page, reject );
	await bar.getByRole( 'button', { name: 'Reject' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Reject' } );
	const confirm = dialog.getByRole( 'button', { name: 'Reject' } );

	await expect( confirm ).toBeDisabled();
	await dialog
		.getByLabel( 'Feedback the advertiser will see' )
		.fill( 'Not a fit for this section.' );
	await expectModalA11y( page );
	await confirm.click();
	await expect( statusOf( page ) ).toHaveText( /rejected/i );
} );

test( 'a version sent in while it was being read is shown, not approved', async ( {
	page,
} ) => {
	const { approve } = seed();

	await signInToAdmin( page );

	// The screen names the version it was showing; here it is an older one.
	await page.route( '**/review/campaigns/*/decision*', ( route ) =>
		route.continue( {
			postData: JSON.stringify( {
				...route.request().postDataJSON(),
				revision: 99,
			} ),
		} )
	);
	await open( page, approve );
	await page.getByRole( 'button', { name: 'Approve and publish' } ).click();

	await expect( page.locator( '.aggr-flash--error' ) ).toContainText(
		'The advertiser changed this campaign after you opened it.'
	);
	await expect( statusOf( page ) ).toHaveText( /submitted/i );
} );

test( 'an advertiser request is carried out or declined where it is read', async ( {
	page,
} ) => {
	const { asked } = seed();

	await signInToAdmin( page );
	await open( page, asked );

	const request = page.getByRole( 'region', {
		name: 'The advertiser has asked for something',
	} );

	await expect( request ).toContainText( 'Our opening moved.' );

	// Declining explains itself in a dialog, and nothing has moved meanwhile.
	await request.getByRole( 'button', { name: 'Decline request' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Decline request' } );

	await expect(
		dialog.getByLabel( 'Explanation for the advertiser' )
	).toBeFocused();
	await expectModalA11y( page );
	await dialog.getByRole( 'button', { name: 'Go back' } ).click();

	await request.getByRole( 'button', { name: 'Pause campaign' } ).click();
	await expect( statusOf( page ) ).toHaveText( /paused/i );
	await expect( request ).toHaveCount( 0 );
	await expectAdminA11y( page );
} );
