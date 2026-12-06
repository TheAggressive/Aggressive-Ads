<?php
/**
 * Delivery terms a package presets for the campaigns sold from it.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Domain\Line_Item_Rules;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_Error;

/**
 * A package's line-item strategy: validated, versioned, and written onto a
 * campaign's default line item when the package is chosen (#281).
 *
 * **A configuration factory, not a second campaign model.** Terms are the same
 * fields a line item already has, checked by `Line_Item_Validator`, and they
 * become an ordinary line item that stays editable by the ordinary workflow.
 * Nothing reads a package at serve time.
 *
 * **When terms are applied.** On a package selection saved through
 * `Campaign_Editor`, when the campaign has not already received this
 * package's current terms. Re-saving the same package changes nothing, so a
 * line item somebody edited keeps the edit. Moving to a package whose terms
 * changed, or to another package, rewrites the strategy; moving to a package
 * that presets nothing resets it to `Line_Item_Rules::STRATEGY_DEFAULTS`, so
 * the old package's caps do not travel with the campaign. A package that has
 * never had terms leaves a line item alone, which is every campaign that
 * predates this.
 *
 * A running campaign changes package through `Live_Package_Change`, which
 * does not save through the editor: its strategy is not rewritten mid-flight.
 */
final class Package_Terms {

	/** Write attempts before giving up, re-reading the line item's revision each time. */
	private const ATTEMPTS = 2;

	/**
	 * Constructor.
	 *
	 * @param Package_Repository   $packages   The catalogue.
	 * @param Campaign_Repository  $campaigns  Where the applied marker is kept.
	 * @param Line_Item_Repository $line_items The default line item.
	 * @param Line_Item_Validator  $validator  The line item's own field rules.
	 */
	public function __construct(
		private readonly Package_Repository $packages,
		private readonly Campaign_Repository $campaigns,
		private readonly Line_Item_Repository $line_items,
		private readonly Line_Item_Validator $validator
	) {
	}

	/**
	 * Validates a terms set for storage.
	 *
	 * @param mixed $terms Candidate terms: an object of strategy fields, or empty.
	 * @return array<string, int|string>|WP_Error Clean terms, encoded as a line item stores them.
	 */
	public function clean( mixed $terms ): array|WP_Error {
		if ( ! is_array( $terms ) ) {
			return $this->invalid( '' );
		}

		if ( array() === $terms ) {
			return array();
		}

		foreach ( array_keys( $terms ) as $field ) {
			if ( ! array_key_exists( (string) $field, Line_Item_Rules::STRATEGY_DEFAULTS ) ) {
				return $this->invalid( (string) $field );
			}
		}

		// Checked against the defaults, so a cap or goal the terms leave out
		// is judged against what the line item would really hold.
		$clean = $this->validator->validate( $terms, Line_Item_Rules::STRATEGY_DEFAULTS );

		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		ksort( $clean );

		return $clean;
	}

	/**
	 * The complete strategy a campaign on this package starts with.
	 *
	 * @param int $package_id Package post id.
	 * @return array<string, int|string>|WP_Error
	 */
	public function strategy_for( int $package_id ): array|WP_Error {
		$terms = $this->clean( $this->packages->line_item_terms( $package_id ) );

		if ( is_wp_error( $terms ) ) {
			return new WP_Error(
				'aggr_package_misconfigured',
				__( 'That package is not configured completely. Please choose another package or get in touch.', 'aggressive-ads' ),
				array(
					'status' => 422,
					'field'  => 'package_id',
				)
			);
		}

		return array_merge( Line_Item_Rules::STRATEGY_DEFAULTS, $terms );
	}

	/**
	 * Writes the package's strategy onto the default line item when it is due.
	 *
	 * @param int $campaign_id Campaign post id.
	 * @param int $package_id  Selected package, or zero for none.
	 * @return bool Whether the line item now holds what the selection promises.
	 */
	public function apply( int $campaign_id, int $package_id ): bool {
		$version = $package_id > 0 ? $this->packages->terms_version( $package_id ) : 0;
		$marker  = $package_id . ':' . $version;
		$applied = $this->campaigns->applied_package_terms( $campaign_id );

		if ( $applied === $marker ) {
			return true;
		}

		$was_preset = '' !== $applied && (int) substr( (string) strrchr( $applied, ':' ), 1 ) > 0;

		if ( 0 === $version && ! $was_preset ) {
			$this->campaigns->set_applied_package_terms( $campaign_id, $marker );

			return true;
		}

		$strategy = $package_id > 0 ? $this->strategy_for( $package_id ) : Line_Item_Rules::STRATEGY_DEFAULTS;

		if ( is_wp_error( $strategy ) ) {
			return false;
		}

		for ( $attempt = 0; $attempt < self::ATTEMPTS; ++$attempt ) {
			$row = $this->line_items->ensure_default( $campaign_id );

			if ( null === $row ) {
				return false;
			}

			if ( false !== $this->line_items->update( (int) $row['id'], $campaign_id, $strategy, (int) $row['revision'] ) ) {
				$this->campaigns->set_applied_package_terms( $campaign_id, $marker );

				return true;
			}
		}

		return false;
	}

	/**
	 * A terms set this plugin cannot store.
	 *
	 * @param string $field The field refused, or empty for the whole set.
	 */
	private function invalid( string $field ): WP_Error {
		return new WP_Error(
			'aggr_invalid_package_terms',
			__( 'Choose delivery terms a line item supports.', 'aggressive-ads' ),
			array(
				'status' => 422,
				'field'  => '' === $field ? 'line_item_terms' : 'line_item_terms.' . $field,
			)
		);
	}
}
