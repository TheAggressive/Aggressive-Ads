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

		return match ( true ) {
			'POST' === $method && 'customers' === $path    => $this->answer( 200, $this->create( 'cus', $body ) ),
			'POST' === $method && 'invoiceitems' === $path => $this->answer( 200, $this->create( 'ii', $body ) ),
			'POST' === $method && 'invoices' === $path     => $this->answer( 200, $this->create( 'in', $body + array( 'status' => 'draft' ) ) ),
			'GET' === $method && 2 === count( $parts )     => $this->retrieve( $parts[1] ),
			'DELETE' === $method                           => $this->delete( $parts[1] ),
			'finalize' === ( $parts[2] ?? '' )             => $this->finalize( $parts[1] ),
			'void' === ( $parts[2] ?? '' )                 => $this->answer( 200, $this->set( $parts[1], array( 'status' => 'void' ) ) ),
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
			if ( ( $object['invoice'] ?? '' ) === $id ) {
				$amount += (int) $object['amount'];
			}
		}

		return $this->answer(
			200,
			$this->set(
				$id,
				array(
					'status'             => 'open',
					'number'             => 'APEX-' . $id,
					'hosted_invoice_url' => 'https://invoice.stripe.com/i/' . $id,
					'amount_due'         => $amount,
					'due_date'           => time() + DAY_IN_SECONDS,
				)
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
