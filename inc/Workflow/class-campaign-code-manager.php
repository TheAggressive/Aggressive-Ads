<?php
/**
 * Making and ending discount codes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Campaign_Code_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Campaign_Code_Repository;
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
 */
final class Campaign_Code_Manager {

	/**
	 * Constructor.
	 *
	 * @param Campaign_Code_Repository $codes    Codes.
	 * @param Package_Repository       $packages The packages a code may cover.
	 * @param Audit_Repository         $audit    Audit log.
	 */
	public function __construct(
		private readonly Campaign_Code_Repository $codes,
		private readonly Package_Repository $packages,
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
				: new WP_Error( 'aggr_code_not_saved', __( 'The code could not be saved. Please try again.', 'aggressive-ads' ), array( 'status' => 500 ) );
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

		$this->record( 'code.ended', 'Discount code ended.', $code_id, array() );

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
			'amount_minor' => __( 'Enter an amount above zero and its currency.', 'aggressive-ads' ),
			'end_date'     => __( 'Choose a last day that is not in the past and not before the first day.', 'aggressive-ads' ),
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
