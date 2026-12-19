<?php
/**
 * The staff list of discount codes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_Error;

/**
 * Shapes codes for the staff screen.
 *
 * Staff-only: every caller checks `aggr_manage_billing`.
 */
final class Campaign_Code_Data {

	/** Rows per page. */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Repository $codes    Codes and their uses.
	 * @param Package_Repository       $packages Package names.
	 */
	public function __construct(
		private readonly Campaign_Code_Repository $codes,
		private readonly Package_Repository $packages
	) {
	}

	/**
	 * One page of codes, newest first.
	 *
	 * @param int $page 1-based page.
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}|WP_Error
	 */
	public function view( int $page ): array|WP_Error {
		$page   = max( 1, $page );
		$found  = $this->codes->page( $page, self::PER_PAGE );
		$counts = null === $found ? null : $this->codes->counts( array_column( $found['rows'], 'id' ) );

		if ( null === $found || null === $counts ) {
			return new WP_Error( 'aggr_codes_unavailable', __( 'The codes could not be read. Please try again.', 'aggressive-ads' ), array( 'status' => 503 ) );
		}

		$this->packages->prime( array_values( array_unique( array_merge( ...array_column( $found['rows'], 'package_ids' ), ...array( array() ) ) ) ) );

		$now  = time();
		$rows = array();

		foreach ( $found['rows'] as $code ) {
			$uses = $counts[ $code['id'] ];

			$rows[] = array(
				'id'       => $code['id'],
				'code'     => $code['code'],
				'discount' => $code['percent'] > 0
					/* translators: %d: percentage. */
					? sprintf( __( '%d%% off', 'aggressive-ads' ), $code['percent'] )
					/* translators: %s: amount, e.g. USD 25.00. */
					: sprintf( __( '%s off', 'aggressive-ads' ), Money::format( $code['amount_minor'], $code['currency'] ) ),
				'covers'   => $this->covers( $code['package_ids'], $code['first_only'] ),
				'uses'     => $code['max_uses'] > 0
					/* translators: 1: times used. 2: most times it may be used. */
					? sprintf( __( '%1$s of %2$s', 'aggressive-ads' ), number_format_i18n( $uses ), number_format_i18n( $code['max_uses'] ) )
					: number_format_i18n( $uses ),
				// A first-campaign code is worth one use each, which `covers` already says.
				'perOrg'   => $code['first_only'] || 0 === $code['max_per_org'] ? '' : sprintf(
					/* translators: %s: how many campaigns each advertiser may use a code on. */
					__( '%s per advertiser', 'aggressive-ads' ),
					number_format_i18n( $code['max_per_org'] )
				),
				'dates'    => sprintf(
					/* translators: 1: start date. 2: end date. */
					__( '%1$s to %2$s', 'aggressive-ads' ),
					Review_Format::date( $code['starts_at'] > 0 ? $code['starts_at'] : $code['created_at'] ),
					Review_Format::date( $code['ends_at'] )
				),
				'standing' => Campaign_Code_Rules::standing( $code, $uses, $now ),
				'canEnd'   => Campaign_Code_Rules::ACTIVE === $code['state'],
				'note'     => $code['note'],
			);
		}

		return array(
			'rows'    => $rows,
			'total'   => $found['total'],
			'page'    => $page,
			'perPage' => self::PER_PAGE,
		);
	}

	/**
	 * Packages on sale, for choosing what a code covers.
	 *
	 * @return list<array{id: int, name: string, currency: string}>
	 */
	public function packages(): array {
		$ids = $this->packages->active_ids();

		$this->packages->prime( $ids );

		return array_map(
			fn ( int $id ): array => array(
				'id'       => $id,
				'name'     => $this->packages->name( $id ),
				'currency' => $this->packages->currency( $id ),
			),
			array_values( $ids )
		);
	}

	/**
	 * Who and what a code is for, in words.
	 *
	 * @param array<int, int> $package_ids Packages, or none for every one.
	 * @param bool            $first_only  Whether it is for first campaigns only.
	 */
	private function covers( array $package_ids, bool $first_only ): string {
		$packages = array() === $package_ids
			? __( 'Every package', 'aggressive-ads' )
			: implode( ', ', array_map( fn ( int $id ): string => $this->packages->exists( $id ) ? $this->packages->name( $id ) : __( 'A deleted package', 'aggressive-ads' ), $package_ids ) );

		return $first_only
			/* translators: %s: package names, or "Every package". */
			? sprintf( __( '%s, first campaigns only', 'aggressive-ads' ), $packages )
			: $packages;
	}
}
