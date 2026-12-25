<?php
/**
 * What each dashboard figure is made of, and which sellers are top.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Sales_Figures;
use PHPUnit\Framework\TestCase;

/**
 * Each column reads one source one way. A sign or a source mixed up here
 * would show a publisher money they never took, or hide money they did.
 */
final class SalesFiguresTest extends TestCase {

	private const PERIODS = array(
		array(
			'key'  => '2027-02',
			'from' => 2,
			'to'   => 3,
		),
		array(
			'key'  => '2027-01',
			'from' => 1,
			'to'   => 2,
		),
	);

	public function test_each_column_reads_its_own_account_with_its_own_sign(): void {
		$ledger = array(
			self::sum( Ledger_Account::BILLED, 'USD', 0, -50000 ),
			self::sum( Ledger_Account::CASH_PROVIDER, 'USD', 0, 30000 ),
			self::sum( Ledger_Account::REFUNDS_PAID, 'USD', 0, 1000 ),
			self::sum( Ledger_Account::CREDITS_ISSUED, 'USD', 0, 2000 ),
			self::sum( Ledger_Account::WRITE_OFF, 'USD', 0, 4000 ),
			// Receivable is a balance, not a month's figure; it is never a column.
			self::sum( Ledger_Account::RECEIVABLE, 'USD', 0, 99999 ),
		);
		$orders = array(
			array(
				'currency' => 'USD',
				'bucket'   => 0,
				'sold'     => 60000,
				'credited' => 5000,
			),
		);

		$rows = Sales_Figures::monthly( self::PERIODS, $ledger, $orders, array() );

		$this->assertSame(
			array(
				'key'           => '2027-02',
				'currency'      => 'USD',
				'sold'          => 55000,
				'paid_directly' => 0,
				'invoiced'      => 50000,
				'collected'     => 30000,
				'refunded'      => 1000,
				'credited'      => 2000,
				'written_off'   => 4000,
			),
			$rows[0]
		);
	}

	public function test_a_prepaid_sale_is_sold_and_paid_directly_but_never_invoiced(): void {
		$rows = Sales_Figures::monthly(
			self::PERIODS,
			array(),
			array(),
			array(
				array(
					'currency' => 'USD',
					'bucket'   => 1,
					'amount'   => 45000,
				),
			)
		);

		$this->assertSame( 45000, $rows[1]['sold'] );
		$this->assertSame( 45000, $rows[1]['paid_directly'] );
		$this->assertSame( 0, $rows[1]['invoiced'] );
		$this->assertSame( 0, $rows[1]['collected'] );
	}

	public function test_currencies_are_never_added_and_each_gets_every_month(): void {
		$rows = Sales_Figures::monthly(
			self::PERIODS,
			array( self::sum( Ledger_Account::CASH_PROVIDER, 'USD', 1, 100 ) ),
			array(
				array(
					'currency' => 'JPY',
					'bucket'   => 0,
					'sold'     => 50000,
					'credited' => 0,
				),
			),
			array()
		);

		$this->assertSame(
			array( '2027-02 JPY', '2027-02 USD', '2027-01 JPY', '2027-01 USD' ),
			array_map( static fn ( array $row ): string => $row['key'] . ' ' . $row['currency'], $rows )
		);
		$this->assertSame( array( 50000, 0, 0, 0 ), array_column( $rows, 'sold' ) );
		$this->assertSame( array( 0, 0, 0, 100 ), array_column( $rows, 'collected' ) );
	}

	public function test_nothing_happened_is_no_rows(): void {
		$this->assertSame( array(), Sales_Figures::monthly( self::PERIODS, array(), array(), array() ) );
	}

	public function test_the_top_sellers_are_per_currency_largest_first_and_only_ones_that_sold(): void {
		$sellers = array(
			self::seller( 4, 'USD', 100 ),
			self::seller( 2, 'USD', 300 ),
			self::seller( 3, 'USD', 300 ),
			self::seller( 5, 'USD', 0 ),
			self::seller( 6, 'USD', -200 ),
			self::seller( 1, 'EUR', 50 ),
			self::seller( 7, 'USD', 200 ),
		);

		$top = Sales_Figures::top( $sellers, 3 );

		$this->assertSame(
			array( 'EUR 1', 'USD 2', 'USD 3', 'USD 7' ),
			array_map( static fn ( array $row ): string => $row['currency'] . ' ' . $row['id'], $top ),
			'Ties go to the lower id; the limit is per currency.'
		);

		$this->assertSame(
			array( 'EUR 1', 'USD 2', 'USD 3', 'USD 7', 'USD 4' ),
			array_map( static fn ( array $row ): string => $row['currency'] . ' ' . $row['id'], Sales_Figures::top( $sellers, 10 ) ),
			'A seller of nothing, or of less than nothing after credits, is never a top seller.'
		);
	}

	/**
	 * One ledger sum.
	 *
	 * @param string $account  Account.
	 * @param string $currency Currency.
	 * @param int    $bucket   Period index.
	 * @param int    $sum      Signed sum.
	 * @return array{account: string, currency: string, bucket: int, sum: int}
	 */
	private static function sum( string $account, string $currency, int $bucket, int $sum ): array {
		return array(
			'account'  => $account,
			'currency' => $currency,
			'bucket'   => $bucket,
			'sum'      => $sum,
		);
	}

	/**
	 * One seller.
	 *
	 * @param int    $id       Id.
	 * @param string $currency Currency.
	 * @param int    $sold     Sold.
	 * @return array{id: int, currency: string, sold: int, credited: int, campaigns: int}
	 */
	private static function seller( int $id, string $currency, int $sold ): array {
		return array(
			'id'        => $id,
			'currency'  => $currency,
			'sold'      => $sold,
			'credited'  => 0,
			'campaigns' => 1,
		);
	}
}
