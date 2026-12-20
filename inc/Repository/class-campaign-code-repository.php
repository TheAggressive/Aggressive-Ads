<?php
/**
 * Codes and the campaigns they are used on.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Install\Campaign_Code_Schema;
use WP_Error;

/**
 * Owns `aggr_codes` and `aggr_code_uses`.
 *
 * A campaign has at most one use row, enforced by the `campaign` key. The row
 * is made when a code is entered and only starts to count when the campaign is
 * submitted, so a draft nobody finishes never spends a code.
 *
 * Reads that decide money return a WP_Error when they fail, never an empty
 * answer: "no code" and "could not look" lead to different prices.
 *
 * @phpstan-import-type Code from Campaign_Code_Rules
 * @phpstan-import-type Terms from Campaign_Code_Rules
 * @phpstan-import-type Payment from Campaign_Code_Rules
 * @phpstan-type Code_Use array{id: int, campaign_id: int, code_id: int, org_id: int, package_id: int, list_price_minor: int, price_minor: int, currency: string, state: string}
 */
final class Campaign_Code_Repository {

	/** Seconds to wait for another submission using the same code. */
	private const LOCK_TIMEOUT = 5;

	/**
	 * How long a use may be held by a campaign that is not submitted.
	 *
	 * The hold is taken just before the status is written, so for a moment
	 * every honest submission looks like this. Past it, the submission failed
	 * after taking the use, or an ending failed to return it.
	 */
	public const STRANDED_AFTER = 5 * MINUTE_IN_SECONDS;

	/** Prefixed codes table. */
	public function codes_table(): string {
		global $wpdb;

		return $wpdb->prefix . Campaign_Code_Schema::CODES_TABLE;
	}

	/** Prefixed uses table. */
	public function uses_table(): string {
		global $wpdb;

		return $wpdb->prefix . Campaign_Code_Schema::USES_TABLE;
	}

	/** Creates or repairs both tables. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$columns = Campaign_Code_Schema::columns();
		$indexes = Campaign_Code_Schema::index_names();

		foreach ( Campaign_Code_Schema::ddl( $wpdb->prefix, $wpdb->get_charset_collate() ) as $table => $ddl ) {
			dbDelta( $ddl );
			Schema_Integrity_Repository::require_shape( $wpdb->prefix . $table, $columns[ $table ], $indexes[ $table ] );
		}
	}

	/** Drops both tables. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		foreach ( array( $this->uses_table(), $this->codes_table() ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}

	/**
	 * Stores a new discount code.
	 *
	 * @param array<string, mixed> $terms      Validated terms.
	 * @param int                  $created_by Who made it.
	 * @param int                  $now        Now.
	 * @phpstan-param Terms $terms
	 * @return int Its id, or 0 when the code is taken or the write failed.
	 */
	public function create( array $terms, int $created_by, int $now ): int {
		return $this->insert(
			array(
				'kind'        => Campaign_Code_Rules::DISCOUNT,
				'org_id'      => 0,
				'payment_ref' => '',
				'paid_at'     => 0,
			) + $terms,
			'',
			$created_by,
			$now
		);
	}

	/**
	 * Stores a code that stands for a payment: one use, of one package.
	 *
	 * @param array<string, mixed> $payment    Validated payment.
	 * @param string               $label      What staff see; the code itself is not stored.
	 * @param string               $hash       The code's hash.
	 * @param int                  $created_by Who made it.
	 * @param int                  $now        Now.
	 * @phpstan-param Payment $payment
	 * @return int Its id, or 0 when the label or hash is taken or the write failed.
	 */
	public function create_prepaid( array $payment, string $label, string $hash, int $created_by, int $now ): int {
		return $this->insert(
			array(
				'kind'         => Campaign_Code_Rules::PREPAID,
				'code'         => $label,
				'percent'      => 0,
				'amount_minor' => $payment['amount_minor'],
				'currency'     => $payment['currency'],
				'package_ids'  => array( $payment['package_id'] ),
				'first_only'   => false,
				'starts_at'    => 0,
				'ends_at'      => $payment['ends_at'],
				'max_uses'     => 1,
				'max_per_org'  => 0,
				'org_id'       => $payment['org_id'],
				'payment_ref'  => $payment['payment_ref'],
				'paid_at'      => $payment['paid_at'],
				'note'         => $payment['note'],
			),
			$hash,
			$created_by,
			$now
		);
	}

