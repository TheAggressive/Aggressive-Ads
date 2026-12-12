<?php
/**
 * Persistence for an organization's billing terms.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Billing_Schema;

/**
 * One row per organization that has been given terms or billed.
 *
 * An organization with no row is on the default terms. Writes are guarded by
 * an expected revision, so two staff changing one organization's terms at once
 * cannot silently overwrite each other.
 */
final class Commercial_Account_Repository {

	/** Table name suffix. */
	public const TABLE = 'aggr_commercial_accounts';

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Billing_Schema::accounts_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * An organization's account row, or null when it has none.
	 *
	 * @param int $org_id Organization.
	 * @return array{terms: string, net_days: int, provider: string, provider_customer: string, revision: int}|null
	 */
	public function find( int $org_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Terms decide whether a campaign may run; a stale cached copy could release one that should be held.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT terms, net_days, provider, provider_customer, revision FROM %i WHERE org_id = %d', $this->table_name(), $org_id ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return null;
		}

		return array(
			'terms'             => (string) $row['terms'],
			'net_days'          => (int) $row['net_days'],
			'provider'          => (string) $row['provider'],
			'provider_customer' => (string) $row['provider_customer'],
			'revision'          => (int) $row['revision'],
		);
	}

	/**
	 * Writes terms if the stored revision is the one the editor saw.
	 *
	 * Revision 0 means "no row yet": the insert succeeds only if nobody created
	 * one in the meantime.
	 *
	 * @param int    $org_id            Organization.
	 * @param string $terms             Validated terms.
	 * @param int    $net_days          Validated net days.
	 * @param int    $expected_revision The revision the editor saw, 0 for none.
	 * @param int    $user_id           Who changed them.
	 * @return int|false|null The new revision, null when the revision did not
	 *                        match, or false when the write itself failed.
	 */
	public function save_terms( int $org_id, string $terms, int $net_days, int $expected_revision, int $user_id ): int|false|null {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		if ( 0 === $expected_revision ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- First write; the unique org key refuses a racing second one.
			$written = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (org_id, terms, net_days, revision, updated_by, created_at, updated_at) VALUES (%d, %s, %d, 1, %d, %s, %s)', $this->table_name(), $org_id, $terms, $net_days, $user_id, $now, $now ) );

			if ( false === $written ) {
				return false;
			}

			return 1 === (int) $written ? 1 : null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Revision-guarded update; a cache has nothing to offer a write.
		$written = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET terms = %s, net_days = %d, revision = revision + 1, updated_by = %d, updated_at = %s WHERE org_id = %d AND revision = %d', $this->table_name(), $terms, $net_days, $user_id, $now, $org_id, $expected_revision ) );

		if ( false === $written ) {
			return false;
		}

		return 1 === (int) $written ? $expected_revision + 1 : null;
	}

	/**
	 * Records the organization's Stripe customer, once.
	 *
	 * An organization with no account row gets one on its default terms. One
	 * that already has a customer keeps it: two workers racing to create one
	 * both read back the first.
	 *
	 * @param int    $org_id   Organization.
	 * @param string $customer Stripe customer id.
	 * @return string The customer now recorded, or '' when the write failed.
	 */
	public function record_customer( int $org_id, string $customer ): string {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-statement upsert that never replaces a recorded customer.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT INTO %i (org_id, provider, provider_customer, created_at, updated_at) VALUES (%d, 'stripe', %s, %s, %s)
				ON DUPLICATE KEY UPDATE provider = IF(provider_customer = '', 'stripe', provider), provider_customer = IF(provider_customer = '', VALUES(provider_customer), provider_customer)",
				$this->table_name(),
				$org_id,
				$customer,
				$now,
				$now
			)
		);

		return $this->find( $org_id )['provider_customer'] ?? '';
	}

	/**
	 * Replaces a Stripe customer the current key can no longer see.
	 *
	 * Guarded by the customer being replaced, so two workers replacing one
	 * both read back the first replacement.
	 *
	 * @param int    $org_id   Organization.
	 * @param string $old      The customer recorded now.
	 * @param string $customer The new Stripe customer id.
	 * @return string The customer now recorded, or '' when the write failed.
	 */
	public function replace_customer( int $org_id, string $old, string $customer ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-set on the recorded customer.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET provider_customer = %s, updated_at = %s WHERE org_id = %d AND provider_customer = %s', $this->table_name(), $customer, gmdate( 'Y-m-d H:i:s' ), $org_id, $old ) );

		return $this->find( $org_id )['provider_customer'] ?? '';
	}
}
