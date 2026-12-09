<?php
/**
 * Migration 36: amounts in zero-decimal currencies, in their real minor unit.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Install;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Core\Post_Types;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Repository;
use Aggressive\Ads\Repository\Line_Item_Repository;
use Aggressive\Ads\Repository\Minor_Unit_Repository;
use Aggressive\Ads\Repository\Package_Repository;

/**
 * Corrects package prices and campaign budgets priced in yen or won.
 *
 * Synchronous inside the versioned upgrade rather than a cron backfill: only
 * objects priced in a zero-decimal currency are visited, which on most sites
 * is none, and each correction is idempotent (`Minor_Unit_Repository`), so a
 * request that dies midway leaves the version unstamped and the next one
 * finishes the job without dividing anything twice.
 *
 * A campaign's default line item carries a projection of its budget, so it is
 * re-projected after the campaign is corrected.
 */
final class Minor_Unit_Migrator {

	/** Objects examined per query. */
	private const BATCH = 100;

	/** Batches per type before stopping, so a fault cannot loop forever. */
	private const MAX_BATCHES = 1000;

	/**
	 * Constructor.
	 *
	 * @param Minor_Unit_Repository $amounts    Amount correction.
	 * @param Line_Item_Repository  $line_items Budget projection.
	 * @param Audit_Repository      $audit      Audit persistence.
	 */
	public function __construct(
		private readonly Minor_Unit_Repository $amounts,
		private readonly Line_Item_Repository $line_items,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Corrects every pending package and campaign.
	 *
	 * @return array{fixed: int, blocked: int}
	 */
	public function run(): array {
		$totals = array(
			'fixed'   => 0,
			'blocked' => 0,
		);

		$types = array(
			Post_Types::PACKAGE  => array( Package_Repository::META_CURRENCY, Package_Repository::META_PRICE_CENTS ),
			Post_Types::CAMPAIGN => array( Campaign_Repository::META_CURRENCY, Campaign_Repository::META_BUDGET_CENTS ),
		);

		foreach ( $types as $type => [ $currency_key, $amount_key ] ) {
			for ( $batch = 0; $batch < self::MAX_BATCHES; $batch++ ) {
				$ids = $this->amounts->pending( $type, $currency_key, self::BATCH );

				if ( array() === $ids ) {
					break;
				}

				foreach ( $ids as $id ) {
					$result = $this->amounts->correct( $id, $amount_key );

					if ( ! $result['fixed'] ) {
						++$totals['blocked'];
						$this->record_blocked( $type, $id, $result['from'] );
						continue;
					}

					++$totals['fixed'];

					if ( Post_Types::CAMPAIGN === $type && $this->line_items->table_exists() ) {
						$this->line_items->sync_default_from_campaign( $id, true );
					}
				}
			}
		}

		if ( $totals['fixed'] > 0 || $totals['blocked'] > 0 ) {
			$this->audit->insert(
				new Audit_Event(
					event: 'currency.minor_units_migrated',
					object_type: 'plugin',
					message: 'Corrected amounts in zero-decimal currencies to their minor unit.',
					context: $totals
				)
			);
		}

		return $totals;
	}

	/**
	 * Records an amount left uncorrected because it was not exact.
	 *
	 * @param string $type   Post type.
	 * @param int    $id     Object id.
	 * @param int    $amount The stored amount.
	 */
	private function record_blocked( string $type, int $id, int $amount ): void {
		$this->audit->insert(
			new Audit_Event(
				event: 'currency.minor_units_blocked',
				outcome: Audit_Event::OUTCOME_FAILED,
				object_type: Post_Types::PACKAGE === $type ? 'package' : 'campaign',
				object_id: $id,
				message: 'A zero-decimal amount is not a whole number of units; left uncorrected for review.',
				context: array( 'stored' => $amount )
			)
		);
	}
}
