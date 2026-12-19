<?php
/**
 * Credits and refunds on paid invoices, through Stripe credit notes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Billing\Stripe_Client;
use Aggressive\Ads\Domain\Ledger_Postings;
use Aggressive\Ads\Domain\Ledger_Transaction;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Invoice_Repository;
use Aggressive\Ads\Repository\Money_Movement_Repository;
use Aggressive\Ads\Security\Capabilities;
use Aggressive\Ads\Security\Rate_Limiter;
use WP_Error;

/**
 * Staff give money back on a paid invoice in one of two ways, both as a
 * Stripe credit note on that invoice: as account credit, which Stripe takes
 * off the organization's next invoice, or as a refund to the card.
 *
 * What is recorded is what Stripe holds, never what was asked for: the staff
 * action creates the credit note, then projects the invoice's credit notes
 * through the same code a webhook or the daily check runs. Projection is
 * idempotent, so a webhook racing the action records everything once.
 */
final class Credit_Notes {

	/** Account credit, taken off the next invoice. */
	public const CREDIT = 'credit';

	/** Money back to the card. */
	public const REFUND = 'refund';

	/** Longest reason kept. */
	public const REASON_MAX = 500;

	/** Most invoices the daily check re-reads for unsettled refunds. */
	public const PENDING_LIMIT = 100;

	/**
	 * Wires the workflow.
	 *
	 * @param Invoice_Repository        $invoices  Invoices.
	 * @param Money_Movement_Repository $movements Payments, credits and refunds.
	 * @param Stripe_Client             $stripe    Stripe.
	 * @param Ledger                    $ledger    The ledger.
	 * @param Audit_Repository          $audit     Audit log.
	 * @param Rate_Limiter              $limiter   Bounds staff money actions.
	 */
	public function __construct(
		private readonly Invoice_Repository $invoices,
		private readonly Money_Movement_Repository $movements,
		private readonly Stripe_Client $stripe,
		private readonly Ledger $ledger,
		private readonly Audit_Repository $audit,
		private readonly Rate_Limiter $limiter
	) {
	}

	/**
	 * Credits or refunds part or all of what was paid on an invoice.
	 *
	 * @param int    $invoice_id Local invoice.
	 * @param string $kind       `credit` or `refund`.
	 * @param int    $amount     Minor units.
	 * @param string $reason     Why, for the audit log.
	 * @param string $operation_id Stable caller-generated request identity.
	 * @return array{credit_note: string, creditable: int}|WP_Error The credit
	 *         note, and what can still be credited or refunded after it.
	 */
	public function issue( int $invoice_id, string $kind, int $amount, string $reason, string $operation_id = '' ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to credit or refund invoices.', 'aggressive-ads' ), array( 'status' => 403 ) );
		}

		$reason = trim( $reason );

		if ( ! in_array( $kind, array( self::CREDIT, self::REFUND ), true ) || $amount < 1 || '' === $reason || mb_strlen( $reason ) > self::REASON_MAX || 1 !== preg_match( '/^[a-f0-9-]{32,36}$/D', $operation_id ) ) {
			return new WP_Error( 'aggr_credit_invalid', __( 'Choose credit or refund, an amount above zero and a reason.', 'aggressive-ads' ), array( 'status' => 400 ) );
		}

