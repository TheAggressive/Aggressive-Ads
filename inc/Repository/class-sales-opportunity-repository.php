<?php
/**
 * Sales suggestions read from facts other features own, and their dismissals.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Domain\Click_Rate_Rules;
use Aggressive\Ads\Domain\Line_Item_Rules;
use Aggressive\Ads\Domain\Proposal_Rules;
use Aggressive\Ads\Domain\Sales_Opportunity_Basis;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Install\Proposal_Schema;
use Aggressive\Ads\Install\Publisher_Schema;
use Aggressive\Ads\Install\Schema;

/**
 * Reads the opportunities and owns `aggr_sales_dismissals` (#284).
 *
 * Nothing is projected: each list is the current answer to its rule, so a
 * renewal accepted or a shortfall resolved a second ago is already gone. The
 * only thing stored is what a person set aside, and the fact they set it
 * aside on; the same suggestion returns when that fact is no longer true.
 *
 * Each kind's `fact` is the one number its suggestion turns on:
 *
 * - under-delivered and behind pace: when the shortfall was found;
 * - ending soon: when the campaign ends;
 * - click rate fell: when the two weeks compared ended;
 * - larger package and lapsed: when the advertiser's last campaign ended.
 *
 * Campaign status is read from the campaign, not its line item: a campaign
 * waiting for review has a draft line item and is still something booked.
 *
 * @phpstan-type Opportunity_Row array{subject_id: int, campaign_id: int, org_id: int, fact: int}
 * @phpstan-type Click_Weeks array{before_shown: int, before_clicks: int, after_shown: int, after_clicks: int}
 */
final class Sales_Opportunity_Repository {

	/** Unprefixed table. */
	public const TABLE = 'aggr_sales_dismissals';

	/** Campaigns an advertiser still has in hand. A draft is not booked. */
	private const BOOKED = array(
		Post_Statuses::SUBMITTED,
		Post_Statuses::REVIEW,
		Post_Statuses::CHANGES,
		Post_Statuses::APPROVED,
		Post_Statuses::SCHEDULED,
		Post_Statuses::LIVE,
		Post_Statuses::PAUSED,
	);

