<?php
/**
 * The accounts the commercial ledger posts to.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * A closed list, so a typo cannot open an account.
 *
 * Debits are positive and credits negative, and every transaction sums to zero
 * in each currency (`Ledger_Transaction`). What the accounts mean, and why there
 * is no revenue account, is in `docs/platform-p19-billing-domain.md`: `billed`
 * records that an amount was invoiced, not that it was earned.
 */
final class Ledger_Account {

	/** What an organization owes. */
	public const RECEIVABLE = 'receivable';

	/** Amounts invoiced: the other side of a receivable. */
	public const BILLED = 'billed';

	/** Money settled through the payment provider. */
	public const CASH_PROVIDER = 'cash_provider';

	/** Credit notes issued against what was owed. */
	public const CREDITS_ISSUED = 'credits_issued';

	/** Money paid back. */
	public const REFUNDS_PAID = 'refunds_paid';

	/** Receivables given up as uncollectible. */
	public const WRITE_OFF = 'write_off';

	/** Every account. */
	public const ALL = array(
		self::RECEIVABLE,
		self::BILLED,
		self::CASH_PROVIDER,
		self::CREDITS_ISSUED,
		self::REFUNDS_PAID,
		self::WRITE_OFF,
	);

	/**
	 * Whether a name is one of the accounts.
	 *
	 * @param string $account Account name.
	 */
	public static function is_known( string $account ): bool {
		return in_array( $account, self::ALL, true );
	}
}
