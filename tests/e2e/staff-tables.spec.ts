import { expect, test, type Page } from '@playwright/test';
import { signInToAdmin } from './admin-login';
import {
	EVERY_SCREEN_TIMEOUT,
	openScreen,
	staffScreens,
	type StaffScreen,
} from './staff-screens';
import { wpPluginFile } from './wp-cli';

/** A table's first row, measured against its headings and its fixed column. */
type Column = {
	heading: string;
	/** Pixels between the edge the column is set to and its heading's text. */
	offset: number;
	/** Whether the fixed Actions column hides part of the value. */
	covered: boolean;
	/** Whether the value runs into the next column's. */
	overlaps: boolean;
};

/**
 * Every column of the first row of every table on the screen.
 *
 * Measured on what is drawn (the text, a pill or an avatar), not on the cell:
 * the cells always lined up, and it was the padding inside them that did not.
 *
 * @param page Page with a screen open.
 */
async function columns( page: Page ): Promise< Column[] > {
	return page.evaluate( () => {
		const drawn = ( cell: Element ) => {
			const range = document.createRange();
			range.selectNodeContents( cell );

			const boxes = [
				...range.getClientRects(),
				...[
					...cell.querySelectorAll(
						'.aggr-state, .aggr-pill, .aggr-initials'
					),
				].map( ( mark ) => mark.getBoundingClientRect() ),
			].filter( ( box ) => box.width > 1 && box.height > 1 );

			return boxes.length > 0
				? {
						left: Math.min( ...boxes.map( ( box ) => box.left ) ),
						right: Math.max( ...boxes.map( ( box ) => box.right ) ),
				  }
				: null;
		};

		return [
			...document.querySelectorAll( '.dataviews-view-table' ),
		].flatMap( ( table ) => {
			const cells = [
				...( table.querySelector( 'tbody tr' )?.children ?? [] ),
			];
			const fixed =
				table
					.querySelector(
						'tbody .dataviews-view-table__actions-column'
					)
					?.getBoundingClientRect().left ?? Infinity;

			return [ ...table.querySelectorAll( 'thead th' ) ].flatMap(
				( heading, index ) => {
					const cell = cells[ index ];
					// Neither is a value with a heading over it.
					if (
						! cell ||
						heading.matches(
							'.dataviews-view-table__checkbox-column, .dataviews-view-table__actions-column'
						)
					) {
						return [];
					}

					// A heading is a button with padding where it opens a menu,
					// and plain text where its column has nothing to offer.
					const button = heading.querySelector(
						'.dataviews-view-table-header-button'
					);

					const value = drawn( cell );
					const next = cells[ index + 1 ]
						? drawn( cells[ index + 1 ] )
						: null;

					const title = button
						? button.getBoundingClientRect()
						: drawn( heading );

					if ( ! value || ! title ) {
						return [];
					}

					const pad = button
						? parseFloat( getComputedStyle( button ).paddingLeft )
						: 0;
					const atEnd = cell.querySelector(
						'.dataviews-view-table__cell-align-end'
					);

					return [
						{
							heading: ( heading.textContent ?? '' ).trim(),
							offset: Math.round(
								atEnd
									? title.right - pad - value.right
									: title.left + pad - value.left
							),
							covered: value.right > fixed + 1,
							overlaps: !! next && value.right > next.left + 1,
						},
					];
				}
			);
		} );
	} );
}

/**
 * Signs in and gives the tables rows to measure.
 *
 * @param page Page.
 */
async function screensWithRows( page: Page ): Promise< StaffScreen[] > {
	test.setTimeout( EVERY_SCREEN_TIMEOUT );
	await signInToAdmin( page );

	for ( const seed of [
		'seed-organizations',
		'seed-opportunities',
		'seed-shortfalls',
		'seed-proposal',
	] ) {
		wpPluginFile( `tests/e2e/${ seed }.php` );
	}

	return staffScreens( page );
}

/**
 * A heading sat up to a dozen pixels to the side of what it named, and on
 * Billing the fixed Actions column covered the day an invoice was due.
 */
test( 'on a laptop every heading sits over its column and nothing is covered', async ( {
	page,
} ) => {
	await page.setViewportSize( { width: 1440, height: 900 } );

	let measured = 0;

	for ( const screen of await screensWithRows( page ) ) {
		await test.step( screen.name, async () => {
			await openScreen( page, screen );

			for ( const column of await columns( page ) ) {
				const where = `${ screen.name }, ${ column.heading }`;

				measured++;
				expect
					.soft(
						Math.abs( column.offset ),
						`${ where }: the heading is ${ column.offset }px off`
					)
					.toBeLessThanOrEqual( 2 );
				expect
					.soft( column.covered, `${ where }: covered by Actions` )
					.toBe( false );
				expect
					.soft( column.overlaps, `${ where }: runs into the next` )
					.toBe( false );
			}
		} );
	}

	// Six screens have rows; a sweep that met empty tables proves nothing.
	expect( measured ).toBeGreaterThan( 25 );
} );

/**
 * A phone shows what the row is and how it stands; the rest scrolls. The
 * Actions column was wide enough to hide the status on every screen.
 */
test( 'on a phone a row shows its name and its whole status', async ( {
	page,
} ) => {
	await page.setViewportSize( { width: 390, height: 844 } );

	let measured = 0;

	for ( const screen of await screensWithRows( page ) ) {
		// Its first column is a paragraph of reasons, and says the status too.
		if ( 'Opportunities' === screen.name ) {
			continue;
		}

		await test.step( screen.name, async () => {
			await openScreen( page, screen );

			const [ name, status ] = await columns( page );

			for ( const column of [ name, status ] ) {
				if ( ! column ) {
					continue;
				}

				const where = `${ screen.name }, ${ column.heading }`;

				measured++;
				expect
					.soft( column.covered, `${ where }: covered by Actions` )
					.toBe( false );
				expect
					.soft( column.overlaps, `${ where }: runs into the next` )
					.toBe( false );
			}
		} );
	}

	expect( measured ).toBeGreaterThan( 10 );
} );

/** The button that adds something moved from one screen to the next. */
test( 'the main action is in the page header on every screen that has one', async ( {
	page,
} ) => {
	const actions: Record< string, string > = {
		Review: 'Create campaign',
		Proposals: 'Start proposal',
		Placements: 'New placement',
		Packages: 'New package',
		Organizations: 'New organization',
		Codes: 'Add discount code',
	};
	const found: string[] = [];

	for ( const screen of await screensWithRows( page ) ) {
		const action = actions[ screen.name ];

		if ( ! action ) {
			continue;
		}

		await openScreen( page, screen );
		await expect(
			page
				.locator( '.aggr-admin-head' )
				.getByText( action, { exact: true } ),
			screen.name
		).toBeVisible();
		found.push( screen.name );
	}

	expect( found.sort() ).toEqual( Object.keys( actions ).sort() );
} );
