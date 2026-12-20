import { expect, test } from '@playwright/test';
import { expectAdminA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { solidPng } from './png';
import { wp } from './wp-cli';

const SCREEN = '/wp-admin/admin.php?page=aggr-settings';
const PERSON = 'e2e-settings-reviewer';

test( 'a section is one press away, and a link can open at it', async ( {
	page,
} ) => {
	await signInToAdmin( page );
	await page.goto( SCREEN );

	const sections = page.getByRole( 'navigation', {
		name: 'Settings sections',
	} );
	const heading = page.getByRole( 'heading', { level: 2, name: 'Access' } );

	await expect( heading ).not.toBeInViewport();

	// Every section is listed, and no link goes nowhere.
	const targets = await sections
		.getByRole( 'link' )
		.evaluateAll( ( links ) =>
			links.map( ( link ) => link.getAttribute( 'href' ) )
		);

	expect( targets ).toEqual(
		await page
			.locator( '.aggr-settings-section__intro h2' )
			.evaluateAll( ( found ) => found.map( ( h2 ) => `#${ h2.id }` ) )
	);

	await sections.getByRole( 'link', { name: 'Access' } ).click();
	await expect( heading ).toBeInViewport();

	// The same address opened afresh, as another screen links to it.
	await page.goto( '/wp-admin/' );
	await page.goto( `${ SCREEN }#aggr-settings-access` );
	await expect( heading ).toBeInViewport();
} );

test( 'the logo is chosen from the media library and taken away again', async ( {
	page,
} ) => {
	await signInToAdmin( page );
	await page.goto( SCREEN );

	const field = page.getByLabel( 'Logo URL' );
	const preview = page.getByRole( 'img', {
		name: 'The logo advertisers see',
	} );
	const saved = page.getByText( 'Saved.', { exact: true } ).first();

	await expect( field ).toHaveValue( '' );
	await expect( preview ).toHaveCount( 0 );
	await page
		.getByRole( 'button', { name: 'Choose from the Media Library' } )
		.click();

	const library = page.locator( '.media-modal' );

	await library.locator( 'input[type="file"]' ).setInputFiles( {
		name: 'e2e-settings-logo.png',
		mimeType: 'image/png',
		buffer: solidPng( 320, 80 ),
	} );
	await expect( library.locator( '.attachment.selected' ) ).toHaveCount( 1 );
	await library
		.getByRole( 'button', { name: 'Select', exact: true } )
		.click();

	await expect( field ).toHaveValue( /e2e-settings-logo.*\.png$/ );
	await expect( preview ).toBeVisible();
	await expect
		.poll( () =>
			preview.evaluate( ( img: HTMLImageElement ) => img.naturalWidth )
		)
		.toBe( 320 );
	await expect( saved ).toBeVisible();
	await expectAdminA11y( page );

	await page.reload();
	await expect( field ).toHaveValue( /e2e-settings-logo.*\.png$/ );
	await page.getByRole( 'button', { name: 'Remove logo' } ).click();
	await expect( field ).toHaveValue( '' );
	await expect( preview ).toHaveCount( 0 );
	await expect( saved ).toBeVisible();

	await page.reload();
	await expect( field ).toHaveValue( '' );

	const id = wp(
		'post',
		'list',
		'--post_type=attachment',
		'--post_status=inherit',
		'--s=e2e-settings-logo',
		'--format=ids'
	).trim();

	if ( id ) {
		wp( 'post', 'delete', ...id.split( /\s+/ ), '--force' );
	}
} );

test( 'review access is given with Enter and taken away only after asking', async ( {
	page,
} ) => {
	wp(
		'user',
		'create',
		PERSON,
		`${ PERSON }@example.test`,
		'--role=editor',
		'--display_name=E2E Settings Reviewer'
	);

	try {
		await signInToAdmin( page );
		await page.goto( SCREEN );

		const access = page.getByRole( 'region', { name: 'Access' } );
		const field = access.getByLabel( 'Give someone review access' );
		const remove = access.getByRole( 'button', {
			name: 'Remove: E2E Settings Reviewer',
		} );

		await field.fill( 'nobody-by-this-name' );
		await field.press( 'Enter' );
		await expect(
			access.getByText( /No user was found with that name/ )
		).toBeVisible();
		// Kept, to be corrected rather than typed again.
		await expect( field ).toHaveValue( 'nobody-by-this-name' );

		await field.fill( PERSON );
		await field.press( 'Enter' );
		await expect(
			access.getByText( 'Review access given.' )
		).toBeVisible();
		await expect( remove ).toBeVisible();
		await expect( field ).toHaveValue( '' );
		await expectAdminA11y( page );

		// "No" leaves it alone.
		let asked = '';

		page.once( 'dialog', ( dialog ) => {
			asked = dialog.message();
			void dialog.dismiss();
		} );
		await remove.click();
		expect( asked ).toContain( 'E2E Settings Reviewer' );
		await page.reload();
		await expect( remove ).toBeVisible();

		// Removing one person keeps the name being typed for the next.
		await field.fill( 'somebody-else' );
		page.once( 'dialog', ( dialog ) => void dialog.accept() );
		await remove.click();
		await expect(
			access.getByText( 'Review access removed.' )
		).toBeVisible();
		await expect( remove ).toHaveCount( 0 );
		await expect( field ).toHaveValue( 'somebody-else' );
	} finally {
		wp( 'user', 'delete', PERSON, '--yes' );
	}
} );