	/**
	 * Writes a code's row.
	 *
	 * @param array<string, mixed> $row        Its columns.
	 * @param string               $hash       A prepaid code's hash, or empty.
	 * @param int                  $created_by Who made it.
	 * @param int                  $now        Now.
	 * @phpstan-param array{kind: string, code: string, percent: int, amount_minor: int, currency: string, package_ids: list<int>, first_only: bool, starts_at: int, ends_at: int, max_uses: int, max_per_org: int, org_id: int, payment_ref: string, paid_at: int, note: string} $row
	 * @return int Its id, or 0.
	 */
	private function insert( array $row, string $hash, int $created_by, int $now ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE on the unique code and hash, so two people making one code get one.
		$written = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO %i (kind, code, secret_hash, percent, amount_minor, currency, package_ids, first_only, starts_at, ends_at, max_uses, max_per_org, org_id, payment_ref, paid_at, note, state, created_by, created_at)
				VALUES (%s, %s, NULLIF(%s, ''), %d, %d, %s, %s, %d, %d, %d, %d, %d, %d, %s, %d, %s, %s, %d, %d)",
				$this->codes_table(),
				$row['kind'],
				$row['code'],
				$hash,
				$row['percent'],
				$row['amount_minor'],
				$row['currency'],
				implode( ',', $row['package_ids'] ),
				$row['first_only'] ? 1 : 0,
				$row['starts_at'],
				$row['ends_at'],
				$row['max_uses'],
				$row['max_per_org'],
				$row['org_id'],
				$row['payment_ref'],
				$row['paid_at'],
				$row['note'],
				Campaign_Code_Rules::ACTIVE,
				$created_by,
				$now
			)
		);

		return 1 === $written ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Ends a code. Campaigns already submitted with it keep their price.
	 *
	 * @param int $code_id Code.
	 * @return bool Whether this call ended it.
	 */
	public function end( int $code_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional write to this plugin's own table.
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE %i SET state = %s WHERE id = %d AND state = %s', $this->codes_table(), Campaign_Code_Rules::ENDED, $code_id, Campaign_Code_Rules::ACTIVE ) );
	}

	/**
	 * A code by id.
	 *
	 * @param int $code_id Code.
	 * @return Code|WP_Error|null
	 */
	public function find( int $code_id ): array|WP_Error|null {
		return $this->code_row( 'id = %d', $code_id );
	}

	/**
	 * A code by what people type.
	 *
	 * @param string $code Normalized code.
	 * @return Code|WP_Error|null
	 */
	public function find_by_code( string $code ): array|WP_Error|null {
		return $this->code_row( 'code = %s', $code );
	}

	/**
	 * A prepaid code by its hash.
	 *
	 * @param string $hash `Prepaid_Code::hash()` of what was typed.
	 * @return Code|WP_Error|null
	 */
	public function find_by_secret( string $hash ): array|WP_Error|null {
		return $this->code_row( 'secret_hash = %s', $hash );
	}

	/**
	 * Whether a campaign was sold for a payment already made.
	 *
	 * Billing asks before it records a sale. Only a counted use answers yes: a
	 * draft's code has not been taken, and a dropped one is not priced in.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool|WP_Error An error is not "no": that would invoice someone who paid.
	 */
	public function is_prepaid( int $campaign_id ): bool|WP_Error {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Two keyed reads of this plugin's own tables that decide whether money is asked for.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i uses INNER JOIN %i codes ON codes.id = uses.code_id WHERE uses.campaign_id = %d AND uses.state IN (%s, %s) AND codes.kind = %s',
				$this->uses_table(),
				$this->codes_table(),
				$campaign_id,
				Campaign_Code_Rules::HELD,
				Campaign_Code_Rules::USED,
				Campaign_Code_Rules::PREPAID
			)
		);

		return null === $found || '' !== $wpdb->last_error ? self::unreadable() : (int) $found > 0;
	}

	/**
	 * The campaign each code is counted on.
	 *
	 * @param array<int, int> $code_ids Codes used at most once each.
	 * @return array<int, int> Campaign by code id.
	 */
	public function campaigns_for( array $code_ids ): array {
		global $wpdb;

		if ( array() === $code_ids ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $code_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A staff list's read of this plugin's own table, at most one page of codes.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One value is merged in per generated placeholder.
			$wpdb->prepare(
				"SELECT code_id, MAX(campaign_id) AS campaign_id FROM %i WHERE code_id IN ({$in}) AND state IN (%s, %s) GROUP BY code_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The fragment is %d placeholders only.
				array_merge( array( $this->uses_table() ), $code_ids, Campaign_Code_Rules::COUNTED )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? array_map( 'intval', array_column( $rows, 'campaign_id', 'code_id' ) ) : array();
	}

	/**
	 * A page of codes, newest first.
	 *
	 * @param int    $page     1-based page.
	 * @param int    $per_page Rows per page.
	 * @param string $search   Text in the code staff see, its note, how a prepaid
	 *                         one was paid, or the organization it is for; '' for
	 *                         all.
	 * @return array{rows: list<Code>, total: int}|null Null when the read failed.
	 */
	public function page( int $page, int $per_page, string $search = '' ): ?array {
		global $wpdb;

		$from = 'FROM %i c';
		$args = array( $this->codes_table() );

		if ( '' !== $search ) {
			$like  = '%' . $wpdb->esc_like( $search ) . '%';
			$from .= ' LEFT JOIN %i org ON org.ID = c.org_id WHERE c.code LIKE %s OR c.note LIKE %s OR c.payment_ref LIKE %s OR org.post_title LIKE %s OR org.post_title LIKE %s';
			array_push( $args, $wpdb->posts, $like, $like, $like, ...Post_Title::likes( $search ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- A staff list over this plugin's own table; the source is one of the two fixed fragments above and its values are bound.
		$total = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $from, ...$args ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- A staff list over this plugin's own table; the source is one of the two fixed fragments above and its values are bound.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT c.* ' . $from . ' ORDER BY c.id DESC LIMIT %d OFFSET %d', ...array_merge( $args, array( $per_page, ( max( 1, $page ) - 1 ) * $per_page ) ) ), ARRAY_A );

		if ( null === $total || ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array(
			'rows'  => array_map( array( self::class, 'shape_code' ), array_values( $rows ) ),
			'total' => (int) $total,
		);
	}

	/**
	 * How many uses count against each code.
	 *
	 * @param array<int, int> $code_ids Codes.
	 * @return array<int, int>|null Uses by code id, every id present. Null when the read failed.
	 */
	public function counts( array $code_ids ): ?array {
		global $wpdb;

		if ( array() === $code_ids ) {
			return array();
		}

		$in = implode( ', ', array_fill( 0, count( $code_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A staff count over this plugin's own table.
		$rows = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One value is merged in per generated placeholder.
			$wpdb->prepare(
				"SELECT code_id, COUNT(*) AS uses FROM %i WHERE code_id IN ({$in}) AND state IN (%s, %s) GROUP BY code_id", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The fragment is %d placeholders only.
				array_merge( array( $this->uses_table() ), $code_ids, Campaign_Code_Rules::COUNTED )
			),
			ARRAY_A
		);

		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return null;
		}

		return array_map( 'intval', array_column( $rows, 'uses', 'code_id' ) ) + array_fill_keys( $code_ids, 0 );
	}

	/**
	 * The use on a campaign, dropped ones included.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Code_Use|WP_Error|null
	 */
	public function use_for( int $campaign_id ): array|WP_Error|null {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A keyed read of this plugin's own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE campaign_id = %d', $this->uses_table(), $campaign_id ), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			return self::unreadable();
		}

		return is_array( $row ) ? self::shape_use( $row ) : null;
	}

	/**
	 * Puts a code on a campaign, uncounted.
	 *
	 * Replaces a dropped use. A use whose price the campaign carries is not
	 * replaced: the unique key refuses the insert.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $code_id     Code.
	 * @param int    $org_id      Its organization.
	 * @param int    $package_id  Its package.
	 * @param int    $list_minor  The package's price.
	 * @param int    $price_minor The price with the code.
	 * @param string $currency    Currency.
	 * @param int    $now         Now.
	 * @return bool
	 */
	public function enter( int $campaign_id, int $code_id, int $org_id, int $package_id, int $list_minor, int $price_minor, string $currency, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clears a use that is no longer priced in.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE campaign_id = %d AND state = %s', $this->uses_table(), $campaign_id, Campaign_Code_Rules::DROPPED ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE on the unique campaign.
		$written = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i (campaign_id, code_id, org_id, package_id, list_price_minor, price_minor, currency, state, created_at, updated_at)
				VALUES (%d, %d, %d, %d, %d, %d, %s, %s, %d, %d)',
				$this->uses_table(),
				$campaign_id,
				$code_id,
				$org_id,
				$package_id,
				$list_minor,
				$price_minor,
				$currency,
				Campaign_Code_Rules::ENTERED,
				$now,
				$now
			)
		);

		return 1 === $written;
	}

	/**
	 * Records the price a campaign was given when its package was saved again.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param int    $package_id  Its package.
	 * @param int    $list_minor  The package's price.
	 * @param int    $price_minor The price with the code.
	 * @param string $currency    Currency.
	 * @return void
	 */
	public function reprice( int $campaign_id, int $package_id, int $list_minor, int $price_minor, string $currency ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A keyed write to this plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET package_id = %d, list_price_minor = %d, price_minor = %d, currency = %s WHERE campaign_id = %d', $this->uses_table(), $package_id, $list_minor, $price_minor, $currency, $campaign_id ) );
	}

	/**
	 * Moves a campaign's use from one of some states to another.
	 *
	 * @param int                $campaign_id Campaign.
	 * @param array<int, string> $from        States it may be in.
	 * @param string             $to          State to leave it in.
	 * @param int                $now         Now.
	 * @return bool Whether it moved.
	 */
	public function move( int $campaign_id, array $from, string $to, int $now ): bool {
		global $wpdb;

		$in = implode( ', ', array_fill( 0, count( $from ), '%s' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One conditional write to this plugin's own table.
		return 1 === $wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- One value is merged in per generated placeholder.
			$wpdb->prepare(
				"UPDATE %i SET state = %s, updated_at = %d WHERE campaign_id = %d AND state IN ({$in})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The fragment is %s placeholders only.
				array_merge( array( $this->uses_table(), $to, $now, $campaign_id ), $from )
			)
		);
	}

	/**
	 * Takes the code off a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool False when the write failed.
	 */
	public function remove( int $campaign_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A keyed delete from this plugin's own table.
		return false !== $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE campaign_id = %d', $this->uses_table(), $campaign_id ) );
	}

	/**
	 * Counts an entered use against its code, if the code has one left.
	 *
	 * Counting and taking happen under one lock per code, so two advertisers
	 * submitting the last use cannot both have it.
	 *
	 * @param array<string, mixed> $used The entered use.
	 * @param array<string, mixed> $code Its code.
	 * @param int                  $now  Now.
	 * @phpstan-param Code_Use $used
	 * @phpstan-param Code $code
	 * @return bool False when none is left, or that could not be established.
	 */
	public function take( array $used, array $code, int $now ): bool {
		global $wpdb;

		$lock = 'aggr_code_' . get_current_blog_id() . '_' . $code['id'];

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The advisory lock is the cross-request serialization primitive.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_TIMEOUT ) ) ) {
			return false;
		}

		try {
			if ( ! $this->has_room( $code, $used['org_id'] ) ) {
				// Only now, when it decides something: uses no submission still
				// wants are given back before this one is refused.
				$this->return_stranded( $code['id'], $now );

				if ( ! $this->has_room( $code, $used['org_id'] ) ) {
					return false;
				}
			}

			return $this->move( $used['campaign_id'], array( Campaign_Code_Rules::ENTERED ), Campaign_Code_Rules::HELD, $now );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases only the lock this request took.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Whether a code has a use left for an organization.
	 *
	 * @param array<string, mixed> $code   Code.
	 * @param int                  $org_id Organization.
	 * @phpstan-param Code $code
	 * @return bool False also when the uses could not be counted.
	 */
	public function has_room( array $code, int $org_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The count a limit is decided on; it must not be cached.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT COUNT(*) AS every_use, COALESCE(SUM(CASE WHEN org_id = %d THEN 1 ELSE 0 END), 0) AS org_uses FROM %i WHERE code_id = %d AND state IN (%s, %s)',
				$org_id,
				$this->uses_table(),
				$code['id'],
				Campaign_Code_Rules::HELD,
				Campaign_Code_Rules::USED
			),
			ARRAY_A
		);

		if ( ! is_array( $row ) || '' !== $wpdb->last_error ) {
			return false;
		}

		$org_limit = Campaign_Code_Rules::org_limit( $code );

		return ( 0 === $code['max_uses'] || (int) $row['every_use'] < $code['max_uses'] )
			&& ( 0 === $org_limit || (int) $row['org_uses'] < $org_limit );
	}

	/**
	 * Whether an organization has another campaign that was bought.
	 *
	 * Submitted counts as bought: two submitted together are not both first.
	 * One that was rejected or cancelled before it ran is not a purchase.
	 *
	 * @param int $org_id      Organization.
	 * @param int $campaign_id The campaign not to count.
	 * @return bool True also when that could not be established.
	 */
	public function has_bought( int $org_id, int $campaign_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Decides a price; it must not be cached.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i campaigns
				INNER JOIN %i org ON org.post_id = campaigns.ID AND org.meta_key = %s AND org.meta_value = %s
				LEFT JOIN %i ran ON ran.post_id = campaigns.ID AND ran.meta_key = %s
				WHERE campaigns.post_type = %s AND campaigns.ID <> %d
				AND ( campaigns.post_status IN (%s, %s, %s, %s, %s, %s, %s, %s) OR ( campaigns.post_status = %s AND ran.meta_value > '0' ) )",
				$wpdb->posts,
				$wpdb->postmeta,
				Org_Repository::META_ORG_ID,
				(string) $org_id,
				$wpdb->postmeta,
				Campaign_Repository::META_FIRST_LIVE_AT,
				\Aggressive\Ads\Core\Post_Types::CAMPAIGN,
				$campaign_id,
				Post_Statuses::SUBMITTED,
				Post_Statuses::REVIEW,
				Post_Statuses::CHANGES,
				Post_Statuses::APPROVED,
				Post_Statuses::SCHEDULED,
				Post_Statuses::LIVE,
				Post_Statuses::PAUSED,
				Post_Statuses::COMPLETE,
				Post_Statuses::CANCELLED
			)
		);

		return null === $found || '' !== $wpdb->last_error || (int) $found > 0;
	}

	/**
	 * Gives back uses held by campaigns that are not submitted.
	 *
	 * @param int $code_id Code.
	 * @param int $now     Now.
	 */
	private function return_stranded( int $code_id, int $now ): void {
		global $wpdb;

		// Two statements: Studio's SQLite has no UPDATE with a join.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A recovery read under the code's lock.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT uses.campaign_id FROM %i uses INNER JOIN %i campaigns ON campaigns.ID = uses.campaign_id
				WHERE uses.code_id = %d AND uses.state = %s AND uses.updated_at < %d AND campaigns.post_status IN (%s, %s, %s)',
				$this->uses_table(),
				$wpdb->posts,
				$code_id,
				Campaign_Code_Rules::HELD,
				$now - self::STRANDED_AFTER,
				Post_Statuses::DRAFT,
				Post_Statuses::REJECTED,
				Post_Statuses::CANCELLED
			)
		);

		foreach ( $ids as $campaign_id ) {
			$this->move( (int) $campaign_id, array( Campaign_Code_Rules::HELD ), Campaign_Code_Rules::ENTERED, $now );
		}
	}

	/**
	 * One code by one column.
	 *
	 * @param string     $where A literal condition of this class with one placeholder.
	 * @param int|string $value Its value.
	 * @return Code|WP_Error|null
	 */
	private function code_row( string $where, int|string $value ): array|WP_Error|null {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The condition is a literal of this class; its value is bound.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM %i WHERE {$where}", $this->codes_table(), $value ), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			return self::unreadable();
		}

		return is_array( $row ) ? self::shape_code( $row ) : null;
	}

	/** The answer to a read that failed. */
	private static function unreadable(): WP_Error {
		return new WP_Error( 'aggr_code_unavailable', __( 'The code could not be checked. Please try again.', 'aggressive-ads' ), array( 'status' => 503 ) );
	}

	/**
	 * A code row as typed values.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Code
	 */
	private static function shape_code( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'kind'         => (string) $row['kind'],
			'code'         => (string) $row['code'],
			'percent'      => (int) $row['percent'],
			'amount_minor' => (int) $row['amount_minor'],
			'currency'     => (string) $row['currency'],
			'package_ids'  => array_values( array_filter( array_map( 'absint', explode( ',', (string) $row['package_ids'] ) ) ) ),
			'first_only'   => 1 === (int) $row['first_only'],
			'starts_at'    => (int) $row['starts_at'],
			'ends_at'      => (int) $row['ends_at'],
			'max_uses'     => (int) $row['max_uses'],
			'max_per_org'  => (int) $row['max_per_org'],
			'org_id'       => (int) $row['org_id'],
			'payment_ref'  => (string) $row['payment_ref'],
			'paid_at'      => (int) $row['paid_at'],
			'note'         => (string) $row['note'],
			'state'        => (string) $row['state'],
			'created_by'   => (int) $row['created_by'],
			'created_at'   => (int) $row['created_at'],
		);
	}

	/**
	 * A use row as typed values.
	 *
	 * @param array<string, mixed> $row Row.
	 * @return Code_Use
	 */
	private static function shape_use( array $row ): array {
		return array(
			'id'               => (int) $row['id'],
			'campaign_id'      => (int) $row['campaign_id'],
			'code_id'          => (int) $row['code_id'],
			'org_id'           => (int) $row['org_id'],
			'package_id'       => (int) $row['package_id'],
			'list_price_minor' => (int) $row['list_price_minor'],
			'price_minor'      => (int) $row['price_minor'],
			'currency'         => (string) $row['currency'],
			'state'            => (string) $row['state'],
		);
	}
}
