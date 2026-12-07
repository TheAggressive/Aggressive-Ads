import { expect, test } from '@playwright/test';
import { expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';
import { solidPng } from './png';

/**
 * A date some days ahead, as a date input holds it.
 *
 * @param days Days from now.
 * @return `YYYY-MM-DD`.
 */
function futureDate( days: number ): string {
	return new Date( Date.now() + days * 24 * 60 * 60 * 1000 )
		.toISOString()
		.slice( 0, 10 );
}

test( 'every file dropped at once lands on the size it matches', async ( {
	page,
} ) => {
	/*
	 * **Two files, one drop, both sizes filled.** Each is sent through its
	 * own size's form, so what this proves beyond the matching (which Jest
	 * covers) is that the server accepts the dropped file exactly as it
	 * accepts one chosen on the card, and that the page moves on once, after
	 * both, rather than after the first.
	 *
	 * The negative half comes first. A file of a size nothing is waiting
	 * for is left out and named once, not raised as an error; a file that is
	 * exactly twice a waiting size is called out, because that size would
	 * otherwise stay empty. Neither sends anything.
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
	await expect(
		page.getByRole( 'heading', { level: 2, name: 'Add your ads' } )
	).toBeFocused();

	const zone = page.locator( '[data-aggr-bulk][data-aggr-upload-ready]' );
	const link = page.getByLabel( 'Destination link for every ad' );

	// The link is entered on this step, so the summary must not defer it.
	await expect( page.locator( '.aggr-summary' ) ).toContainText(
		'Not added yet'
	);
	await expect( page.locator( '.aggr-summary' ) ).not.toContainText(
		'Added on the next step'
	);

	// No link yet, and the zone says so before anything is dropped.
	await expect( zone.locator( '[data-aggr-bulk-link-hint]' ) ).toBeVisible();
	const input = zone.locator( 'input[data-aggr-bulk-input]' );

	await expect( zone ).toBeVisible();
	await expect(
		zone.getByRole( 'button', { name: 'Browse files' } )
	).toBeEnabled();

	let posts = 0;
	page.on( 'request', ( request ) => {
		/*
		 * Matched on the request's shape, not its body: Playwright hands back
		 * no body for a multipart post carrying a file, so looking for the
		 * action name in it counted nothing and passed the negative below over
		 * a check that could never fire. Nothing else on this step posts a
		 * multipart form to admin-post.php once the link is in.
		 */
		if (
			'POST' === request.method() &&
			request.url().includes( 'admin-post.php' ) &&
			( request.headers()[ 'content-type' ] ?? '' ).startsWith(
				'multipart/form-data'
			)
		) {
			posts++;
		}
	} );

	// A file for another campaign, and one exported at twice the size.
	await input.setInputFiles( [
		{
			name: 'e2e-skyscraper.png',
			mimeType: 'image/png',
			buffer: solidPng( 160, 600 ),
		},
		{
			name: 'e2e-leaderboard@2x.png',
			mimeType: 'image/png',
			buffer: solidPng( 1456, 180 ),
		},
	] );

	// Not for this campaign: named once, quietly, with no row of its own.
	await expect( zone.locator( '[data-aggr-bulk-status]' ) ).toHaveText(
		/^Not used: e2e-skyscraper\.png\./
	);
	await expect(
		zone
			.locator( '.aggr-dropzone__item:visible' )
			.filter( { hasText: 'e2e-skyscraper.png' } )
	).toHaveCount( 0 );

	// Nearly fits a size still waiting: said, because that size stays empty.
	const retina = zone
		.locator( '.aggr-dropzone__item' )
		.filter( { hasText: 'e2e-leaderboard@2x.png' } );

	await expect( retina ).toBeVisible();
	await expect( retina ).toContainText(
		'is 1456 × 180, 2 times the 728 × 90'
	);
	await expect( retina ).toContainText( 'Save it at 728 × 90' );
	expect( posts, 'A file that fits no waiting size was sent.' ).toBe( 0 );
	await expectPortalA11y( page );

	await input.setInputFiles( [
		{
			name: 'e2e-drop-leaderboard.png',
			mimeType: 'image/png',
			buffer: solidPng( 728, 90 ),
		},
		{
			name: 'e2e-drop-sidebar.png',
			mimeType: 'image/png',
			buffer: solidPng( 300, 250 ),
		},
		{
			name: 'e2e-drop-extra.png',
			mimeType: 'image/png',
			buffer: solidPng( 120, 600 ),
		},
	] );

	/*
	 * **Held, not thrown away.** Dropped before the link, the files wait,
	 * each saying where it will go, and nothing is sent. Adding the link is
	 * all it takes: they were dragged in once, and once is enough.
	 */
	const leaderboardRow = zone
		.locator( '.aggr-dropzone__item' )
		.filter( { hasText: 'e2e-drop-leaderboard.png' } );

	await expect( leaderboardRow ).toContainText(
		'Goes to Homepage leaderboard once the link is added.'
	);
	await expect(
		zone
			.locator( '.aggr-dropzone__item' )
			.filter( { hasText: 'e2e-drop-sidebar.png' } )
	).toContainText( 'Goes to Article sidebar once the link is added.' );
	await expect( zone.locator( '[data-aggr-bulk-status]' ) ).toContainText(
		'Your files upload as soon as it is in.'
	);
	await expect( link ).toBeFocused();
	expect( posts, 'A file was sent before there was a link.' ).toBe( 0 );

	await link.fill( 'www.example.com/drop' );
	await expect( zone.locator( '[data-aggr-bulk-link-hint]' ) ).toBeHidden();
	await link.blur();

	await expect(
		page.getByRole( 'status' ).filter( { hasText: 'Creative uploaded' } )
	).toBeVisible();
	await expect( page.locator( '.aggr-ads-progress' ) ).toContainText(
		'2 of 2 sizes ready'
	);
	expect( posts, 'Each file is one post through its own form.' ).toBe( 2 );

	// The file that was not used is still named once the page has moved on.
	await expect(
		page
			.locator( '.aggr-toast' )
			.filter( { hasText: 'Not used: e2e-drop-extra.png.' } )
	).toBeVisible();

	for ( const [ region, file ] of [
		[ 'Homepage leaderboard', 'e2e-drop-leaderboard.png' ],
		[ 'Article sidebar', 'e2e-drop-sidebar.png' ],
	] ) {
		const card = page.getByRole( 'region', { name: region } );

		await expect( card ).toContainText( file );
		await expect(
			card.getByText( 'https://www.example.com/drop', { exact: true } )
		).toBeVisible();
	}

	// Nothing left to drop onto, so the zone is gone.
	await expect( page.locator( '[data-aggr-bulk]' ) ).toHaveCount( 0 );
} );

