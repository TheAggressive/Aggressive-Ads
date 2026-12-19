<?php
/**
 * Renewal offers: one per flight.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Install\Publisher_Schema;

/**
 * Persistence for `aggr_renewals`.
 *
 * Every state change is one conditional UPDATE naming the states it may
 * leave, so two people accepting at once cannot both win and a decided offer
 * cannot be decided again by a stale page. The unique key on the source
 * campaign makes "one renewal per flight" the database's rule, not this
 * class's.
 *
 * See docs/platform-p20-publisher-workflow.md.
 */
final class Renewal_Repository {

	/** Unprefixed table. */
	public const TABLE = 'aggr_renewals';

	public const OFFERED  = 'offered';
	public const ACCEPTED = 'accepted';
	public const DECLINED = 'declined';
	public const EXPIRED  = 'expired';
	public const FAILED   = 'failed';

	/**
	 * Seconds after which an acceptance that never finished — the request died
	 * between claiming the row and recording the new campaign — may be claimed
	 * again.
	 */
	public const STALE_ACCEPT = 10 * MINUTE_IN_SECONDS;

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Publisher_Schema::renewals_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
		Schema_Integrity_Repository::require_shape( $this->table_name(), Publisher_Schema::renewals_columns(), Publisher_Schema::renewals_index_names() );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * The renewal of one flight, if there is one.
	 *
	 * @param int $source_id Source campaign.
	 * @return array{id: int, source_campaign_id: int, renewal_campaign_id: int, org_id: int, state: string, price_minor: int, currency: string, offered_at: int, expires_at: int, decided_at: int, decided_by: int, last_error_code: string}|null
	 */
	public function for_source( int $source_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A primary read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE source_campaign_id = %d', $this->table_name(), $source_id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * The renewal a campaign was made by, if it was.
	 *
	 * @param int $renewal_id Renewal campaign.
	 * @return array{id: int, source_campaign_id: int, renewal_campaign_id: int, org_id: int, state: string, price_minor: int, currency: string, offered_at: int, expires_at: int, decided_at: int, decided_by: int, last_error_code: string}|null
	 */
	public function for_renewal_campaign( int $renewal_id ): ?array {
		global $wpdb;

		if ( $renewal_id <= 0 ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A keyed read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE renewal_campaign_id = %d', $this->table_name(), $renewal_id ), ARRAY_A );

		return is_array( $row ) ? self::shape( $row ) : null;
	}

	/**
	 * Records an offer, unless this flight already has a renewal row.
	 *
	 * @param int $source_id  Source campaign.
	 * @param int $org_id     Its organization.
	 * @param int $expires_at When the offer stops being shown.
	 * @param int $now        Now.
	 * @return bool Whether a new offer was written.
	 */
	public function offer( int $source_id, int $org_id, int $expires_at, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The unique source key makes a second offer for the same flight a no-op.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (source_campaign_id, org_id, state, offered_at, expires_at) VALUES (%d, %d, %s, %d, %d)',
				$this->table_name(),
				$source_id,
				$org_id,
				self::OFFERED,
				$now,
				$expires_at
			)
		);

		return 1 === (int) $written;
	}

