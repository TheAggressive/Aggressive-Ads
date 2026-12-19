<?php
/**
 * A simulated Stripe for integration tests.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests;

use Aggressive\Ads\Billing\Stripe_Client;

/**
 * Stripe with state: customers, invoices with a lifecycle, invoice items.
 * Hooked to `pre_http_request` by the test, so nothing leaves the machine.
 * `$failing` makes a path answer with an error status.
 */
trait Simulated_Stripe {

	/**
	 * Requests that reached the simulated Stripe: method, path, body, idempotency key.
	 *
	 * @var list<array{method: string, path: string, body: array<string, mixed>, key: string}>
	 */
	private array $sent = array();

	/**
	 * Stripe's objects, by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $objects = array();

	/**
	 * Paths that fail, with the HTTP status they fail with; 0 for a timeout.
	 *
	 * @var array<string, int>
	 */
	private array $failing = array();

	/**
	 * Credit note answers by idempotency key: Stripe replays the first.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private array $replayed = array();

	/**
	 * The status a new refund starts in.
	 *
	 * @var string
	 */
	private string $refund_status = 'succeeded';

	/**
	 * The simulated Stripe: customers, invoices with a lifecycle, invoice items.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request arguments.
	 * @param string               $url  Request URL.
	 * @return mixed
	 */
	public function stripe( mixed $pre, array $args, string $url ): mixed {
		if ( ! str_starts_with( $url, Stripe_Client::BASE_URL ) ) {
			return $pre;
		}

		$path   = (string) wp_parse_url( substr( $url, strlen( Stripe_Client::BASE_URL ) ), PHP_URL_PATH );
		$method = (string) $args['method'];
		$body   = array();

		parse_str( (string) $args['body'], $body );

		$this->sent[] = array(
			'method' => $method,
			'path'   => $path,
			'body'   => $body,
			'key'    => (string) ( $args['headers']['Idempotency-Key'] ?? '' ),
		);

		if ( isset( $this->failing[ $path ] ) ) {
			return 0 === $this->failing[ $path ]
				? new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' )
				: $this->answer( $this->failing[ $path ], array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$parts = explode( '/', $path );
		$query = array();

		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );

		return match ( true ) {
			'POST' === $method && 'credit_notes' === $path => $this->credit_note( $body, (string) ( $args['headers']['Idempotency-Key'] ?? '' ) ),
			'GET' === $method && 'credit_notes' === $path  => $this->list_credit_notes( (string) ( $query['invoice'] ?? '' ) ),
			'POST' === $method && 'customers' === $path    => $this->answer( 200, $this->create( 'cus', $body ) ),
			'POST' === $method && 'invoiceitems' === $path => $this->answer( 200, $this->create( 'ii', $body ) ),
			'POST' === $method && 'invoices' === $path     => $this->answer( 200, $this->create( 'in', $body + array( 'status' => 'draft' ) ) ),
			'GET' === $method && 2 === count( $parts )     => $this->retrieve( $parts[1] ),
			'DELETE' === $method                           => $this->delete( $parts[1] ),
			'finalize' === ( $parts[2] ?? '' )             => $this->finalize( $parts[1] ),
			'void' === ( $parts[2] ?? '' )                 => $this->void_invoice( $parts[1] ),
			'mark_uncollectible' === ( $parts[2] ?? '' )   => $this->mark_uncollectible( $parts[1] ),
			'send' === ( $parts[2] ?? '' )                 => $this->answer( 200, $this->objects[ $parts[1] ] ),
			default                                        => $this->answer( 404, array( 'error' => array( 'type' => 'invalid_request_error' ) ) ),
		};
	}

	/**
	 * Creates a Stripe object.
	 *
	 * @param string               $prefix Id prefix.
	 * @param array<string, mixed> $fields Its fields.
	 * @return array<string, mixed>
	 */
	private function create( string $prefix, array $fields ): array {
		$id = $prefix . '_' . ( count( $this->objects ) + 1 );

		$this->objects[ $id ] = array( 'id' => $id ) + $fields;

		return $this->objects[ $id ];
	}

	/**
	 * Updates a Stripe object.
	 *
	 * @param string               $id     Object.
	 * @param array<string, mixed> $fields Changed fields.
	 * @return array<string, mixed>
	 */
	private function set( string $id, array $fields ): array {
		$this->objects[ $id ] = $fields + $this->objects[ $id ];

		return $this->objects[ $id ];
	}

	/**
	 * Removes a Stripe object.
	 *
	 * @param string $id Object.
	 * @return array<string, mixed>
	 */
	private function drop( string $id ): array {
		unset( $this->objects[ $id ] );

		return array( 'id' => $id );
	}

	/**
	 * Retrieves an object, or Stripe's 404 for one it does not have.
	 *
	 * @param string $id Object.
	 * @return array<string, mixed>
	 */
	private function retrieve( string $id ): array {
		if ( ! isset( $this->objects[ $id ] ) ) {
			return $this->answer(
				404,
				array(
					'error' => array(
						'type' => 'invalid_request_error',
						'code' => 'resource_missing',
					),
				)
			);
		}

		return $this->answer( 200, $this->objects[ $id ] );
	}

	/**
	 * Deletes an invoice, as Stripe does: drafts only.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	private function delete( string $id ): array {
		if ( 'draft' !== ( $this->objects[ $id ]['status'] ?? '' ) ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		return $this->answer( 200, array( 'deleted' => true ) + $this->drop( $id ) );
	}

	/**
	 * Finalises a draft, as Stripe does: once.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	protected function finalize( string $id ): array {
		if ( 'draft' !== $this->objects[ $id ]['status'] ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$amount = 0;

		foreach ( $this->objects as $object ) {
			if ( ( $object['invoice'] ?? '' ) === $id && str_starts_with( (string) $object['id'], 'ii_' ) ) {
				$amount += (int) $object['amount'];
			}
		}

		// The customer's credit balance (negative) is applied first, as
		// Stripe does; an invoice it covers in full is paid on finalising.
		$customer = (string) ( $this->objects[ $id ]['customer'] ?? '' );
		$applied  = min( $amount, max( 0, - (int) ( $this->objects[ $customer ]['balance'] ?? 0 ) ) );

		if ( $applied > 0 ) {
			$this->set( $customer, array( 'balance' => (int) $this->objects[ $customer ]['balance'] + $applied ) );
		}

		return $this->answer(
			200,
			$this->set(
				$id,
				array(
					'status'                           => $amount - $applied > 0 ? 'open' : 'paid',
					'number'                           => 'APEX-' . $id,
					'hosted_invoice_url'               => 'https://invoice.stripe.com/i/' . $id,
					'total'                            => $amount,
					'amount_due'                       => $amount - $applied,
					'amount_remaining'                 => $amount - $applied,
					'amount_paid'                      => 0,
					'applied_balance'                  => $applied,
					'post_payment_credit_notes_amount' => 0,
					'due_date'                         => time() + DAY_IN_SECONDS,
				)
			)
		);
	}

	/**
	 * Marks an open invoice uncollectible; Stripe refuses any other.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	private function mark_uncollectible( string $id ): array {
		if ( 'open' !== ( $this->objects[ $id ]['status'] ?? '' ) ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		return $this->answer( 200, $this->set( $id, array( 'status' => 'uncollectible' ) ) );
	}

	/**
	 * Voids an invoice, giving back any credit balance it used.
	 *
	 * @param string $id Invoice.
	 * @return array<string, mixed>
	 */
	private function void_invoice( string $id ): array {
		$customer = (string) ( $this->objects[ $id ]['customer'] ?? '' );
		$applied  = (int) ( $this->objects[ $id ]['applied_balance'] ?? 0 );

		if ( $applied > 0 && isset( $this->objects[ $customer ] ) ) {
			$this->set( $customer, array( 'balance' => (int) ( $this->objects[ $customer ]['balance'] ?? 0 ) - $applied ) );
		}

		return $this->answer( 200, $this->set( $id, array( 'status' => 'void' ) ) );
	}

	/**
	 * Creates a credit note, as Stripe does. On a paid invoice it is bounded by
	 * what was paid less what was credited, and refunded to the card or put on
	 * the customer's balance. On an open invoice it comes off what is still
	 * owed (pre-payment). A repeated idempotency key replays the first answer.
	 *
	 * @param array<string, mixed> $body Form body.
	 * @param string               $key  Idempotency key.
	 * @return array<string, mixed>
	 */
	private function credit_note( array $body, string $key ): array {
		if ( '' !== $key && isset( $this->replayed[ $key ] ) ) {
			return $this->answer( 200, $this->replayed[ $key ] );
		}

		$invoice = (string) ( $body['invoice'] ?? '' );
		$amount  = (int) ( $body['amount'] ?? 0 );
		$paid    = (int) ( $this->objects[ $invoice ]['amount_paid'] ?? 0 );
		$noted   = (int) ( $this->objects[ $invoice ]['post_payment_credit_notes_amount'] ?? 0 );

		$status = (string) ( $this->objects[ $invoice ]['status'] ?? '' );

		if ( 'open' === $status ) {
			return $this->pre_payment_credit_note( $invoice, $amount, $body, $key );
		}

		if ( 'paid' !== $status || $amount < 1 || $amount > $paid - $noted ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$refund = null;

		if ( isset( $body['refund_amount'] ) ) {
			$refund = $this->create(
				're',
				array(
					'amount'   => (int) $body['refund_amount'],
					'currency' => $this->objects[ $invoice ]['currency'],
					'status'   => $this->refund_status,
				)
			)['id'];
		} else {
			$customer = (string) $this->objects[ $invoice ]['customer'];
			$this->set( $customer, array( 'balance' => (int) ( $this->objects[ $customer ]['balance'] ?? 0 ) - $amount ) );
		}

		$this->set( $invoice, array( 'post_payment_credit_notes_amount' => $noted + $amount ) );

		$note = $this->create(
			'cn',
			array(
				'invoice'            => $invoice,
				'currency'           => $this->objects[ $invoice ]['currency'],
				'amount'             => $amount,
				'status'             => 'issued',
				'refund'             => $refund,
				'out_of_band_amount' => (int) ( $body['out_of_band_amount'] ?? 0 ),
				'created'            => time(),
				'metadata'           => $body['metadata'] ?? array(),
			)
		);

		if ( '' !== $key ) {
			$this->replayed[ $key ] = $note;
		}

		return $this->answer( 200, $note );
	}

	/**
	 * A credit note on an open invoice: it comes off what is still owed, and
	 * an invoice it covers in full is paid, as Stripe does.
	 *
	 * @param string               $invoice Invoice.
	 * @param int                  $amount  Minor units.
	 * @param array<string, mixed> $body    Form body.
	 * @param string               $key     Idempotency key.
	 * @return array<string, mixed>
	 */
	private function pre_payment_credit_note( string $invoice, int $amount, array $body, string $key ): array {
		$remaining = (int) ( $this->objects[ $invoice ]['amount_remaining'] ?? 0 );

		if ( $amount < 1 || $amount > $remaining || isset( $body['credit_amount'] ) || isset( $body['refund_amount'] ) ) {
			return $this->answer( 400, array( 'error' => array( 'type' => 'invalid_request_error' ) ) );
		}

		$this->set(
			$invoice,
			array(
				'amount_due'                      => (int) $this->objects[ $invoice ]['amount_due'] - $amount,
				'amount_remaining'                => $remaining - $amount,
				'pre_payment_credit_notes_amount' => (int) ( $this->objects[ $invoice ]['pre_payment_credit_notes_amount'] ?? 0 ) + $amount,
				'status'                          => $remaining > $amount ? 'open' : 'paid',
			)
		);

		$note = $this->create(
			'cn',
			array(
				'invoice'            => $invoice,
				'currency'           => $this->objects[ $invoice ]['currency'],
				'amount'             => $amount,
				'type'               => 'pre_payment',
				'status'             => 'issued',
				'refund'             => null,
				'out_of_band_amount' => 0,
				'created'            => time(),
				'metadata'           => $body['metadata'] ?? array(),
			)
		);

		if ( '' !== $key ) {
			$this->replayed[ $key ] = $note;
		}

		return $this->answer( 200, $note );
	}

	/**
	 * An invoice's credit notes, oldest first.
	 *
	 * @param string $invoice Invoice.
	 * @return array<string, mixed>
	 */
	private function list_credit_notes( string $invoice ): array {
		$notes = array_values( array_filter( $this->objects, static fn ( array $stored ): bool => str_starts_with( (string) $stored['id'], 'cn_' ) && ( $stored['invoice'] ?? '' ) === $invoice ) );

		return $this->answer(
			200,
			array(
				'object'   => 'list',
				'data'     => $notes,
				'has_more' => false,
			)
		);
	}

	/**
	 * A simulated HTTP response.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Body.
	 * @return array<string, mixed>
	 */
	private function answer( int $status, array $body ): array {
		return array(
			'headers'  => array(),
			'body'     => (string) wp_json_encode( $body ),
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Requests sent to a path.
	 *
	 * @param string $method Method.
	 * @param string $path   Path.
	 * @return list<array{method: string, path: string, body: array<string, mixed>, key: string}>
	 */
	private function sent_to( string $method, string $path ): array {
		return array_values( array_filter( $this->sent, static fn ( array $sent ): bool => $method === $sent['method'] && $path === $sent['path'] ) );
	}
}
