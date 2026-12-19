<?php
/**
 * What a code is worth, and when it may be used.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * The rules of a code, with no storage and no clock of their own.
 *
 * A discount code takes something off a package's price. A prepaid code says
 * the package was paid for outside the plugin, and sells it for that amount.
 *
 * See [codes](../../docs/platform-codes.md).
 *
 * @phpstan-type Code array{id: int, kind: string, code: string, percent: int, amount_minor: int, currency: string, package_ids: list<int>, first_only: bool, starts_at: int, ends_at: int, max_uses: int, max_per_org: int, org_id: int, payment_ref: string, paid_at: int, note: string, state: string, created_by: int, created_at: int}
 * @phpstan-type Terms array{code: string, percent: int, amount_minor: int, currency: string, package_ids: list<int>, first_only: bool, starts_at: int, ends_at: int, max_uses: int, max_per_org: int, note: string}
 * @phpstan-type Payment array{package_id: int, amount_minor: int, currency: string, org_id: int, payment_ref: string, paid_at: int, ends_at: int, note: string}
 */
final class Campaign_Code_Rules {

	/** Takes something off the price. */
	public const DISCOUNT = 'discount';

	/** Stands for a payment already made. */
	public const PREPAID = 'prepaid';

	/** A code that may be used inside its dates. */
	public const ACTIVE = 'active';

	/** A code staff ended. It stays, because campaigns were sold with it. */
	public const ENDED = 'ended';

	/** On a campaign that is not submitted. Counts against no limit. */
	public const ENTERED = 'entered';

	/** On a submitted campaign that has not run. Counts. */
	public const HELD = 'held';

	/** On a campaign that has run. Counts, and is never given back by an ending. */
	public const USED = 'used';

	/** No longer priced in, because the campaign moved to another package. */
	public const DROPPED = 'dropped';

	/** The uses that count against a code. */
	public const COUNTED = array( self::HELD, self::USED );

	/** The uses whose price the campaign carries. */
	public const PRICED = array( self::ENTERED, self::HELD, self::USED );

	public const MIN_LENGTH = 4;

	public const MAX_LENGTH = 40;

	public const MAX_NOTE = 500;

	public const MAX_USES = 100000;

	public const MAX_PACKAGES = 50;

	public const MAX_REFERENCE = 190;

	/**
	 * A typed code as it is stored, or empty when it cannot be one.
	 *
	 * Case and spaces are how people retype what they were read over a phone.
	 *
	 * @param string $typed What was typed.
	 * @return string
	 */
	public static function normalize( string $typed ): string {
		$code = strtoupper( (string) preg_replace( '/\s+/', '', $typed ) );

		return 1 === preg_match( '/\A[A-Z0-9][A-Z0-9-]{' . ( self::MIN_LENGTH - 1 ) . ',' . ( self::MAX_LENGTH - 1 ) . '}\z/', $code ) ? $code : '';
	}

	/**
	 * The first term of a new code that is wrong, or empty.
	 *
	 * @param array<string, mixed> $terms The code being made; `code` already normalized.
	 * @param int                  $now   Now.
	 * @phpstan-param Terms $terms
	 * @return string The field.
	 */
	public static function problem( array $terms, int $now ): string {
		$percent = 0 !== $terms['percent'];
		$amount  = 0 !== $terms['amount_minor'];

		return match ( true ) {
			'' === $terms['code'] => 'code',
			// One or the other: a code worth both would need a rule for which comes first.
			$percent === $amount, $percent && ( $terms['percent'] < 1 || $terms['percent'] > 99 ) => 'percent',
			$amount && ( $terms['amount_minor'] < 1 || 1 !== preg_match( '/\A[A-Z]{3}\z/', $terms['currency'] ) ) => 'amount_minor',
			$terms['ends_at'] <= max( $now, $terms['starts_at'] ) => 'end_date',
			$terms['max_uses'] < 0 || $terms['max_uses'] > self::MAX_USES => 'max_uses',
			$terms['max_per_org'] < 0 || $terms['max_per_org'] > self::MAX_USES => 'max_per_org',
			count( $terms['package_ids'] ) > self::MAX_PACKAGES => 'package_ids',
			mb_strlen( $terms['note'] ) > self::MAX_NOTE => 'note',
			default => '',
		};
	}

