import { expect, test } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';

const SCREEN = '/wp-admin/admin.php?page=aggr-conversions';

/**
 * A conversion's life on its screen: made, its key copied, archived and
 * brought back. What archiving does to a report is the integration suite's.
 */
test( 'a conversion is created, its key copied, archived after asking, and restored', async ( {
	page,
	context,
} ) => {
	await context.grantPermissions( [ 'clipboard-read', 'clipboard-write' ] );
	await signInToAdmin( page );
	await page.goto( SCREEN );

	const screen = page.locator( '#aggr-conversions-root' );
	const notice = screen.locator( '.components-notice' );
	const row = ( name: string ) =>
		screen.getByRole( 'row', { name: new RegExp( name ) } );
	const create = async ( name: string ): Promise< void > => {
		await page.getByRole( 'button', { name: 'New conversion' } ).click();

		const dialog = page.getByRole( 'dialog' );

		await expect( dialog.getByLabel( 'Name' ) ).toBeFocused();
		// Nothing to save yet, and Enter knows it.
		await dialog.getByLabel( 'Name' ).press( 'Enter' );
		await expect( dialog ).toBeVisible();
		await expectModalA11y( page );
		await dialog.getByLabel( 'Name' ).fill( name );
		await dialog.getByLabel( 'Name' ).press( 'Enter' );
		await expect( dialog ).toBeHidden();
		await expect( notice ).toContainText( `“${ name }” is saved.` );
	};
	const choose = async ( name: string, action: string ): Promise< void > => {
		await row( name ).getByRole( 'button', { name: 'Actions' } ).click();

		const item = page.getByRole( 'menuitem', { name: action } );

		// The last row's menu may still be closing, and offers the same words.
		await expect( item ).toHaveCount( 1 );
		await item.click();
	};

	await create( 'E2E signup' );
	await create( 'E2E purchase' );
	await expectAdminA11y( page );

	await choose( 'E2E signup', 'Copy reporting key' );
	await expect( notice ).toContainText( 'Reporting key copied' );

	const key = (
		await row( 'E2E signup' ).locator( 'code' ).innerText()
	).trim();

	expect(
		await page.evaluate( () => window.navigator.clipboard.readText() )
	).toBe( key );

	// Asked first, and "no" leaves it alone.
	page.once( 'dialog', ( asked ) => void asked.dismiss() );
	await choose( 'E2E signup', 'Archive' );
	await expect( row( 'E2E signup' ) ).toContainText( 'Accepting reports' );

	page.once( 'dialog', ( asked ) => {
		expect( asked.message() ).toContain( 'E2E signup' );
		void asked.accept();
	} );
	await choose( 'E2E signup', 'Archive' );
	await expect( row( 'E2E signup' ) ).toContainText( 'Archived' );

	// The second one must not redraw the first as it was before.
	page.once( 'dialog', ( asked ) => void asked.accept() );
	await choose( 'E2E purchase', 'Archive' );
	await expect( row( 'E2E purchase' ) ).toContainText( 'Archived' );
	await expect( row( 'E2E signup' ) ).toContainText( 'Archived' );

	await choose( 'E2E signup', 'Restore' );
	await expect( notice ).toContainText( 'accepting reports again' );
	await expect( row( 'E2E signup' ) ).toContainText( 'Accepting reports' );
	await expect( row( 'E2E signup' ).locator( 'code' ) ).toHaveText( key );
} );
