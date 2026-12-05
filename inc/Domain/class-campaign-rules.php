<?php
/**
 * The campaign rules, as pure functions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Every rule that can be decided from values alone.
 *
 * No WordPress, no database, no clock of its own — `now` is always passed in,
 * so "is this start date in the future?" is a function rather than something
 * that behaves differently depending on when the suite runs.
 */
final class Campaign_Rules {

	public const ERROR_TITLE_MISSING       = 'title_missing';
	public const ERROR_NO_CREATIVES        = 'no_creatives';
	public const ERROR_NO_PLACEMENTS       = 'no_placements';
	public const ERROR_PLACEMENT_INACTIVE  = 'placement_inactive';
	public const ERROR_PLACEMENT_UNCOVERED = 'placement_uncovered';
	public const ERROR_CREATIVE_KIND       = 'creative_kind_not_allowed';
	public const ERROR_CREATIVE_PLACEMENT  = 'creative_placement_not_selected';
	public const ERROR_CREATIVE_SIZE       = 'creative_size_mismatch';
	public const ERROR_IMAGE_SET           = 'aggr_image_set_invalid';
	public const ERROR_HTML5               = 'aggr_html5_policy_changed';
	public const ERROR_CLICK_URL_MISSING   = 'click_url_missing';
	public const ERROR_CLICK_URL_INVALID   = 'click_url_invalid';
	public const ERROR_START_MISSING       = 'start_date_missing';
	public const ERROR_START_IN_PAST       = 'start_date_in_past';
	public const ERROR_START_NOT_MIDNIGHT  = 'start_date_not_midnight';
	public const ERROR_END_MISSING         = 'end_date_missing';
	public const ERROR_END_BEFORE_START    = 'end_date_before_start';
	public const ERROR_END_NOT_DAY_END     = 'end_date_not_day_end';
	public const ERROR_ORG_NOT_ACTIVE      = 'organization_not_active';
	public const ERROR_ORG_MISSING         = 'organization_missing';
	public const ERROR_PACKAGE_MISSING     = 'package_missing';
	public const ERROR_PACKAGE_UNAVAILABLE = 'package_unavailable';
	public const ERROR_PRICE_MISSING       = 'price_missing';

	/**
	 * The things a reviewer checks before approving, in the order they check them.
	 *
	 * The review screen's readiness list is these, each ticked or showing the
	 * problems that block it. Every problem code below belongs to exactly one;
	 * `CampaignRulesCheckGroupTest` finds every `ERROR_` constant by reflection
	 * and fails if one is added without a group, so a new rule cannot be
	 * enforced at approval and invisible on the list.
	 *
	 * @var list<string>
	 */
	public const CHECK_GROUPS = array( 'details', 'advertiser', 'package', 'schedule', 'placements', 'artwork' );

	/**
	 * Which readiness check a validation problem belongs to.
	 *
	 * Artwork and its destination link are one check: both are the creative,
	 * and a reviewer fixes them in the same place. An unrecognised code lands
	 * under details rather than nowhere, so a problem is never dropped from the
	 * list — the guard would still refuse, and the list must say why.
	 *
	 * @param string $code Problem code from Campaign_Validator.
	 * @return string One of CHECK_GROUPS.
	 */
	public static function check_group( string $code ): string {
		return match ( $code ) {
			self::ERROR_ORG_MISSING,
			self::ERROR_ORG_NOT_ACTIVE      => 'advertiser',
			self::ERROR_PACKAGE_MISSING,
			self::ERROR_PACKAGE_UNAVAILABLE,
			self::ERROR_PRICE_MISSING       => 'package',
			self::ERROR_START_MISSING,
			self::ERROR_START_IN_PAST,
			self::ERROR_START_NOT_MIDNIGHT,
			self::ERROR_END_MISSING,
			self::ERROR_END_BEFORE_START,
			self::ERROR_END_NOT_DAY_END     => 'schedule',
			self::ERROR_NO_PLACEMENTS,
			self::ERROR_PLACEMENT_INACTIVE  => 'placements',
			self::ERROR_NO_CREATIVES,
			self::ERROR_PLACEMENT_UNCOVERED,
			self::ERROR_CREATIVE_KIND,
			self::ERROR_CREATIVE_PLACEMENT,
			self::ERROR_CREATIVE_SIZE,
			self::ERROR_IMAGE_SET,
			self::ERROR_HTML5,
			self::ERROR_CLICK_URL_MISSING,
			self::ERROR_CLICK_URL_INVALID   => 'artwork',
			default                         => 'details',
		};
	}

	/**
	 * The only creative kind an advertiser may submit.
	 *
	 * `code` and `html5` are arbitrary markup on a public page, so they require
	 * a reviewer. See docs/threat-model.md.
	 */
	public const ADVERTISER_CREATIVE_KIND = 'image';