	/** Prefixed table. */
	public function table_name(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/** Creates or repairs the table. */
	public function install_table(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		dbDelta( Publisher_Schema::sales_dismissals_table_ddl( $this->table_name(), $wpdb->get_charset_collate() ) );
		Schema_Integrity_Repository::require_shape( $this->table_name(), Publisher_Schema::sales_dismissals_columns(), Publisher_Schema::sales_dismissals_index_names() );
	}

	/** Drops the table. Uninstall only. */
	public function drop_table(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Dropping this plugin's own table on uninstall; the identifier is bound as %i.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $this->table_name() ) );
	}

	/**
	 * How many opportunities of one kind stand now.
	 *
	 * For a larger package these are the advertisers who could be offered one.
	 * Whether a package is free is `Workflow\Package_Upgrades`' answer.
	 *
	 * @param string                  $kind  A `Sales_Opportunity_Rules` kind.
	 * @param Sales_Opportunity_Basis $basis What this reading is measured against.
	 * @return int|null Null when the read failed, which is not the same as none.
	 */
	public function count( string $kind, Sales_Opportunity_Basis $basis ): ?int {
		global $wpdb;

		list( $sql, $args ) = $this->source( $kind, $basis );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The source is a literal of this class holding placeholders only; its values are bound here.
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( {$sql} ) opportunities", ...$args ) );

		return null === $count || '' !== $wpdb->last_error ? null : (int) $count;
	}

	/**
	 * A slice of one kind, most urgent first.
	 *
	 * The oldest shortfall, the nearest end and the advertiser whose campaign
	 * ended most recently come first.
	 *
	 * @param string                  $kind   A `Sales_Opportunity_Rules` kind.
	 * @param Sales_Opportunity_Basis $basis  What this reading is measured against.
	 * @param int                     $offset Rows to skip.
	 * @param int                     $limit  Rows to return.
	 * @return list<Opportunity_Row>|null Null when the read failed.
	 */
	public function slice( string $kind, Sales_Opportunity_Basis $basis, int $offset, int $limit ): ?array {
		list( $sql, $args ) = $this->source( $kind, $basis );

		$order = in_array( $kind, Sales_Opportunity_Rules::ABOUT_ORGANIZATION, true ) ? 'DESC' : 'ASC';

		return $this->rows( "SELECT * FROM ( {$sql} ) opportunities ORDER BY fact {$order}, subject_id ASC LIMIT %d OFFSET %d", array_merge( $args, array( $limit, $offset ) ) );
	}

	/**
	 * One opportunity, if it still stands on this fact.
	 *
	 * @param string                  $kind       A `Sales_Opportunity_Rules` kind.
	 * @param int                     $subject_id Its subject.
	 * @param int                     $fact       The fact it was shown with.
	 * @param Sales_Opportunity_Basis $basis      What this reading is measured against.
	 * @return Opportunity_Row|null Also null when the read failed, so nothing is dismissed unseen.
	 */
	public function standing( string $kind, int $subject_id, int $fact, Sales_Opportunity_Basis $basis ): ?array {
		list( $sql, $args ) = $this->source( $kind, $basis );

		return $this->rows( "SELECT * FROM ( {$sql} ) opportunities WHERE subject_id = %d AND fact = %d LIMIT 1", array_merge( $args, array( $subject_id, $fact ) ) )[0] ?? null;
	}

	/**
	 * Sets an opportunity aside on the fact it stands on.
	 *
	 * @param string $kind        Kind.
	 * @param array  $opportunity The opportunity, as standing() returned it.
	 * @param int    $user_id     Who dismissed it.
	 * @param string $reason      Why.
	 * @param int    $now         Clock.
	 * @return bool Whether it is stored.
	 *
	 * @phpstan-param Opportunity_Row $opportunity
	 */
	public function dismiss( string $kind, array $opportunity, int $user_id, string $reason, int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One row per subject, enforced by the unique key; a later dismissal replaces the fact.
		$done = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (kind, subject_id, fact, org_id, reason, dismissed_by, dismissed_at) VALUES (%s, %d, %d, %d, %s, %d, %d)
				ON DUPLICATE KEY UPDATE fact = VALUES(fact), org_id = VALUES(org_id), reason = VALUES(reason), dismissed_by = VALUES(dismissed_by), dismissed_at = VALUES(dismissed_at)',
				$this->table_name(),
				$kind,
				$opportunity['subject_id'],
				$opportunity['fact'],
				$opportunity['org_id'],
				mb_substr( $reason, 0, Sales_Opportunity_Rules::MAX_REASON ),
				$user_id,
				$now
			)
		);

