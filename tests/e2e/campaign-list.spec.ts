import { expect, test } from '@playwright/test';
import { expectNoHorizontalOverflow, expectPortalA11y } from './accessibility';
import { signIn } from './sign-in-helper';

/*
 * The campaigns list at every width.
 *
 * Its fixed columns once added up to more than the table, which left the name
 * column nothing: names printed one letter to a line, on a desktop too. The
 * list is a table where the columns fit and a card per campaign where they do
 * not, so each width is asked the same things: can the name be read, does
 * anything cover anything else, and is every figure still there.
 */

const FIGURES = [ 'Sizes', 'Impressions', 'Clicks', 'CTR', 'Conversions' ];

test( 'a campaign can be read in the list at every width', async ( {
	page,
} ) => {
	await page.goto( '/advertiser/' );
	await signIn( page, 'advertiser@example.test', 'advertiser' );
	await page.goto( '/advertiser/campaigns/' );

	const region = page.getByRole( 'region', { name: 'Campaigns table' } );
	const row = region.getByRole( 'row' ).nth( 1 );

	for ( const width of [ 1440, 1280, 1024, 768, 390, 320 ] ) {
		await page.setViewportSize( { width, height: 900 } );

		const seen = await row.evaluate( ( element ) => {
			const cells = [ ...element.children ].map( ( cell ) => {
				const range = document.createRange();
				range.selectNodeContents( cell );
				const { left, right, top, bottom } =
					range.getBoundingClientRect();
				return { left, right, top, bottom };
			} );
			const filled = cells.filter( ( box ) => box.right > box.left );
			const wrap = element.closest( '.aggr-tablewrap' )!;

			return {
				name: element.children[ 0 ].getBoundingClientRect().width,
				covered: filled.some( ( a, at ) =>
					filled
						.slice( at + 1 )
						.some(
							( b ) =>
								a.left < b.right - 1 &&
								b.left < a.right - 1 &&
								a.top < b.bottom - 1 &&
								b.top < a.bottom - 1
						)
				),
				sideways: wrap.scrollWidth - wrap.clientWidth,
			};
		} );

		expect( seen.name, `Name at ${ width }px.` ).toBeGreaterThan( 120 );
		expect( seen.covered, `Cells overlap at ${ width }px.` ).toBe( false );
		expect( seen.sideways, `Scrolls at ${ width }px.` ).toBeLessThan( 2 );

		// Still a table to a screen reader, with every heading and figure.
		for ( const figure of FIGURES ) {
			await expect(
				region.getByRole( 'columnheader', { name: figure } )
			).toHaveCount( 1 );
			await expect(
				row.locator( `[data-aggr-label="${ figure }"]` )
			).toBeVisible();
		}

		await expect( row.getByRole( 'cell' ) ).toHaveCount( 9 );
		await expectNoHorizontalOverflow( page );
	}

	await expectPortalA11y( page );
} );
