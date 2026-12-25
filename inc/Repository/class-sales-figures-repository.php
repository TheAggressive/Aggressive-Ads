<?php
/**
 * Reads behind the sales dashboard. Nothing here writes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Line_Item_Rules;
use Aggressive\Ads\Domain\Sales_Figures;
use Aggressive\Ads\Domain\Sales_Periods;
use Aggressive\Ads\Install\Campaign_Code_Schema;
use Aggressive\Ads\Install\Schema;

/**
 * Sums from the tables billing, codes, renewals and delivery already own (#283).
 *
 * Nothing is projected or cached: every figure is read when the screen is, so
 * there is no copy to fall behind the ledger and no job to fail. Each method
 * returns null when its read failed, so the screen can say so rather than
 * show a zero that looks like a quiet month.
 *
 * Dates: ledger entries and orders store UTC `Y-m-d H:i:s`; a prepaid code
 * stores the Unix time staff said the money arrived. Periods are passed as
 * Unix ranges and turned into whichever the column holds.
 *
 * @phpstan-import-type Period from Sales_Periods
 * @phpstan-import-type Ledger_Sum from Sales_Figures
 * @phpstan-import-type Order_Sum from Sales_Figures
 * @phpstan-import-type Prepaid_Sum from Sales_Figures
 * @phpstan-import-type Seller from Sales_Figures
 * @phpstan-type Ending array{campaign_id: int, renewal_state: string, renewed: bool}
 * @phpstan-type Open_Shortfall array{state: string, goal: int, delivered: int, currency: string, total: int}
 */
final class Sales_Figures_Repository {

	/**
	 * Ledger sums per account, currency and period.
	 *
	 * @param array<int, mixed> $periods Newest first.
	 * @phpstan-param list<Period> $periods
	 * @return list<Ledger_Sum>|null
	 */
	public function ledger_by_period( array $periods ): ?array {
		global $wpdb;

		$accounts = Sales_Figures::ledger_accounts();
		$slots    = implode( ', ', array_fill( 0, count( $accounts ), '%s' ) );
		$bucket   = self::bucket( 'created_at', $periods, true );
		$span     = self::span( $periods, true );

		$rows = $this->rows(
			"SELECT account, currency, {$bucket['sql']} AS bucket, SUM(amount_minor) AS total
			FROM %i
			WHERE account IN ( {$slots} ) AND created_at >= %s AND created_at < %s
			GROUP BY account, currency, bucket",
			array_merge( $bucket['args'], array( $wpdb->prefix . Ledger_Repository::ENTRIES ), $accounts, $span )
		);

		return null === $rows ? null : array_map(
			static fn ( array $row ): array => array(
				'account'  => (string) $row['account'],
				'currency' => (string) $row['currency'],
				'bucket'   => (int) $row['bucket'],
				'sum'      => (int) $row['total'],
			),
			$rows
		);
	}

	/**
	 * Order sums per currency and period, void orders left out.
	 *
	 * `sold` is sales and package upgrades; `credited` is downgrades, which
	 * the caller takes off. Kept apart because the column is unsigned.
	 *
	 * @param array<int, mixed> $periods Newest first.
	 * @phpstan-param list<Period> $periods
	 * @return list<Order_Sum>|null
	 */
	public function orders_by_period( array $periods ): ?array {
		global $wpdb;

		$bucket = self::bucket( 'created_at', $periods, true );

		$rows = $this->rows(
			"SELECT currency, {$bucket['sql']} AS bucket,
				SUM(CASE WHEN kind = %s THEN 0 ELSE amount_minor END) AS sold,
				SUM(CASE WHEN kind = %s THEN amount_minor ELSE 0 END) AS credited
			FROM %i
			WHERE state <> %s AND created_at >= %s AND created_at < %s
			GROUP BY currency, bucket",
			array_merge(
				$bucket['args'],
				array( Order_Repository::KIND_CREDIT, Order_Repository::KIND_CREDIT, $wpdb->prefix . Order_Repository::TABLE, Order_Repository::VOID ),
				self::span( $periods, true )
			)
		);

		return null === $rows ? null : array_map(
			static fn ( array $row ): array => array(
				'currency' => (string) $row['currency'],
				'bucket'   => (int) $row['bucket'],
				'sold'     => (int) $row['sold'],
				'credited' => (int) $row['credited'],
			),
			$rows
		);
	}

