<?php
/**
 * Billing terms, without WordPress.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Billing_Terms;
use PHPUnit\Framework\TestCase;

/**
 * Prepay has no net days; invoice terms are 1 to 90.
 */
final class BillingTermsTest extends TestCase {

	public function test_valid_terms_are_accepted(): void {
		$this->assertSame( array(), Billing_Terms::problems( Billing_Terms::PREPAY, 0 ) );
		$this->assertSame( array(), Billing_Terms::problems( Billing_Terms::INVOICE, 1 ) );
		$this->assertSame( array(), Billing_Terms::problems( Billing_Terms::INVOICE, Billing_Terms::MAX_NET_DAYS ) );
	}

	public function test_invalid_terms_are_named(): void {
		$this->assertSame( array( 'unknown_terms' ), Billing_Terms::problems( 'card', 0 ) );
		$this->assertSame( array( 'prepay_has_no_net_days' ), Billing_Terms::problems( Billing_Terms::PREPAY, 30 ) );
		$this->assertSame( array( 'net_days_out_of_range' ), Billing_Terms::problems( Billing_Terms::INVOICE, 0 ) );
		$this->assertSame( array( 'net_days_out_of_range' ), Billing_Terms::problems( Billing_Terms::INVOICE, Billing_Terms::MAX_NET_DAYS + 1 ) );
	}
}
