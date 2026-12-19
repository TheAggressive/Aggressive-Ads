<?php
/**
 * The opportunities list, with the facts behind each row.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Domain\Inventory_Availability;
use Aggressive\Ads\Domain\Sales_Opportunity_Rules;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Inventory_Availability_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Renewal_Repository;
use Aggressive\Ads\Repository\Sales_Opportunity_Repository;
use Aggressive\Ads\Repository\Shortfall_Repository;
use Aggressive\Ads\Workflow\Campaign_Renewals;
use WP_Error;

/**
 * Shapes opportunities for the staff list (#284).
 *
 * Each row carries the facts it was found on, worded here, so the screen shows
 * the same evidence the rule read. A fact that could not be read says so; it
 * is never left out, because a missing line looks like a clean answer.
 *
 * Staff-only: every caller checks `aggr_review_campaigns`.
 *
 * @phpstan-import-type Opportunity_Row from Sales_Opportunity_Repository
 * @phpstan-type Fact array{label: string, value: string}
 * @phpstan-type Action array{label: string, url: string}
 */
final class Sales_Opportunity_Data {

	/** Rows per page. */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param Sales_Opportunity_Repository      $opportunities What stands.
	 * @param Shortfall_Repository              $shortfalls    Measured delivery.
	 * @param Renewal_Repository                $offers        Renewal offers.
	 * @param Campaign_Renewals                 $renewals      Whether, and as what, a campaign renews.
	 * @param Inventory_Availability_Repository $availability  The advertiser's own availability answer.
	 * @param Campaign_Repository               $campaigns     Titles, dates and placements.
	 * @param Package_Repository                $packages      Package names.
	 * @param Org_Repository                    $orgs          Organization names.
	 */
	public function __construct(
		private readonly Sales_Opportunity_Repository $opportunities,
		private readonly Shortfall_Repository $shortfalls,
		private readonly Renewal_Repository $offers,
		private readonly Campaign_Renewals $renewals,
		private readonly Inventory_Availability_Repository $availability,
		private readonly Campaign_Repository $campaigns,
		private readonly Package_Repository $packages,
		private readonly Org_Repository $orgs
	) {
	}

	/**
	 * One page of the list, most urgent first.
	 *
	 * @param string $kind One kind, or '' for all.
	 * @param int    $page 1-based page.
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}|WP_Error
	 */
	public function view( string $kind, int $page ): array|WP_Error {
		$now    = time();
		$page   = max( 1, $page );
		$totals = array();

		foreach ( '' === $kind ? Sales_Opportunity_Rules::KINDS : array( $kind ) as $one ) {
			$count = $this->opportunities->count( $one, $now );

			if ( null === $count ) {
				return self::unavailable();
			}

			$totals[ $one ] = $count;
		}

		$found = array();

		foreach ( Sales_Opportunity_Rules::slices( $totals, $page, self::PER_PAGE ) as $one => $slice ) {
			$rows = $this->opportunities->slice( $one, $now, $slice['offset'], $slice['limit'] );

			if ( null === $rows ) {
				return self::unavailable();
			}

			foreach ( $rows as $row ) {
				$found[] = array(
					'kind' => $one,
					'row'  => $row,
				);
			}
		}

		return array(
			'rows'    => $this->shape_all( $found, $now ),
			'total'   => array_sum( $totals ),
			'page'    => $page,
			'perPage' => self::PER_PAGE,
		);
	}