	/**
	 * Campaigns paid for with a prepaid code, per currency and period.
	 *
	 * Counted by the use, so a lost code made again for the same payment is
	 * one sale and not two; dated by when staff said the money arrived.
	 *
	 * @param array<int, mixed> $periods Newest first.
	 * @phpstan-param list<Period> $periods
	 * @return list<Prepaid_Sum>|null
	 */
	public function prepaid_by_period( array $periods ): ?array {
		$bucket = self::bucket( 'c.paid_at', $periods, false );

		$rows = $this->rows(
			"SELECT u.currency AS currency, {$bucket['sql']} AS bucket, SUM(u.price_minor) AS amount
			FROM %i u
			INNER JOIN %i c ON c.id = u.code_id AND c.kind = %s
			WHERE u.state IN ( %s, %s ) AND c.paid_at >= %d AND c.paid_at < %d
			GROUP BY u.currency, bucket",
			array_merge( $bucket['args'], $this->prepaid_args(), self::span( $periods, false ) )
		);

		return null === $rows ? null : array_map(
			static fn ( array $row ): array => array(
				'currency' => (string) $row['currency'],
				'bucket'   => (int) $row['bucket'],
				'amount'   => (int) $row['amount'],
			),
			$rows
		);
	}

	/**
	 * What each organization sold in a span, orders and prepaid codes together.
	 *
	 * @param int $from Unix time, inclusive.
	 * @param int $to   Unix time, exclusive.
	 * @return list<Seller>|null
	 */
	public function sold_by_org( int $from, int $to ): ?array {
		return $this->sellers( 'o.org_id', '', array(), 'u.org_id', $from, $to );
	}

	/**
	 * What each package sold in a span, orders and prepaid codes together.
	 *
	 * A billed campaign's package is the one it has now, since a package
	 * change settles through its own orders on the same campaign. Id 0 is a
	 * campaign with no package, such as one sold through a proposal.
	 *
	 * @param int $from Unix time, inclusive.
	 * @param int $to   Unix time, exclusive.
	 * @return list<Seller>|null
	 */
	public function sold_by_package( int $from, int $to ): ?array {
		global $wpdb;

		return $this->sellers(
			'COALESCE(pm.meta_value, 0)',
			' LEFT JOIN %i pm ON pm.post_id = o.campaign_id AND pm.meta_key = %s',
			array( $wpdb->postmeta, Campaign_Repository::META_PACKAGE_ID ),
			'u.package_id',
			$from,
			$to
		);
	}

