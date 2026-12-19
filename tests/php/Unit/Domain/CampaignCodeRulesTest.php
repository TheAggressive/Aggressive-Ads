<?php
/**
 * Discount code rules.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Campaign_Code_Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a code is worth, when it works, and which terms are refused.
 */
final class CampaignCodeRulesTest extends TestCase {

	private const NOW = 1_800_000_000;

	/**
	 * A 20 percent code open now, with some of it changed.
	 *
	 * @param array<string, mixed> $over Differences.
	 * @return array<string, mixed>
	 */
	private static function code( array $over = array() ): array {
		return $over + array(
			'id'           => 1,
			'kind'         => Campaign_Code_Rules::DISCOUNT,
			'code'         => 'SPRING20',
			'percent'      => 20,
			'amount_minor' => 0,
			'currency'     => '',
			'package_ids'  => array(),
			'first_only'   => false,
			'starts_at'    => self::NOW - 100,
			'ends_at'      => self::NOW + 100,
			'max_uses'     => 0,
			'max_per_org'  => 0,
			'org_id'       => 0,
			'payment_ref'  => '',
			'paid_at'      => 0,
			'note'         => '',
			'state'        => Campaign_Code_Rules::ACTIVE,
			'created_by'   => 1,
			'created_at'   => self::NOW - 100,
		);
	}

	/**
	 * What people type, and how it is stored.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function typed(): array {
		return array(
			'as printed'          => array( 'SPRING20', 'SPRING20' ),
			'any case and spaces' => array( " spring 20\n", 'SPRING20' ),
			'hyphens'             => array( 'spring-20', 'SPRING-20' ),
			'too short'           => array( 'ABC', '' ),
			'shortest'            => array( 'ABCD', 'ABCD' ),
			'longest'             => array( str_repeat( 'A', 40 ), str_repeat( 'A', 40 ) ),
			'too long'            => array( str_repeat( 'A', 41 ), '' ),
			'leading hyphen'      => array( '-ABCD', '' ),
			'punctuation'         => array( "ABCD'--", '' ),
			'not ASCII'           => array( 'ÜBER20', '' ),
		);
	}

	#[DataProvider( 'typed' )]
	public function test_a_typed_code_is_read_one_way( string $typed, string $stored ): void {
		$this->assertSame( $stored, Campaign_Code_Rules::normalize( $typed ) );
	}

	/**
	 * Codes, prices and what is left to pay.
	 *
	 * @return array<string, array{array<string, mixed>, int, string, int|null}>
	 */
	public static function prices(): array {
		$amount = array(
			'percent'      => 0,
			'amount_minor' => 2500,
			'currency'     => 'USD',
		);
		$paid   = array(
			'kind'        => Campaign_Code_Rules::PREPAID,
			'package_ids' => array( 7 ),
		) + $amount;

		return array(
			'a percentage'                 => array( array(), 45000, 'USD', 36000 ),
			'rounds to the advertiser'     => array( array( 'percent' => 10 ), 999, 'USD', 899 ),
			'a percentage of any currency' => array( array(), 50000, 'JPY', 40000 ),
			'the smallest percentage'      => array( array( 'percent' => 1 ), 50, 'USD', 49 ),
			'nothing left'                 => array( array( 'percent' => 99 ), 50, 'USD', null ),
			'an amount'                    => array( $amount, 45000, 'USD', 42500 ),
			'an amount, another currency'  => array( $amount, 45000, 'EUR', null ),
			'an amount equal to the price' => array( $amount, 2500, 'USD', null ),
			'an amount above the price'    => array( $amount, 2400, 'USD', null ),
			'one unit left'                => array( $amount, 2501, 'USD', 1 ),
			'a package it covers'          => array( array( 'package_ids' => array( 3, 7 ) ), 45000, 'USD', 36000 ),
			'a package it does not cover'  => array( array( 'package_ids' => array( 3 ) ), 45000, 'USD', null ),
			'a package with no price'      => array( array(), 0, 'USD', null ),
			'a code worth nothing'         => array( array( 'percent' => 0 ), 45000, 'USD', null ),
			'paid less than the price'     => array( $paid, 45000, 'USD', 2500 ),
			'paid exactly the price'       => array( $paid, 2500, 'USD', 2500 ),
			'paid more than today’s price' => array( $paid, 2400, 'USD', 2500 ),
			'paid for another package'     => array( array( 'package_ids' => array( 3 ) ) + $paid, 45000, 'USD', null ),
			'paid for no named package'    => array( array( 'package_ids' => array() ) + $paid, 45000, 'USD', null ),
			'paid in another currency'     => array( $paid, 45000, 'EUR', null ),
			'paid nothing'                 => array( array( 'amount_minor' => 0 ) + $paid, 45000, 'USD', null ),
		);
	}

	#[DataProvider( 'prices' )]
	public function test_the_price_with_a_code( array $over, int $list_minor, string $currency, ?int $price ): void {
		$this->assertSame( $price, Campaign_Code_Rules::price( self::code( $over ), 7, $list_minor, $currency ) );
	}

	public function test_a_code_is_open_on_its_first_and_last_second_and_not_outside(): void {
		$code = self::code();

		$this->assertFalse( Campaign_Code_Rules::is_open( $code, $code['starts_at'] - 1 ) );
		$this->assertTrue( Campaign_Code_Rules::is_open( $code, $code['starts_at'] ) );
		$this->assertTrue( Campaign_Code_Rules::is_open( $code, $code['ends_at'] ) );
		$this->assertFalse( Campaign_Code_Rules::is_open( $code, $code['ends_at'] + 1 ) );
		$this->assertFalse( Campaign_Code_Rules::is_open( self::code( array( 'state' => Campaign_Code_Rules::ENDED ) ), self::NOW ) );
	}

