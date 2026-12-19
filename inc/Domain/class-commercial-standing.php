<?php
/**
 * Whether a sold campaign may go live, as a pure rule.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * Commercial eligibility, decided from the order, any override and the clock.
 *
 * **Stored versus effective.** The projection stores what the order says:
 * invoice terms release, a paid prepay order releases, an unpaid one holds,
 * and a campaign sold before billing was on is grandfathered. Everything that
 * depends on *now* — an override that has not yet expired, the billing switch
 * — is decided when read, so an override expires by itself and turning
 * billing off and on again restores what was stored.
 *
 * **Billed with no record holds.** With billing on, a priced campaign that has
 * no row is one whose sale failed to record; going live unpaid is the wrong
 * way to fail, and an override is the way out.
 */
final class Commercial_Standing {

	public const ELIGIBLE = 'eligible';
	public const HELD     = 'held';

	/** Stored: the organization is invoiced after the campaign runs. */
	public const BASIS_INVOICE_TERMS = 'invoice_terms';

	/** Stored: a prepay order that has been paid. */
	public const BASIS_PAID = 'paid';

	/** Stored: sold before billing was on, so never held for payment. */
	public const BASIS_GRANDFATHERED = 'grandfathered';

	/** Stored: a prepay order not yet paid. */
	public const BASIS_AWAITING_PAYMENT = 'awaiting_payment';

	/** Stored or read: a priced campaign whose sale was not recorded. */
	public const BASIS_UNRECORDED = 'unrecorded';

	/** Read only: held, but released until the override expires. */
	public const BASIS_OVERRIDE = 'override';

	/** Read only: billing is off, so nothing is held. */
	public const BASIS_BILLING_OFF = 'billing_off';

	/** Read only: a campaign with no price is never held. */
	public const BASIS_NOT_BILLED = 'not_billed';

	/**
	 * A make-good flight: delivery owed for an earlier shortfall, not sold.
	 * Eligible with no order. Only the make-good workflow marks a campaign
	 * as one; a priced campaign without a sale stays held as unrecorded.
	 */
	public const BASIS_MAKE_GOOD = 'make_good';

	/**
	 * Submitted with a prepaid code: the publisher was paid outside the
	 * plugin. Eligible with no order and no invoice.
	 */
	public const BASIS_PREPAID = 'prepaid';

	/** The longest an override may release a held campaign for. */
	public const MAX_OVERRIDE_DAYS = 30;

	/** The longest reason an override may carry, in characters. */
	public const MAX_REASON_LENGTH = 500;

	/**
	 * The stored standing an order gives its campaign.
	 *
	 * @param string $terms `Billing_Terms::ALL`, snapshotted on the order.
	 * @param bool   $paid  Whether the order has been paid.
	 * @return array{state: string, basis: string}
	 */
	public static function of_order( string $terms, bool $paid ): array {
		if ( $paid ) {
			return self::standing( self::ELIGIBLE, self::BASIS_PAID );
		}

		if ( Billing_Terms::INVOICE === $terms ) {
			return self::standing( self::ELIGIBLE, self::BASIS_INVOICE_TERMS );
		}

		return self::standing( self::HELD, self::BASIS_AWAITING_PAYMENT );
	}

	/**
	 * The standing that counts now.
	 *
	 * @param bool                                                          $billing_on Whether the billing module is on.
	 * @param array{state: string, basis: string, override_until: int}|null $row        The stored projection row.
	 * @param bool                                                          $billed     Whether the campaign has a price.
	 * @param int                                                           $now        Unix seconds.
	 * @return array{state: string, basis: string}
	 */
	public static function effective( bool $billing_on, ?array $row, bool $billed, int $now ): array {
		if ( ! $billing_on ) {
			return self::standing( self::ELIGIBLE, self::BASIS_BILLING_OFF );
		}

		if ( null === $row ) {
			return $billed
				? self::standing( self::HELD, self::BASIS_UNRECORDED )
				: self::standing( self::ELIGIBLE, self::BASIS_NOT_BILLED );
		}

		if ( self::ELIGIBLE === $row['state'] ) {
			return self::standing( self::ELIGIBLE, $row['basis'] );
		}

		if ( $row['override_until'] > $now ) {
			return self::standing( self::ELIGIBLE, self::BASIS_OVERRIDE );
		}

		return self::standing( self::HELD, $row['basis'] );
	}

	/**
	 * What is wrong with an override, if anything.
	 *
	 * @param int    $until  When it expires, Unix seconds.
	 * @param string $reason Why it was given.
	 * @param int    $now    Unix seconds.
	 * @return list<string> Problem codes; empty when valid.
	 */
	public static function override_problems( int $until, string $reason, int $now ): array {
		$problems = array();

		if ( $until <= $now || $until > $now + self::MAX_OVERRIDE_DAYS * 86400 ) {
			$problems[] = 'until_out_of_range';
		}

		$reason = trim( $reason );

		if ( '' === $reason ) {
			$problems[] = 'reason_required';
		} elseif ( mb_strlen( $reason ) > self::MAX_REASON_LENGTH ) {
			$problems[] = 'reason_too_long';
		}

		return $problems;
	}

	/**
	 * A standing.
	 *
	 * @param string $state ELIGIBLE or HELD.
	 * @param string $basis Why.
	 * @return array{state: string, basis: string}
	 */
	private static function standing( string $state, string $basis ): array {
		return array(
			'state' => $state,
			'basis' => $basis,
		);
	}
}
