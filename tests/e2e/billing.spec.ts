import { expect, test, type Page } from '@playwright/test';
import { expectAdminA11y, expectModalA11y } from './accessibility';
import { signInToAdmin } from './admin-login';
import { wp, wpPluginFile } from './wp-cli';

/**
 * Billing's three staff controls: the switch, an organization's terms, and
 * releasing a campaign that waits for payment.
 *
 * Each one decides whether an advertiser's campaign runs before it is paid, so
 * what is asserted is the decision reaching the server and coming back, not
 * just the control drawing: the switch is read again after a reload, the terms
 * after reopening the modal, and the release from the panel the server sends.
 */

const SETTINGS = '/wp-admin/admin.php?page=aggr-settings';
const ORGANIZATIONS = '/wp-admin/admin.php?page=aggr-organizations';
const BILLING = '/wp-admin/admin.php?page=aggr-billing';

/** Billing off again, whatever a test left it as, for the specs after this. */
test.afterAll( () => {
	wp(
		'eval',
		'\\Aggressive\\Ads\\Plugin::instance()->container()->get( \\Aggressive\\Ads\\Core\\Settings::class )->set_billing( false );'
	);
} );

/**
 * The billing switch's outcome line. The Stripe section below it has its own,
 * so the switch's is the first on the screen.
 */
function switchOutcome( page: Page ) {
	return page.getByRole( 'status' ).first();
}

/** The billing switch on the Settings screen. */
function billingSwitch( page: Page ) {
	return page.getByRole( 'checkbox', { name: 'Billing', exact: true } );
}

test( 'billing is switched on and off only after asking', async ( {
	page,
} ) => {
	await signInToAdmin( page );
	await page.goto( SETTINGS );

	await expect(
		page.getByRole( 'heading', { level: 2, name: 'Billing' } )
	).toBeVisible();
	await expect( billingSwitch( page ) ).not.toBeChecked();

	// Asking is not doing. The question takes focus, so a keyboard or
	// screen-reader user hears it, and cancelling hands focus back.
	await billingSwitch( page ).click();

	const turnOn = page.getByRole( 'button', { name: 'Turn billing on' } );

	await expect( page.getByText( /^Turn billing on\?/ ) ).toBeVisible();
	await expect( turnOn ).toBeFocused();
	await expect( billingSwitch( page ) ).not.toBeChecked();
	await expectAdminA11y( page );

	await page.getByRole( 'button', { name: 'Cancel', exact: true } ).click();
	await expect( turnOn ).toBeHidden();
	await expect( billingSwitch( page ) ).toBeFocused();
	await expect( billingSwitch( page ) ).not.toBeChecked();

	// Confirmed, it goes through and stays through a reload.
	await billingSwitch( page ).click();
	await turnOn.click();
	await expect( switchOutcome( page ) ).toHaveText( 'Billing is on.' );
	await expect( billingSwitch( page ) ).toBeChecked();
	// Scoped to the screen: the notice is also spoken, through a live region.
	await expect(
		page
			.locator( '#aggr-settings-root' )
			.getByText( /^Payments are not collected until both Stripe keys/ )
	).toBeVisible();

	await page.reload();
	await expect( billingSwitch( page ) ).toBeChecked();

	await billingSwitch( page ).click();
	await page.getByRole( 'button', { name: 'Turn billing off' } ).click();
	await expect( switchOutcome( page ) ).toHaveText( 'Billing is off.' );

	await page.reload();
	await expect( billingSwitch( page ) ).not.toBeChecked();
} );

test( 'the Stripe card says what is missing and edits one key in place', async ( {
	page,
} ) => {
	await signInToAdmin( page );
	await page.goto( SETTINGS );

	const section = page.locator( '.aggr-settings-stripe' );
	const secretRow = section.locator( '.aggr-stripe-key' ).first();

	await expect(
		section.getByRole( 'heading', { level: 3, name: 'Stripe' } )
	).toBeVisible();

	// Nothing connected yet: the steps show, and each key says why it matters.
	await expect( section.locator( '.aggr-stripe-steps li' ) ).toHaveCount( 3 );
	await expect( secretRow ).toContainText( 'Needed to create invoices' );
	await expect(
		section.getByText( 'Needed to receive payments' )
	).toBeVisible();

	// The webhook address is there to copy, and it is this site's.
	await expect(
		section.getByLabel( 'Webhook endpoint', { exact: true } )
	).toHaveValue( /\/wp-json\/aggr\/v1\/billing\/stripe\/events$/ );

	// No empty fields until one is asked for.
	await expect( section.locator( 'input[type="password"]' ) ).toHaveCount(
		0
	);
	await expectAdminA11y( page );

	const add = secretRow.getByRole( 'button', { name: 'Add Secret key' } );

	await add.click();

	const field = secretRow.getByLabel( 'Secret key' );

	await expect( field ).toBeFocused();
	await expect( field ).toHaveAttribute( 'type', 'password' );
	await expectAdminA11y( page );

	// A publishable key is refused by the server before Stripe is asked, and
	// the refusal is shown in the row, not swallowed.
	await field.fill( 'pk_test_51AbCdEfGhIjKlMnOpQrStUvWx' );
	await page.keyboard.press( 'Enter' );
	await expect(
		secretRow.getByText( /That is a publishable key/ )
	).toBeVisible();
	await expect( secretRow ).toContainText( 'Needed to create invoices' );

	// Escape closes the field and hands focus back to the button that opened it.
	await field.press( 'Escape' );
	await expect( section.locator( 'input[type="password"]' ) ).toHaveCount(
		0
	);
	await expect( add ).toBeFocused();
} );

