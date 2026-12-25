<?php
/**
 * Campaign collection queries.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Statuses;
use Aggressive\Ads\Core\Post_Types;

/**
 * Owns paged and set-valued campaign reads; single-record reads stay separate.
 */
final class Campaign_Query_Repository {

	/**
	 * Staff review queue across organizations.
	 *
	 * **Deliberately unscoped by organization.** A reviewer works across every
	 * advertiser, and the authorization for that is the `aggr_review_campaigns`
	 * capability, checked by the caller before it gets here. It is the one
	 * listing in the plugin without an org clause, which is why it says so.
	 *
	 * Ordered oldest-modified first, so the campaign that has waited longest is
	 * at the top and no submission sits at the bottom of page three forever.
	 * `modified` rather than the submitted_at meta on purpose: every transition
	 * goes through wp_update_post(), so post_modified already tracks the last
	 * status change, and ordering by meta_value_num would join on the key and
	 * silently drop any campaign missing it, the same trap that hid placements
	 * without a sort order.
	 *
	 * @param array<int, string> $statuses Campaign statuses.
	 * @param int                $page Page number.
	 * @param bool               $pending_updates_only Pending creative updates only.
	 * @param bool               $pending_requests_only Advertiser requests awaiting a decision only.
	 * @param string             $search Words in the campaign title, or text in its organization's name; '' for every campaign.
	 * @param bool               $newest_first Last changed first, for looking something up; a queue is worked oldest first.
	 * @return array{ids: array<int, int>, total: int, pages: int}
	 */
	public function for_review( array $statuses, int $page = 1, bool $pending_updates_only = false, bool $pending_requests_only = false, string $search = '', bool $newest_first = false ): array {
		$wanted = array_values(
			array_filter( $statuses, static fn ( $status ): bool => is_string( $status ) && Post_Statuses::is_valid( $status ) )
		);

		if ( array() === $wanted ) {
			return array(
				'ids'   => array(),
				'total' => 0,
				'pages' => 0,
			);
		}

		$order = $newest_first ? 'DESC' : 'ASC';
		$args  = array(
			'post_type'              => Post_Types::CAMPAIGN,
			'post_status'            => $wanted,
			'posts_per_page'         => Campaign_Repository::PAGE_SIZE,
			'paged'                  => max( 1, $page ),
			'fields'                 => 'ids',
			'orderby'                => array(
				'modified' => $order,
				'ID'       => $order,
			),
			'update_post_term_cache' => false,
		);

		/*
		 * In the query, not over the page it returns: searching the twenty
		 * rows on screen would find a campaign only if it happened to be on
		 * the page already.
		 */
		if ( '' !== $search ) {
			$args['s']              = $search;
			$args['search_columns'] = array( 'post_title' );
		}

		if ( $pending_updates_only ) {
			/*
			 * Two kinds of creative work waiting on one tab, ORed rather than
			 * summed into a single counter.
			 *
			 * A replacement swaps artwork on a running campaign; a new creative
			 * added to one has never been published at all. Both need the same
			 * decision from the same person, and both were invisible before —
			 * the second had no counter, no tab and no route, so a creative
			 * added after a campaign went live could never be approved and
			 * therefore could never serve.
			 */
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded staff queue against two denormalized counts.
				'relation' => 'OR',
				array(
					'key'     => Campaign_Repository::META_PENDING_UPDATES,
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
				array(
					'key'     => Campaign_Repository::META_PENDING_CREATIVES,
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			);
		}

		/*
		 * Advertiser asks that need a staff decision: a submitted edit to a
		 * running campaign, or a request for a transition only staff can make.
		 *
		 * Both are stored as meta on the campaign rather than in a queue table,
		 * so this is the query that makes them findable. Until it existed there
		 * was no screen, no count and no notification carrying them, and an
		 * advertiser could submit a change that nobody was ever told about.
		 */
		if ( $pending_requests_only ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded staff queue; both keys are written only by the change workflow.
				'relation' => 'OR',
				array(
					'key'     => Campaign_Repository::META_PENDING_EDITS_SENT,
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
				array(
					'key'     => Campaign_Repository::META_ACTION_REQUEST,
					'compare' => 'EXISTS',
				),
			);
		}

		if ( '' === $search ) {
			return $this->page_result( new \WP_Query( $args ) );
		}

		$or_advertiser = static fn ( string $title_match ): string => self::or_advertiser( $title_match, $search );

		add_filter( 'posts_search', $or_advertiser );

		try {
			return $this->page_result( new \WP_Query( $args ) );
		} finally {
			remove_filter( 'posts_search', $or_advertiser );
		}
	}

	/**
	 * Widens a title search to campaigns whose organization has the text in its name.
	 *
	 * For staff only, who may see every organization. `for_org()` must never
	 * use it: its search stays inside one tenant.
	 *
	 * @param string $title_match WordPress's own title condition, starting with AND.
	 * @param string $search      What was typed.
	 * @return string
	 */
	private static function or_advertiser( string $title_match, string $search ): string {
		global $wpdb;

		list( $as_typed, $encoded ) = Post_Title::likes( $search );

		// WordPress's condition is already escaped, and stays out of prepare():
		// a percent sign in it would be read as a placeholder.
		return " AND ( ( 1 = 1 {$title_match} ) OR {$wpdb->posts}.ID IN ( " . $wpdb->prepare(
			'SELECT link.post_id FROM %i link INNER JOIN %i org ON org.ID = link.meta_value WHERE link.meta_key = %s AND org.post_type = %s AND ( org.post_title LIKE %s OR org.post_title LIKE %s )',
			$wpdb->postmeta,
			$wpdb->posts,
			Campaign_Repository::META_ORG_ID,
			Post_Types::ORGANIZATION,
			$as_typed,
			$encoded
		) . ' ) )';
	}

	/**
	 * How many campaigns are waiting on a staff decision about a request.
	 *
	 * Drives the queue tab and the menu badge from one query, so the number on
	 * the menu and the number of rows behind it cannot disagree.
	 *
	 * @return int
	 */
	public function campaigns_with_pending_requests(): int {
		return $this->for_review( Post_Statuses::all(), 1, false, true )['total'];
	}

	/**
	 * Number of campaigns with creative work awaiting review: replacements, or
	 * new creatives waiting to be published.
	 *
	 * @return int
	 */
	public function campaigns_with_pending_updates(): int {
		$query = new \WP_Query(
			array(
				'post_type'              => Post_Types::CAMPAIGN,
				'post_status'            => Post_Statuses::all(),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Count for the dedicated staff update queue.
					'relation' => 'OR',
					array(
						'key'     => Campaign_Repository::META_PENDING_UPDATES,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
					array(
						'key'     => Campaign_Repository::META_PENDING_CREATIVES,
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * How many campaigns sit in each of the given statuses.
	 *
	 * One query for the whole set rather than one per status: the queue's tabs
	 * all need a number, and five COUNT queries to draw five tabs is how an
	 * admin screen becomes the slowest page on the site.
	 *
	 * @param array<int, string> $statuses Campaign statuses to count.
	 * @return array<string, int> Status slug to count, including zeroes.
	 */
	public function count_by_status( array $statuses ): array {
		$counts = array();

		foreach ( $statuses as $status ) {
			if ( is_string( $status ) && Post_Statuses::is_valid( $status ) ) {
				$counts[ $status ] = 0;
			}
		}

		if ( array() === $counts ) {
			return array();
		}

		$totals = (array) wp_count_posts( Post_Types::CAMPAIGN );

		foreach ( array_keys( $counts ) as $status ) {
			$counts[ $status ] = isset( $totals[ $status ] ) ? (int) $totals[ $status ] : 0;
		}

		return $counts;
	}

	/**
	 * One organization's newest campaigns.
	 *
	 * Scoped by organization in the query rather than filtered afterwards. The
	 * array-filtering version works until somebody adds pagination, at which
	 * point page two is short for reasons nobody can explain, and the fix that
	 * suggests itself is to remove the filter.
	 *
	 * @param int                $org_id Organization id.
	 * @param int                $page Page number.
	 * @param array<int, string> $statuses Statuses to include, or empty for every status.
	 * @param string             $search   Words to find in the campaign name, or '' for none.
	 * @param int                $per_page Rows per page.
	 * @return array{ids: array<int, int>, total: int, pages: int}
	 */
	public function for_org( int $org_id, int $page, array $statuses = array(), string $search = '', int $per_page = Campaign_Repository::PAGE_SIZE ): array {
		if ( $org_id <= 0 ) {
			return array(
				'ids'   => array(),
				'total' => 0,
				'pages' => 0,
			);
		}

		$args = array(
			'post_type'              => Post_Types::CAMPAIGN,

			/*
			 * Narrowed to our own statuses whatever the caller asked for.
			 * An unrecognised status reaching `WP_Query` would be dropped
			 * by WordPress and the query would widen to its default, which
			 * is `publish` — a status no campaign ever has, so the list
			 * would come back empty and read as "you have no campaigns".
			 */
			'post_status'            => self::requested_statuses( $statuses ),
			'posts_per_page'         => max( 1, min( 100, $per_page ) ),
			'paged'                  => max( 1, $page ),
			'fields'                 => 'ids',
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'update_post_term_cache' => false,
			'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- This indexed meta predicate is the tenant scope.
				array(
					'key'   => Campaign_Repository::META_ORG_ID,
					'value' => (string) $org_id,
				),
			),
		);

		/*
		 * **The search narrows the tenant query; it never replaces it.** The
		 * organization predicate above is in the same query, so a name that
		 * matches only another organization's campaign finds nothing. Names
		 * only: a campaign has no body an advertiser wrote, and matching
		 * excerpts or content would surface rows for text nobody can see.
		 */
		$search = trim( $search );

		if ( '' !== $search ) {
			$args['s']              = $search;
			$args['search_columns'] = array( 'post_title' );
		}

		return $this->page_result( new \WP_Query( $args ) );
	}

	/**
	 * How many of an organization's campaigns are in the given statuses.
	 *
	 * One id and the found-rows count, with no caches primed: a dashboard tile
	 * needs the number, not twenty campaigns it will never draw.
	 *
	 * @param int                $org_id   Organization id.
	 * @param array<int, string> $statuses Statuses to include, or empty for every status.
	 * @return int
	 */
	public function count_for_org( int $org_id, array $statuses = array() ): int {
		if ( $org_id <= 0 ) {
			return 0;
		}

		$query = new \WP_Query(
			array(
				'post_type'              => Post_Types::CAMPAIGN,
				'post_status'            => self::requested_statuses( $statuses ),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- This indexed meta predicate is the tenant scope.
					array(
						'key'   => Campaign_Repository::META_ORG_ID,
						'value' => (string) $org_id,
					),
				),
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * The statuses a query may ask for, always a subset of ours.
	 *
	 * @param array<int, string> $statuses Requested statuses, or empty for all.
	 * @return array<int, string>
	 */
	private static function requested_statuses( array $statuses ): array {
		$allowed = array_values( array_intersect( $statuses, Post_Statuses::all() ) );

		return array() === $allowed ? Post_Statuses::all() : $allowed;
	}

	/**
	 * Complete live set for one placement, lowest id first.
	 *
	 * Fill rotates equally among this list. Order is stable so a test can name
	 * the members; it is not a serving priority.
	 *
	 * @param int $placement_id Placement id.
	 * @return array<int, int>
	 */
	public function live_ids_for_placement( int $placement_id ): array {
		if ( $placement_id <= 0 ) {
			return array();
		}

		$ids       = array();
		$offset    = 0;
		$page_size = 100;

		do {
			$page = get_posts(
				array(
					'post_type'              => Post_Types::CAMPAIGN,
					'post_status'            => Post_Statuses::LIVE,
					'numberposts'            => $page_size,
					'offset'                 => $offset,
					'fields'                 => 'ids',
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded live set for one placement.
						array(
							'key'     => Campaign_Repository::META_PLACEMENT_ID,
							'value'   => $placement_id,
							'compare' => '=',
							'type'    => 'NUMERIC',
						),
					),
				)
			);

			$page       = array_map( 'intval', $page );
			$page_count = count( $page );
			$ids        = array_merge( $ids, $page );
			$offset    += $page_count;
		} while ( $page_size === $page_count );

		return array_values( $ids );
	}

	/**
	 * Normalizes an ids-only WP_Query page.
	 *
	 * @param \WP_Query $query Completed query.
	 * @return array{ids: array<int, int>, total: int, pages: int}
	 */
	private function page_result( \WP_Query $query ): array {
		$ids = array();

		foreach ( $query->posts as $post ) {
			$ids[] = $post instanceof \WP_Post ? (int) $post->ID : (int) $post;
		}

		return array(
			'ids'   => $ids,
			'total' => (int) $query->found_posts,
			'pages' => (int) $query->max_num_pages,
		);
	}
}
