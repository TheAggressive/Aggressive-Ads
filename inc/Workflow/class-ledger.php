<?php
/**
 * The only writer of the commercial ledger.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Ledger_Repository;
use WP_Error;

/**
 * Posts balanced transactions, once each.
 *
 * Every commercial fact P19 records — an invoice, a payment, a credit, a
 * refund, a write-off — reaches the ledger through `post()`, built by
 * `Domain\Ledger_Postings`. Nothing else inserts entries, and nothing at all
 * updates or deletes them.
 *
 * **A replay is not an error.** Provider webhooks are delivered at least once,
 * so posting the same transaction again returns the id it already has. The
 * same key with different contents is refused and audited: it means two
 * different facts were given one identity, and taking either for the other
 * would put the wrong amount on the books.
 */
final class Ledger {

	/**
	 * Constructor.
	 *
	 * @param Ledger_Repository $ledger Ledger persistence.
	 * @param Audit_Repository  $audit  Audit persistence.
	 */
	public function __construct(
		private readonly Ledger_Repository $ledger,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Posts a transaction, or returns the one already posted under its key.
	 *
	 * @param Ledger_Transaction $transaction What to post.
	 * @return int|WP_Error The transaction id.
	 */
	public function post( Ledger_Transaction $transaction ): int|WP_Error {
		$problems = $transaction->problems();

		if ( array() !== $problems ) {
			return $this->refuse( $transaction, 'aggr_ledger_invalid', $problems );
		}

		if ( $transaction->corrects_id > 0 && $this->ledger->org_of( $transaction->corrects_id ) !== $transaction->org_id ) {
			return $this->refuse( $transaction, 'aggr_ledger_correction_unknown', array( 'A correction must reverse a transaction of the same organization.' ) );
		}

		if ( ! $this->ledger->tables_exist() ) {
			$this->ledger->install_tables();
		}

		$result = $this->ledger->insert( $transaction );

		if ( null === $result ) {
			return $this->refuse( $transaction, 'aggr_ledger_write_failed', array( 'The ledger could not be written.' ) );
		}

		if ( $result['conflict'] ) {
			return $this->refuse( $transaction, 'aggr_ledger_key_reused', array( 'That idempotency key already belongs to a different transaction.' ) );
		}

		return $result['id'];
	}

	/**
	 * Refuses and records why, without amounts.
	 *
	 * @param Ledger_Transaction $transaction The refused transaction.
	 * @param string             $code        Error code.
	 * @param array<int, string> $problems    Reasons.
	 */
	private function refuse( Ledger_Transaction $transaction, string $code, array $problems ): WP_Error {
		$this->audit->insert(
			new Audit_Event(
				event: 'ledger.post_refused',
				outcome: Audit_Event::OUTCOME_FAILED,
				object_type: 'ledger',
				org_id: max( 0, $transaction->org_id ),
				message: 'A ledger transaction was refused.',
				context: array(
					'code' => $code,
					'kind' => $transaction->kind,
				)
			)
		);

		return new WP_Error( $code, implode( ' ', $problems ), array( 'problems' => $problems ) );
	}
}
