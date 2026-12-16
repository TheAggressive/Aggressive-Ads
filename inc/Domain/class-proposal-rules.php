<?php
/**
 * Pure rules for proposals: states, limits, the terms fingerprint and discounts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * What a proposal may become, and what makes two versions' terms the same.
 *
 * The fingerprint is what a discount approval and an acceptance are bound to,
 * so it covers everything the advertiser is shown and agrees to (every line,
 * the currency and the note) and each line's list price, so an approved
 * discount cannot silently widen when a package's price rises. Expiry is checked on its own when accepting and
 * is not part of the terms.
 */
final class Proposal_Rules {

	public const REQUESTED         = 'requested';
	public const DRAFT             = 'draft';
	public const SENT              = 'sent';
	public const CHANGES_REQUESTED = 'changes_requested';
	public const ACCEPTED          = 'accepted';
	public const DECLINED          = 'declined';
	public const EXPIRED           = 'expired';
	public const WITHDRAWN         = 'withdrawn';

	public const STATES = array(
		self::REQUESTED,
		self::DRAFT,
		self::SENT,
		self::CHANGES_REQUESTED,
		self::ACCEPTED,
		self::DECLINED,
		self::EXPIRED,
		self::WITHDRAWN,
	);

	/** States staff can still revise; revising starts or reuses a draft version. */
	public const REVISABLE = array( self::REQUESTED, self::DRAFT, self::SENT, self::CHANGES_REQUESTED, self::EXPIRED );

	/** States staff can withdraw from. */
	public const WITHDRAWABLE = array( self::REQUESTED, self::DRAFT, self::SENT, self::CHANGES_REQUESTED );

	public const MAX_LINES       = 20;
	public const MAX_NOTE        = 2000;
	public const MAX_REASON      = 500;
	public const MIN_EXPIRY_DAYS = 1;
	public const MAX_EXPIRY_DAYS = 90;
	public const GOAL_TYPES      = array( 'impressions', 'clicks' );

	/**
	 * The canonical fingerprint of a version's terms.
	 *
	 * Lines are taken in line order with a fixed key order, so the same terms
	 * always hash the same and any change to a price, date, goal or package
	 * changes it.
	 *
	 * @param list<array{package_id: int, list_price_minor: int, price_minor: int, start_ts: int, end_ts: int, goal_type: string, goal_amount: int}> $lines    Lines in order.
	 * @param string                                                                                                                                 $currency ISO 4217 code.
	 * @param string                                                                                                                                 $note     Note shown to the advertiser.
	 * @return string 64 hex characters.
	 */
	public static function terms_hash( array $lines, string $currency, string $note ): string {
		$canonical = array(
			'currency' => strtoupper( $currency ),
			'note'     => $note,
			'lines'    => array_map(
				static fn ( array $line ): array => array(
					(int) $line['package_id'],
					(int) $line['list_price_minor'],
					(int) $line['price_minor'],
					(int) $line['start_ts'],
					(int) $line['end_ts'],
					(string) $line['goal_type'],
					(int) $line['goal_amount'],
				),
				array_values( $lines )
			),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure-domain canonical JSON; this layer cannot depend on WordPress.
		return hash( 'sha256', (string) json_encode( $canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) );
	}

	/**
	 * Whether any line is priced below the list price it was saved against.
	 *
	 * @param list<array{price_minor: int, list_price_minor: int}> $lines Lines.
	 * @return bool
	 */
	public static function has_discount( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( (int) $line['price_minor'] < (int) $line['list_price_minor'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The version's total, in the currency's minor unit.
	 *
	 * @param list<array{price_minor: int}> $lines Lines.
	 * @return int
	 */
	public static function total( array $lines ): int {
		return array_sum( array_map( static fn ( array $line ): int => (int) $line['price_minor'], $lines ) );
	}

	/**
	 * Whether a goal is acceptable: none at all, or a positive impressions or
	 * clicks quantity.
	 *
	 * @param string $type   Goal type, or '' for none.
	 * @param int    $amount Quantity.
	 * @return bool
	 */
	public static function valid_goal( string $type, int $amount ): bool {
		if ( '' === $type ) {
			return 0 === $amount;
		}

		return in_array( $type, self::GOAL_TYPES, true ) && $amount > 0;
	}
}
