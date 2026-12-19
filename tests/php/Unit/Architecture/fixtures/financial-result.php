<?php
/**
 * PHPStan financial result fixture.
 *
 * @package Aggressive\Ads\Tests
 */

use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Workflow\Ledger;

/**
 * Discards a financial write result.
 *
 * @param Ledger             $ledger Ledger writer.
 * @param Ledger_Transaction $transaction Balanced transaction.
 */
function unchecked_financial_result( Ledger $ledger, Ledger_Transaction $transaction ): void {
	$ledger->post( $transaction );
}

/**
 * Propagates the financial write result.
 *
 * @param Ledger             $ledger Ledger writer.
 * @param Ledger_Transaction $transaction Balanced transaction.
 */
function checked_financial_result( Ledger $ledger, Ledger_Transaction $transaction ): int|WP_Error {
	return $ledger->post( $transaction );
}