		return false !== $done && '' === $wpdb->last_error;
	}

	/**
	 * How each organization has answered renewals so far.
	 *
	 * @param array<int, int> $org_ids Organizations.
	 * @return array<int, array{renewed: int, declined: int, unanswered: int}>|null Organizations with any history; null when the read failed.
	 */
	public function renewal_history( array $org_ids ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $org_ids ), static fn ( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$slots = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The IN list is built from %d placeholders only, matching the spread ids.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read for a page of organizations, over the org_state index.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT org_id, state, COUNT(*) AS answers FROM %i WHERE org_id IN ( {$slots} ) AND state IN (%s, %s, %s) GROUP BY org_id, state",
				$wpdb->prefix . Renewal_Repository::TABLE,
				...array_merge( $ids, array( Renewal_Repository::ACCEPTED, Renewal_Repository::DECLINED, Renewal_Repository::EXPIRED ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$keys    = array(
			Renewal_Repository::ACCEPTED => 'renewed',
			Renewal_Repository::DECLINED => 'declined',
			Renewal_Repository::EXPIRED  => 'unanswered',
		);
		$history = array();

		foreach ( $rows as $row ) {
			$org = (int) $row['org_id'];

			$history[ $org ] ??= array(
				'renewed'    => 0,
				'declined'   => 0,
				'unanswered' => 0,
			);

			$history[ $org ][ $keys[ (string) $row['state'] ] ] = (int) $row['answers'];
		}

		return $history;
	}

	/**
	 * What each ad showed and earned in the two weeks compared.
	 *
	 * @param array<int, int>         $creative_ids Ads.
	 * @param Sales_Opportunity_Basis $basis        What this reading is measured against.
	 * @return array<int, Click_Weeks>|null By ad; null when the read failed.
	 */
	public function click_weeks( array $creative_ids, Sales_Opportunity_Basis $basis ): ?array {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $creative_ids ) ) );

		if ( array() === $ids ) {
			return array();
		}

		list( $sql, $args ) = $this->weeks_source( $basis );

		$slots = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- The source is a literal of this class and the IN list is built from %d placeholders only; every value is bound here.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM ( {$sql} ) weeks WHERE creative_id IN ( {$slots} )", ...array_merge( $args, $ids ) ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		$weeks = array();

		foreach ( $rows as $row ) {
			$weeks[ (int) $row['creative_id'] ] = array(
				'before_shown'  => (int) $row['before_shown'],
				'before_clicks' => (int) $row['before_clicks'],
				'after_shown'   => (int) $row['after_shown'],
				'after_clicks'  => (int) $row['after_clicks'],
			);
		}

		return $weeks;
	}

	/**
	 * The query behind one kind, dismissed rows already left out.
	 *
	 * @param string                  $kind  A `Sales_Opportunity_Rules` kind.
	 * @param Sales_Opportunity_Basis $basis What this reading is measured against.
	 * @return array{0: string, 1: list<int|string>} SQL holding placeholders only, and their values.
	 */
	private function source( string $kind, Sales_Opportunity_Basis $basis ): array {
		return match ( $kind ) {
			Sales_Opportunity_Rules::UNDER_DELIVERED => $this->shortfall_source( $kind, Shortfall_Repository::UNDERDELIVERED ),
			Sales_Opportunity_Rules::BEHIND_PACE     => $this->shortfall_source( $kind, Shortfall_Repository::AT_RISK ),
			Sales_Opportunity_Rules::ENDING_SOON     => $this->ending_source( $basis->now ),
			Sales_Opportunity_Rules::CLICK_RATE_FELL => $this->click_rate_source( $basis ),
			Sales_Opportunity_Rules::LARGER_PACKAGE  => $this->well_served_source( $basis->now ),
			default                                  => $this->idle_source(
				$kind,
				$basis->now - ( Sales_Opportunity_Rules::LAPSED_UNTIL_DAYS * DAY_IN_SECONDS ),
				$basis->now - ( Sales_Opportunity_Rules::LAPSED_AFTER_DAYS * DAY_IN_SECONDS )
			),
		};
	}

	/**
	 * Shortfalls in one state.
	 *
	 * @param string $kind  Kind.
	 * @param string $state Shortfall state.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function shortfall_source( string $kind, string $state ): array {
		global $wpdb;

		return array(
			'SELECT s.id AS subject_id, s.campaign_id AS campaign_id, s.org_id AS org_id, s.detected_at AS fact
			FROM %i s
			LEFT JOIN %i d ON d.kind = %s AND d.subject_id = s.id AND d.fact = s.detected_at
			WHERE s.state = %s AND d.id IS NULL',
			array( $wpdb->prefix . Shortfall_Repository::TABLE, $this->table_name(), $kind, $state ),
		);
	}

	/**
	 * Running campaigns ending within the window with no renewal made or
	 * declined, for advertisers who can still buy.
	 *
	 * A make-good is delivery owed, so there is nothing of the advertiser's to
	 * renew; a declined renewal is an answer, not an opening.
	 *
	 * @param int $now Clock.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function ending_source( int $now ): array {
		global $wpdb;

		return array(
			'SELECT li.campaign_id AS subject_id, li.campaign_id AS campaign_id, li.organization_id AS org_id, li.end_at_ts AS fact
			FROM %i li
			INNER JOIN %i p ON p.ID = li.campaign_id AND p.post_type = %s AND p.post_status IN (%s, %s)
			INNER JOIN %i o ON o.ID = li.organization_id AND o.post_type = %s
			LEFT JOIN %i suspended ON suspended.post_id = li.organization_id AND suspended.meta_key = %s AND suspended.meta_value = %s
			LEFT JOIN %i good ON good.post_id = li.campaign_id AND good.meta_key = %s
			LEFT JOIN %i r ON r.source_campaign_id = li.campaign_id AND ( r.renewal_campaign_id IS NOT NULL OR r.state = %s )
			LEFT JOIN %i d ON d.kind = %s AND d.subject_id = li.campaign_id AND d.fact = li.end_at_ts
			WHERE li.status IN (%s, %s) AND li.default_key = 1 AND li.end_at_ts >= %d AND li.end_at_ts <= %d
			AND suspended.meta_id IS NULL AND good.meta_id IS NULL AND r.id IS NULL AND d.id IS NULL',
			array(
				$wpdb->prefix . Schema::LINE_ITEMS_TABLE,
				$wpdb->posts,
				Post_Types::CAMPAIGN,
				Post_Statuses::LIVE,
				Post_Statuses::PAUSED,
				$wpdb->posts,
				Post_Types::ORGANIZATION,
				$wpdb->postmeta,
				Org_Repository::META_ORG_STATE,
				Org_Repository::STATE_SUSPENDED,
				$wpdb->postmeta,
				Make_Good_Repository::META_SOURCE,
				$wpdb->prefix . Renewal_Repository::TABLE,
				Renewal_Repository::DECLINED,
				$this->table_name(),
				Sales_Opportunity_Rules::ENDING_SOON,
				Line_Item_Rules::LIVE,
				Line_Item_Rules::PAUSED,
				$now,
				$now + ( Sales_Opportunity_Rules::ENDING_WITHIN_DAYS * DAY_IN_SECONDS ),
			),
		);
	}

	/**
	 * Impressions and clicks of every ad, in each of the two weeks compared.
	 *
	 * Delivery counted before ads were measured separately has no creative, so
	 * it cannot say anything about one.
	 *
	 * @param Sales_Opportunity_Basis $basis What this reading is measured against.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function weeks_source( Sales_Opportunity_Basis $basis ): array {
		global $wpdb;

		// No day is final yet, so no week is either: an empty range finds nothing.
		list( $first, $second, $end ) = $basis->weeks ?? array( '1970-01-01', '1970-01-01', '1970-01-01' );

		return array(
			'SELECT r.creative_id AS creative_id, r.campaign_id AS campaign_id,
				SUM(CASE WHEN r.day_utc < %s THEN r.impressions ELSE 0 END) AS before_shown,
				SUM(CASE WHEN r.day_utc < %s THEN r.clicks ELSE 0 END) AS before_clicks,
				SUM(CASE WHEN r.day_utc >= %s THEN r.impressions ELSE 0 END) AS after_shown,
				SUM(CASE WHEN r.day_utc >= %s THEN r.clicks ELSE 0 END) AS after_clicks
			FROM %i r
			WHERE r.day_utc >= %s AND r.day_utc < %s AND r.creative_id > 0
			GROUP BY r.creative_id, r.campaign_id',
			array( $second, $second, $second, $second, $wpdb->prefix . Schema::ROLLUPS_TABLE, $first, $end ),
		);
	}

	/**
	 * Current ads of running campaigns whose click rate fell by the staff's
	 * percentage, on the staff's minimum of impressions, and by more than
	 * chance explains.
	 *
	 * The last condition is the usual test of two proportions, multiplied out
	 * so nothing divides by zero, and in floating point because the products
	 * outgrow an integer.
	 *
	 * @param Sales_Opportunity_Basis $basis What this reading is measured against.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function click_rate_source( Sales_Opportunity_Basis $basis ): array {
		global $wpdb;

		list( $weeks, $args ) = $this->weeks_source( $basis );

		$fact = (int) strtotime( ( $basis->weeks[2] ?? '1970-01-02' ) . ' 00:00:00 UTC' );

		return array(
			"SELECT w.creative_id AS subject_id, w.campaign_id AS campaign_id, li.organization_id AS org_id, %d AS fact
			FROM ( {$weeks} ) w
			INNER JOIN %i p ON p.ID = w.campaign_id AND p.post_type = %s AND p.post_status = %s
			INNER JOIN %i li ON li.campaign_id = w.campaign_id AND li.default_key = 1
			INNER JOIN %i c ON c.ID = w.creative_id AND c.post_type = %s AND c.post_status <> 'trash'
			LEFT JOIN %i replaced ON replaced.post_id = w.creative_id AND replaced.meta_key = %s AND replaced.meta_value <> '0' AND replaced.meta_value <> ''
			LEFT JOIN %i d ON d.kind = %s AND d.subject_id = w.creative_id AND d.fact = %d
			WHERE replaced.meta_id IS NULL AND d.id IS NULL
			AND w.before_shown >= %d AND w.after_shown >= %d
			AND 100 * w.after_clicks * w.before_shown <= ( 100 - %d ) * w.before_clicks * w.after_shown
			AND 1e4 * ( 1e0 * w.before_clicks * w.after_shown - 1e0 * w.after_clicks * w.before_shown ) * ( 1e0 * w.before_clicks * w.after_shown - 1e0 * w.after_clicks * w.before_shown ) * ( w.before_shown + w.after_shown )
				> 1e0 * %d * w.before_shown * w.after_shown * ( w.before_clicks + w.after_clicks ) * ( w.before_shown + w.after_shown - w.before_clicks - w.after_clicks )",
			array_merge(
				array( $fact ),
				$args,
				array(
					$wpdb->posts,
					Post_Types::CAMPAIGN,
					Post_Statuses::LIVE,
					$wpdb->prefix . Schema::LINE_ITEMS_TABLE,
					$wpdb->posts,
					Post_Types::CREATIVE,
					$wpdb->postmeta,
					Creative_Repository::META_REPLACED_BY,
					$this->table_name(),
					Sales_Opportunity_Rules::CLICK_RATE_FELL,
					$fact,
					$basis->min_impressions,
					$basis->min_impressions,
					$basis->fall_pct,
					Click_Rate_Rules::CHANCE_Z_SQUARED,
				)
			),
		);
	}

	/**
	 * Advertisers not yet lapsed whose last campaign met its delivery goal.
	 *
	 * A make-good is not something they bought, and the campaign it made up
	 * for was the one that fell short.
	 *
	 * @param int $now Clock.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function well_served_source( int $now ): array {
		global $wpdb;

		list( $idle, $args ) = $this->idle_source( Sales_Opportunity_Rules::LARGER_PACKAGE, $now - ( Sales_Opportunity_Rules::LAPSED_AFTER_DAYS * DAY_IN_SECONDS ) + 1, $now );

		return array(
			"SELECT idle.* FROM ( {$idle} ) idle
			WHERE EXISTS ( SELECT 1 FROM %i s WHERE s.campaign_id = idle.campaign_id AND s.state = %s )
			AND NOT EXISTS ( SELECT 1 FROM %i good WHERE good.post_id = idle.campaign_id AND good.meta_key = %s )",
			array_merge(
				$args,
				array( $wpdb->prefix . Shortfall_Repository::TABLE, Shortfall_Repository::MET, $wpdb->postmeta, Make_Good_Repository::META_SOURCE )
			),
		);
	}

	/**
	 * Active organizations whose last campaign ended between two moments, with
	 * nothing booked and no proposal open.
	 *
	 * @param string $kind  Kind, for its dismissals.
	 * @param int    $from  Earliest end, inclusive.
	 * @param int    $until Latest end, inclusive.
	 * @return array{0: string, 1: list<int|string>}
	 */
	private function idle_source( string $kind, int $from, int $until ): array {
		global $wpdb;

		$items     = $wpdb->prefix . Schema::LINE_ITEMS_TABLE;
		$booked    = implode( ', ', array_fill( 0, count( self::BOOKED ), '%s' ) );
		$proposing = implode( ', ', array_fill( 0, count( Proposal_Rules::WITHDRAWABLE ), '%s' ) );

		return array(
			"SELECT last.org_id AS subject_id,
				( SELECT MAX(c.campaign_id) FROM %i c WHERE c.organization_id = last.org_id AND c.status = %s AND c.end_at_ts = last.fact ) AS campaign_id,
				last.org_id AS org_id, last.fact AS fact
			FROM (
				SELECT li.organization_id AS org_id, MAX(li.end_at_ts) AS fact
				FROM %i li
				INNER JOIN %i p ON p.ID = li.campaign_id AND p.post_type = %s AND p.post_status = %s
				WHERE li.status = %s AND li.default_key = 1 AND li.end_at_ts >= %d
				GROUP BY li.organization_id
			) last
			INNER JOIN %i o ON o.ID = last.org_id AND o.post_type = %s
			LEFT JOIN %i suspended ON suspended.post_id = last.org_id AND suspended.meta_key = %s AND suspended.meta_value = %s
			LEFT JOIN %i d ON d.kind = %s AND d.subject_id = last.org_id AND d.fact = last.fact
			WHERE last.fact <= %d AND suspended.meta_id IS NULL AND d.id IS NULL
			AND NOT EXISTS (
				SELECT 1 FROM %i b INNER JOIN %i bp ON bp.ID = b.campaign_id
				WHERE b.organization_id = last.org_id AND bp.post_type = %s AND bp.post_status IN ( {$booked} )
			)
			AND NOT EXISTS ( SELECT 1 FROM %i pr WHERE pr.org_id = last.org_id AND pr.state IN ( {$proposing} ) )",
			array_merge(
				array(
					$items,
					Line_Item_Rules::COMPLETED,
					$items,
					$wpdb->posts,
					Post_Types::CAMPAIGN,
					Post_Statuses::COMPLETE,
					Line_Item_Rules::COMPLETED,
					$from,
					$wpdb->posts,
					Post_Types::ORGANIZATION,
					$wpdb->postmeta,
					Org_Repository::META_ORG_STATE,
					Org_Repository::STATE_SUSPENDED,
					$this->table_name(),
					$kind,
					$until,
					$items,
					$wpdb->posts,
					Post_Types::CAMPAIGN,
				),
				self::BOOKED,
				array( $wpdb->prefix . Proposal_Schema::PROPOSALS_TABLE ),
				Proposal_Rules::WITHDRAWABLE
			),
		);
	}

	/**
	 * Runs one of this class's queries and types its rows.
	 *
	 * @param string            $sql  Literal SQL of this class, placeholders only.
	 * @param array<int, mixed> $args Its values.
	 * @return list<Opportunity_Row>|null Null when the read failed.
	 */
	private function rows( string $sql, array $args ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Every caller passes a literal of this class holding placeholders only; a cached list would show what has already been dealt with.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, ...$args ), ARRAY_A );

		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}

		return array_values(
			array_map(
				static fn ( array $row ): array => array(
					'subject_id'  => (int) $row['subject_id'],
					'campaign_id' => (int) $row['campaign_id'],
					'org_id'      => (int) $row['org_id'],
					'fact'        => (int) $row['fact'],
				),
				$rows
			)
		);
	}
}
