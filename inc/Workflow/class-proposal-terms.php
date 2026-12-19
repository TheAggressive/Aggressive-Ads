<?php
/**
 * The commercial terms a campaign was accepted on, and their lock.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use WP_Error;

/**
 * A campaign converted from an accepted proposal line keeps that line's
 * package, placements, dates, price, currency and goal (#282).
 *
 * One answer for every surface that could change them: the campaign editor
 * screens a save, the live change workflow refuses a change request, the
 * line-item editor refuses a goal change, and the approval guard refuses a
 * campaign whose stored terms no longer match the line however they changed.
 *
 * Reads repositories only. The state machine depends on its guards, so this
 * class cannot depend on the state machine or on the conversion workflow.
 *
 * @phpstan-import-type Terms from Proposal_Repository
 */
final class Proposal_Terms {

	/**
	 * Campaign fields an accepted proposal fixes. Price and currency are not
	 * editable fields at all: they come with the package, which is locked.
	 */
	public const LOCKED_FIELDS = array( 'package_id', 'placement_ids', 'start_ts', 'end_ts' );

	/**
	 * Constructor.
	 *
	 * @param Proposal_Repository  $proposals  Accepted lines.
	 * @param Campaign_Repository  $campaigns  The campaign as stored.
	 * @param Line_Item_Repository $line_items Its delivery goal.
	 */
	public function __construct(
		private readonly Proposal_Repository $proposals,
		private readonly Campaign_Repository $campaigns,
		private readonly Line_Item_Repository $line_items
	) {
	}

	/**
	 * The accepted terms behind a campaign, or null when it has none.
	 *
	 * @param int $campaign_id Campaign.
	 * @return Terms|WP_Error|null
	 */
	public function of( int $campaign_id ): array|WP_Error|null {
		return $this->proposals->terms_for_campaign( $campaign_id );
	}

	/**
	 * Screens an editor save. A locked field posted unchanged is dropped, so
	 * re-saving a form that shows the agreed package cannot re-price it at
	 * list; a locked field posted changed refuses the save.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $fields      Posted fields.
	 * @return array<string, mixed>|WP_Error
	 */
	public function screen( int $campaign_id, array $fields ): array|WP_Error {
		$posted = array_intersect( self::LOCKED_FIELDS, array_keys( $fields ) );

		if ( array() === $posted ) {
			return $fields;
		}

		$terms = $this->of( $campaign_id );

		if ( is_wp_error( $terms ) ) {
			return $terms;
		}

		if ( null === $terms ) {
			return $fields;
		}

		foreach ( $posted as $field ) {
			if ( $this->differs( $campaign_id, $field, $fields[ $field ] ) ) {
				return self::locked( $field );
			}
		}

		return array_diff_key( $fields, array_flip( self::LOCKED_FIELDS ) );
	}

	/**
	 * The first locked field a change set touches, or '' when it touches none
	 * or the campaign has no accepted terms.
	 *
	 * @param int                  $campaign_id Campaign.
	 * @param array<string, mixed> $edits       Proposed changes.
	 * @return string
	 */
	public function touched( int $campaign_id, array $edits ): string {
		$touched = array_intersect( self::LOCKED_FIELDS, array_keys( $edits ) );
		$terms   = $this->of( $campaign_id );

		if ( array() === $touched || null === $terms ) {
			return '';
		}

		if ( is_wp_error( $terms ) ) {
			return (string) reset( $touched );
		}

		foreach ( self::LOCKED_FIELDS as $field ) {
			if ( array_key_exists( $field, $edits ) && $this->differs( $campaign_id, $field, $edits[ $field ] ) ) {
				return $field;
			}
		}

		return '';
	}

	/**
	 * Whether a campaign's stored terms are still the ones accepted. A
	 * campaign with no accepted terms always matches.
	 *
	 * @param int $campaign_id Campaign.
	 * @return bool
	 */
	public function matches( int $campaign_id ): bool {
		$terms = $this->of( $campaign_id );

		if ( null === $terms ) {
			return true;
		}

		if ( is_wp_error( $terms ) || ! $terms['agreement_valid'] || $this->campaigns->org_id( $campaign_id ) !== $terms['org_id'] ) {
			return false;
		}

		if ( $this->campaigns->package_id( $campaign_id ) !== $terms['package_id']
			|| $this->campaigns->start_ts( $campaign_id ) !== $terms['start_ts']
			|| $this->campaigns->end_ts( $campaign_id ) !== $terms['end_ts']
			|| $this->campaigns->budget_cents( $campaign_id ) !== $terms['price_minor']
			|| $this->campaigns->currency( $campaign_id ) !== $terms['currency'] ) {
			return false;
		}

		if ( '' === $terms['goal_type'] ) {
			return true;
		}

		$line_item = $this->line_items->default_for_campaign( $campaign_id );

		if ( null === $line_item ) {
			return false;
		}

		$goal_type   = (string) ( $line_item['goal_type'] ?? '' );
		$goal_amount = (int) ( $line_item['goal_amount'] ?? 0 );

		return $goal_type === $terms['goal_type'] && $goal_amount === $terms['goal_amount'];
	}

	/**
	 * The approval guard, as the state machine calls it.
	 *
	 * @return callable(int): (true|WP_Error)
	 */
	public function as_guard(): callable {
		return fn ( int $campaign_id ): true|WP_Error => $this->matches( $campaign_id )
			? true
			: new WP_Error(
				'aggr_proposal_terms_changed',
				__( 'This campaign no longer matches the proposal it was accepted from, so it cannot be approved. Send a new proposal for different terms.', 'aggressive-ads' ),
				array( 'status' => 409 )
			);
	}

	/**
	 * Refusal for a change to a locked field.
	 *
	 * @param string $field The field.
	 * @return WP_Error
	 */
	public static function locked( string $field ): WP_Error {
		return new WP_Error(
			'aggr_campaign_terms_locked',
			__( 'These terms were agreed in a proposal and cannot be changed. Ask the publisher for a new proposal.', 'aggressive-ads' ),
			array(
				'status' => 409,
				'field'  => $field,
			)
		);
	}

	/**
	 * Whether a posted value differs from the stored one.
	 *
	 * @param int    $campaign_id Campaign.
	 * @param string $field       A locked field.
	 * @param mixed  $value       Posted value.
	 * @return bool
	 */
	private function differs( int $campaign_id, string $field, mixed $value ): bool {
		if ( 'placement_ids' === $field ) {
			$posted = is_array( $value ) ? array_values( array_unique( array_filter( array_map( 'absint', $value ) ) ) ) : array();
			$stored = array_map( 'intval', $this->campaigns->placement_ids( $campaign_id ) );
			sort( $posted );
			sort( $stored );

			return $posted !== $stored;
		}

		$stored = match ( $field ) {
			'package_id' => $this->campaigns->package_id( $campaign_id ),
			'start_ts'   => $this->campaigns->start_ts( $campaign_id ),
			default      => $this->campaigns->end_ts( $campaign_id ),
		};

		return ( is_scalar( $value ) ? (int) $value : -1 ) !== $stored;
	}
}
