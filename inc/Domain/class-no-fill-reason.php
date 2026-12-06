<?php
/**
 * Structured taxonomy for unfilled decision opportunities.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Structured reason taxonomy for no_fill measurement events.
 */
final class No_Fill_Reason {

	public const NO_CANDIDATES  = 'no_candidates';
	public const ALL_INELIGIBLE = 'all_ineligible';

	/**
	 * Advertisements existed; none was the size this viewport asked for.
	 *
	 * Kept apart from `ALL_INELIGIBLE` because it is the one no-fill a
	 * publisher can act on directly: a responsive placement serving a
	 * breakpoint nobody has supplied artwork for. Folded into "every
	 * advertisement was ineligible" it would read as a campaign problem rather
	 * than a missing size.
	 */
	public const SIZE_UNAVAILABLE    = 'size_unavailable';
	public const SCHEDULE_EXCLUDED   = 'schedule_excluded';
	public const TARGETING_MISMATCH  = 'targeting_mismatch';
	public const FREQUENCY_CAPPED    = 'frequency_capped';
	public const PACING_THROTTLED    = 'pacing_throttled';
	public const COMPETITIVE_EXCLUDE = 'competitive_exclude';
	public const PIPELINE_ERROR      = 'pipeline_error';
	public const UNKNOWN             = 'unknown';

	/**
	 * All structured no-fill reasons.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::NO_CANDIDATES,
			self::ALL_INELIGIBLE,
			self::SIZE_UNAVAILABLE,
			self::SCHEDULE_EXCLUDED,
			self::TARGETING_MISMATCH,
			self::FREQUENCY_CAPPED,
			self::PACING_THROTTLED,
			self::COMPETITIVE_EXCLUDE,
			self::PIPELINE_ERROR,
			self::UNKNOWN,
		);
	}

	/**
	 * Whether an empty slot for this reason is the system doing its job.
	 *
	 * A publisher reading the no-fill table needs to know which rows to act on,
	 * and the answer is not "the big ones". A visitor capped by frequency,
	 * held back by pacing, outside the targeting or separated from a
	 * competitor is a rule someone set, working — administration.md has told
	 * publishers to read those as a diagnosis since the report shipped. That
	 * sentence lived only in a document; this is it where the screen can use it.
	 *
	 * Everything else is worth a look: no ad assigned is unsold inventory,
	 * every assignment ineligible or outside its schedule is demand that cannot
	 * run, a missing size is configuration, and a pipeline error or an unknown
	 * reason is a defect. An unrecognised code lands there too, because a new
	 * reason nobody has classified should be looked at, not waved through.
	 *
	 * @param string $reason Structured reason.
	 * @return bool
	 */
	public static function is_expected( string $reason ): bool {
		return in_array(
			$reason,
			array(
				self::TARGETING_MISMATCH,
				self::FREQUENCY_CAPPED,
				self::PACING_THROTTLED,
				self::COMPETITIVE_EXCLUDE,
			),
			true
		);
	}

	/**
	 * Maps an internal Exclusion_Reason code to a structured No_Fill_Reason.
	 *
	 * @param string $exclusion_reason Internal exclusion code.
	 * @return string Structured reason.
	 */
	public static function from_exclusion_reason( string $exclusion_reason ): string {
		return match ( $exclusion_reason ) {
			Exclusion_Reason::NO_FILL,
			''                                     => self::NO_CANDIDATES,

			Exclusion_Reason::ELIGIBILITY_INVALID_CLICK_URL,
			Exclusion_Reason::ELIGIBILITY_MISSING_ATTACHMENT,
			Exclusion_Reason::ELIGIBILITY_INVALID_WEIGHT => self::ALL_INELIGIBLE,

			Exclusion_Reason::ELIGIBILITY_SIZE_MISMATCH => self::SIZE_UNAVAILABLE,

			Exclusion_Reason::SCHEDULE_NOT_STARTED,
			Exclusion_Reason::SCHEDULE_EXPIRED,
			Exclusion_Reason::SCHEDULE_DAYPART_EXCLUDED,
			Exclusion_Reason::SCHEDULE_INVALID_TIMEZONE => self::SCHEDULE_EXCLUDED,

			Exclusion_Reason::TARGETING_EXCLUDED => self::TARGETING_MISMATCH,

			Exclusion_Reason::FREQUENCY_CAPPED => self::FREQUENCY_CAPPED,

			Exclusion_Reason::PACING_DAILY_CAP_REACHED,
			Exclusion_Reason::PACING_LIFETIME_CAP_REACHED,
			Exclusion_Reason::PACING_BEHIND_PACE,
			Exclusion_Reason::PACING_THROTTLED,
			Exclusion_Reason::PACING_UNAVAILABLE => self::PACING_THROTTLED,

			Exclusion_Reason::PAGE_COMPETITIVE_SEPARATION,
			Exclusion_Reason::PAGE_ROADBLOCK_INCOMPLETE,
			Exclusion_Reason::PAGE_DUPLICATE_ASSET => self::COMPETITIVE_EXCLUDE,

			Exclusion_Reason::ELIGIBILITY_STAGE_ERROR,
			Exclusion_Reason::ELIGIBILITY_POLICY_UNAVAILABLE,
			Exclusion_Reason::SCHEDULE_STAGE_ERROR,
			Exclusion_Reason::TARGETING_STAGE_ERROR,
			Exclusion_Reason::FREQUENCY_STAGE_ERROR,
			Exclusion_Reason::PACING_STAGE_ERROR,
			Exclusion_Reason::PRIORITY_STAGE_ERROR => self::PIPELINE_ERROR,

			default => self::UNKNOWN,
		};
	}
}
