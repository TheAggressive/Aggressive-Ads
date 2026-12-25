<?php
/**
 * What the sales dashboard's figures mean, from the sums its reads return.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Turns ledger, order and prepaid-code sums into the dashboard's figures.
 *
 * Every figure is one source read one way, so each can be checked against the
 * screen that owns it (docs/platform-sales-dashboard.md):
 *
 * - **Sold**: orders recorded at approval (sales and package upgrades, less
 *   downgrades), plus campaigns paid directly with a prepaid code. Nothing
 *   void counts.
 * - **Paid directly**: the prepaid-code part of Sold, which never reaches
 *   Stripe and so never appears in the columns after it.
 * - **Invoiced**, **Collected**, **Refunded**, **Credited** and **Written
 *   off**: the ledger's `billed`, `cash_provider`, `refunds_paid`,
 *   `credits_issued` and `write_off` accounts. `billed` is a credit account,
 *   so it is negated; `cash_provider` is payments less refunds.
 *
 * Amounts in different currencies are never added together.
 *
 * @phpstan-import-type Period from Sales_Periods
 * @phpstan-type Month array{key: string, currency: string, sold: int, paid_directly: int, invoiced: int, collected: int, refunded: int, credited: int, written_off: int}
 * @phpstan-type Ledger_Sum array{account: string, currency: string, bucket: int, sum: int}
 * @phpstan-type Order_Sum array{currency: string, bucket: int, sold: int, credited: int}
 * @phpstan-type Prepaid_Sum array{currency: string, bucket: int, amount: int}
 * @phpstan-type Seller array{id: int, currency: string, sold: int, credited: int, campaigns: int}
 */
final class Sales_Figures {

	/** Ledger account behind each column it supplies, and its sign. */
	private const LEDGER_COLUMNS = array(
		Ledger_Account::BILLED         => array( 'invoiced', -1 ),
		Ledger_Account::CASH_PROVIDER  => array( 'collected', 1 ),
		Ledger_Account::REFUNDS_PAID   => array( 'refunded', 1 ),
		Ledger_Account::CREDITS_ISSUED => array( 'credited', 1 ),
		Ledger_Account::WRITE_OFF      => array( 'written_off', 1 ),
	);

	/**
	 * The ledger accounts the monthly figures read.
	 *
	 * @return list<string>
	 */
	public static function ledger_accounts(): array {
		return array_keys( self::LEDGER_COLUMNS );
	}

	/**
	 * One row per month and currency, newest month first.
	 *
	 * A currency with any figure in the span gets a row in every month, zeros
	 * included, so a quiet month reads as a quiet month rather than a gap.
	 *
	 * @param array<int, mixed> $periods Newest first.
	 * @param array<int, mixed> $ledger  Ledger sums by account, currency and period index.
	 * @param array<int, mixed> $orders  Order sums by currency and period index.
	 * @param array<int, mixed> $prepaid Prepaid-code sums by currency and period index.
	 * @phpstan-param list<Period> $periods
	 * @phpstan-param list<Ledger_Sum> $ledger
	 * @phpstan-param list<Order_Sum> $orders
	 * @phpstan-param list<Prepaid_Sum> $prepaid
	 * @return list<Month>
	 */
	public static function monthly( array $periods, array $ledger, array $orders, array $prepaid ): array {
		$cells = array();

		foreach ( $ledger as $sum ) {
			if ( ! isset( self::LEDGER_COLUMNS[ $sum['account'] ] ) ) {
				continue;
			}

			[ $column, $sign ] = self::LEDGER_COLUMNS[ $sum['account'] ];

			$cells[ $sum['currency'] ][ $sum['bucket'] ][ $column ] = ( $cells[ $sum['currency'] ][ $sum['bucket'] ][ $column ] ?? 0 ) + ( $sign * $sum['sum'] );
		}

		foreach ( $orders as $sum ) {
			$cells[ $sum['currency'] ][ $sum['bucket'] ]['sold'] = ( $cells[ $sum['currency'] ][ $sum['bucket'] ]['sold'] ?? 0 ) + $sum['sold'] - $sum['credited'];
		}

		foreach ( $prepaid as $sum ) {
			$cell = $cells[ $sum['currency'] ][ $sum['bucket'] ] ?? array();

			$cell['sold']          = ( $cell['sold'] ?? 0 ) + $sum['amount'];
			$cell['paid_directly'] = ( $cell['paid_directly'] ?? 0 ) + $sum['amount'];

			$cells[ $sum['currency'] ][ $sum['bucket'] ] = $cell;
		}

		ksort( $cells );

		$rows = array();

		foreach ( $periods as $index => $period ) {
			foreach ( $cells as $currency => $buckets ) {
				$cell   = $buckets[ $index ] ?? array();
				$rows[] = array(
					'key'           => $period['key'],
					'currency'      => (string) $currency,
					'sold'          => $cell['sold'] ?? 0,
					'paid_directly' => $cell['paid_directly'] ?? 0,
					'invoiced'      => $cell['invoiced'] ?? 0,
					'collected'     => $cell['collected'] ?? 0,
					'refunded'      => $cell['refunded'] ?? 0,
					'credited'      => $cell['credited'] ?? 0,
					'written_off'   => $cell['written_off'] ?? 0,
				);
			}
		}

		return $rows;
	}

	/**
	 * The biggest sellers of each currency, largest first.
	 *
	 * Something that sold nothing in the span is not a top seller, whatever
	 * else it did: an organization whose only order was a downgrade is not
	 * listed. Ties go to the lower id, so the same data always gives the same
	 * list.
	 *
	 * @param array<int, mixed> $rows  Sellers, any order.
	 * @param int               $limit Most per currency.
	 * @phpstan-param list<Seller> $rows
	 * @return list<Seller>
	 */
	public static function top( array $rows, int $limit ): array {
		usort(
			$rows,
			static fn ( array $a, array $b ): int => array( $a['currency'], $b['sold'], $a['id'] ) <=> array( $b['currency'], $a['sold'], $b['id'] )
		);

		$kept  = array();
		$count = array();

		foreach ( $rows as $row ) {
			if ( $row['sold'] <= 0 ) {
				continue;
			}

			$count[ $row['currency'] ] = ( $count[ $row['currency'] ] ?? 0 ) + 1;

			if ( $count[ $row['currency'] ] <= $limit ) {
				$kept[] = $row;
			}
		}

		return $kept;
	}
}
