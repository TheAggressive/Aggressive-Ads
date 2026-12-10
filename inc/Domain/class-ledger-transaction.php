<?php
/**
 * One immutable, balanced posting to the commercial ledger.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

/**
 * A commercial fact as balanced entries, or a list of reasons it is not one.
 *
 * Pure: no WordPress, no database. `Workflow\Ledger::post()` refuses anything
 * `problems()` names, so a transaction that does not balance can never be
 * written, and the database-level sweep (`Ledger_Repository::unbalanced()`)
 * exists to prove that stayed true.
 *
 * Entries are `account`, `currency` and a signed `amount` in the currency's
 * minor unit: debits positive, credits negative. Every kind but a correction
 * lists its debit first, because its kind fixes which account is debited.
 */
final class Ledger_Transaction {

	/** The kinds of fact a transaction records. */
	public const KINDS = array( 'invoice_finalised', 'invoice_voided', 'payment', 'credit_note', 'refund', 'write_off', 'correction' );

	/** Longest idempotency key: the width of a utf8mb4 unique index. */
	public const MAX_KEY_LENGTH = 191;

	/**
	 * Constructor.
	 *
	 * @param string                                                            $idempotency_key What makes a replay the same transaction, e.g. `payment:ch_123`.
	 * @param int                                                               $org_id          The organization every entry belongs to.
	 * @param string                                                            $kind            One of `KINDS`.
	 * @param string                                                            $source_ref      The provider object or local record it came from.
	 * @param array<int, array{account: string, currency: string, amount: int}> $entries         Entries, in order.
	 * @param int                                                               $corrects_id     The transaction a correction reverses, or zero.
	 */
	public function __construct(
		public readonly string $idempotency_key,
		public readonly int $org_id,
		public readonly string $kind,
		public readonly string $source_ref,
		public readonly array $entries,
		public readonly int $corrects_id = 0
	) {
	}

	/**
	 * Why this cannot be posted, or an empty list when it can.
	 *
	 * @return array<int, string>
	 */
	public function problems(): array {
		$problems = array();

		if ( '' === $this->idempotency_key || strlen( $this->idempotency_key ) > self::MAX_KEY_LENGTH || 1 !== preg_match( '/^[\x21-\x7E]+$/', $this->idempotency_key ) ) {
			$problems[] = 'The idempotency key must be 1–191 printable ASCII characters.';
		}

		if ( $this->org_id <= 0 ) {
			$problems[] = 'A transaction belongs to one organization.';
		}

		if ( ! in_array( $this->kind, self::KINDS, true ) ) {
			$problems[] = 'Unknown transaction kind.';
		}

		if ( 'correction' === $this->kind && $this->corrects_id <= 0 ) {
			$problems[] = 'A correction names the transaction it corrects.';
		}

		if ( count( $this->entries ) < 2 ) {
			$problems[] = 'A transaction has at least two entries.';
		}

		// A negative amount would swap the accounts its kind names: a payment
		// that adds to what is owed. Only a correction reverses a direction.
		if ( 'correction' !== $this->kind && ( $this->entries[0]['amount'] ?? 0 ) < 0 ) {
			$problems[] = 'A posting moves a positive amount; only a correction reverses one.';
		}

		$sums = array();

		foreach ( $this->entries as $entry ) {
			if ( ! Ledger_Account::is_known( $entry['account'] ) ) {
				$problems[] = 'Unknown ledger account.';
			}

			if ( 1 !== preg_match( '/^[A-Z]{3}$/', $entry['currency'] ) ) {
				$problems[] = 'A currency is a three-letter ISO 4217 code.';
			}

			if ( 0 === $entry['amount'] ) {
				$problems[] = 'An entry moves a non-zero amount.';
			}

			$sums[ $entry['currency'] ] = ( $sums[ $entry['currency'] ] ?? 0 ) + $entry['amount'];
		}

		foreach ( $sums as $sum ) {
			if ( 0 !== $sum ) {
				$problems[] = 'Every currency in a transaction must balance to zero.';
				break;
			}
		}

		return array_values( array_unique( $problems ) );
	}

	/**
	 * A fingerprint of what the transaction says.
	 *
	 * Stored with it, so the same idempotency key arriving with different
	 * amounts is refused instead of being taken for a replay.
	 */
	public function fingerprint(): string {
		return hash(
			'sha256',
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure domain code cannot call WordPress; the input is integers and validated strings.
			(string) json_encode(
				array( $this->org_id, $this->kind, $this->source_ref, $this->corrects_id, $this->entries ),
				JSON_UNESCAPED_SLASHES
			)
		);
	}
}