	public function test_a_first_campaign_code_is_worth_one_use_whatever_its_limit(): void {
		$this->assertSame( 3, Campaign_Code_Rules::org_limit( self::code( array( 'max_per_org' => 3 ) ) ) );
		$this->assertSame( 0, Campaign_Code_Rules::org_limit( self::code() ) );
		$this->assertSame(
			1,
			Campaign_Code_Rules::org_limit(
				self::code(
					array(
						'max_per_org' => 3,
						'first_only'  => true,
					)
				)
			)
		);
	}

	/**
	 * Terms, and the first one that is wrong.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function terms(): array {
		$amount = array(
			'percent'      => 0,
			'amount_minor' => 2500,
			'currency'     => 'USD',
		);

		return array(
			'a percentage'            => array( array(), '' ),
			'an amount'               => array( $amount, '' ),
			'no code'                 => array( array( 'code' => '' ), 'code' ),
			'neither'                 => array( array( 'percent' => 0 ), 'percent' ),
			'both'                    => array( array( 'percent' => 5 ) + $amount, 'percent' ),
			'99 percent'              => array( array( 'percent' => 99 ), '' ),
			'100 percent'             => array( array( 'percent' => 100 ), 'percent' ),
			'a negative percentage'   => array( array( 'percent' => -5 ), 'percent' ),
			'a negative amount'       => array( array( 'amount_minor' => -5 ) + $amount, 'amount_minor' ),
			'an amount of nothing'    => array( array( 'currency' => '' ) + $amount, 'amount_minor' ),
			'ends in the past'        => array(
				array(
					'starts_at' => 0,
					'ends_at'   => self::NOW,
				),
				'end_date',
			),
			'ends before it starts'   => array(
				array(
					'starts_at' => self::NOW + 200,
					'ends_at'   => self::NOW + 100,
				),
				'end_date',
			),
			'too many uses'           => array( array( 'max_uses' => Campaign_Code_Rules::MAX_USES + 1 ), 'max_uses' ),
			'negative uses'           => array( array( 'max_per_org' => -1 ), 'max_per_org' ),
			'too many packages'       => array( array( 'package_ids' => range( 1, Campaign_Code_Rules::MAX_PACKAGES + 1 ) ), 'package_ids' ),
			'a note that is too long' => array( array( 'note' => str_repeat( 'é', Campaign_Code_Rules::MAX_NOTE + 1 ) ), 'note' ),
		);
	}

	#[DataProvider( 'terms' )]
	public function test_the_first_wrong_term_is_named( array $over, string $field ): void {
		$this->assertSame( $field, Campaign_Code_Rules::problem( self::code( $over ), self::NOW ) );
	}

	/**
	 * Codes, uses and where they stand.
	 *
	 * @return array<string, array{array<string, mixed>, int, string}>
	 */
	public static function standings(): array {
		return array(
			'active'              => array( array( 'max_uses' => 5 ), 4, 'active' ),
			'used up'             => array( array( 'max_uses' => 5 ), 5, 'used_up' ),
			'no limit'            => array( array(), 5000, 'active' ),
			'not started'         => array( array( 'starts_at' => self::NOW + 1 ), 0, 'scheduled' ),
			'over'                => array( array( 'ends_at' => self::NOW - 1 ), 0, 'expired' ),
			'ended beats expired' => array(
				array(
					'state'   => Campaign_Code_Rules::ENDED,
					'ends_at' => self::NOW - 1,
				),
				0,
				'ended',
			),
		);
	}

	#[DataProvider( 'standings' )]
	public function test_where_a_code_stands( array $over, int $uses, string $standing ): void {
		$this->assertSame( $standing, Campaign_Code_Rules::standing( self::code( $over ), $uses, self::NOW ) );
	}

	/**
	 * Payments, and the first thing wrong with each.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function payments(): array {
		return array(
			'right'                => array( array(), '' ),
			'paid this second'     => array( array( 'paid_at' => self::NOW ), '' ),
			'longest reference'    => array( array( 'payment_ref' => str_repeat( 'é', 190 ) ), '' ),
			'longest note'         => array( array( 'note' => str_repeat( 'é', 500 ) ), '' ),
			'no package'           => array( array( 'package_id' => 0 ), 'package_id' ),
			'nothing paid'         => array( array( 'amount_minor' => 0 ), 'amount_minor' ),
			'less than nothing'    => array( array( 'amount_minor' => -1 ), 'amount_minor' ),
			'a package unpriced'   => array( array( 'currency' => '' ), 'amount_minor' ),
			'no reference'         => array( array( 'payment_ref' => '' ), 'payment_ref' ),
			'too long a reference' => array( array( 'payment_ref' => str_repeat( 'é', 191 ) ), 'payment_ref' ),
			'no day paid'          => array( array( 'paid_at' => 0 ), 'paid_on' ),
			'paid in the future'   => array( array( 'paid_at' => self::NOW + 1 ), 'paid_on' ),
			'over already'         => array( array( 'ends_at' => self::NOW ), 'end_date' ),
			'too long a note'      => array( array( 'note' => str_repeat( 'é', 501 ) ), 'note' ),
		);
	}

	#[DataProvider( 'payments' )]
	public function test_the_first_wrong_fact_about_a_payment_is_named( array $over, string $field ): void {
		$payment = $over + array(
			'package_id'   => 7,
			'amount_minor' => 45000,
			'currency'     => 'USD',
			'org_id'       => 0,
			'payment_ref'  => 'Check 1042',
			'paid_at'      => self::NOW - 100,
			'ends_at'      => self::NOW + 100,
			'note'         => '',
		);

		$this->assertSame( $field, Campaign_Code_Rules::payment_problem( $payment, self::NOW ) );
	}
}
