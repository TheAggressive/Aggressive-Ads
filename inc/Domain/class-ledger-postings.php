<?php
/**
 * The commercial events, as ledger transactions.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * One builder per event, so the debit and credit of each are decided once.
 *
 * The table these implement is in the P19 definition. Each idempotency key
 * names the event and the provider object it came from, so a webhook
 * delivered twice posts once.
 */
final class Ledger_Postings {

	/**
	 * A finalised invoice was voided before anything was paid on it: the
	 * organization no longer owes it. The exact reverse of invoice_finalised.
	 *
	 * @param int    $org_id      Organization.
	 * @param string $currency    ISO 4217 code.
	 * @param int    $amount      Positive amount in minor units: what was finalised.
	 * @param string $invoice_ref Provider invoice id.
	 */
	public static function invoice_voided( int $org_id, string $currency, int $amount, string $invoice_ref ): Ledger_Transaction {
		return self::pair( 'invoice_voided', $org_id, $currency, $amount, $invoice_ref, Ledger_Account::BILLED, Ledger_Account::RECEIVABLE );
	}

	/**
	 * An invoice was finalised: the organization owes it.
	 *
	 * @param int    $org_id      Organization.
	 * @param string $currency    ISO 4217 code.
	 * @param int    $amount      Positive amount in minor units.
	 * @param string $invoice_ref Provider invoice id.
	 */
	public static function invoice_finalised( int $org_id, string $currency, int $amount, string $invoice_ref ): Ledger_Transaction {
		return self::pair( 'invoice_finalised', $org_id, $currency, $amount, $invoice_ref, Ledger_Account::RECEIVABLE, Ledger_Account::BILLED );
	}

	/**
	 * A payment succeeded: what was owed is settled.
	 *
	 * @param int    $org_id      Organization.
	 * @param string $currency    ISO 4217 code.
	 * @param int    $amount      Positive amount in minor units.
	 * @param string $payment_ref Provider charge or payment id.
	 */
	public static function payment( int $org_id, string $currency, int $amount, string $payment_ref ): Ledger_Transaction {
		return self::pair( 'payment', $org_id, $currency, $amount, $payment_ref, Ledger_Account::CASH_PROVIDER, Ledger_Account::RECEIVABLE );
	}

	/**
	 * A credit note reduced what is owed.
	 *
	 * @param int    $org_id     Organization.
	 * @param string $currency   ISO 4217 code.
	 * @param int    $amount     Positive amount in minor units.
	 * @param string $credit_ref Provider credit note id.
	 */
	public static function credit_note( int $org_id, string $currency, int $amount, string $credit_ref ): Ledger_Transaction {
		return self::pair( 'credit_note', $org_id, $currency, $amount, $credit_ref, Ledger_Account::CREDITS_ISSUED, Ledger_Account::RECEIVABLE );
	}

	/**
	 * Money was paid back.
	 *
	 * @param int    $org_id     Organization.
	 * @param string $currency   ISO 4217 code.
	 * @param int    $amount     Positive amount in minor units.
	 * @param string $refund_ref Provider refund id.
	 */
	public static function refund( int $org_id, string $currency, int $amount, string $refund_ref ): Ledger_Transaction {
		return self::pair( 'refund', $org_id, $currency, $amount, $refund_ref, Ledger_Account::REFUNDS_PAID, Ledger_Account::CASH_PROVIDER );
	}

	/**
	 * What was owed was given up as uncollectible.
	 *
	 * @param int    $org_id      Organization.
	 * @param string $currency    ISO 4217 code.
	 * @param int    $amount      Positive amount in minor units.
	 * @param string $invoice_ref Provider invoice id.
	 */
	public static function write_off( int $org_id, string $currency, int $amount, string $invoice_ref ): Ledger_Transaction {
		return self::pair( 'write_off', $org_id, $currency, $amount, $invoice_ref, Ledger_Account::WRITE_OFF, Ledger_Account::RECEIVABLE );
	}

	/**
	 * A transaction that reverses another, entry for entry.
	 *
	 * Ledger rows are never edited; a mistake is undone by posting its mirror
	 * and, if needed, the right transaction after it.
	 *
	 * @param int                                                               $corrects_id Transaction being reversed.
	 * @param int                                                               $org_id      Its organization.
	 * @param array<int, array{account: string, currency: string, amount: int}> $entries     Its entries.
	 * @param string                                                            $reason_ref  Why, as a stable reference.
	 */
	public static function correction( int $corrects_id, int $org_id, array $entries, string $reason_ref ): Ledger_Transaction {
		$mirrored = array_map(
			static fn ( array $entry ): array => array(
				'account'  => $entry['account'],
				'currency' => $entry['currency'],
				'amount'   => -$entry['amount'],
			),
			$entries
		);

		return new Ledger_Transaction( 'correction:' . $corrects_id, $org_id, 'correction', $reason_ref, $mirrored, $corrects_id );
	}

	/**
	 * A debit and the matching credit.
	 *
	 * @param string $kind     Transaction kind.
	 * @param int    $org_id   Organization.
	 * @param string $currency ISO 4217 code.
	 * @param int    $amount   Positive amount in minor units; a negative one is
	 *                         named by the transaction's problems().
	 * @param string $ref      Source reference.
	 * @param string $debit    Account debited.
	 * @param string $credit   Account credited.
	 */
	private static function pair( string $kind, int $org_id, string $currency, int $amount, string $ref, string $debit, string $credit ): Ledger_Transaction {
		return new Ledger_Transaction(
			$kind . ':' . $ref,
			$org_id,
			$kind,
			$ref,
			array(
				array(
					'account'  => $debit,
					'currency' => $currency,
					'amount'   => $amount,
				),
				array(
					'account'  => $credit,
					'currency' => $currency,
					'amount'   => -$amount,
				),
			)
		);
	}
}
