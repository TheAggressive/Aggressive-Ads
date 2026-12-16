import { expect, test } from '@playwright/test';
import { expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';
import { wpPluginFile } from './wp-cli';

type Fixture = { proposal: number; package: number; start: string };

/*
 * The advertiser's side of a proposal: the offer appears in Proposals with
 * its agreed price, accepting it records the answer and closes the offer,
 * and Ask for a quote on Inventory starts a request staff will price.
 */
test( 'an advertiser accepts an offer and asks for a quote', async ( {
	page,
} ) => {
	const fixture: Fixture = JSON.parse(
		wpPluginFile( 'tests/e2e/seed-proposal.php' ).trim()
	);

	expect( fixture.proposal, 'The proposal was not sent.' ).toBeGreaterThan(
		0
	);

	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );

	await page
		.getByRole( 'navigation', { name: 'Portal', exact: true } )
		.getByRole( 'link', { name: 'Proposals', exact: true } )
		.click();

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Proposals' } )
	).toBeVisible();

	const row = page.getByRole( 'row', {
		name: new RegExp( `Proposal #${ fixture.proposal }\\b` ),
	} );

	await expect( row ).toContainText( 'Waiting for your answer' );
	await expect( row ).toContainText( '450.00' );
	await expectPortalA11y( page );

	await row
		.getByRole( 'link', { name: `Proposal #${ fixture.proposal }` } )
		.click();

	const offer = page.getByRole( 'region', {
		name: 'The offer',
		exact: true,
	} );

	await expect( offer ).toContainText( 'E2E Proposal package' );
	await expect( offer ).toContainText( 'Spring launch on the leaderboard.' );
	await expectPortalA11y( page );

	await page.getByRole( 'button', { name: /^Accept for .*450\.00/ } ).click();

	await expect(
		page.getByText(
			'Accepted. The publisher has been told. Each line becomes a campaign on these terms for you to add your ads.'
		)
	).toBeVisible();
	await expect( page.getByText( 'Accepted', { exact: true } ) ).toBeVisible();
	await expect(
		page.getByRole( 'region', { name: 'Your answer' } )
	).toHaveCount( 0 );

	// Accepting made the line a campaign draft on the agreed terms.
	await page.getByRole( 'link', { name: 'Add your ads' } ).click();
	await expect( page ).toHaveURL( /\/advertiser\/campaigns\/\d+\/$/ );
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'E2E Proposal package' } )
	).toBeVisible();

	// Ask for a quote from Inventory.
	await page.goto( '/advertiser/inventory/' );
	await page
		.getByRole( 'group', { name: 'Package', exact: true } )
		.getByRole( 'radio', { name: /E2E Proposal package/ } )
		.check();
	await page
		.getByLabel( 'Start date', { exact: true } )
		.fill( fixture.start );
	await page
		.getByRole( 'button', { name: 'Check availability', exact: true } )
		.click();

	await page
		.getByLabel( 'Note to the publisher (optional)', { exact: true } )
		.fill( 'Could we add a second flight in June?' );
	await page
		.getByRole( 'button', { name: 'Ask for a quote', exact: true } )
		.click();

	await expect( page ).toHaveURL( /\/advertiser\/proposals\/\d+\// );
	await expect(
		page.getByText(
			'Request sent. The publisher will price it and send you a proposal.'
		)
	).toBeVisible();
	await expect(
		page.getByText( 'Quote requested', { exact: true } )
	).toBeVisible();
	await expect(
		page.getByRole( 'region', { name: 'What you asked for' } )
	).toContainText( 'Could we add a second flight in June?' );
	await expectPortalA11y( page );
} );