	/**
	 * Every row on the page, with what they share read once.
	 *
	 * @param list<array{kind: string, row: Opportunity_Row}> $found Rows and their kinds.
	 * @param int                                             $now   Clock.
	 * @return list<array<string, mixed>>
	 */
	private function shape_all( array $found, int $now ): array {
		$rows    = array_column( $found, 'row' );
		$orgs    = array_column( $rows, 'org_id' );
		$history = $this->opportunities->renewal_history( $orgs );
		$shaped  = array();

		$this->campaigns->prime( array_merge( array_column( $rows, 'campaign_id' ), $orgs ) );

		foreach ( $found as $one ) {
			$row     = $one['row'];
			$exists  = $this->campaigns->exists( $row['campaign_id'] );
			$details = match ( $one['kind'] ) {
				Sales_Opportunity_Rules::ENDING_SOON => $this->ending( $row, $now ),
				Sales_Opportunity_Rules::LAPSED      => $this->lapsed( $row, $now ),
				default                              => $this->shortfall( $row, $one['kind'] ),
			};

			if ( Sales_Opportunity_Rules::ENDING_SOON === $one['kind'] || Sales_Opportunity_Rules::LAPSED === $one['kind'] ) {
				$details['facts'][] = self::fact( __( 'Earlier renewals', 'aggressive-ads' ), self::history_text( $history, $row['org_id'] ) );
			}

			$shaped[] = array(
				'id'           => $one['kind'] . ':' . $row['subject_id'],
				'kind'         => $one['kind'],
				'subjectId'    => $row['subject_id'],
				'fact'         => $row['fact'],
				'organization' => $this->orgs->name( $row['org_id'] ),
				'campaign'     => $exists ? $this->campaigns->title( $row['campaign_id'] ) : __( '(deleted campaign)', 'aggressive-ads' ),
				'campaignUrl'  => $exists ? Review_Screen::campaign_url( $row['campaign_id'] ) : '',
				'rule'         => self::rule( $one['kind'] ),
				'facts'        => $details['facts'],
				'actionLabel'  => $details['action']['label'],
				'actionUrl'    => $details['action']['url'],
			);
		}

		return $shaped;
	}

	/**
	 * The rule a kind of suggestion follows, in one sentence.
	 *
	 * @param string $kind Kind.
	 */
	private static function rule( string $kind ): string {
		return match ( $kind ) {
			Sales_Opportunity_Rules::UNDER_DELIVERED => __( 'Finished short of its delivery goal, and nobody has decided what to do about it.', 'aggressive-ads' ),
			Sales_Opportunity_Rules::BEHIND_PACE     => __( 'Past half its flight and behind the pace its delivery goal needs.', 'aggressive-ads' ),
			Sales_Opportunity_Rules::ENDING_SOON     => sprintf(
				/* translators: %d: number of days. */
				_n( 'Running, ends within %d day, and has no renewal.', 'Running, ends within %d days, and has no renewal.', Sales_Opportunity_Rules::ENDING_WITHIN_DAYS, 'aggressive-ads' ),
				Sales_Opportunity_Rules::ENDING_WITHIN_DAYS
			),
			default                                  => sprintf(
				/* translators: %d: number of days. */
				_n( 'Last campaign ended at least %d day ago, with nothing booked and no open proposal since.', 'Last campaign ended at least %d days ago, with nothing booked and no open proposal since.', Sales_Opportunity_Rules::LAPSED_AFTER_DAYS, 'aggressive-ads' ),
				Sales_Opportunity_Rules::LAPSED_AFTER_DAYS
			),
		};
	}

	/**
	 * A flight short of, or behind on, its goal.
	 *
	 * @param array  $row  Opportunity.
	 * @param string $kind Which of the two.
	 * @return array{facts: list<Fact>, action: Action}
	 *
	 * @phpstan-param Opportunity_Row $row
	 */
	private function shortfall( array $row, string $kind ): array {
		$shortfall = $this->shortfalls->find( $row['subject_id'] );
		$facts     = array( self::fact( _x( 'Found', 'when under-delivery was found', 'aggressive-ads' ), self::day( $row['fact'] ) ) );

		if ( null === $shortfall ) {
			array_unshift( $facts, self::fact( __( 'Delivered', 'aggressive-ads' ), self::unread() ) );
		} else {
			array_unshift(
				$facts,
				self::fact(
					__( 'Delivered', 'aggressive-ads' ),
					sprintf(
						/* translators: 1: delivered count, 2: goal, 3: metric such as "impressions". */
						__( '%1$s of %2$s %3$s', 'aggressive-ads' ),
						number_format_i18n( $shortfall['delivered'] ),
						number_format_i18n( $shortfall['goal'] ),
						'clicks' === $shortfall['metric'] ? __( 'clicks', 'aggressive-ads' ) : __( 'impressions', 'aggressive-ads' )
					)
				)
			);
		}

		if ( Sales_Opportunity_Rules::UNDER_DELIVERED === $kind ) {
			return array(
				'facts'  => $facts,
				'action' => self::action( __( 'Resolve under-delivery', 'aggressive-ads' ), Shortfall_Screen::url() ),
			);
		}

		$facts[] = self::fact( _x( 'Ends', 'when a campaign ends', 'aggressive-ads' ), self::day( $this->campaigns->end_ts( $row['campaign_id'] ) ) );

		return array(
			'facts'  => $facts,
			'action' => $this->open_campaign( $row['campaign_id'] ),
		);
	}