test( 'an organization is given invoice terms and they are read back', async ( {
	page,
} ) => {
	wpPluginFile( 'tests/e2e/seed-organizations.php' );

	await signInToAdmin( page );
	await page.goto( ORGANIZATIONS );

	const row = page
		.locator( '.dataviews-view-table tbody tr' )
		.filter( { hasText: 'ZEPHYR OUTDOOR CO' } )
		.first();
	const openTerms = async (): Promise< void > => {
		await row.getByRole( 'button', { name: 'Actions' } ).click();
		await page.getByRole( 'menuitem', { name: 'Billing terms' } ).click();
	};

	await openTerms();

	const modal = page.getByRole( 'dialog' );
	const invoice = modal.getByRole( 'radio', { name: /^Invoice:/ } );
	const prepay = modal.getByRole( 'radio', { name: /^Prepay:/ } );

	// The modal reads the terms before offering to change them.
	await expect( prepay ).toBeChecked();
	await expectModalA11y( page );

	await invoice.check();
	await modal.getByLabel( 'Days to pay an invoice' ).fill( '14' );
	await modal.getByRole( 'button', { name: 'Save terms' } ).click();
	await expect( modal ).toBeHidden();

	// Read back from the server, not from the modal's own state.
	await openTerms();
	await expect( invoice ).toBeChecked();
	await expect( modal.getByLabel( 'Days to pay an invoice' ) ).toHaveValue(
		'14'
	);

	// Put the fixture back, so the spec can run twice against one site.
	await prepay.check();
	await modal.getByRole( 'button', { name: 'Save terms' } ).click();
	await expect( modal ).toBeHidden();
} );

test( 'a campaign waiting for payment is released from the keyboard', async ( {
	page,
} ) => {
	const campaignId = wpPluginFile(
		'tests/e2e/seed-held-campaign.php'
	).trim();

	expect( campaignId, 'The fixture campaign was not held.' ).not.toBe( '0' );

	await signInToAdmin( page );
	await page.goto(
		`/wp-admin/admin.php?page=aggr-review&campaign=${ campaignId }`
	);

	const panel = page.locator( 'section[aria-labelledby="aggr-payment"]' );

	await expect(
		panel.getByRole( 'heading', { name: 'Awaiting payment' } )
	).toBeVisible();
	await expectAdminA11y( page );

	const release = panel.getByRole( 'button', { name: 'Release' } );

	// No reason, no release: the reason is what the audit log keeps.
	await expect( release ).toBeDisabled();

	await panel.getByLabel( 'Release for' ).focus();
	await panel.getByLabel( 'Release for' ).selectOption( '7' );
	await panel.getByLabel( 'Reason', { exact: true } ).focus();
	await page.keyboard.type( 'Paid by bank transfer.' );
	await page.keyboard.press( 'Tab' );
	await expect( release ).toBeFocused();
	await page.keyboard.press( 'Enter' );

	// The panel the server sends back says it is released, until when and why.
	await expect(
		panel.getByRole( 'heading', { name: 'Released without payment' } )
	).toBeVisible();
	await expect( panel.getByText( /^Until .+\./ ) ).toBeVisible();
	await expect(
		panel.getByText( 'Reason: Paid by bank transfer.' )
	).toBeVisible();
	await expect(
		panel.getByRole( 'button', { name: 'Change the release' } )
	).toBeVisible();
	await expectAdminA11y( page );
} );

