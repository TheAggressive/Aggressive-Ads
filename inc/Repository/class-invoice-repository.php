<?php
/**
 * Persistence for invoices.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Billing_Schema;

/**
 * One invoice per order: what was asked of Stripe, and what Stripe answered.
 *
 * Every state change is guarded by the state it comes from, so two workers
 * on one invoice cannot both issue it, and a webhook arriving early cannot be
 * overwritten by a late worker.
 */
final class Invoice_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_invoices';

	/** Not yet issued in Stripe: queued, or part-way through. */
	public const PENDING = 'pending';

	/** Issued and awaiting payment. */
	public const OPEN = 'open';

	/** Paid in full. */
	public const PAID = 'paid';

	/** Marked uncollectible in Stripe. */
	public const UNCOLLECTIBLE = 'uncollectible';

	/** Voided in Stripe after it was issued. */
	public const VOID = 'void';

	/** Never issued: its order was voided first. */
	public const CANCELLED = 'cancelled';

	/** Columns every read returns. */
	private const COLUMNS = 'id, order_id, org_id, campaign_id, provider_invoice, provider_item, hosted_url, number, currency, total_minor, amount_due_minor, amount_paid_minor, due_at, state, attempts, key_generation, next_attempt_at, last_error_code, emailed_at';

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::invoices_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
		Schema_Integrity_Repository::require_shape( $this->table_name(), Billing_Schema::invoices_columns(), Billing_Schema::invoices_index_names() );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * Queues an order's invoice, unless it has one.
	 *
	 * @param int    $order_id    Order.
	 * @param int    $org_id      Organization.
	 * @param int    $campaign_id Campaign.
	 * @param string $currency    ISO 4217 code.
	 * @param int    $amount      Minor units.
	 * @return bool Whether one was queued now.
	 */
	public function queue( int $order_id, int $org_id, int $campaign_id, string $currency, int $amount ): bool {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique order key is the guard; a second approval finds the first invoice rather than erroring.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (order_id, org_id, campaign_id, currency, total_minor, amount_due_minor, state, next_attempt_at, created_at, updated_at) VALUES (%d, %d, %d, %s, %d, %d, %s, %s, %s, %s)',
				$this->table_name(),
				$order_id,
				$org_id,
				$campaign_id,
				$currency,
				$amount,
				$amount,
				self::PENDING,
				$now,
				$now,
				$now
			)
		);

		return 1 === (int) $written;
	}

	/**
	 * An invoice by id.
	 *
	 * @param int $id Invoice.
	 * @return array{id: int, order_id: int, org_id: int, campaign_id: int, provider_invoice: string, provider_item: string, hosted_url: string, number: string, currency: string, total_minor: int, amount_due_minor: int, amount_paid_minor: int, due_at: int, state: string, attempts: int, key_generation: int, next_attempt_at: int, last_error_code: string, emailed_at: int}|null
	 */
	public function find( int $id ): ?array {
		return $this->one( 'id', $id );
	}

	/**
	 * An order's invoice.
	 *
	 * @param int $order_id Order.
	 * @return array{id: int, order_id: int, org_id: int, campaign_id: int, provider_invoice: string, provider_item: string, hosted_url: string, number: string, currency: string, total_minor: int, amount_due_minor: int, amount_paid_minor: int, due_at: int, state: string, attempts: int, key_generation: int, next_attempt_at: int, last_error_code: string, emailed_at: int}|null
	 */
	public function for_order( int $order_id ): ?array {
		return $this->one( 'order_id', $order_id );
	}

	/**
	 * The invoice Stripe knows by an id.
	 *
	 * @param string $provider_invoice Stripe invoice id.
	 * @return int|null Invoice id, zero when absent, null on read failure.
	 */
	public function id_for_provider( string $provider_invoice ): ?int {
		global $wpdb;

		if ( '' === $provider_invoice ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read by the unique provider key.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE provider_invoice = %s', $this->table_name(), $provider_invoice ) );

		return '' === $wpdb->last_error ? (int) $id : null;
	}

	/**
	 * Serializes provider reads and local projections for an invoice.
	 *
	 * @param int $id Invoice.
	 */
	public function claim_projection_lock( int $id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site-scoped advisory lock for financial workers.
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', 'aggr_invoice_' . get_current_blog_id() . '_' . $id ) );
	}

	/**
	 * Releases the invoice projection lock.
	 *
	 * @param int $id Invoice.
	 */
	public function release_projection_lock( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases this connection's invoice lock.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'aggr_invoice_' . get_current_blog_id() . '_' . $id ) );
	}

	/**
	 * Records an invoice paid in full.
	 *
	 * @param int $id     Invoice.
	 * @param int $amount What Stripe says was paid.
	 * @return bool Whether this call moved it to paid.
	 */
	public function record_paid( int $id, int $amount ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: an open or uncollectible invoice becomes paid, once.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s, amount_paid_minor = %d, provider_updated_at = %d, updated_at = %s WHERE id = %d AND state IN (%s, %s)', $this->table_name(), self::PAID, $amount, time(), gmdate( 'Y-m-d H:i:s' ), $id, self::OPEN, self::UNCOLLECTIBLE ) );

		return 1 === (int) $written;
	}

	/**
	 * Orders with durable amounts and terms whose invoice enqueue was interrupted.
	 *
	 * @param int $limit Most orders to return.
	 * @return list<int>|null Null on read failure.
	 */
	public function missing_orders( int $limit ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-scoped order scan and unique invoice order key.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT o.id FROM %i o LEFT JOIN %i i ON i.order_id = o.id WHERE o.state = %s AND o.kind IN (%s, %s) AND i.id IS NULL ORDER BY o.id LIMIT %d', ( new Order_Repository() )->table_name(), $this->table_name(), Order_Repository::OPEN, Order_Repository::KIND_SALE, Order_Repository::KIND_CHARGE, max( 1, $limit ) ) );

		return '' === $wpdb->last_error ? array_values( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * Invoices waiting to be issued whose next attempt is due, soonest first.
	 *
	 * @param int $limit Most to return.
	 * @return list<int> Invoice ids.
	 */
	public function due( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A worker's batch, served by the state/next-attempt index.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE state = %s AND next_attempt_at <= %s ORDER BY next_attempt_at, id LIMIT %d', $this->table_name(), self::PENDING, gmdate( 'Y-m-d H:i:s' ), max( 1, $limit ) ) );

		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Issued invoices, including terminal projections that may need repair.
	 *
	 * @param int $after Last id already seen.
	 * @param int $limit Most to return.
	 * @return list<int>|null
	 */
	public function awaiting_payment( int $after, int $limit ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reconciliation's keyset page.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE state IN (%s, %s, %s, %s) AND id > %d ORDER BY id LIMIT %d', $this->table_name(), self::OPEN, self::UNCOLLECTIBLE, self::PAID, self::VOID, $after, max( 1, $limit ) ) );

		return '' === $wpdb->last_error ? array_values( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * Invoices Stripe has refused to issue at least once and that are still waiting.
	 *
	 * @return int
	 */
	public function count_failing(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count for the health check.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s AND attempts > 0', $this->table_name(), self::PENDING ) );
	}

	/**
	 * Records the Stripe draft or its line, once.
	 *
	 * @param int    $id    Invoice.
	 * @param string $field `provider_invoice` or `provider_item`.
	 * @param string $value Stripe's id.
	 * @return bool Whether it is recorded (now or already, as this value).
	 */
	public function record_step( int $id, string $field, string $value ): bool {
		global $wpdb;

		if ( ! in_array( $field, array( 'provider_invoice', 'provider_item' ), true ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Written only while empty, so a resumed run cannot replace the draft a first run made; the column name is from a closed list.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET %i = %s, updated_at = %s WHERE id = %d AND state = %s AND ( %i IS NULL OR %i = %s )', $this->table_name(), $field, $value, gmdate( 'Y-m-d H:i:s' ), $id, self::PENDING, $field, $field, '' ) );

		return ( $this->find( $id )[ $field ] ?? '' ) === $value;
	}

	/**
	 * Records an invoice Stripe has finalised.
	 *
	 * @param int                                                                                                  $id     Invoice.
	 * @param array{number: string, hosted_url: string, total: int, amount_due: int, due_at: int, updated_at: int} $issued What Stripe said: the total invoiced, and what is left to pay after any account credit Stripe applied.
	 * @return bool Whether this call moved it from pending to open.
	 */
	public function record_issued( int $id, array $issued ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded: only a pending invoice becomes open, once.
		$written = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, number = %s, hosted_url = %s, total_minor = %d, amount_due_minor = %d, due_at = %s, provider_updated_at = %d, last_error_code = %s, next_attempt_at = NULL, updated_at = %s WHERE id = %d AND state = %s',
				$this->table_name(),
				self::OPEN,
				$issued['number'],
				$issued['hosted_url'],
				$issued['total'],
				$issued['amount_due'],
				gmdate( 'Y-m-d H:i:s', $issued['due_at'] ),
				$issued['updated_at'],
				'',
				gmdate( 'Y-m-d H:i:s' ),
				$id,
				self::PENDING
			)
		);

		return 1 === (int) $written;
	}

	/**
	 * Records a failed attempt and when to try again.
	 *
	 * @param int    $id      Invoice.
	 * @param int    $next_at Unix seconds of the next attempt.
	 * @param string $code    The error code, never a message.
	 * @param bool   $rotate  Whether the next attempt needs new idempotency keys.
	 */
	public function record_failure( int $id, int $next_at, string $code, bool $rotate = false ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded retry bookkeeping.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = attempts + 1, key_generation = key_generation + %d, next_attempt_at = %s, last_error_code = %s, updated_at = %s WHERE id = %d AND state = %s', $this->table_name(), $rotate ? 1 : 0, gmdate( 'Y-m-d H:i:s', $next_at ), substr( $code, 0, 64 ), gmdate( 'Y-m-d H:i:s' ), $id, self::PENDING ) );
	}

	/**
	 * Moves an invoice to a new state from one it is in now.
	 *
	 * @param int                $id   Invoice.
	 * @param array<int, string> $from States it may be leaving.
	 * @param string             $to   State it enters.
	 * @return bool Whether this call moved it.
	 */
	public function transition( int $id, array $from, string $to ): bool {
		global $wpdb;

		$from = array_values( $from );

		if ( array() === $from ) {
			return false;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- State-guarded transition; the state placeholders are generated and every value is bound.
		$written = $wpdb->query( $wpdb->prepare( "UPDATE %i SET state = %s, next_attempt_at = NULL, updated_at = %s WHERE id = %d AND state IN ({$placeholders})", array_merge( array( $this->table_name(), $to, gmdate( 'Y-m-d H:i:s' ), $id ), $from ) ) );

		return 1 === (int) $written;
	}

	/**
	 * Records that Stripe emailed the invoice.
	 *
	 * @param int $id Invoice.
	 */
	public function record_emailed( int $id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One column on one row.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET emailed_at = %s WHERE id = %d', $this->table_name(), gmdate( 'Y-m-d H:i:s' ), $id ) );
	}

	/**
	 * One invoice by a unique column.
	 *
	 * @param string $column `id` or `order_id`.
	 * @param int    $value  Its value.
	 * @return array{id: int, order_id: int, org_id: int, campaign_id: int, provider_invoice: string, provider_item: string, hosted_url: string, number: string, currency: string, total_minor: int, amount_due_minor: int, amount_paid_minor: int, due_at: int, state: string, attempts: int, key_generation: int, next_attempt_at: int, last_error_code: string, emailed_at: int}|null
	 */
	private function one( string $column, int $value ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Read by a unique key; a worker deciding what to send Stripe must see the current row. The column list is a constant.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE %i = %d', $this->table_name(), $column, $value ), ARRAY_A );

		return is_array( $row ) ? self::hydrate( $row ) : null;
	}

	/**
	 * Invoices newest first, for the staff Billing screen, with each one's
	 * order kind (sale, or a package change's charge).
	 *
	 * @param int    $page        1-based page.
	 * @param int    $per_page    Rows per page.
	 * @param string $state       One state, or '' for all.
	 * @param int    $due_before  With a state, only invoices due before this
	 *                            Unix time; 0 for any due date.
	 * @param string $search      Text in the invoice number, the organization's
	 *                            name or the campaign's, or '' for all.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function page( int $page, int $per_page, string $state = '', int $due_before = 0, string $search = '' ): array {
		global $wpdb;

		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		$orders   = $wpdb->prefix . Order_Repository::TABLE;
		$columns  = implode( ', ', array_map( static fn ( string $column ): string => 'i.' . $column, explode( ', ', self::COLUMNS ) ) );
		$joins    = '';
		$where    = ' WHERE 1 = 1';
		$args     = array();
		$joined   = array();

		if ( '' !== $search ) {
			$joins  = ' LEFT JOIN %i org ON org.ID = i.org_id LEFT JOIN %i campaign ON campaign.ID = i.campaign_id';
			$joined = array( $wpdb->posts, $wpdb->posts );
			$titles = Post_Title::likes( $search );
			$where .= ' AND ( i.number LIKE %s OR org.post_title LIKE %s OR org.post_title LIKE %s OR campaign.post_title LIKE %s OR campaign.post_title LIKE %s )';
			array_push( $args, '%' . $wpdb->esc_like( $search ) . '%', ...$titles, ...$titles );
		}

		if ( '' !== $state ) {
			$where .= ' AND i.state = %s';
			$args[] = $state;

			if ( $due_before > 0 ) {
				$where .= ' AND i.due_at < %s';
				$args[] = gmdate( 'Y-m-d H:i:s', $due_before );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A staff list's count; the joins and conditions are each one of the fixed fragments above and its values are bound.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i i' . $joins . $where, $this->table_name(), ...$joined, ...$args ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The column list is built from a constant; the joins and conditions are each one of the fixed fragments above and its values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . $columns . ', o.kind AS order_kind FROM %i i LEFT JOIN %i o ON o.id = i.order_id' . $joins . $where . ' ORDER BY i.id DESC LIMIT %d OFFSET %d', $this->table_name(), $orders, ...array_merge( $joined, $args, array( $per_page, $offset ) ) ), ARRAY_A );

		return array(
			'rows'  => array_values(
				array_map(
					static fn ( array $row ): array => self::hydrate( $row ) + array( 'kind' => (string) ( $row['order_kind'] ?? Order_Repository::KIND_SALE ) ),
					is_array( $rows ) ? $rows : array()
				)
			),
			'total' => $total,
		);
	}

	/**
	 * One organization's issued invoices, newest first, for its billing page.
	 *
	 * Issued only: an invoice still being created has no number or page to
	 * show, and a cancelled one never reached Stripe.
	 *
	 * @param int $org_id Organization.
	 * @param int $limit  Most rows.
	 * @return list<array{id: int, order_id: int, org_id: int, campaign_id: int, provider_invoice: string, provider_item: string, hosted_url: string, number: string, currency: string, total_minor: int, amount_due_minor: int, amount_paid_minor: int, due_at: int, state: string, attempts: int, key_generation: int, next_attempt_at: int, last_error_code: string, emailed_at: int}>
	 */
	public function for_org( int $org_id, int $limit ): array {
		global $wpdb;

		if ( $org_id <= 0 ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- One organization's rows on its (org_id, id) key; the column list is a constant.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::COLUMNS . ' FROM %i WHERE org_id = %d AND state IN (%s, %s, %s, %s) ORDER BY id DESC LIMIT %d', $this->table_name(), $org_id, self::OPEN, self::PAID, self::UNCOLLECTIBLE, self::VOID, max( 1, $limit ) ), ARRAY_A );

		return array_values( array_map( static fn ( array $row ): array => self::hydrate( $row ), is_array( $rows ) ? $rows : array() ) );
	}

	/**
	 * Whether any invoice exists, so a site that turned billing off can still
	 * reach the invoices it issued.
	 */
	public function any(): bool {
		global $wpdb;

		$table = $this->table_name();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema introspection: a site that never turned billing on has no table.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row by primary key order.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i LIMIT 1', $this->table_name() ) );
	}

	/**
	 * A stored row as the repository returns it.
	 *
	 * @param array<string, mixed> $row Columns.
	 * @return array{id: int, order_id: int, org_id: int, campaign_id: int, provider_invoice: string, provider_item: string, hosted_url: string, number: string, currency: string, total_minor: int, amount_due_minor: int, amount_paid_minor: int, due_at: int, state: string, attempts: int, key_generation: int, next_attempt_at: int, last_error_code: string, emailed_at: int}
	 */
	private static function hydrate( array $row ): array {
		$time = static fn ( mixed $value ): int => is_string( $value ) && '' !== $value ? (int) strtotime( $value . ' UTC' ) : 0;

		return array(
			'id'                => (int) $row['id'],
			'order_id'          => (int) $row['order_id'],
			'org_id'            => (int) $row['org_id'],
			'campaign_id'       => (int) $row['campaign_id'],
			'provider_invoice'  => (string) $row['provider_invoice'],
			'provider_item'     => (string) $row['provider_item'],
			'hosted_url'        => (string) $row['hosted_url'],
			'number'            => (string) $row['number'],
			'currency'          => (string) $row['currency'],
			'total_minor'       => (int) $row['total_minor'],
			'amount_due_minor'  => (int) $row['amount_due_minor'],
			'amount_paid_minor' => (int) $row['amount_paid_minor'],
			'due_at'            => $time( $row['due_at'] ),
			'state'             => (string) $row['state'],
			'attempts'          => (int) $row['attempts'],
			'key_generation'    => (int) $row['key_generation'],
			'next_attempt_at'   => $time( $row['next_attempt_at'] ),
			'last_error_code'   => (string) $row['last_error_code'],
			'emailed_at'        => $time( $row['emailed_at'] ),
		);
	}
}
