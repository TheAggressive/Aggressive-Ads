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
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use WP_Error;

/**
 * Shapes codes for the staff screen.
 *
 * Staff-only: every caller checks `aggr_manage_billing`.
 *
 * @phpstan-import-type Code from Campaign_Code_Rules
 */
final class Campaign_Code_Data {

	/** Rows per page. */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Repository $codes    Codes and their uses.
	 * @param Package_Repository       $packages Package names.
	 * @param Org_Repository           $orgs     Organization names.
	 */
	public function __construct(
		private readonly Campaign_Code_Repository $codes,
		private readonly Package_Repository $packages,
		private readonly Org_Repository $orgs
	) {
	}

	/**
	 * One page of codes, newest first.
	 *
	 * @param int    $page   1-based page.
	 * @param string $search Text in a code, its note, its payment or its organization.
	 * @return array{rows: list<array<string, mixed>>, total: int, page: int, perPage: int}|WP_Error
	 */
	public function view( int $page, string $search = '' ): array|WP_Error {
		$page   = max( 1, $page );
		$found  = $this->codes->page( $page, self::PER_PAGE, $search );
		$counts = null === $found ? null : $this->codes->counts( array_column( $found['rows'], 'id' ) );

		if ( null === $found || null === $counts ) {
			return new WP_Error( 'aggr_codes_unavailable', __( 'The codes could not be read. Please try again.', 'aggressive-ads' ), array( 'status' => 503 ) );
		}

		$this->packages->prime( array_values( array_unique( array_merge( ...array_column( $found['rows'], 'package_ids' ), ...array( array() ) ) ) ) );

		$prepaid   = array_filter( $found['rows'], static fn ( array $code ): bool => Campaign_Code_Rules::PREPAID === $code['kind'] );
		$campaigns = $this->codes->campaigns_for( array_column( $prepaid, 'id' ) );
		$this->orgs->prime( array_column( $prepaid, 'org_id' ) );

		$now  = time();
		$rows = array();

		foreach ( $found['rows'] as $code ) {
			$uses = $counts[ $code['id'] ];

			$rows[] = array(
				'id'       => $code['id'],
				'code'     => $code['code'],
				'prepaid'  => Campaign_Code_Rules::PREPAID === $code['kind'],
				'discount' => $this->worth( $code ),
				'covers'   => $this->covers( $code ),
				'payment'  => Campaign_Code_Rules::PREPAID !== $code['kind'] ? '' : sprintf(
					/* translators: 1: how it was paid, e.g. "Check 1042". 2: the day it was paid. */
					__( '%1$s, paid %2$s', 'aggressive-ads' ),
					$code['payment_ref'],
					Review_Format::date( $code['paid_at'] )
				),
				'campaign' => isset( $campaigns[ $code['id'] ] ) ? Review_Screen::campaign_url( $campaigns[ $code['id'] ] ) : '',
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
				'terms'    => Campaign_Code_Rules::PREPAID === $code['kind'] ? null : $this->terms( $code ),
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
	 * @return list<array{id: int, name: string, currency: string, price: int}>
	 */
	public function packages(): array {
		$ids = $this->packages->active_ids();

		$this->packages->prime( $ids );

		return array_map(
			fn ( int $id ): array => array(
				'id'       => $id,
				'name'     => $this->packages->name( $id ),
				'currency' => $this->packages->currency( $id ),
				'price'    => $this->packages->price_cents( $id ),
			),
			array_values( $ids )
		);
	}

	/**
	 * Organizations a prepaid code can be kept for.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public function organizations(): array {
		return $this->orgs->active_names();
	}

	/**
	 * A discount code's terms, for making another like it.
	 *
	 * Every package it named is here, sold or not: leaving one out of a copy
	 * would turn a code for one package into a code for all of them.
	 *
	 * @param array<string, mixed> $code The code.
	 * @phpstan-param Code $code
	 * @return array{percent: int, amount: int, currency: string, maxUses: int, maxPerOrg: int, firstOnly: bool, packages: list<array{id: int, name: string}>}
	 */
	private function terms( array $code ): array {
		return array(
			'percent'   => $code['percent'],
			'amount'    => $code['amount_minor'],
			'currency'  => $code['currency'],
			'maxUses'   => $code['max_uses'],
			'maxPerOrg' => $code['max_per_org'],
			'firstOnly' => $code['first_only'],
			'packages'  => array_map(
				fn ( int $id ): array => array(
					'id'   => $id,
					'name' => $this->package_name( $id ),
				),
				$code['package_ids']
			),
		);
	}

	/**
	 * A package's name, or that it is gone.
	 *
	 * @param int $id Package.
	 * @return string
	 */
	private function package_name( int $id ): string {
		return $this->packages->exists( $id ) ? $this->packages->name( $id ) : __( 'A deleted package', 'aggressive-ads' );
	}

	/**
	 * What a code is worth, in words.
	 *
	 * @param array<string, mixed> $code Code.
	 * @phpstan-param Code $code
	 */
	private function worth( array $code ): string {
		if ( $code['percent'] > 0 ) {
			/* translators: %d: percentage. */
			return sprintf( __( '%d%% off', 'aggressive-ads' ), $code['percent'] );
		}

		$amount = Money::format( $code['amount_minor'], $code['currency'] );

		return Campaign_Code_Rules::PREPAID === $code['kind']
			/* translators: %s: amount, e.g. USD 400.00. */
			? sprintf( __( '%s already paid', 'aggressive-ads' ), $amount )
			/* translators: %s: amount, e.g. USD 25.00. */
			: sprintf( __( '%s off', 'aggressive-ads' ), $amount );
	}

	/**
	 * Who and what a code is for, in words.
	 *
	 * @param array<string, mixed> $code Code.
	 * @phpstan-param Code $code
	 */
	private function covers( array $code ): string {
		$packages = array() === $code['package_ids']
			? __( 'Every package', 'aggressive-ads' )
			: implode( ', ', array_map( $this->package_name( ... ), $code['package_ids'] ) );

		if ( $code['org_id'] > 0 ) {
			$name = $this->orgs->name( $code['org_id'] );

			/* translators: 1: package name. 2: organization name. */
			return sprintf( __( '%1$s, only for %2$s', 'aggressive-ads' ), $packages, '' === $name ? __( 'a deleted organization', 'aggressive-ads' ) : $name );
		}

		return $code['first_only']
			/* translators: %s: package names, or "Every package". */
			? sprintf( __( '%s, first campaigns only', 'aggressive-ads' ), $packages )
			: $packages;
	}
}