	/**
	 * Submission and coverage share one supported-kind policy; authority to ingest remains separate.
	 *
	 * @param string   $kind Persisted revision kind.
	 * @param int|null $source_version Version from an already validated source snapshot.
	 */
	public static function supported_creative_kind( string $kind, ?int $source_version ): bool {
		return self::ADVERTISER_CREATIVE_KIND === $kind || ( 'html5' === $kind && 2 === $source_version ) || ( 'video' === $kind && 3 === $source_version );
	}

	/**
	 * Schemes a destination URL may use.
	 *
	 * @var array<int, string>
	 */
	public const ALLOWED_URL_SCHEMES = array( 'http', 'https' );

	/**
	 * Whether a destination URL is acceptable.
	 *
	 * The scheme allowlist is what blocks `javascript:` and `data:`. Credential
	 * -bearing URLs are refused because the credential ends up in a public
	 * href, in analytics, and in every referrer header that follows it.
	 *
	 * This is the value-level check; the workflow layer additionally runs
	 * wp_http_validate_url(), which knows about the site's own restrictions.
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	public static function is_valid_click_url( string $url ): bool {
		$url = trim( $url );

		if ( '' === $url ) {
			return false;
		}

		// A control character can split a header or truncate a comparison, and
		// no legitimate URL contains one.
		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $url ) ) {
			return false;
		}

		$parts = self::parse( $url );

		if ( null === $parts ) {
			return false;
		}

		if ( ! isset( $parts['scheme'] ) || ! in_array( strtolower( $parts['scheme'] ), self::ALLOWED_URL_SCHEMES, true ) ) {
			return false;
		}

		if ( ! isset( $parts['host'] ) || '' === $parts['host'] ) {
			return false;
		}

		return ! isset( $parts['user'] ) && ! isset( $parts['pass'] );
	}

	/**
	 * Splits a stored `{width}x{height}` size into integers.
	 *
	 * Only the ASCII `x` form is accepted. U+00D7 MULTIPLICATION SIGN looks
	 * right in a label and would never match an uploaded file.
	 *
	 * @param string $size Size string, e.g. `728x90`.
	 * @return array{0: int, 1: int}|null
	 */
	public static function parse_size( string $size ): ?array {
		if ( 1 !== preg_match( '/^(\d{1,5})x(\d{1,5})$/', trim( $size ), $matches ) ) {
			return null;
		}

		$width  = (int) $matches[1];
		$height = (int) $matches[2];

		if ( $width < 1 || $height < 1 ) {
			return null;
		}

		return array( $width, $height );
	}

	/**
	 * Whether an image's real dimensions match a declared size.
	 *
	 * @param int    $width  Detected width.
	 * @param int    $height Detected height.
	 * @param string $size   Declared size, e.g. `728x90`.
	 * @return bool
	 */
	public static function size_matches( int $width, int $height, string $size ): bool {
		$parsed = self::parse_size( $size );

		if ( null === $parsed ) {
			return false;
		}

		return $parsed[0] === $width && $parsed[1] === $height;
	}

	/**
	 * Midnight of the day a moment falls in, in a named timezone.
	 *
	 * `DateTimeImmutable` is PHP, not WordPress, so this stays inside the
	 * Domain boundary — the caller supplies the timezone name because reading
	 * the site's is a WordPress call this namespace may not make.
	 *
	 * @param int    $now      Moment to find the day of, UTC Unix seconds.
	 * @param string $timezone Timezone name, e.g. `Europe/London`.
	 * @return int Midnight of that day, UTC Unix seconds.
	 */
	public static function day_start_ts( int $now, string $timezone ): int {
		try {
			$zone = new \DateTimeZone( $timezone );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}

		return ( new \DateTimeImmutable( '@' . $now ) )
			->setTimezone( $zone )
			->setTime( 0, 0 )
			->getTimestamp();
	}

	/**
	 * The last second of a fixed-length run, in a named timezone.
	 *
	 * A package sells a number of calendar days, and the start day is the first
	 * of them — a 30-day package starting on the 1st runs through the 30th, not
	 * the 31st. The day is found first and the clock set afterwards, because
	 * adding `N × 86400` seconds lands an hour off across a daylight-saving
	 * change and fails `validate_day_boundaries()`.
	 *
	 * @param int    $start_ts Start of the first day, UTC Unix seconds. Zero means unset.
	 * @param int    $days     Calendar days the package runs.
	 * @param string $timezone Timezone name, e.g. `Europe/London`.
	 * @return int 23:59:59 on the last day, UTC Unix seconds, or zero when either input is unset.
	 */
	public static function fixed_end_ts( int $start_ts, int $days, string $timezone ): int {
		if ( $start_ts <= 0 || $days <= 0 ) {
			return 0;
		}

		try {
			$zone = new \DateTimeZone( $timezone );
		} catch ( \Exception $e ) {
			$zone = new \DateTimeZone( 'UTC' );
		}

		return ( new \DateTimeImmutable( '@' . $start_ts ) )
			->setTimezone( $zone )
			->setTime( 0, 0 )
			->modify( '+' . ( $days - 1 ) . ' days' )
			->setTime( 23, 59, 59 )
			->getTimestamp();
	}