	/**
	 * A campaign about to end.
	 *
	 * @param array $row Opportunity.
	 * @param int   $now Clock.
	 * @return array{facts: list<Fact>, action: Action}
	 *
	 * @phpstan-param Opportunity_Row $row
	 */
	private function ending( array $row, int $now ): array {
		$campaign  = $row['campaign_id'];
		$renewable = $this->renewals->can_renew( $campaign );
		$terms     = true === $renewable ? $this->renewals->terms( $campaign ) : null;
		$facts     = array(
			self::fact( _x( 'Ends', 'when a campaign ends', 'aggressive-ads' ), self::day( $row['fact'] ) ),
			self::fact( __( 'Package', 'aggressive-ads' ), $this->packages->name( $this->campaigns->package_id( $campaign ) ) ),
		);

		if ( null === $terms ) {
			$facts[] = self::fact( _x( 'Renewal', 'whether a campaign can be renewed', 'aggressive-ads' ), is_wp_error( $renewable ) ? $renewable->get_error_message() : self::unread() );

			return array(
				'facts'  => $facts,
				'action' => self::propose( $row['org_id'] ),
			);
		}

		$offer   = $this->offers->for_source( $campaign );
		$facts[] = self::fact( _x( 'Renewal', 'whether a campaign can be renewed', 'aggressive-ads' ), self::offer_text( $offer['state'] ?? '' ) );
		$facts[] = self::fact(
			__( 'Next flight', 'aggressive-ads' ),
			sprintf(
				/* translators: 1: first day, 2: last day, 3: price with its currency. */
				__( '%1$s to %2$s, %3$s', 'aggressive-ads' ),
				self::day( $terms['start_ts'] ),
				self::day( $terms['end_ts'] ),
				Money::format( $terms['price_minor'], $terms['currency'] )
			)
		);
		$facts[] = self::fact( __( 'Same placements then', 'aggressive-ads' ), $this->availability_text( $campaign, $terms['start_ts'], $terms['end_ts'], $now ) );

		return array(
			'facts'  => $facts,
			'action' => $this->open_campaign( $campaign ),
		);
	}

	/**
	 * An advertiser who has not come back.
	 *
	 * @param array $row Opportunity.
	 * @param int   $now Clock.
	 * @return array{facts: list<Fact>, action: Action}
	 *
	 * @phpstan-param Opportunity_Row $row
	 */
	private function lapsed( array $row, int $now ): array {
		$days = (int) floor( ( $now - $row['fact'] ) / DAY_IN_SECONDS );

		return array(
			'facts'  => array(
				self::fact(
					__( 'Last campaign ended', 'aggressive-ads' ),
					sprintf(
						/* translators: 1: date, 2: number of days. */
						_n( '%1$s, %2$s day ago', '%1$s, %2$s days ago', $days, 'aggressive-ads' ),
						self::day( $row['fact'] ),
						number_format_i18n( $days )
					)
				),
				self::fact( __( 'Package', 'aggressive-ads' ), $this->packages->name( $this->campaigns->package_id( $row['campaign_id'] ) ) ),
			),
			'action' => self::propose( $row['org_id'] ),
		);
	}