test( 'a file refused as too large gives its size back to the one dropped next', async ( {
	page,
} ) => {
	/*
	 * The reported defect, step by step. A refused file stayed on the list
	 * holding its size, so the corrected file dropped next was turned away as
	 * a duplicate and the refusal never cleared.
	 *
	 * The oversized PNG is the right dimensions with bytes after IEND, which
	 * browsers ignore when decoding: only its weight is wrong.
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

	const zone = page.locator( '[data-aggr-bulk][data-aggr-upload-ready]' );
	const input = zone.locator( 'input[data-aggr-bulk-input]' );
	const rows = zone.locator( '.aggr-dropzone__item' );

	await input.setInputFiles( [
		{
			name: 'e2e-heavy-leaderboard.png',
			mimeType: 'image/png',
			buffer: Buffer.concat( [
				solidPng( 728, 90 ),
				Buffer.alloc( 200 * 1024 ),
			] ),
		},
		{
			name: 'e2e-fix-sidebar.png',
			mimeType: 'image/png',
			buffer: solidPng( 300, 250 ),
		},
	] );

	const heavy = rows.filter( { hasText: 'e2e-heavy-leaderboard.png' } );

	await expect( heavy ).toHaveClass( /is-error/ );
	await expect(
		rows.filter( { hasText: 'e2e-fix-sidebar.png' } )
	).toContainText( 'Goes to Article sidebar once the link is added.' );

	await input.setInputFiles( [
		{
			name: 'e2e-fix-leaderboard.png',
			mimeType: 'image/png',
			buffer: solidPng( 728, 90 ),
		},
	] );

	// The refusal is gone, and the corrected file takes the size.
	await expect( heavy ).toHaveCount( 0 );
	await expect(
		rows.filter( { hasText: 'e2e-fix-leaderboard.png' } )
	).toContainText( 'Goes to Homepage leaderboard once the link is added.' );
	await expectPortalA11y( page );

	const link = page.getByLabel( 'Destination link for every ad' );

	await link.fill( 'www.example.com/fixed' );
	await link.blur();

	await expect( page.locator( '.aggr-ads-progress' ) ).toContainText(
		'2 of 2 sizes ready'
	);
	await expect(
		page.getByRole( 'region', { name: 'Homepage leaderboard' } )
	).toContainText( 'e2e-fix-leaderboard.png' );
} );
