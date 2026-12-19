<?php
/**
 * Making and ending codes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Domain\Prepaid_Code;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
use Aggressive\Ads\Repository\Org_Repository;
use Aggressive\Ads\Repository\Package_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * The staff side of codes.
 *
 * Needs `aggr_manage_billing`, as approving a proposal's discount does. A code
 * is never edited: what it was worth is what campaigns were sold with, so a
 * mistake is ended and made again.
 *
 * @phpstan-import-type Terms from Campaign_Code_Rules
 * @phpstan-import-type Payment from Campaign_Code_Rules
 */
final class Campaign_Code_Manager {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Repository $codes    Codes.
	 * @param Package_Repository       $packages The packages a code may cover.
	 * @param Org_Repository           $orgs     Who a prepaid code may be kept for.
	 * @param Audit_Repository         $audit    Audit log.
	 */
	public function __construct(
		private readonly Campaign_Code_Repository $codes,
		private readonly Package_Repository $packages,
		private readonly Org_Repository $orgs,
		private readonly Audit_Repository $audit
	) {
	}

	/**
	 * Makes a code.
	 *
	 * @param array<string, mixed> $terms Terms; `code` as typed.
	 * @phpstan-param Terms $terms
	 * @return int|WP_Error Its id. A refusal names the field in its data.
	 */
	public function create( array $terms ): int|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return self::forbidden();
		}

		$terms['code']        = Campaign_Code_Rules::normalize( $terms['code'] );
		$terms['package_ids'] = array_values( array_unique( $terms['package_ids'] ) );
		$terms['currency']    = 0 === $terms['amount_minor'] ? '' : strtoupper( $terms['currency'] );
		$terms['note']        = trim( sanitize_textarea_field( $terms['note'] ) );

		$problem = Campaign_Code_Rules::problem( $terms, time() );

		if ( '' !== $problem ) {
			return self::invalid( $problem, self::problem_message( $problem ) );
		}

		foreach ( $terms['package_ids'] as $package_id ) {
			if ( ! $this->packages->exists( $package_id ) ) {
				return self::invalid( 'package_ids', __( 'One of those packages no longer exists.', 'aggressive-ads' ) );
			}

			// A code that could never work on a package it names is a mistake
			// the advertiser would otherwise be the one to find.
			if ( $terms['amount_minor'] > 0 && ( $this->packages->currency( $package_id ) !== $terms['currency'] || $this->packages->price_cents( $package_id ) <= $terms['amount_minor'] ) ) {
				return self::invalid(
					'package_ids',
					sprintf(
						/* translators: %s: package name. */
						__( '%s is priced in another currency, or costs no more than this discount. A code must leave something to pay.', 'aggressive-ads' ),
						$this->packages->name( $package_id )
					)
				);
			}
		}

		$code_id = $this->codes->create( $terms, get_current_user_id(), time() );

		if ( $code_id <= 0 ) {
			return is_array( $this->codes->find_by_code( $terms['code'] ) )
				? new WP_Error(
					'aggr_code_exists',
					__( 'That code already exists. Codes are not reused, even after they end.', 'aggressive-ads' ),
					array(
						'status' => 409,
						'field'  => 'code',
					)
				)
				: self::not_saved();
		}

		$this->record(
			'code.created',
			'Discount code created.',
			$code_id,
			array(
				'percent'      => $terms['percent'],
				'amount_minor' => $terms['amount_minor'],
				'currency'     => $terms['currency'],
				'max_uses'     => $terms['max_uses'],
				'ends_at'      => $terms['ends_at'],
			)
		);

		return $code_id;
	}

	/**
	 * Makes a code for a payment the publisher already has.
	 *
	 * The code is returned once. Only its hash is stored, so it can be given
	 * to the advertiser now and never read again.
	 *
	 * @param array<string, mixed> $payment The payment; its currency is the package's.
	 * @phpstan-param Payment $payment
	 * @return array{id: int, code: string}|WP_Error A refusal names the field in its data.
	 */
	public function create_prepaid( array $payment ): array|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return self::forbidden();
		}

		$payment['currency']    = $this->packages->exists( $payment['package_id'] ) ? $this->packages->currency( $payment['package_id'] ) : '';
		$payment['payment_ref'] = trim( sanitize_text_field( $payment['payment_ref'] ) );
		$payment['note']        = trim( sanitize_textarea_field( $payment['note'] ) );

		$problem = Campaign_Code_Rules::payment_problem( $payment, time() );

		if ( '' !== $problem ) {
			return self::invalid( $problem, self::problem_message( $problem ) );
		}

		// A package nobody can submit would leave a paid advertiser stuck.
		if ( ! $this->packages->is_active( $payment['package_id'] ) ) {
			return self::invalid( 'package_id', __( 'That package is not on sale. Choose one that is.', 'aggressive-ads' ) );
		}

		if ( 0 !== $payment['org_id'] && ! $this->orgs->is_active( $payment['org_id'] ) ) {
			return self::invalid( 'org_id', __( 'That organization is not active.', 'aggressive-ads' ) );
		}

		// Tried again only when the four characters staff see are already on
		// another code, one time in a million.
		for ( $try = 0; $try < 3; $try++ ) {
			$code    = Prepaid_Code::from_bytes( random_bytes( Prepaid_Code::BYTES ) );
			$code_id = $this->codes->create_prepaid( $payment, Prepaid_Code::masked( $code ), Prepaid_Code::hash( $code ), get_current_user_id(), time() );

			if ( $code_id > 0 ) {
				// Not the reference: it may name a bank account, and the row has it.
				$this->record(
					'code.prepaid_created',
					'Code created for a payment made outside the plugin.',
					$code_id,
					array(
						'package_id'   => $payment['package_id'],
						'amount_minor' => $payment['amount_minor'],
						'currency'     => $payment['currency'],
						'for_org_id'   => $payment['org_id'],
						'paid_at'      => $payment['paid_at'],
						'ends_at'      => $payment['ends_at'],
					)
				);

				return array(
					'id'   => $code_id,
					'code' => Prepaid_Code::display( $code ),
				);
			}
		}

		return self::not_saved();
	}

	/**
	 * Ends a code. Campaigns already submitted with it keep their price.
	 *
	 * @param int $code_id Code.
	 * @return true|WP_Error
	 */
	public function end( int $code_id ): bool|WP_Error {
		if ( ! current_user_can( Capabilities::MANAGE_BILLING ) ) {
			return self::forbidden();
		}

		if ( ! $this->codes->end( $code_id ) ) {
			return new WP_Error( 'aggr_code_not_active', __( 'That code has already ended.', 'aggressive-ads' ), array( 'status' => 409 ) );
		}

		$this->record( 'code.ended', 'Code ended.', $code_id, array() );

		return true;
	}

	/**
	 * What to say about a wrong term.
	 *
	 * @param string $field The field `Campaign_Code_Rules::problem()` named.
	 */
	private static function problem_message( string $field ): string {
		return match ( $field ) {
			'code'         => __( 'Use 4 to 40 letters, numbers and hyphens for the code.', 'aggressive-ads' ),
			'percent'      => __( 'Enter a percentage from 1 to 99, or an amount, but not both.', 'aggressive-ads' ),
			'amount_minor' => __( 'Enter an amount above zero.', 'aggressive-ads' ),
			'end_date'     => __( 'Choose a last day that is not in the past and not before the first day.', 'aggressive-ads' ),
			'package_id'   => __( 'Choose the package that was paid for.', 'aggressive-ads' ),
			'payment_ref'  => __( 'Say how it was paid, such as a check number or transfer reference, in 190 characters or fewer.', 'aggressive-ads' ),
			'paid_on'      => __( 'Choose the day it was paid, not a future one.', 'aggressive-ads' ),
			'package_ids'  => __( 'Choose fewer packages, or leave them all unselected to cover every package.', 'aggressive-ads' ),
			'note'         => __( 'That note is too long.', 'aggressive-ads' ),
			default        => __( 'Enter a whole number of uses, or 0 for no limit.', 'aggressive-ads' ),
		};
	}

	/**
	 * Audits a change to a code, without the code itself.
	 *
	 * @param string               $event   Event.
	 * @param string               $message Fixed summary.
	 * @param int                  $code_id Code.
	 * @param array<string, mixed> $context Its terms.
	 */
	private function record( string $event, string $message, int $code_id, array $context ): void {
		$this->audit->insert(
			new Audit_Event(
				event: $event,
				object_type: 'code',
				object_id: $code_id,
				message: $message,
				context: $context,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/** A write that did not happen. */
	private static function not_saved(): WP_Error {
		return new WP_Error( 'aggr_code_not_saved', __( 'The code could not be saved. Please try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
	}

	/** Nobody but billing staff. */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'aggr_forbidden', __( 'You do not have permission to manage codes.', 'aggressive-ads' ), array( 'status' => 403 ) );
	}

	/**
	 * A term that is wrong.
	 *
	 * @param string $field   Field.
	 * @param string $message What to tell the person.
	 */
	private static function invalid( string $field, string $message ): WP_Error {
		return new WP_Error(
			'aggr_code_invalid',
			$message,
			array(
				'status' => 422,
				'field'  => $field,
			)
		);
	}
}