	/**
	 * Where a renewal offer has got to.
	 *
	 * @param string $state Renewal state, or '' when none was made.
	 */
	private static function offer_text( string $state ): string {
		return match ( $state ) {
			Renewal_Repository::OFFERED => __( 'Offered; the advertiser has not answered', 'aggressive-ads' ),
			Renewal_Repository::EXPIRED => __( 'Offered; the offer expired unanswered', 'aggressive-ads' ),
			Renewal_Repository::FAILED  => __( 'Accepted, but the new campaign could not be made', 'aggressive-ads' ),
			''                          => __( 'Not offered yet', 'aggressive-ads' ),
			default                     => __( 'Being made now', 'aggressive-ads' ),
		};
	}

	/**
	 * Whether the same placements are free for the next flight: the answer the
	 * advertiser would be given, so the two never disagree.
	 *
	 * @param int $campaign Campaign.
	 * @param int $start    Next flight's start.
	 * @param int $end      Next flight's end.
	 * @param int $now      Clock.
	 */
	private function availability_text( int $campaign, int $start, int $end, int $now ): string {
		$state = $this->availability->assess( $this->campaigns->placement_ids( $campaign ), $start, $end, $now );

		return match ( is_wp_error( $state ) ? '' : $state ) {
			Inventory_Availability::AVAILABLE   => __( 'Available', 'aggressive-ads' ),
			Inventory_Availability::UNAVAILABLE => __( 'Sold out for those dates', 'aggressive-ads' ),
			Inventory_Availability::LIMITED     => __( 'Not certain; check the Outlook', 'aggressive-ads' ),
			default                             => self::unread(),
		};
	}

	/**
	 * How the organization answered earlier renewals.
	 *
	 * @param array<int, array{renewed: int, declined: int, unanswered: int}>|null $history By organization, or null when unread.
	 * @param int                                                                  $org_id  Organization.
	 */
	private static function history_text( ?array $history, int $org_id ): string {
		if ( null === $history ) {
			return self::unread();
		}

		if ( ! isset( $history[ $org_id ] ) ) {
			return _x( 'None offered before', 'earlier renewals', 'aggressive-ads' );
		}

		return sprintf(
			/* translators: 1, 2, 3: counts of earlier renewal offers. */
			__( '%1$s accepted, %2$s declined, %3$s unanswered', 'aggressive-ads' ),
			number_format_i18n( $history[ $org_id ]['renewed'] ),
			number_format_i18n( $history[ $org_id ]['declined'] ),
			number_format_i18n( $history[ $org_id ]['unanswered'] )
		);
	}

	/**
	 * The way to the campaign itself.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Action
	 */
	private function open_campaign( int $campaign_id ): array {
		return self::action( __( 'Open campaign', 'aggressive-ads' ), $this->campaigns->exists( $campaign_id ) ? Review_Screen::campaign_url( $campaign_id ) : '' );
	}

	/**
	 * The way to a new proposal for an organization.
	 *
	 * @param int $org_id Organization.
	 * @return Action
	 */
	private static function propose( int $org_id ): array {
		return self::action( __( 'Write a proposal', 'aggressive-ads' ), Proposal_Screen::new_url( $org_id ) );
	}

	/**
	 * One labelled fact.
	 *
	 * @param string $label Label.
	 * @param string $value Value.
	 * @return Fact
	 */
	private static function fact( string $label, string $value ): array {
		return array(
			'label' => $label,
			'value' => '' === $value ? '—' : $value,
		);
	}

	/**
	 * One next step.
	 *
	 * @param string $label Label.
	 * @param string $url   Staff screen, or '' for none.
	 * @return Action
	 */
	private static function action( string $label, string $url ): array {
		return array(
			'label' => $label,
			'url'   => $url,
		);
	}

	/**
	 * A day in the site's timezone and format.
	 *
	 * @param int $at Unix time.
	 */
	private static function day( int $at ): string {
		return $at > 0 ? (string) wp_date( (string) get_option( 'date_format' ), $at ) : '';
	}

	/** What a fact says when it could not be read. */
	private static function unread(): string {
		return __( 'Could not be checked', 'aggressive-ads' );
	}

	/** The list could not be read, which is not the same as an empty one. */
	private static function unavailable(): WP_Error {
		return new WP_Error( 'aggr_opportunities_unavailable', __( 'The list could not be loaded.', 'aggressive-ads' ), array( 'status' => 500 ) );
	}
}
