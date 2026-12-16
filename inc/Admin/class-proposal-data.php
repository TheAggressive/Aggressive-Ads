<?php
/**
 * What the staff Proposals screen lists and offers to choose from.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Admin;

use Aggressive\Ads\Core\Money;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Repository\Proposal_Repository;
use Aggressive\Ads\Workflow\Proposals;
use WP_Error;

/**
 * One page of proposals with the organization, owner and current total each
 * row shows, read for the whole page at once; and the organizations and
 * packages a proposal can be written for.
 *
 * Authorization is the workflow's: every list goes through Proposals::page().
 *
 * @phpstan-import-type Proposal from Proposal_Repository
 * @phpstan-type Row array{id: int, organization: string, orgId: int, state: string, version: int, total: string, lines: int, owner: string, updatedAt: int, expiresAt: int, requested: bool}
 */
final class Proposal_Data {

	/** Rows per page, the REST list's too. */
	public const PER_PAGE = 25;

	/**
	 * Constructor.
	 *
	 * @param Proposals           $proposals Staff workflow, which authorizes the list.
	 * @param Proposal_Repository $rows      Current versions.
	 * @param Org_Repository      $orgs      Organization names.
	 * @param Package_Repository  $packages  Packages on sale.
	 */
	public function __construct(
		private readonly Proposals $proposals,
		private readonly Proposal_Repository $rows,
		private readonly Org_Repository $orgs,
		private readonly Package_Repository $packages
	) {
	}

	/**
	 * One page of the list.
	 *
	 * @param string $state A proposal state, or '' for all.
	 * @param int    $page  1-based page.
	 * @return array{rows: list<Row>, total: int, page: int, perPage: int}|WP_Error
	 */
	public function view( string $state, int $page ): array|WP_Error {
		$page  = max( 1, $page );
		$found = $this->proposals->page( $state, $page, self::PER_PAGE );

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		$versions = $this->rows->current_versions( array_column( $found['rows'], 'id' ) );
		cache_users( array_values( array_filter( array_column( $found['rows'], 'owner_id' ) ) ) );
		$this->orgs->prime( array_column( $found['rows'], 'org_id' ) );

		$rows = array();

		foreach ( $found['rows'] as $proposal ) {
			$version = $versions[ $proposal['id'] ] ?? null;
			$owner   = $proposal['owner_id'] > 0 ? get_userdata( $proposal['owner_id'] ) : false;

			$rows[] = array(
				'id'           => $proposal['id'],
				'organization' => $this->orgs->name( $proposal['org_id'] ),
				'orgId'        => $proposal['org_id'],
				'state'        => $proposal['state'],
				'version'      => $proposal['current_version'],
				'total'        => null === $version || '' === $version['currency'] ? '' : Money::format( $version['total_minor'], $version['currency'] ),
				'lines'        => null === $version ? 0 : count( $version['lines'] ),
				'owner'        => $owner instanceof \WP_User ? $owner->display_name : '',
				'updatedAt'    => $proposal['updated_at_ts'],
				'expiresAt'    => null === $version ? 0 : $version['expires_at_ts'],
				'requested'    => $proposal['requested_by'] > 0,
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
	 * Active organizations, by name, for a new proposal.
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public function organizations(): array {
		$out = array();
		$ids = $this->orgs->all_ids();

		$this->orgs->prime( $ids );

		foreach ( $ids as $org_id ) {
			if ( $this->orgs->is_active( (int) $org_id ) ) {
				$out[] = array(
					'id'   => (int) $org_id,
					'name' => $this->orgs->name( (int) $org_id ),
				);
			}
		}

		usort( $out, static fn ( array $a, array $b ): int => strcasecmp( $a['name'], $b['name'] ) );

		return $out;
	}

	/**
	 * Packages on sale, with what a line needs to price and date itself.
	 * `days` is 0 for a package the buyer chooses the length of.
	 *
	 * @return list<array{id: int, name: string, priceMinor: int, currency: string, days: int}>
	 */
	public function packages(): array {
		$out = array();
		$ids = $this->packages->active_ids();

		$this->packages->prime( $ids );

		foreach ( $ids as $package_id ) {
			$package_id = (int) $package_id;
			$out[]      = array(
				'id'         => $package_id,
				'name'       => $this->packages->name( $package_id ),
				'priceMinor' => $this->packages->price_cents( $package_id ),
				'currency'   => $this->packages->currency( $package_id ),
				'days'       => $this->packages->has_custom_duration( $package_id ) ? 0 : $this->packages->duration_days( $package_id ),
			);
		}

		return $out;
	}
}
