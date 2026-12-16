<?php
/**
 * View data for the portal's Proposals screens.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Portal;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Workflow\Proposal_Responses;

/**
 * Formats what Proposal_Responses allows a member to see.
 *
 * Every value comes from the workflow's member-facing shape, so nothing here
 * can reach a field the workflow left out (list prices, discounts, the staff
 * owner). Text is returned raw; the templates escape it.
 *
 * @phpstan-import-type Offer from Proposal_Responses
 */
final class Proposals_View_Data {

	/**
	 * Constructor.
	 *
	 * @param View_Data           $view      Which organization the screen is about.
	 * @param Proposal_Responses  $responses The advertiser's proposal workflow.
	 * @param Package_Repository  $packages  Package names.
	 * @param Campaign_Repository $campaigns Whether a line's campaign still exists.
	 * @param Org_Repository      $orgs      The buying organization's name.
	 */
	public function __construct(
		private readonly View_Data $view,
		private readonly Proposal_Responses $responses,
		private readonly Package_Repository $packages,
		private readonly Campaign_Repository $campaigns,
		private readonly Org_Repository $orgs
	) {
	}

	/**
	 * The organization's proposals, or null without an organization.
	 *
	 * @return array{org_name: string, rows: list<array{id: int, state: string, total: string, lines: int, expires: string, created: string, url: string}>}|null
	 */
	public function page(): ?array {
		$org_id = $this->view->org_id();
		$offers = 0 === $org_id ? null : $this->responses->for_org( $org_id );

		if ( null === $offers || is_wp_error( $offers ) ) {
			return null;
		}

		$rows = array();

		foreach ( $offers as $offer ) {
			$rows[] = array(
				'id'      => $offer['id'],
				'state'   => $offer['state'],
				'total'   => '' === $offer['currency'] ? '' : Money::format( $offer['total_minor'], $offer['currency'] ),
				'lines'   => count( $offer['lines'] ),
				'expires' => self::date( $offer['expires_at_ts'] ),
				'created' => self::date( $offer['created_at_ts'] ),
				'url'     => Routes::url( Request::ROUTE_PROPOSALS, $offer['id'] ),
			);
		}

		return array(
			'org_name' => $this->view->org_name(),
			'rows'     => $rows,
		);
	}

	/**
	 * One proposal, or null when the caller may not see it.
	 *
	 * @param int $id Proposal.
	 * @return array{id: int, state: string, version: int, terms_token: string, note: string, request_note: string, decision_note: string, total: string, expires: string, decided: string, can_answer: bool, lines: list<array{package: string, dates: string, goal: string, price: string, url: string}>}|null
	 */
	public function offer( int $id ): ?array {
		$offer = $this->responses->offer( $id );

		if ( is_wp_error( $offer ) ) {
			return null;
		}

		$lines = array();

		foreach ( $offer['lines'] as $line ) {
			$lines[] = array(
				'package' => $this->packages->name( $line['package_id'] ),
				'dates'   => self::date( $line['start_ts'] ) . ' – ' . self::date( $line['end_ts'] ),
				'goal'    => self::goal( $line['goal_type'], $line['goal_amount'] ),
				'price'   => Money::format( $line['price_minor'], $offer['currency'] ),
				'url'     => $this->campaign_url( $line['campaign_id'] ),
			);
		}

		return array(
			'id'            => $offer['id'],
			'state'         => $offer['state'],
			'version'       => $offer['version'],
			'terms_token'   => $offer['terms_token'],
			'note'          => $offer['note'],
			'request_note'  => $offer['request_note'],
			'decision_note' => $offer['decision_note'],
			'total'         => '' === $offer['currency'] ? '' : Money::format( $offer['total_minor'], $offer['currency'] ),
			'expires'       => self::date( $offer['expires_at_ts'] ),
			'decided'       => self::date( $offer['decided_at_ts'] ),
			'can_answer'    => $offer['can_answer'],
			'lines'         => $lines,
		);
	}

	/**
	 * An accepted proposal as a printable insertion order, or null when the
	 * caller may not see it or it was never accepted.
	 *
	 * @param int $id Proposal.
	 * @return array{number: int, site: string, organization: string, version: int, accepted_by: string, accepted: string, total: string, lines: list<array{package: string, dates: string, goal: string, price: string}>}|null
	 */
	public function insertion_order( int $id ): ?array {
		$order = $this->responses->insertion_order( $id );

		if ( is_wp_error( $order ) ) {
			return null;
		}

		$lines = array();

		foreach ( $order['lines'] as $line ) {
			$lines[] = array(
				'package' => $this->packages->name( $line['package_id'] ),
				'dates'   => self::date( $line['start_ts'] ) . ' – ' . self::date( $line['end_ts'] ),
				'goal'    => self::goal( $line['goal_type'], $line['goal_amount'] ),
				'price'   => Money::format( $line['price_minor'], $order['currency'] ),
			);
		}

		$accepted_by = get_userdata( $order['decided_by'] );

		return array(
			'number'       => $order['id'],
			'site'         => (string) get_bloginfo( 'name' ),
			'organization' => $this->orgs->name( $order['org_id'] ),
			'version'      => $order['version'],
			'accepted_by'  => $accepted_by instanceof \WP_User ? $accepted_by->display_name : '',
			'accepted'     => self::date( $order['decided_at_ts'] ),
			'total'        => Money::format( $order['total_minor'], $order['currency'] ),
			'lines'        => $lines,
		);
	}

	/**
	 * A goal in words, or '' when the package's own applies.
	 *
	 * @param string $type   impressions or clicks.
	 * @param int    $amount Target.
	 * @return string
	 */
	private static function goal( string $type, int $amount ): string {
		if ( $amount <= 0 ) {
			return '';
		}

		return 'clicks' === $type
			/* translators: %s: number of clicks. */
			? sprintf( _n( '%s click', '%s clicks', $amount, 'aggressive-ads' ), number_format_i18n( $amount ) )
			/* translators: %s: number of impressions. */
			: sprintf( _n( '%s impression', '%s impressions', $amount, 'aggressive-ads' ), number_format_i18n( $amount ) );
	}

	/**
	 * The portal page of the campaign a line became, or '' before it exists
	 * or once it is deleted. The page itself decides who may open it.
	 *
	 * @param int $campaign_id Campaign, or 0.
	 * @return string
	 */
	private function campaign_url( int $campaign_id ): string {
		return $campaign_id > 0 && $this->campaigns->exists( $campaign_id )
			? Routes::url( Request::ROUTE_CAMPAIGNS, $campaign_id )
			: '';
	}

	/**
	 * A site-local date, or '' for none.
	 *
	 * @param int $ts Unix time.
	 * @return string
	 */
	private static function date( int $ts ): string {
		return $ts > 0 ? (string) wp_date( (string) get_option( 'date_format' ), $ts ) : '';
	}
}