	/**
	 * Checks a campaign's date window.
	 *
	 * **The bound is the start of the current day, not the current moment.**
	 * A campaign start is required to be midnight in the site timezone by
	 * `validate_day_boundaries()`, so comparing it against `now` refused every
	 * start earlier than tomorrow: today's midnight is always in the past by
	 * the time somebody fills in the form. The two rules together made "start
	 * today" unreachable, and the date input's `min` was set to tomorrow to
	 * match a restriction nobody had chosen.
	 *
	 * Starting today is the ordinary case — a publisher sells a week and the
	 * advertiser wants it running now — so the question is whether the chosen
	 * *day* has passed, not whether its first second has.
	 *
	 * @param int $start_ts          Start time, UTC Unix seconds.
	 * @param int $end_ts            End time, UTC Unix seconds. Zero means none, which is refused.
	 * @param int $earliest_start_ts Earliest acceptable start, normally midnight today.
	 * @return Validation_Result
	 */
	public static function validate_window( int $start_ts, int $end_ts, int $earliest_start_ts ): Validation_Result {
		$result = new Validation_Result();

		if ( $start_ts <= 0 ) {
			$result->add( self::ERROR_START_MISSING, 'start_ts' );

			return $result;
		}

		if ( $start_ts < $earliest_start_ts ) {
			$result->add(
				self::ERROR_START_IN_PAST,
				'start_ts',
				array(
					'start_ts' => $start_ts,
					'now'      => $earliest_start_ts,
				)
			);
		}

		/*
		 * Every campaign ends. Open-ended runs were allowed once, and a
		 * campaign stored that way still runs until it is ended; a new or
		 * resubmitted one has to say when it stops, so it can be priced,
		 * scheduled against inventory and reminded before it finishes.
		 */
		if ( $end_ts <= 0 ) {
			$result->add( self::ERROR_END_MISSING, 'end_ts' );
		} elseif ( $end_ts <= $start_ts ) {
			$result->add(
				self::ERROR_END_BEFORE_START,
				'end_ts',
				array(
					'start_ts' => $start_ts,
					'end_ts'   => $end_ts,
				)
			);
		}

		return $result;
	}

	/**
	 * Requires a schedule to cover whole local calendar days.
	 *
	 * The canonical representation is 00:00:00 at the beginning and 23:59:59
	 * at the end. Converting in the site timezone (rather than adding 86,400
	 * seconds) keeps those boundaries correct across DST transitions.
	 *
	 * @param int    $start_ts Start time, UTC Unix seconds.
	 * @param int    $end_ts   End time, UTC Unix seconds. Zero means open-ended.
	 * @param string $timezone IANA timezone or fixed UTC offset.
	 * @return Validation_Result
	 */
	public static function validate_day_boundaries( int $start_ts, int $end_ts, string $timezone ): Validation_Result {
		$result = new Validation_Result();
		$zone   = new \DateTimeZone( $timezone );

		if ( $start_ts > 0 && '00:00:00' !== ( new \DateTimeImmutable( '@' . $start_ts ) )->setTimezone( $zone )->format( 'H:i:s' ) ) {
			$result->add( self::ERROR_START_NOT_MIDNIGHT, 'start_ts' );
		}

		if ( $end_ts > 0 && '23:59:59' !== ( new \DateTimeImmutable( '@' . $end_ts ) )->setTimezone( $zone )->format( 'H:i:s' ) ) {
			$result->add( self::ERROR_END_NOT_DAY_END, 'end_ts' );
		}

		return $result;
	}

	/**
	 * Parses a URL without depending on WordPress.
	 *
	 * The WordPress helper this layer would otherwise reach for is a WordPress
	 * function, and this layer calls none. PHP's own parser returns false on
	 * failure and emits no warning for the cases that matter here.
	 *
	 * @param string $url Candidate URL.
	 * @return array<string, mixed>|null
	 */
	private static function parse( string $url ): ?array {
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is a WordPress function, and this layer must not call one; see docs/architecture.md.

		return is_array( $parts ) ? $parts : null;
	}
}
