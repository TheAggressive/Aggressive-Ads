<?php
/**
 * The commercial ledger's rules, without a database.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Ledger_Account;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Ledger_Transaction;
use PHPUnit\Framework\TestCase;

/**
 * Every transaction balances in each currency, or it is not a transaction.
 */
final class LedgerTransactionTest extends TestCase {

	/**
	 * A transaction with these entries.
	 *
	 * @param array<int, array{account: string, currency: string, amount: int}> $entries Entries.
	 */
	private function with( array $entries ): Ledger_Transaction {
		return new Ledger_Transaction( 'payment:ch_1', 7, 'payment', 'ch_1', $entries );
	}

	/**
	 * One entry.
	 *
	 * @param string $account  Account.
	 * @param int    $amount   Signed amount.
	 * @param string $currency Currency.
	 * @return array{account: string, currency: string, amount: int}
	 */
	private function entry( string $account, int $amount, string $currency = 'USD' ): array {
		return array(
			'account'  => $account,
			'currency' => $currency,
			'amount'   => $amount,
		);
	}

	public function test_every_posting_balances_and_moves_what_it_says(): void {
		$cases = array(
			'invoice_finalised' => array( Ledger_Postings::invoice_finalised( 7, 'USD', 45000, 'in_1' ), Ledger_Account::RECEIVABLE, Ledger_Account::BILLED ),
			'invoice_voided'    => array( Ledger_Postings::invoice_voided( 7, 'USD', 45000, 'in_1' ), Ledger_Account::BILLED, Ledger_Account::RECEIVABLE ),
			'payment'           => array( Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' ), Ledger_Account::CASH_PROVIDER, Ledger_Account::RECEIVABLE ),
			'credit_note'       => array( Ledger_Postings::credit_note( 7, 'USD', 5000, 'cn_1' ), Ledger_Account::CREDITS_ISSUED, Ledger_Account::RECEIVABLE ),
			'refund'            => array( Ledger_Postings::refund( 7, 'USD', 5000, 're_1' ), Ledger_Account::REFUNDS_PAID, Ledger_Account::CASH_PROVIDER ),
			'write_off'         => array( Ledger_Postings::write_off( 7, 'USD', 45000, 'in_1' ), Ledger_Account::WRITE_OFF, Ledger_Account::RECEIVABLE ),
		);

		foreach ( $cases as $kind => [ $transaction, $debit, $credit ] ) {
			$this->assertSame( array(), $transaction->problems(), "{$kind} does not validate." );
			$this->assertSame( $kind, $transaction->kind );
			$this->assertSame( $debit, $transaction->entries[0]['account'], "{$kind} debits the wrong account." );
			$this->assertGreaterThan( 0, $transaction->entries[0]['amount'] );
			$this->assertSame( $credit, $transaction->entries[1]['account'], "{$kind} credits the wrong account." );
			$this->assertSame( 0, $transaction->entries[0]['amount'] + $transaction->entries[1]['amount'] );
			$this->assertStringStartsWith( $kind . ':', $transaction->idempotency_key );
		}
	}

	public function test_an_invoice_paid_in_full_leaves_nothing_owed(): void {
		$owed = 0;

		foreach ( array( Ledger_Postings::invoice_finalised( 7, 'JPY', 50000, 'in_1' ), Ledger_Postings::payment( 7, 'JPY', 50000, 'ch_1' ) ) as $transaction ) {
			foreach ( $transaction->entries as $entry ) {
				$owed += Ledger_Account::RECEIVABLE === $entry['account'] ? $entry['amount'] : 0;
			}
		}

		$this->assertSame( 0, $owed );
	}

	public function test_an_unbalanced_transaction_is_refused(): void {
		$problems = $this->with(
			array(
				$this->entry( Ledger_Account::CASH_PROVIDER, 45000 ),
				$this->entry( Ledger_Account::RECEIVABLE, -44999 ),
			)
		)->problems();

		$this->assertContains( 'Every currency in a transaction must balance to zero.', $problems );
	}

	public function test_each_currency_balances_on_its_own(): void {
		// Zero overall, but 100 USD and -100 EUR: two unbalanced currencies.
		$problems = $this->with(
			array(
				$this->entry( Ledger_Account::CASH_PROVIDER, 100, 'USD' ),
				$this->entry( Ledger_Account::RECEIVABLE, -100, 'EUR' ),
			)
		)->problems();

		$this->assertContains( 'Every currency in a transaction must balance to zero.', $problems );
	}

	public function test_malformed_entries_and_headers_are_refused(): void {
		$cases = array(
			'unknown account' => array( $this->with( array( $this->entry( 'revenue', 1 ), $this->entry( Ledger_Account::BILLED, -1 ) ) ), 'Unknown ledger account.' ),
			'zero amount'     => array( $this->with( array( $this->entry( Ledger_Account::RECEIVABLE, 0 ), $this->entry( Ledger_Account::BILLED, 0 ) ) ), 'An entry moves a non-zero amount.' ),
			'bad currency'    => array( $this->with( array( $this->entry( Ledger_Account::RECEIVABLE, 1, 'usd' ), $this->entry( Ledger_Account::BILLED, -1, 'usd' ) ) ), 'A currency is a three-letter ISO 4217 code.' ),
			'one entry'       => array( $this->with( array( $this->entry( Ledger_Account::RECEIVABLE, 1 ) ) ), 'A transaction has at least two entries.' ),
			'no organization' => array( new Ledger_Transaction( 'payment:ch_1', 0, 'payment', 'ch_1', Ledger_Postings::payment( 7, 'USD', 1, 'ch_1' )->entries ), 'A transaction belongs to one organization.' ),
			'unknown kind'    => array( new Ledger_Transaction( 'gift:1', 7, 'gift', '1', Ledger_Postings::payment( 7, 'USD', 1, 'x' )->entries ), 'Unknown transaction kind.' ),
			'empty key'       => array( new Ledger_Transaction( '', 7, 'payment', 'x', Ledger_Postings::payment( 7, 'USD', 1, 'x' )->entries ), 'The idempotency key must be 1–191 printable ASCII characters.' ),
			'loose key'       => array( new Ledger_Transaction( str_repeat( 'k', 192 ), 7, 'payment', 'x', Ledger_Postings::payment( 7, 'USD', 1, 'x' )->entries ), 'The idempotency key must be 1–191 printable ASCII characters.' ),
		);

		foreach ( $cases as $name => [ $transaction, $problem ] ) {
			$this->assertContains( $problem, $transaction->problems(), "{$name} was accepted." );
		}
	}

	public function test_a_negative_amount_cannot_reverse_a_posting(): void {
		// A refund passed as a payment of minus the amount would add to what is owed.
		$this->assertContains( 'A posting moves a positive amount; only a correction reverses one.', Ledger_Postings::payment( 7, 'USD', -45000, 'ch_1' )->problems() );
		$this->assertSame( array(), Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' )->problems() );
	}

	public function test_a_correction_mirrors_what_it_reverses_and_names_it(): void {
		$original   = Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' );
		$correction = Ledger_Postings::correction( 12, 7, $original->entries, 'mistyped' );

		$this->assertSame( array(), $correction->problems() );
		$this->assertSame( 12, $correction->corrects_id );

		foreach ( $original->entries as $line => $entry ) {
			$this->assertSame( -$entry['amount'], $correction->entries[ $line ]['amount'] );
		}

		$unnamed = new Ledger_Transaction( 'correction:x', 7, 'correction', 'x', $correction->entries );
		$this->assertContains( 'A correction names the transaction it corrects.', $unnamed->problems() );
	}

	public function test_the_fingerprint_changes_with_any_amount(): void {
		$this->assertSame(
			Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' )->fingerprint(),
			Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' )->fingerprint()
		);
		$this->assertNotSame(
			Ledger_Postings::payment( 7, 'USD', 45000, 'ch_1' )->fingerprint(),
			Ledger_Postings::payment( 7, 'USD', 45001, 'ch_1' )->fingerprint()
		);
	}
}