	/**
	 * What each listed campaign was sold for, whether billed or paid directly.
	 *
	 * @param array<int, int> $campaign_ids Campaigns.
	 * @return array<int, array{currency: string, sold: int}>|null Keyed by campaign; a campaign nobody paid for is absent.
	 */
	public function sold_by_campaign( array $campaign_ids ): ?array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $campaign_ids ) ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$slots  = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		$orders = $this->rows(
			"SELECT campaign_id, currency,
				SUM(CASE WHEN kind = %s THEN 0 ELSE amount_minor END) AS sold,
				SUM(CASE WHEN kind = %s THEN amount_minor ELSE 0 END) AS credited
			FROM %i
			WHERE state <> %s AND campaign_id IN ( {$slots} )
			GROUP BY campaign_id, currency",
			array_merge( array( Order_Repository::KIND_CREDIT, Order_Repository::KIND_CREDIT, $wpdb->prefix . Order_Repository::TABLE, Order_Repository::VOID ), $ids )
		);
		$paid   = $this->rows(
			"SELECT u.campaign_id AS campaign_id, u.currency AS currency, u.price_minor AS sold, 0 AS credited
			FROM %i u
			INNER JOIN %i c ON c.id = u.code_id AND c.kind = %s
			WHERE u.state IN ( %s, %s ) AND u.campaign_id IN ( {$slots} )",
			array_merge( $this->prepaid_args(), $ids )
		);

		if ( null === $orders || null === $paid ) {
			return null;
		}

		$sold = array();

		foreach ( array_merge( $orders, $paid ) as $row ) {
			$campaign = (int) $row['campaign_id'];

			// One currency per campaign: a change between currencies is never
			// settled by an order, so a second currency cannot appear.
			$sold[ $campaign ] = array(
				'currency' => (string) $row['currency'],
				'sold'     => ( $sold[ $campaign ]['sold'] ?? 0 ) + (int) $row['sold'] - (int) $row['credited'],
			);
		}

		return $sold;
	}

	/**
	 * Net money received through Stripe from each organization in a span.
	 *
	 * @param int $from Unix time, inclusive.
	 * @param int $to   Unix time, exclusive.
	 * @return array<int, array<string, int>>|null Organization → currency → amount.
	 */
	public function collected_by_org( int $from, int $to ): ?array {
		global $wpdb;

		return $this->by_org(
			'SELECT org_id, currency, SUM(amount_minor) AS total FROM %i WHERE account = %s AND created_at >= %s AND created_at < %s GROUP BY org_id, currency',
			array( $wpdb->prefix . Ledger_Repository::ENTRIES, Ledger_Account::CASH_PROVIDER, gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ) )
		);
	}

	/**
	 * Every organization's balance: positive is owed, negative is credit held.
	 *
	 * @return array<int, array<string, int>>|null Organization → currency → amount.
	 */
	public function balances(): ?array {
		global $wpdb;

		return $this->by_org(
			'SELECT org_id, currency, SUM(amount_minor) AS total FROM %i WHERE account = %s GROUP BY org_id, currency',
			array( $wpdb->prefix . Ledger_Repository::ENTRIES, Ledger_Account::RECEIVABLE )
		);
	}

	/**
	 * Open invoices past their due date.
	 *
	 * The same test as the Billing screen's *Overdue* filter.
	 *
	 * @param int $now Unix time.
	 */
	public function overdue_invoices( int $now ): ?int {
		global $wpdb;

		$rows = $this->rows(
			'SELECT COUNT(*) AS total FROM %i WHERE state = %s AND due_at < %s',
			array( $wpdb->prefix . Invoice_Repository::TABLE, Invoice_Repository::OPEN, gmdate( 'Y-m-d H:i:s', $now ) )
		);

		return null === $rows ? null : (int) ( $rows[0]['total'] ?? 0 );
	}

	/**
	 * Running campaigns whose flight ends in a span, with their renewal.
	 *
	 * The default line item's end, which is the campaign's, as the ending
	 * notice and the Opportunities screen read it. A make-good is left out:
	 * it is delivery owed, not something to renew.
	 *
	 * @param int $from Unix time, inclusive.
	 * @param int $to   Unix time, exclusive.
	 * @return list<Ending>|null
	 */
	public function ending( int $from, int $to ): ?array {
		global $wpdb;

		$rows = $this->rows(
			'SELECT li.campaign_id AS campaign_id, r.state AS renewal_state, r.renewal_campaign_id AS renewal_id
			FROM %i li
			INNER JOIN %i p ON p.ID = li.campaign_id AND p.post_type = %s AND p.post_status IN ( %s, %s )
			LEFT JOIN %i good ON good.post_id = li.campaign_id AND good.meta_key = %s
			LEFT JOIN %i r ON r.source_campaign_id = li.campaign_id
			WHERE li.status IN ( %s, %s ) AND li.default_key = 1 AND li.end_at_ts >= %d AND li.end_at_ts < %d AND good.meta_id IS NULL',
			array(
				$wpdb->prefix . Schema::LINE_ITEMS_TABLE,
				$wpdb->posts,
				Post_Types::CAMPAIGN,
				Post_Statuses::LIVE,
				Post_Statuses::PAUSED,
				$wpdb->postmeta,
				Make_Good_Repository::META_SOURCE,
				$wpdb->prefix . Renewal_Repository::TABLE,
				Line_Item_Rules::LIVE,
				Line_Item_Rules::PAUSED,
				$from,
				$to,
			)
		);

		return null === $rows ? null : array_map(
			static fn ( array $row ): array => array(
				'campaign_id'   => (int) $row['campaign_id'],
				'renewal_state' => (string) ( $row['renewal_state'] ?? '' ),
				'renewed'       => (int) ( $row['renewal_id'] ?? 0 ) > 0,
			),
			$rows
		);
	}

	/**
	 * Shortfalls not yet decided, with the invoice a credit would go against.
	 *
	 * The same invoice `Shortfall_Credits` credits: the campaign's open order's,
	 * while it is open or paid. `currency` is '' when there is none.
	 *
	 * @return list<Open_Shortfall>|null
	 */
	public function open_shortfalls(): ?array {
		global $wpdb;

		$rows = $this->rows(
			'SELECT s.state AS state, s.goal AS goal, s.delivered AS delivered, i.currency AS currency, i.total_minor AS total
			FROM %i s
			LEFT JOIN %i o ON o.open_campaign_id = s.campaign_id
			LEFT JOIN %i i ON i.order_id = o.id AND i.state IN ( %s, %s )
			WHERE s.state IN ( %s, %s )',
			array(
				$wpdb->prefix . Shortfall_Repository::TABLE,
				$wpdb->prefix . Order_Repository::TABLE,
				$wpdb->prefix . Invoice_Repository::TABLE,
				Invoice_Repository::OPEN,
				Invoice_Repository::PAID,
				Shortfall_Repository::AT_RISK,
				Shortfall_Repository::UNDERDELIVERED,
			)
		);

		return null === $rows ? null : array_map(
			static fn ( array $row ): array => array(
				'state'     => (string) $row['state'],
				'goal'      => (int) $row['goal'],
				'delivered' => (int) $row['delivered'],
				'currency'  => (string) ( $row['currency'] ?? '' ),
				'total'     => (int) ( $row['total'] ?? 0 ),
			),
			$rows
		);
	}

	/**
	 * Orders and prepaid uses grouped by one key, in a span.
	 *
	 * @param string            $order_key   Column of the order query to group by, a literal of this class.
	 * @param string            $order_join  A join the key needs, a literal of this class with placeholders only, or ''.
	 * @param array<int, mixed> $join_args   The join's values.
	 * @param string            $prepaid_key Column of the prepaid query to group by, a literal of this class.
	 * @param int               $from        Unix time, inclusive.
	 * @param int               $to          Unix time, exclusive.
	 * @return list<Seller>|null
	 */
	private function sellers( string $order_key, string $order_join, array $join_args, string $prepaid_key, int $from, int $to ): ?array {
		global $wpdb;

		$orders = $this->rows(
			"SELECT {$order_key} AS seller_id, o.currency AS currency,
				SUM(CASE WHEN o.kind = %s THEN 0 ELSE o.amount_minor END) AS sold,
				SUM(CASE WHEN o.kind = %s THEN o.amount_minor ELSE 0 END) AS credited,
				COUNT(DISTINCT CASE WHEN o.kind = %s THEN o.campaign_id END) AS campaigns
			FROM %i o{$order_join}
			WHERE o.state <> %s AND o.created_at >= %s AND o.created_at < %s
			GROUP BY {$order_key}, o.currency",
			array_merge(
				array( Order_Repository::KIND_CREDIT, Order_Repository::KIND_CREDIT, Order_Repository::KIND_SALE, $wpdb->prefix . Order_Repository::TABLE ),
				$join_args,
				array( Order_Repository::VOID, gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ) )
			)
		);
		$paid   = $this->rows(
			"SELECT {$prepaid_key} AS seller_id, u.currency AS currency, SUM(u.price_minor) AS sold, 0 AS credited, COUNT(DISTINCT u.campaign_id) AS campaigns
			FROM %i u
			INNER JOIN %i c ON c.id = u.code_id AND c.kind = %s
			WHERE u.state IN ( %s, %s ) AND c.paid_at >= %d AND c.paid_at < %d
			GROUP BY {$prepaid_key}, u.currency",
			array_merge( $this->prepaid_args(), array( $from, $to ) )
		);

		if ( null === $orders || null === $paid ) {
			return null;
		}

		$sellers = array();

		foreach ( array_merge( $orders, $paid ) as $row ) {
			$key = (int) $row['seller_id'] . '|' . (string) $row['currency'];

			$sellers[ $key ] = array(
				'id'        => (int) $row['seller_id'],
				'currency'  => (string) $row['currency'],
				'sold'      => ( $sellers[ $key ]['sold'] ?? 0 ) + (int) $row['sold'] - (int) $row['credited'],
				'credited'  => ( $sellers[ $key ]['credited'] ?? 0 ) + (int) $row['credited'],
				'campaigns' => ( $sellers[ $key ]['campaigns'] ?? 0 ) + (int) $row['campaigns'],
			);
		}

		return array_values( $sellers );
	}

	/**
	 * The tables and values every prepaid-use query starts with.
	 *
	 * @return list<string>
	 */
	private function prepaid_args(): array {
		global $wpdb;

		return array(
			$wpdb->prefix . Campaign_Code_Schema::USES_TABLE,
			$wpdb->prefix . Campaign_Code_Schema::CODES_TABLE,
			Campaign_Code_Rules::PREPAID,
			Campaign_Code_Rules::HELD,
			Campaign_Code_Rules::USED,
		);
	}

	/**
	 * Runs a query of this class and keys its rows by organization and currency.
	 *
	 * @param string            $sql  Literal SQL of this class, placeholders only.
	 * @param array<int, mixed> $args Its values.
	 * @return array<int, array<string, int>>|null
	 */
	private function by_org( string $sql, array $args ): ?array {
		$rows = $this->rows( $sql, $args );

		if ( null === $rows ) {
			return null;
		}

		$amounts = array();

		foreach ( $rows as $row ) {
			$amounts[ (int) $row['org_id'] ][ (string) $row['currency'] ] = (int) $row['total'];
		}

		return $amounts;
	}

	/**
	 * Which period a row falls in, as a `CASE` over the column.
	 *
	 * Periods are newest first and tile, so the first start the value is at
	 * or after is its period. A value before them all is outside the span,
	 * which the caller's `WHERE` already leaves out.
	 *
	 * @param string            $column   Column, a literal of this class.
	 * @param array<int, mixed> $periods  Newest first.
	 * @phpstan-param list<Period> $periods
	 * @param bool              $datetime Whether the column holds UTC `Y-m-d H:i:s` rather than Unix time.
	 * @return array{sql: string, args: list<int|string>}
	 */
	private static function bucket( string $column, array $periods, bool $datetime ): array {
		$sql  = 'CASE';
		$args = array();

		foreach ( $periods as $index => $period ) {
			$sql   .= $datetime ? " WHEN {$column} >= %s THEN %d" : " WHEN {$column} >= %d THEN %d";
			$args[] = $datetime ? gmdate( 'Y-m-d H:i:s', $period['from'] ) : $period['from'];
			$args[] = $index;
		}

		return array(
			'sql'  => $sql . ' END',
			'args' => $args,
		);
	}

	/**
	 * The whole span as the column's own values: start inclusive, end exclusive.
	 *
	 * @param array<int, mixed> $periods  Newest first.
	 * @phpstan-param list<Period> $periods
	 * @param bool              $datetime Whether the column holds UTC `Y-m-d H:i:s`.
	 * @return list<int|string>
	 */
	private static function span( array $periods, bool $datetime ): array {
		$from = $periods[ count( $periods ) - 1 ]['from'];
		$to   = $periods[0]['to'];

		return $datetime ? array( gmdate( 'Y-m-d H:i:s', $from ), gmdate( 'Y-m-d H:i:s', $to ) ) : array( $from, $to );
	}

	/**
	 * Runs one of this class's queries.
	 *
	 * @param string            $sql  Literal SQL of this class, placeholders only.
	 * @param array<int, mixed> $args Its values.
	 * @return list<array<string, mixed>>|null Null when the read failed.
	 */
	private function rows( string $sql, array $args ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Every caller passes a literal of this class holding placeholders only; money figures are read from the ledger, never from a cache of it.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		return array_values( $rows );
	}
}
