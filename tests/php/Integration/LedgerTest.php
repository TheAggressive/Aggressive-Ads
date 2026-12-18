<?php
/**
 * The commercial ledger against real MySQL.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Integration;

use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Install\Ledger_Schema;
use Aggressive\Ads\Install\Schema;
use Aggressive\Ads\Plugin;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use Aggressive\Ads\Workflow\Ledger;
use ReflectionClass;
use WP_Error;
use WP_UnitTestCase;

/**
 * Posted once, balanced, never changed.
 */
final class LedgerTest extends WP_UnitTestCase {

	/**
	 * The writer under test, from the production container.
	 *
	 * @var Ledger
	 */
	private Ledger $ledger;

	/**
	 * Ledger persistence.
	 *
	 * @var Ledger_Repository
	 */
	private Ledger_Repository $rows;

	/** Services and tables. */
	public function set_up(): void {
		parent::set_up();

		$container    = Plugin::instance()->container();
		$this->ledger = $container->get( Ledger::class );
		$this->rows   = $container->get( Ledger_Repository::class );

		$this->rows->install_tables();
	}

	/**
	 * Sorted column names of a live table.
	 *
	 * @param string $table Prefixed table.
	 * @return array<int, string>
	 */
	private function live_columns( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$columns = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );

		sort( $columns );