		if ( ! $this->invoices->claim_projection_lock( $invoice_id ) ) {
			return new WP_Error( 'aggr_invoice_busy', __( 'Another request is already updating this campaign. Please try again.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		try {
			return $this->issue_locked( $invoice_id, $kind, $amount, $reason, $operation_id );
		} finally {
			$this->invoices->release_projection_lock( $invoice_id );
		}
	}

	/**
	 * Issues a staff credit under the invoice lock.
	 *
	 * @param int    $invoice_id Local invoice.
	 * @param string $kind Credit or refund.
	 * @param int    $amount Minor units.
	 * @param string $reason Staff reason.
	 * @param string $operation_id Stable request identity.
	 * @return array{credit_note: string, creditable: int}|WP_Error
	 */
	private function issue_locked( int $invoice_id, string $kind, int $amount, string $reason, string $operation_id ): array|WP_Error {
		$invoice = $this->invoices->find( $invoice_id );

		if ( null === $invoice ) {
			return new WP_Error( 'aggr_invoice_not_found', __( 'That invoice does not exist.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		if ( Invoice_Repository::PAID !== $invoice['state'] ) {
			return new WP_Error( 'aggr_invoice_not_paid', __( 'Only a paid invoice can be credited or refunded. An unpaid one can be voided in Stripe instead.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$allowed = $this->limiter->attempt( Rate_Limiter::ACTION_BILLING_MONEY, get_current_user_id() );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Stripe's figures bound the amount, so a credit note made in Stripe
		// itself, or one this site has not recorded yet, still counts.
		$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $invoice['provider_invoice'] ) );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() || ( $current['id'] ?? '' ) !== $invoice['provider_invoice'] || ( strtoupper( (string) ( $current['currency'] ?? '' ) ) !== $invoice['currency'] ) ) {
			return new WP_Error( 'aggr_invoice_not_found', __( 'That invoice does not exist.', 'aggressive-ads' ), array( 'status' => 404 ) );
		}

		$key        = 'aggr-cn-' . hash( 'sha256', implode( '|', array( Invoices::site_key(), $invoice_id, $operation_id ) ) );
		$operation  = hash( 'sha256', $key );
		$creditable = self::creditable( $current );
		$notes      = $this->notes( $invoice['provider_invoice'] );

		if ( is_wp_error( $notes ) ) {
			$this->record( 'invoice.credit_failed', 'Stripe credit notes could not be read before issuing compensation.', $invoice, array( 'code' => $notes->get_error_code() ), Audit_Event::OUTCOME_FAILED );

			return $notes;
		}

		foreach ( $notes as $existing ) {
			$projected = $this->project( $invoice, $existing );

			if ( is_wp_error( $projected ) ) {
				return self::projection_failed();
			}

			if ( ( $existing['metadata']['aggr_operation'] ?? '' ) !== $operation ) {
				continue;
			}

			if ( ( $existing['metadata']['aggr_kind'] ?? '' ) !== $kind || (int) ( $existing['amount'] ?? 0 ) !== $amount ) {
				return new WP_Error( 'aggr_credit_operation_conflict', __( 'This credit or refund request has already been used for different terms.', 'aggressive-ads' ), array( 'status' => 409 ) );
			}

			return array(
				'credit_note' => (string) $existing['id'],
				'creditable'  => $creditable,
			);
		}

		if ( $amount > $creditable ) {
			return new WP_Error(
				'aggr_credit_too_large',
				__( 'That is more than is left to credit or refund on this invoice.', 'aggressive-ads' ),
				array(
					'status'     => 400,
					'creditable' => $creditable,
				)
			);
		}

		$note = $this->stripe->request(
			'POST',
			'credit_notes',
			array(
				'invoice'  => $invoice['provider_invoice'],
				'amount'   => $amount,
				self::CREDIT === $kind ? 'credit_amount' : 'refund_amount' => $amount,
				'metadata' => array(
					'aggr_site'      => Invoices::site_key(),
					'aggr_invoice'   => (string) $invoice['id'],
					'aggr_operation' => $operation,
					'aggr_kind'      => $kind,
				),
			),
			$key
		);

		if ( is_wp_error( $note ) ) {
			$this->record(
				'invoice.credit_failed',
				'Stripe refused or did not answer a credit or refund.',
				$invoice,
				array(
					'kind' => $kind,
					'code' => $note->get_error_code(),
				),
				Audit_Event::OUTCOME_FAILED
			);

			return $note;
		}

		$note_id = is_string( $note['id'] ?? null ) ? $note['id'] : '';

		$this->record(
			self::CREDIT === $kind ? 'invoice.credit_issued' : 'invoice.refund_issued',
			self::CREDIT === $kind ? 'Staff credited a paid invoice to the organization\'s account.' : 'Staff refunded a paid invoice.',
			$invoice,
			array(
				'credit_note'  => $note_id,
				'amount_minor' => $amount,
				'currency'     => $invoice['currency'],
				'reason'       => mb_substr( $reason, 0, self::REASON_MAX ),
			)
		);

		$synced = $this->sync( $invoice );

		if ( 'processed' !== $synced ) {
			return self::projection_failed();
		}

		return array(
			'credit_note' => $note_id,
			'creditable'  => max( 0, $creditable - $amount ),
		);
	}

	/**
	 * Credits a computed amount against a sale's invoice.
	 *
	 * For credits whose amount the plugin fixes rather than a person types:
	 * a package downgrade (the two prices the advertiser was shown) and a
	 * make-good credit (the undelivered share). The caller authorizes and
	 * records the decision first, so there is no capability or rate limit
	 * here. Once paid, the credit goes on the customer's balance for the next
	 * invoice; while open, it comes off what is owed. Never more than Stripe
	 * says is left to credit.
	 *
	 * @param array<string, mixed>  $invoice  The sale's local invoice, issued.
	 * @param int                   $amount   Minor units wanted.
	 * @param string                $key      Idempotency key, from the decision.
	 * @param array<string, string> $metadata Extra Stripe metadata naming the decision.
	 * @return array{amount: int, credit_note: string}|WP_Error What was credited
	 *         (amount 0 when nothing could be), or why to try again.
	 */
	public function credit_against( array $invoice, int $amount, string $key, array $metadata = array() ): array|WP_Error {
		$id = (int) $invoice['id'];

		if ( ! $this->invoices->claim_projection_lock( $id ) ) {
			return new WP_Error( 'aggr_invoice_busy' );
		}

		try {
			return $this->credit_against_locked( $invoice, $amount, $key, $metadata );
		} finally {
			$this->invoices->release_projection_lock( $id );
		}
	}

	/**
	 * Recovers a computed credit by its permanent provider operation reference.
	 *
	 * @param array<string, mixed>  $invoice Invoice.
	 * @param int                   $amount Minor units.
	 * @param string                $key Decision's stable idempotency key.
	 * @param array<string, string> $metadata Additional metadata.
	 * @return array{amount: int, credit_note: string}|WP_Error
	 */
	private function credit_against_locked( array $invoice, int $amount, string $key, array $metadata ): array|WP_Error {
		$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( (string) $invoice['provider_invoice'] ) );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() || ( $current['id'] ?? '' ) !== $invoice['provider_invoice'] || ( strtoupper( (string) ( $current['currency'] ?? '' ) ) !== $invoice['currency'] ) ) {
			return new WP_Error( 'aggr_invoice_not_found' );
		}

		$operation = hash( 'sha256', $key );
		$notes     = $this->notes( (string) $invoice['provider_invoice'] );

		if ( is_wp_error( $notes ) ) {
			return $notes;
		}

		foreach ( $notes as $note ) {
			if ( ( $note['metadata']['aggr_operation'] ?? '' ) !== $operation ) {
				continue;
			}

			$given = (int) ( $note['amount'] ?? 0 );

			if ( $given <= 0 || $given > $amount || ( $note['invoice'] ?? '' ) !== $invoice['provider_invoice'] || 'issued' !== ( $note['status'] ?? '' ) ) {
				return self::projection_failed();
			}

			$result = $this->project( $invoice, $note );

			return is_wp_error( $result ) ? self::projection_failed() : array(
				'amount'      => $given,
				'credit_note' => (string) $note['id'],
			);
		}

		$status = (string) ( $current['status'] ?? '' );
		$bound  = match ( $status ) {
			'paid'  => self::creditable( $current ),
			'open'  => max( 0, (int) ( $current['amount_remaining'] ?? 0 ) ),
			default => 0,
		};
		$amount = min( $amount, $bound );

		if ( $amount < 1 ) {
			return array(
				'amount'      => 0,
				'credit_note' => '',
			);
		}

		$params = array(
			'invoice'  => (string) $invoice['provider_invoice'],
			'amount'   => $amount,
			'metadata' => array(
				'aggr_site'      => Invoices::site_key(),
				'aggr_invoice'   => (string) $invoice['id'],
				'aggr_operation' => $operation,
			) + $metadata,
		);

		if ( 'paid' === $status ) {
			$params['credit_amount'] = $amount;
		}

		$note = $this->stripe->request( 'POST', 'credit_notes', $params, $key );

		if ( is_wp_error( $note ) ) {
			return $note;
		}

		$synced = $this->sync( $invoice );

		if ( 'processed' !== $synced ) {
			return self::projection_failed();
		}

		return array(
			'amount'      => $amount,
			'credit_note' => is_string( $note['id'] ?? null ) ? $note['id'] : '',
		);
	}

	/**
	 * What can still be credited or refunded on a Stripe invoice.
	 *
	 * @param array<string, mixed> $current Stripe's invoice.
	 * @return int Minor units.
	 */
	public static function creditable( array $current ): int {
		$paid     = $current['amount_paid'] ?? 0;
		$credited = $current['post_payment_credit_notes_amount'] ?? 0;

		return is_int( $paid ) && is_int( $credited ) && $paid >= 0 && $credited >= 0 ? max( 0, $paid - $credited ) : 0;
	}

	/**
	 * Projects the invoice a credit note belongs to, for a credit note event.
	 *
	 * @param string $note_id Stripe credit note.
	 * @return string|WP_Error The outcome code, or why to try again.
	 */
	public function on_credit_note( string $note_id ): string|WP_Error {
		$note = $this->stripe->request( 'GET', 'credit_notes/' . rawurlencode( $note_id ) );

		if ( is_wp_error( $note ) ) {
			return $note;
		}

		$id = $this->invoices->id_for_provider( is_string( $note['invoice'] ?? null ) ? $note['invoice'] : '' );

		if ( null === $id ) {
			return new WP_Error( 'aggr_invoice_read_failed' );
		}

		$invoice = $this->invoices->find( $id );

		return 0 === $id ? 'not_ours' : ( null === $invoice ? new WP_Error( 'aggr_invoice_read_failed' ) : $this->sync( $invoice ) );
	}

	/**
	 * Projects the invoice a refund was recorded against, for a refund event.
	 *
	 * A refund this site never recorded through a credit note is not one of
	 * its own; the credit note event that made it will record it.
	 *
	 * @param string $refund_id Stripe refund.
	 * @return string|WP_Error The outcome code, or why to try again.
	 */
	public function on_refund( string $refund_id ): string|WP_Error {
		$id = $this->movements->invoice_of( Money_Movement_Repository::REFUND, $refund_id );

		if ( null === $id ) {
			return new WP_Error( 'aggr_movement_read_failed' );
		}

		$invoice = $this->invoices->find( $id );

		return 0 === $id ? 'not_ours' : ( null === $invoice ? new WP_Error( 'aggr_invoice_read_failed' ) : $this->sync( $invoice ) );
	}

	/** Re-reads invoices whose refunds Stripe has not settled yet. */
	public function reconcile_pending(): int {
		$ids = $this->movements->invoices_pending( self::PENDING_LIMIT );

		if ( null === $ids ) {
			return 1;
		}

		$failed = 0;

		foreach ( $ids as $invoice_id ) {
			$invoice = $this->invoices->find( $invoice_id );

			if ( null === $invoice || 'processed' !== $this->sync( $invoice ) ) {
				++$failed;
			}
		}

		return $failed;
	}

	/**
	 * Records every credit note Stripe holds for an invoice, and posts what
	 * changed.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @return string|WP_Error `processed` or `other_site`, or why to try again.
	 */
	public function sync( array $invoice ): string|WP_Error {
		$id = (int) $invoice['id'];

		if ( ! $this->invoices->claim_projection_lock( $id ) ) {
			return new WP_Error( 'aggr_invoice_busy' );
		}

		try {
			return $this->sync_locked( $invoice );
		} finally {
			$this->invoices->release_projection_lock( $id );
		}
	}

	/**
	 * Reads and projects credit notes while owning the invoice lock.
	 *
	 * @param array<string, mixed> $invoice Local invoice.
	 * @return string|WP_Error
	 */
	private function sync_locked( array $invoice ): string|WP_Error {
		$ref     = (string) $invoice['provider_invoice'];
		$current = $this->stripe->request( 'GET', 'invoices/' . rawurlencode( $ref ) );

		if ( is_wp_error( $current ) ) {
			return $current;
		}

		if ( ( $current['metadata']['aggr_site'] ?? '' ) !== Invoices::site_key() || ( $current['id'] ?? '' ) !== $invoice['provider_invoice'] || ( strtoupper( (string) ( $current['currency'] ?? '' ) ) !== $invoice['currency'] ) ) {
			return 'other_site';
		}

		$notes = $this->notes( $ref );

		if ( is_wp_error( $notes ) ) {
			return $notes;
		}

		foreach ( $notes as $note ) {
			$projected = $this->project( $invoice, $note );

			if ( is_wp_error( $projected ) ) {
				return $projected;
			}
		}

		return 'processed';
	}

	/**
	 * Reads a bounded set of provider credit notes. Incomplete or malformed
	 * pages cannot authorize additional compensation.
	 *
	 * @param string $ref Provider invoice.
	 * @return list<array<string, mixed>>|WP_Error
	 */
	private function notes( string $ref ): array|WP_Error {
		$after = '';
		$notes = array();

		for ( $page_no = 0; $page_no < 10; ++$page_no ) {
			$page = $this->stripe->request(
				'GET',
				'credit_notes',
				array(
					'invoice' => $ref,
					'limit'   => 100,
				) + ( '' === $after ? array() : array( 'starting_after' => $after ) )
			);

			if ( is_wp_error( $page ) ) {
				return $page;
			}

			if ( ! is_array( $page['data'] ?? null ) ) {
				return new WP_Error( 'aggr_credit_notes_unavailable' );
			}

			$previous = $after;

			foreach ( $page['data'] as $note ) {
				if ( ! is_array( $note ) || ! is_string( $note['id'] ?? null ) || ( $note['invoice'] ?? '' ) !== $ref ) {
					return new WP_Error( 'aggr_credit_note_mismatch' );
				}

				$notes[] = $note;
				$after   = $note['id'];
			}

			if ( true !== ( $page['has_more'] ?? false ) ) {
				return $notes;
			}

			if ( $previous === $after ) {
				break;
			}
		}

		return new WP_Error( 'aggr_credit_notes_incomplete' );
	}

	/** Provider money movement may already exist; retry the projection. */
	private static function projection_failed(): WP_Error {
		return new WP_Error( 'aggr_credit_projection_failed', __( 'Stripe may already have recorded the credit or refund. Check the invoice and retry reconciliation before issuing another.', 'aggressive-ads' ), array( 'status' => 503 ) );
	}

	/**
	 * Records one credit note: its refund, and the part that is account credit.
	 *
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param array<string, mixed> $note    Stripe's credit note.
	 * @return true|WP_Error
	 */
	private function project( array $invoice, array $note ): true|WP_Error {
		if ( ( $note['invoice'] ?? '' ) !== $invoice['provider_invoice'] || ( strtoupper( (string) ( $note['currency'] ?? '' ) ) !== $invoice['currency'] ) || ! in_array( $note['status'] ?? '', array( 'issued', 'void' ), true ) ) {
			return new WP_Error( 'aggr_credit_note_mismatch' );
		}

		if ( ! is_int( $note['amount'] ?? null ) || $note['amount'] <= 0 || $note['amount'] > (int) $invoice['total_minor'] || (int) ( $note['out_of_band_amount'] ?? 0 ) < 0 ) {
			return new WP_Error( 'aggr_credit_amount_mismatch' );
		}

		$note_id  = (string) $note['id'];
		$voided   = 'void' === ( $note['status'] ?? '' );
		$occurred = (int) ( $note['created'] ?? time() );
		$refunded = 0;
		$refund   = is_array( $note['refund'] ?? null ) ? (string) ( $note['refund']['id'] ?? '' ) : (string) ( $note['refund'] ?? '' );

		if ( '' !== $refund ) {
			$object = $this->stripe->request( 'GET', 'refunds/' . rawurlencode( $refund ) );

			if ( is_wp_error( $object ) ) {
				return $object;
			}

			if ( ( $object['id'] ?? '' ) !== $refund || ! is_int( $object['amount'] ?? null ) ) {
				return new WP_Error( 'aggr_refund_mismatch' );
			}

			$refunded = $object['amount'];
			$state    = match ( (string) ( $object['status'] ?? '' ) ) {
				'succeeded'           => Money_Movement_Repository::SUCCEEDED,
				'failed', 'canceled'  => Money_Movement_Repository::FAILED,
				default               => Money_Movement_Repository::PENDING,
			};

			if ( $refunded <= 0 || ( strtoupper( (string) ( $object['currency'] ?? '' ) ) !== $invoice['currency'] ) || $refunded + (int) ( $note['out_of_band_amount'] ?? 0 ) > (int) $note['amount'] ) {
				return new WP_Error( 'aggr_refund_mismatch' );
			}
			$settled = $this->settle( $invoice, Money_Movement_Repository::REFUND, $refund, $note_id, $refunded, $state, $occurred );

			if ( is_wp_error( $settled ) ) {
				return $settled;
			}
		}

		// What is neither refunded nor settled outside Stripe is account
		// credit: on the customer's balance for a paid invoice, or off what is
		// owed for an unpaid one.
		$out_of_band = (int) ( $note['out_of_band_amount'] ?? 0 );
		$credit      = (int) ( $note['amount'] ?? 0 ) - $refunded - $out_of_band;

		if ( $credit > 0 ) {
			$settled = $this->settle( $invoice, Money_Movement_Repository::CREDIT, $note_id, $note_id, $credit, $voided ? Money_Movement_Repository::VOID : Money_Movement_Repository::SUCCEEDED, $occurred );

			if ( is_wp_error( $settled ) ) {
				return $settled;
			}
		}

		// Settled outside Stripe: recorded, but nothing moved through the
		// provider, so nothing is posted. Staff are told once.
		if ( $credit < 0 ) {
			return new WP_Error( 'aggr_credit_amount_mismatch' );
		}

		if ( $out_of_band > 0 ) {
			$before = $this->movements->project( $this->movement( $invoice, Money_Movement_Repository::OUT_OF_BAND, $note_id, $note_id, $out_of_band, $voided ? Money_Movement_Repository::VOID : Money_Movement_Repository::SUCCEEDED, $occurred ) );

			if ( is_wp_error( $before ) ) {
				return $before;
			}

			if ( '' === $before ) {
				$this->record( 'invoice.credit_out_of_band', 'A credit note was settled outside Stripe; the ledger does not record it and it needs recording by hand.', $invoice, array( 'credit_note' => $note_id ), Audit_Event::OUTCOME_FAILED );
			}
		}

		return true;
	}

	/**
	 * Records a movement and posts, or reverses, what its new state means.
	 *
	 * @param array<string, mixed> $invoice  The local invoice.
	 * @param string               $kind     Credit or refund.
	 * @param string               $ref      Provider object.
	 * @param string               $note_id  The credit note that made it.
	 * @param int                  $amount   Minor units.
	 * @param string               $state    State as Stripe has it.
	 * @param int                  $occurred Unix seconds.
	 */
	private function settle( array $invoice, string $kind, string $ref, string $note_id, int $amount, string $state, int $occurred ): true|WP_Error {
		$movement = $this->movement( $invoice, $kind, $ref, $note_id, $amount, $state, $occurred );
		$before   = $this->movements->prior( $movement );

		if ( is_wp_error( $before ) ) {
			return $before;
		}

		$posting = Money_Movement_Repository::REFUND === $kind
			? Ledger_Postings::refund( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, $ref )
			: Ledger_Postings::credit_note( (int) $invoice['org_id'], (string) $invoice['currency'], $amount, $ref );

		if ( Money_Movement_Repository::SUCCEEDED === $state ) {
			$posted = $this->ledger->post( $posting );

			if ( is_wp_error( $posted ) ) {
				return $posted;
			}

			$saved = $this->movements->project( $movement );

			if ( is_wp_error( $saved ) ) {
				return $saved;
			}

			if ( $before === $state ) {
				return true;
			}

			$this->record(
				Money_Movement_Repository::REFUND === $kind ? 'invoice.refunded' : 'invoice.credited',
				Money_Movement_Repository::REFUND === $kind ? 'A refund went through and was posted.' : 'Account credit was recorded and posted.',
				$invoice,
				array(
					'credit_note' => $note_id,
					'reference'   => $ref,
				)
			);

			return true;
		}

		if ( in_array( $state, array( Money_Movement_Repository::VOID, Money_Movement_Repository::FAILED ), true ) ) {
			$exists = $this->ledger->posting_exists( $posting->idempotency_key );

			if ( is_wp_error( $exists ) ) {
				return $exists;
			}

			if ( $exists || Money_Movement_Repository::SUCCEEDED === $before ) {
				$reversed = $this->reverse( $posting, (int) $invoice['org_id'], $kind . '_reversed:' . $ref );

				if ( is_wp_error( $reversed ) ) {
					return $reversed;
				}
			}
		}

		$saved = $this->movements->project( $movement );

		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		if ( $before === $state ) {
			return true;
		}

		if ( Money_Movement_Repository::FAILED === $state ) {
			$this->record(
				'invoice.refund_failed',
				'A refund did not go through.',
				$invoice,
				array(
					'credit_note' => $note_id,
					'reference'   => $ref,
				),
				Audit_Event::OUTCOME_FAILED
			);
		} elseif ( Money_Movement_Repository::VOID === $state && Money_Movement_Repository::SUCCEEDED === $before ) {
			$this->record( 'invoice.credit_voided', 'A credit note was voided in Stripe and its posting reversed.', $invoice, array( 'credit_note' => $note_id ) );
		}

		return true;
	}

	/**
	 * Posts the mirror of a posting already made.
	 *
	 * Posting it again returns the transaction already there under its key,
	 * which the correction then mirrors exactly.
	 *
	 * @param Ledger_Transaction $posting The posting to undo.
	 * @param int                $org_id  Organization.
	 * @param string             $why     Stable reference.
	 */
	private function reverse( Ledger_Transaction $posting, int $org_id, string $why ): int|WP_Error {
		$posted = $this->ledger->post( $posting );

		return is_wp_error( $posted ) ? $posted : $this->ledger->post( Ledger_Postings::correction( $posted, $org_id, $posting->entries, $why ) );
	}

	/**
	 * A movement row's fields.
	 *
	 * @param array<string, mixed> $invoice  The local invoice.
	 * @param string               $kind     Kind.
	 * @param string               $ref      Provider object.
	 * @param string               $note_id  Credit note.
	 * @param int                  $amount   Minor units.
	 * @param string               $state    State.
	 * @param int                  $occurred Unix seconds.
	 * @return array{kind: string, org_id: int, invoice_id: int, provider_ref: string, provider_note: string, currency: string, amount: int, state: string, occurred_at: int}
	 */
	private function movement( array $invoice, string $kind, string $ref, string $note_id, int $amount, string $state, int $occurred ): array {
		return array(
			'kind'          => $kind,
			'org_id'        => (int) $invoice['org_id'],
			'invoice_id'    => (int) $invoice['id'],
			'provider_ref'  => $ref,
			'provider_note' => $note_id,
			'currency'      => (string) $invoice['currency'],
			'amount'        => $amount,
			'state'         => $state,
			'occurred_at'   => $occurred,
		);
	}

	/**
	 * Audits a credit or refund: ids, codes and the staff reason.
	 *
	 * @param string               $event   Event name.
	 * @param string               $message Fixed summary.
	 * @param array<string, mixed> $invoice The local invoice.
	 * @param array<string, mixed> $context Extra ids and codes.
	 * @param string               $outcome Audit outcome.
	 */
	private function record( string $event, string $message, array $invoice, array $context, string $outcome = Audit_Event::OUTCOME_OK ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				outcome: $outcome,
				object_type: 'invoice',
				object_id: (int) $invoice['id'],
				org_id: (int) $invoice['org_id'],
				message: $message,
				context: array(
					'provider_invoice' => (string) $invoice['provider_invoice'],
				) + $context,
				actor_user_id: get_current_user_id()
			)
		);
	}
}