	/**
	 * Claims the right to make this flight's renewal campaign.
	 *
	 * Wins from any undecided or failed state, and from an acceptance that was
	 * claimed but never finished within STALE_ACCEPT. Loses — returns false —
	 * when somebody else has accepted, so only one request ever copies.
	 *
	 * @param int $source_id Source campaign.
	 * @param int $user_id   Who is accepting.
	 * @param int $now       Now.
	 * @return bool
	 */
	public function claim_acceptance( int $source_id, int $user_id, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded claim; exactly one request can move the row.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET state = %s, decided_at = %d, decided_by = %d, last_error_code = '' WHERE source_campaign_id = %d AND renewal_campaign_id IS NULL AND ( state IN (%s, %s, %s, %s) OR ( state = %s AND decided_at < %d ) )",
				$this->table_name(),
				self::ACCEPTED,
				$now,
				$user_id,
				$source_id,
				self::OFFERED,
				self::DECLINED,
				self::EXPIRED,
				self::FAILED,
				self::ACCEPTED,
				$now - self::STALE_ACCEPT
			)
		);

		return 1 === (int) $claimed;
	}

	/**
	 * Records the campaign an acceptance made, and the price it was sold at.
	 *
	 * @param int    $source_id   Source campaign.
	 * @param int    $renewal_id  The renewal campaign.
	 * @param int    $price_minor Price shown, in minor units.
	 * @param string $currency    Its currency.
	 * @return bool
	 */
	public function complete_acceptance( int $source_id, int $renewal_id, int $price_minor, string $currency ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Completes this request's own claim.
		$done = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET renewal_campaign_id = %d, price_minor = %d, currency = %s WHERE source_campaign_id = %d AND state = %s AND renewal_campaign_id IS NULL',
				$this->table_name(),
				$renewal_id,
				$price_minor,
				$currency,
				$source_id,
				self::ACCEPTED
			)
		);

		return 1 === (int) $done;
	}

	/**
	 * Marks an acceptance that could not make its campaign, so it can be retried.
	 *
	 * @param int    $source_id Source campaign.
	 * @param string $code      Why.
	 * @return void
	 */
	public function fail( int $source_id, string $code ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases this request's own claim.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, last_error_code = %s WHERE source_campaign_id = %d AND state IN (%s, %s) AND renewal_campaign_id IS NULL',
				$this->table_name(),
				self::FAILED,
				substr( $code, 0, 64 ),
				$source_id,
				self::ACCEPTED,
				self::FAILED
			)
		);
	}

	/**
	 * Declines an undecided offer.
	 *
	 * @param int $source_id Source campaign.
	 * @param int $user_id   Who declined.
	 * @param int $now       Now.
	 * @return bool Whether it was declined by this call.
	 */
	public function decline( int $source_id, int $user_id, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- State-guarded decision.
		$declined = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s, decided_at = %d, decided_by = %d WHERE source_campaign_id = %d AND state IN (%s, %s, %s)',
				$this->table_name(),
				self::DECLINED,
				$now,
				$user_id,
				$source_id,
				self::OFFERED,
				self::FAILED,
				self::EXPIRED
			)
		);

		return 1 === (int) $declined;
	}

	/**
	 * Expires offers nobody answered.
	 *
	 * @param int $now   Now.
	 * @param int $limit Rows at most.
	 * @return int How many expired.
	 */
	public function expire_due( int $now, int $limit ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bounded sweep on the (state, expires_at) key.
		$expired = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET state = %s WHERE state = %s AND expires_at <= %d LIMIT %d',
				$this->table_name(),
				self::EXPIRED,
				self::OFFERED,
				$now,
				$limit
			)
		);

		return (int) $expired;
	}

	/**
	 * Renewals that failed and have not been retried or declined.
	 *
	 * @return int
	 */
	public function failed_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Site Health count over the state index.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE state = %s', $this->table_name(), self::FAILED ) );
	}

	/**
	 * Forgets a deleted campaign's renewal rows.
	 *
	 * A deleted source takes its offer with it. A deleted renewal campaign
	 * leaves its source renewable again: the row becomes `failed`, which the
	 * next acceptance may claim.
	 *
	 * @param int $campaign_id Deleted campaign.
	 * @return void
	 */
	public function forget_campaign( int $campaign_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup owned by this repository.
		$wpdb->delete( $this->table_name(), array( 'source_campaign_id' => $campaign_id ), array( '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup owned by this repository.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET renewal_campaign_id = NULL, state = %s, last_error_code = 'aggr_renewal_deleted' WHERE renewal_campaign_id = %d",
				$this->table_name(),
				self::FAILED,
				$campaign_id
			)
		);
	}

	/**
	 * A row with typed fields.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array{id: int, source_campaign_id: int, renewal_campaign_id: int, org_id: int, state: string, price_minor: int, currency: string, offered_at: int, expires_at: int, decided_at: int, decided_by: int, last_error_code: string}
	 */
	private static function shape( array $row ): array {
		return array(
			'id'                  => (int) $row['id'],
			'source_campaign_id'  => (int) $row['source_campaign_id'],
			'renewal_campaign_id' => (int) ( $row['renewal_campaign_id'] ?? 0 ),
			'org_id'              => (int) $row['org_id'],
			'state'               => (string) $row['state'],
			'price_minor'         => (int) $row['price_minor'],
			'currency'            => (string) $row['currency'],
			'offered_at'          => (int) $row['offered_at'],
			'expires_at'          => (int) $row['expires_at'],
			'decided_at'          => (int) $row['decided_at'],
			'decided_by'          => (int) $row['decided_by'],
			'last_error_code'     => (string) $row['last_error_code'],
		);
	}
}
