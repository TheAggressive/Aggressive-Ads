<?php
/**
 * What one reading of the opportunities is measured against.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The clock, the two weeks compared and the staff's own limits (#284).
 *
 * Taken once per request and passed to every read, so a count and the rows it
 * counted cannot use different weeks or different settings.
 */
final class Sales_Opportunity_Basis {

	/**
	 * Constructor.
	 *
	 * @param int                                         $now             Clock.
	 * @param array{0: string, 1: string, 2: string}|null $weeks           The weeks, as `Click_Rate_Rules::weeks()` gives them; null when no day is final yet.
	 * @param int                                         $min_impressions Impressions needed in each week.
	 * @param int                                         $fall_pct        Percent fall that counts.
	 */
	public function __construct(
		public readonly int $now,
		public readonly ?array $weeks = null,
		public readonly int $min_impressions = Click_Rate_Rules::DEFAULT_MIN_IMPRESSIONS,
		public readonly int $fall_pct = Click_Rate_Rules::DEFAULT_FALL_PCT
	) {
	}
}