test( 'a paid invoice offers a bounded credit or refund, and says when Stripe cannot take it', async ( {
	page,
} ) => {
	const invoiceId = wpPluginFile( 'tests/e2e/seed-paid-invoice.php' ).trim();

	expect( invoiceId, 'The fixture invoice was not recorded paid.' ).not.toBe(
		'0'
	);

	await signInToAdmin( page );
	await page.goto( BILLING );

	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Billing' } )
	).toBeVisible();

	const row = page.getByRole( 'row', { name: /E2E-0001/ } );

	await expect( row ).toBeVisible();
	await expect(
		row.getByText( 'Paid', { exact: true } ).last()
	).toBeVisible();
	// The invoice is Stripe's page, and the link says it leaves the site.
	await expect(
		row.getByRole( 'link', { name: /E2E-0001.*opens Stripe/ } )
	).toHaveAttribute( 'href', 'https://invoice.stripe.com/i/e2e' );
	await expectAdminA11y( page );

	// Found by its number, and one press from its campaign.
	await page.getByRole( 'searchbox' ).fill( 'nobody has this' );
	await expect( page.getByText( /^No invoices match/ ) ).toBeVisible();
	await page.getByRole( 'searchbox' ).fill( 'e2e-0001' );
	await expect( row ).toBeVisible();
	await expect(
		row.locator( 'a[href*="page=aggr-review"]' )
	).toHaveAttribute( 'href', /[?&]campaign=\d+/ );

	const open = row.getByRole( 'button', { name: 'Credit or refund' } );

	await open.click();

	const dialog = page.getByRole( 'dialog' );
	const give = dialog.getByRole( 'button', { name: /^Credit / } );

	await expect( dialog ).toBeVisible();
	await expectModalA11y( page );

	// More than was paid is refused before anything is sent, and the help
	// text says what the ceiling is.
	await dialog.getByLabel( 'Amount (USD)' ).fill( '450.01' );
	await dialog.getByLabel( 'Reason' ).fill( 'Ran two days short.' );
	await expect(
		dialog.getByText( /no more than 450\.00 USD/ )
	).toBeVisible();
	await expect( give ).toBeDisabled();

	// Everything that is left, filled in rather than sent.
	await dialog.getByRole( 'button', { name: 'All of it' } ).click();
	await expect( dialog.getByLabel( 'Amount (USD)' ) ).toHaveValue( '450.00' );
	await expect(
		dialog.getByRole( 'button', { name: 'Credit 450.00 USD' } )
	).toBeEnabled();

	// A valid amount names itself on the button that moves it.
	await dialog.getByLabel( 'Amount (USD)' ).fill( '100' );
	await expect(
		dialog.getByRole( 'button', { name: 'Credit 100.00 USD' } )
	).toBeEnabled();

	// This site has no Stripe keys: the server refuses, the dialog stays
	// open with the reason, and nothing is recorded as given.
	await dialog.getByRole( 'button', { name: 'Credit 100.00 USD' } ).click();
	await expect(
		dialog
			.getByRole( 'alert' )
			.or( dialog.locator( '.components-notice.is-error' ) )
			.first()
	).toBeVisible();
	await expect( dialog ).toBeVisible();

	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeHidden();
	await expect( open ).toBeFocused();
} );

test( 'an overdue invoice says so and is written off only with a reason', async ( {
	page,
} ) => {
	const invoiceId = wpPluginFile(
		'tests/e2e/seed-overdue-invoice.php'
	).trim();

	expect( invoiceId, 'The fixture invoice was not recorded open.' ).not.toBe(
		'0'
	);

	await signInToAdmin( page );
	await page.goto( BILLING );

	const row = page.getByRole( 'row', { name: /E2E-0002/ } );

	await expect( row ).toBeVisible();
	// Past its due date and unpaid: the state says overdue in words.
	await expect(
		row.getByText( 'Overdue', { exact: true } ).last()
	).toBeVisible();

	await row.getByRole( 'button', { name: 'Write off' } ).click();

	const dialog = page.getByRole( 'dialog' );
	const confirm = dialog.getByRole( 'button', {
		name: 'Write off 450.00 USD',
	} );

	await expect( dialog ).toBeVisible();
	await expect(
		dialog.getByText( /stops asking the advertiser for 450\.00 USD/ )
	).toBeVisible();
	await expectModalA11y( page );

	// Nothing is sent without a reason.
	await expect( confirm ).toBeDisabled();
	await dialog.getByLabel( 'Reason' ).fill( '   ' );
	await expect( confirm ).toBeDisabled();
	await dialog
		.getByLabel( 'Reason' )
		.fill( 'Advertiser closed; no reply in 60 days.' );
	await expect( confirm ).toBeEnabled();

	// This site has no Stripe keys: the server refuses, the dialog stays
	// open with the reason, and the invoice is still open.
	await confirm.click();
	await expect(
		dialog
			.getByRole( 'alert' )
			.or( dialog.locator( '.components-notice.is-error' ) )
			.first()
	).toBeVisible();
	await expect( dialog ).toBeVisible();

	await page.keyboard.press( 'Escape' );
	await expect( dialog ).toBeHidden();
	await expect(
		row.getByText( 'Overdue', { exact: true } ).last()
	).toBeVisible();
} );