		return $columns;
	}

	/**
	 * Index names of a live table, in the order MySQL reports them.
	 *
	 * @param string $table Prefixed table.
	 * @return array<int, string>
	 */
	private function live_indexes( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration schema assertion.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );

		return array_values( array_unique( array_column( is_array( $rows ) ? $rows : array(), 'Key_name' ) ) );
	}

	/**
	 * Rows in one ledger table.
	 *
	 * @param string $table Prefixed table.
	 */
	private function rows_in( string $table ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Integration assertion.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}

	public function test_the_tables_match_their_definition(): void {
		foreach (
			array(
				array( $this->rows->transactions_table(), Ledger_Schema::transactions_columns(), Ledger_Schema::transactions_index_names() ),
				array( $this->rows->entries_table(), Ledger_Schema::entries_columns(), Ledger_Schema::entries_index_names() ),
			) as [ $table, $columns, $indexes ]
		) {
			sort( $columns );

			$this->assertSame( $columns, $this->live_columns( $table ) );
			$this->assertSame( $indexes, $this->live_indexes( $table ) );
		}

		$this->assertGreaterThanOrEqual( 37, Schema::DB_VERSION );
	}

	public function test_an_invoice_and_its_payment_leave_nothing_owed(): void {
		$invoice = $this->ledger->post( Ledger_Postings::invoice_finalised( 7, 'USD', 45000, 'in_1' ) );

		$this->assertIsInt( $invoice );
		$this->assertSame( 45000, $this->rows->balance( 7, 'USD', Ledger_Account::RECEIVABLE ) );

		$this->assertIsInt( $this->ledger->post( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ) ) );
		$this->assertSame( 0, $this->rows->balance( 7, 'USD', Ledger_Account::RECEIVABLE ) );
		$this->assertSame( 45000, $this->rows->balance( 7, 'USD', Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( 0, $this->rows->balance( 8, 'USD', Ledger_Account::RECEIVABLE ), 'Another organization saw the balance.' );
		$this->assertSame( 0, $this->rows->balance( 7, 'EUR', Ledger_Account::CASH_PROVIDER ), 'A balance crossed currencies.' );
	}

	public function test_a_replayed_event_posts_once(): void {
		$first  = $this->ledger->post( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ) );
		$replay = $this->ledger->post( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ) );

		$this->assertSame( $first, $replay );
		$this->assertSame( 1, $this->rows_in( $this->rows->transactions_table() ) );
		$this->assertSame( 2, $this->rows_in( $this->rows->entries_table() ) );
		$this->assertSame( 45000, $this->rows->balance( 7, 'USD', Ledger_Account::CASH_PROVIDER ) );
	}

	public function test_one_key_for_two_different_facts_is_refused_and_audited(): void {
		$this->ledger->post( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ) );

		$result = $this->ledger->post( Ledger_Postings::payment( 7, 'USD', 99999, 'ch_1' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_ledger_key_reused', $result->get_error_code() );
		$this->assertSame( 45000, $this->rows->balance( 7, 'USD', Ledger_Account::CASH_PROVIDER ) );

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A refusal has no object, so it is found by event.
		$refusals = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event = %s AND org_id = %d', ( new Audit_Repository() )->table_name(), 'ledger.post_refused', 7 ) );
		$this->assertSame( 1, $refusals );
	}

	public function test_an_unbalanced_transaction_writes_nothing(): void {
		$unbalanced = new Ledger_Transaction(
			'payment:bad',
			7,
			'payment',
			'bad',
			array(
				array(
					'account'  => Ledger_Account::CASH_PROVIDER,
					'currency' => 'USD',
					'amount'   => 100,
				),
				array(
					'account'  => Ledger_Account::RECEIVABLE,
					'currency' => 'USD',
					'amount'   => -99,
				),
			)
		);

		$result = $this->ledger->post( $unbalanced );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'aggr_ledger_invalid', $result->get_error_code() );
		$this->assertSame( 0, $this->rows_in( $this->rows->transactions_table() ) );
		$this->assertSame( 0, $this->rows_in( $this->rows->entries_table() ) );
	}

	public function test_a_post_interrupted_after_its_header_is_completed_by_the_next_attempt(): void {
		global $wpdb;

		$payment = Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' );
		$id      = $this->ledger->post( $payment );

		$this->assertIsInt( $id );

		// The header survived; the entries did not.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Simulating the interruption.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE transaction_id = %d', $this->rows->entries_table(), $id ) );

		$this->assertSame( $id, $this->ledger->post( $payment ) );
		$this->assertSame( $payment->entries, $this->rows->entries( $id ) );
		$this->assertSame( array(), $this->rows->unbalanced() );
	}

	public function test_a_post_whose_entries_were_only_partly_written_is_refused_then_completed(): void {
		global $wpdb;

		$payment = Ledger_Postings::payment( 7, 'USD', 45000, 'ch_partial' );
		$table   = $this->rows->entries_table();

		// Only the first row of the multi-row insert reaches the table.
		$partial = static fn ( string $query ): string => str_contains( $query, 'INSERT IGNORE INTO' ) && str_contains( $query, $table ) ? (string) preg_replace( '/\),\s*\(.*$/s', ')', $query ) : $query;
		add_filter( 'query', $partial );

		try {
			$refused = $this->ledger->post( $payment );
		} finally {
			remove_filter( 'query', $partial );
		}

		$this->assertWPError( $refused );
		$this->assertSame( 'aggr_ledger_write_failed', $refused->get_error_code() );

		$id = $this->ledger->post( $payment );

		$this->assertIsInt( $id );
		$this->assertSame( $payment->entries, $this->rows->entries( $id ) );
		$this->assertSame( array(), $this->rows->unbalanced() );
	}

	public function test_a_correction_reverses_within_its_organization_only(): void {
		$payment = Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' );
		$id      = $this->ledger->post( $payment );

		$this->assertIsInt( $id );

		$elsewhere = $this->ledger->post( Ledger_Postings::correction( $id, 8, $payment->entries, 'wrong-org' ) );
		$this->assertInstanceOf( WP_Error::class, $elsewhere );
		$this->assertSame( 'aggr_ledger_correction_unknown', $elsewhere->get_error_code() );

		$this->assertIsInt( $this->ledger->post( Ledger_Postings::correction( $id, 7, $payment->entries, 'duplicate-charge' ) ) );
		$this->assertSame( 0, $this->rows->balance( 7, 'USD', Ledger_Account::CASH_PROVIDER ) );
		$this->assertSame( $payment->entries, $this->rows->entries( $id ), 'The corrected transaction was changed.' );
	}

	public function test_the_sweep_finds_a_ledger_tampered_into_imbalance(): void {
		global $wpdb;

		$id = $this->ledger->post( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ) );

		$this->assertSame( array(), $this->rows->unbalanced() );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tampering the plugin itself never does.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET amount_minor = 1 WHERE transaction_id = %d AND line_no = 2', $this->rows->entries_table(), $id ) );

		$this->assertSame(
			array(
				array(
					'transaction_id' => $id,
					'currency'       => 'USD',
					'sum'            => 45001,
				),
			),
			$this->rows->unbalanced()
		);
	}

	public function test_the_ledger_has_no_way_to_change_or_remove_a_row(): void {
		$methods = array_map(
			static fn ( \ReflectionMethod $method ): string => $method->getName(),
			( new ReflectionClass( Ledger_Repository::class ) )->getMethods( \ReflectionMethod::IS_PUBLIC )
		);

		foreach ( $methods as $method ) {
			$this->assertDoesNotMatchRegularExpression( '/update|delete|remove|edit|set_/i', $method, "{$method} could change a ledger row." );
		}

		$this->assertSame( array(), array_values( array_diff( array_map( 'get_class_methods', array( Ledger::class ) )[0], array( '__construct', 'post', 'posting_exists', 'reverse_existing' ) ) ) );
	}
}
