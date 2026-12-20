import { sameOriginUrl, sameOriginUrlWith, stripePageUrl } from '../navigate';

/**
 * The origin is read from jsdom rather than hardcoded, so these assert the
 * relationship between the target and the page rather than a literal host.
 */
describe( 'sameOriginUrl', () => {
	const origin = window.location.origin;

	it( 'resolves a relative path against this origin', () => {
		expect( sameOriginUrl( '/advertiser/campaigns/12/' ) ).toBe(
			`${ origin }/advertiser/campaigns/12/`
		);
	} );

	it( 'accepts an absolute URL on this origin', () => {
		expect( sameOriginUrl( `${ origin }/advertiser/` ) ).toBe(
			`${ origin }/advertiser/`
		);
	} );

	it( 'refuses a javascript: URL', () => {
		expect( sameOriginUrl( 'javascript:alert(1)' ) ).toBeNull();
	} );

	it( 'refuses a data: URL', () => {
		expect(
			sameOriginUrl( 'data:text/html,<script>alert(1)</script>' )
		).toBeNull();
	} );

	it( 'refuses another origin', () => {
		expect( sameOriginUrl( 'https://evil.test/steal' ) ).toBeNull();
	} );

	it( 'refuses a protocol-relative URL, which resolves off-origin', () => {
		expect( sameOriginUrl( '//evil.test/steal' ) ).toBeNull();
	} );
} );

describe( 'sameOriginUrlWith', () => {
	const origin = window.location.origin;

	it( 'adds the parameter and keeps the others', () => {
		expect(
			sameOriginUrlWith(
				'/wp-admin/admin.php?page=aggr-reports&days=7',
				'placement',
				12
			)
		).toBe(
			`${ origin }/wp-admin/admin.php?page=aggr-reports&days=7&placement=12`
		);
	} );

	it( 'replaces a value the address already had', () => {
		expect( sameOriginUrlWith( '/x?placement=1', 'placement', 2 ) ).toBe(
			`${ origin }/x?placement=2`
		);
	} );

	it( 'cannot be used to add a second parameter', () => {
		expect( sameOriginUrlWith( '/x', 'placement', '1&page=other' ) ).toBe(
			`${ origin }/x?placement=1%26page%3Dother`
		);
	} );

	it( 'refuses another origin and a script', () => {
		expect(
			sameOriginUrlWith( 'https://evil.test/', 'placement', 1 )
		).toBeNull();
		expect(
			sameOriginUrlWith( 'javascript:alert(1)', 'placement', 1 )
		).toBeNull();
	} );
} );

describe( 'stripePageUrl', () => {
	it( 'accepts an invoice page on Stripe', () => {
		expect(
			stripePageUrl( 'https://invoice.stripe.com/i/acct_1/test_x' )
		).toBe( 'https://invoice.stripe.com/i/acct_1/test_x' );
	} );

	it( 'refuses another host that merely contains stripe.com', () => {
		expect(
			stripePageUrl( 'https://stripe.com.attacker.example/pay' )
		).toBeNull();
		expect( stripePageUrl( 'https://notstripe.com/pay' ) ).toBeNull();
	} );

	it( 'refuses plain http and scripts', () => {
		expect( stripePageUrl( 'http://invoice.stripe.com/i/x' ) ).toBeNull();
		expect( stripePageUrl( 'javascript:alert(1)' ) ).toBeNull();
		expect( stripePageUrl( '' ) ).toBeNull();
	} );
} );
