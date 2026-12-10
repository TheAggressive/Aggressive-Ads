<?php
/**
 * Commercial eligibility, without WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Billing_Terms;
use Aggressive\Ads\Domain\Commercial_Standing as S;
use PHPUnit\Framework\TestCase;

/**
 * The standing from (terms, payment, override, billing switch, clock).
 */
final class CommercialStandingTest extends TestCase {

	private const NOW = 1_800_000_000;

	/**
	 * A stored row.
	 *
	 * @param string $state ELIGIBLE or HELD.
	 * @param string $basis Why.
	 * @param int    $until Override expiry; 0 for none.
	 * @return array{state: string, basis: string, override_until: int}
	 */
	private static function row( string $state, string $basis, int $until = 0 ): array {
		return array(
			'state'          => $state,
			'basis'          => $basis,
			'override_until' => $until,
		);
	}

	public function test_an_order_holds_only_an_unpaid_prepay_sale(): void {
		$this->assertSame(
			array(
				'state' => S::HELD,
				'basis' => S::BASIS_AWAITING_PAYMENT,
			),
			S::of_order( Billing_Terms::PREPAY, false )
		);
		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_PAID,
			),
			S::of_order( Billing_Terms::PREPAY, true )
		);
		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_INVOICE_TERMS,
			),
			S::of_order( Billing_Terms::INVOICE, false )
		);
		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_PAID,
			),
			S::of_order( Billing_Terms::INVOICE, true )
		);
	}

	public function test_billing_off_releases_everything_whatever_is_stored(): void {
		foreach ( array( null, self::row( S::HELD, S::BASIS_AWAITING_PAYMENT ) ) as $row ) {
			$this->assertSame(
				array(
					'state' => S::ELIGIBLE,
					'basis' => S::BASIS_BILLING_OFF,
				),
				S::effective( false, $row, true, self::NOW )
			);
		}
	}

	public function test_a_missing_row_holds_a_priced_campaign_and_releases_a_free_one(): void {
		$this->assertSame(
			array(
				'state' => S::HELD,
				'basis' => S::BASIS_UNRECORDED,
			),
			S::effective( true, null, true, self::NOW )
		);
		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_NOT_BILLED,
			),
			S::effective( true, null, false, self::NOW )
		);
	}

	public function test_a_stored_row_is_the_answer_until_an_override_applies(): void {
		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_GRANDFATHERED,
			),
			S::effective( true, self::row( S::ELIGIBLE, S::BASIS_GRANDFATHERED ), true, self::NOW )
		);
		$this->assertSame(
			array(
				'state' => S::HELD,
				'basis' => S::BASIS_AWAITING_PAYMENT,
			),
			S::effective( true, self::row( S::HELD, S::BASIS_AWAITING_PAYMENT ), true, self::NOW )
		);
	}

	public function test_an_override_releases_until_it_expires_by_itself(): void {
		$held = static fn ( int $until ): array => self::row( S::HELD, S::BASIS_AWAITING_PAYMENT, $until );

		$this->assertSame(
			array(
				'state' => S::ELIGIBLE,
				'basis' => S::BASIS_OVERRIDE,
			),
			S::effective( true, $held( self::NOW + 1 ), true, self::NOW )
		);
		$this->assertSame(
			array(
				'state' => S::HELD,
				'basis' => S::BASIS_AWAITING_PAYMENT,
			),
			S::effective( true, $held( self::NOW ), true, self::NOW ),
			'An override still applied at the moment it expired.'
		);
		$this->assertSame(
			array(
				'state' => S::HELD,
				'basis' => S::BASIS_AWAITING_PAYMENT,
			),
			S::effective( true, $held( self::NOW - 1 ), true, self::NOW )
		);
	}

	public function test_an_override_needs_a_near_date_and_a_reason(): void {
		$max = self::NOW + S::MAX_OVERRIDE_DAYS * 86400;

		$this->assertSame( array(), S::override_problems( $max, 'Paid by cheque', self::NOW ) );
		$this->assertSame( array( 'until_out_of_range' ), S::override_problems( $max + 1, 'Paid by cheque', self::NOW ) );
		$this->assertSame( array( 'until_out_of_range' ), S::override_problems( self::NOW, 'Paid by cheque', self::NOW ) );
		$this->assertSame( array( 'reason_required' ), S::override_problems( $max, "  \n ", self::NOW ) );
		$this->assertSame( array( 'reason_too_long' ), S::override_problems( $max, str_repeat( 'é', S::MAX_REASON_LENGTH + 1 ), self::NOW ) );
	}
}