	/**
	 * The first fact about a payment that is wrong, or empty.
	 *
	 * @param array<string, mixed> $payment The payment a code will stand for.
	 * @param int                  $now     Now.
	 * @phpstan-param Payment $payment
	 * @return string The field.
	 */
	public static function payment_problem( array $payment, int $now ): string {
		return match ( true ) {
			$payment['package_id'] <= 0 => 'package_id',
			$payment['amount_minor'] < 1 || 1 !== preg_match( '/\A[A-Z]{3}\z/', $payment['currency'] ) => 'amount_minor',
			'' === $payment['payment_ref'] || mb_strlen( $payment['payment_ref'] ) > self::MAX_REFERENCE => 'payment_ref',
			$payment['paid_at'] <= 0 || $payment['paid_at'] > $now => 'paid_on',
			$payment['ends_at'] <= $now => 'end_date',
			mb_strlen( $payment['note'] ) > self::MAX_NOTE => 'note',
			default => '',
		};
	}

	/**
	 * What a package costs with a code, or null when the code does not cover it.
	 *
	 * A prepaid code sells its one package for what was paid, whatever the
	 * package costs today: nothing is left over and nothing more is owed. A
	 * percentage rounds down, to the advertiser, by less than one minor unit.
	 * A code that would leave nothing to pay covers nothing: a campaign priced
	 * at zero is one billing cannot tell from one that was never priced.
	 *
	 * @param array<string, mixed> $code       Code.
	 * @param int                  $package_id Package being bought.
	 * @param int                  $list_minor Its price.
	 * @param string               $currency   Its currency.
	 * @phpstan-param Code $code
	 * @return int|null
	 */
	public static function price( array $code, int $package_id, int $list_minor, string $currency ): ?int {
		if ( $list_minor <= 0 || $package_id <= 0 || ( array() !== $code['package_ids'] && ! in_array( $package_id, $code['package_ids'], true ) ) ) {
			return null;
		}

		if ( self::PREPAID === $code['kind'] ) {
			// Its package is always named: a payment is for something.
			return array() !== $code['package_ids'] && $code['amount_minor'] > 0 && $code['currency'] === $currency ? $code['amount_minor'] : null;
		}

		if ( $code['percent'] > 0 ) {
			$price = intdiv( $list_minor * ( 100 - $code['percent'] ), 100 );
		} elseif ( $code['amount_minor'] > 0 && $code['currency'] === $currency ) {
			$price = $list_minor - $code['amount_minor'];
		} else {
			return null;
		}

		return $price > 0 && $price < $list_minor ? $price : null;
	}

	/**
	 * Whether a code may be used at a moment, limits aside.
	 *
	 * @param array<string, mixed> $code Code.
	 * @param int                  $now  Now.
	 * @phpstan-param Code $code
	 * @return bool
	 */
	public static function is_open( array $code, int $now ): bool {
		return self::ACTIVE === $code['state'] && $code['starts_at'] <= $now && $now <= $code['ends_at'];
	}

	/**
	 * How many campaigns one organization may use a code on, or 0 for any number.
	 *
	 * A first campaign happens once, so a first-campaign code is worth one use
	 * whatever its limit says. The limit is counted under a lock, which is what
	 * stops two first campaigns submitted together from both having it.
	 *
	 * @param array<string, mixed> $code Code.
	 * @phpstan-param Code $code
	 * @return int
	 */
	public static function org_limit( array $code ): int {
		return $code['first_only'] ? 1 : $code['max_per_org'];
	}

	/**
	 * Where a code stands, in one word for the staff list.
	 *
	 * @param array<string, mixed> $code Code.
	 * @param int                  $uses Uses counted against it.
	 * @param int                  $now  Now.
	 * @phpstan-param Code $code
	 * @return string ended, expired, used_up, scheduled or active.
	 */
	public static function standing( array $code, int $uses, int $now ): string {
		return match ( true ) {
			self::ENDED === $code['state']                              => 'ended',
			$now > $code['ends_at']                                     => 'expired',
			$code['max_uses'] > 0 && $uses >= $code['max_uses']         => 'used_up',
			$code['starts_at'] > $now                                   => 'scheduled',
			default                                                     => 'active',
		};
	}
}
