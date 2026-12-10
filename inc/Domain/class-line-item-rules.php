<?php
/**
 * Line-item vocabulary and invariants.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Domain;

use Aggressive\Ads\Core\Post_Statuses;

/** Pure rules shared by migration, workflows, REST and presentation. */
final class Line_Item_Rules {
	public const MAX_NAME_LENGTH  = 191;
	public const MAX_POLICY_BYTES = 16384;
	public const MAX_POLICY_DEPTH = 32;

	/**
	 * The same bounded policy contract applies to writes and stored delivery reads.
	 *
	 * @param string $field Policy column.
	 * @param mixed  $value Decoded policy.
	 * @return array<int, string> Refusal reasons, or an empty list.
	 */
	public static function validate_policy( string $field, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array( 'A delivery policy must be an object.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure domain code cannot call WordPress; invalid UTF-8 and non-JSON values must be refused rather than repaired.
		$encoded = json_encode( $value, 0, self::MAX_POLICY_DEPTH );
		if ( false === $encoded || strlen( $encoded ) > self::MAX_POLICY_BYTES ) {
			return array( 'A delivery policy must fit within 16 KiB and 32 JSON levels.' );
		}
		$problems = match ( $field ) {
			'targeting_rules' => Targeting_Rules::validate( $value ),
			'frequency_policy' => Frequency_Rules::validate( $value ),
			'delivery_settings' => Schedule_Rules::validate_delivery_settings( $value ),
			default => array( 'Unknown delivery policy.' ),
		};
		if ( 'delivery_settings' === $field ) {
			if ( array_key_exists( 'targeting', $value ) ) {
				$problems = array_merge( $problems, Targeting_Rules::validate( $value['targeting'] ) );
			}
			if ( array_key_exists( 'frequency_capping', $value ) ) {
				$problems = array_merge( $problems, Frequency_Rules::validate( $value['frequency_capping'] ) );
			}
		}
		return $problems;
	}

	public const DRAFT     = 'draft';
	public const READY     = 'ready';
	public const SCHEDULED = 'scheduled';
	public const LIVE      = 'live';
	public const PAUSED    = 'paused';
	public const COMPLETED = 'completed';
	public const CANCELLED = 'cancelled';

	public const PRICING_MODELS = array( 'flat', 'cpm', 'cpc', 'cpa', 'share_of_voice' );
	public const GOAL_TYPES     = array( 'none', 'impressions', 'clicks', 'conversions', 'spend', 'share_of_voice' );
	public const PACING_MODES   = array( 'even', 'asap' );

	/**
	 * The delivery strategy a line item starts with, field by field.
	 *
	 * One definition for the two writers that need it: a new default line item,
	 * and a package selection that resets the strategy because the package it
	 * moved to sets none. The keys are also exactly what a package may preset;
	 * `name` and `budget_cents` are not strategy, so they are not here.
	 */
	public const STRATEGY_DEFAULTS = array(
		'pricing_model'     => 'flat',
		'goal_type'         => 'none',
		'goal_amount'       => 0,
		'daily_cap'         => 0,
		'lifetime_cap'      => 0,
		'priority'          => 100,
		'pacing_mode'       => 'even',
		'weight'            => 100,
		'targeting_rules'   => '{}',
		'frequency_policy'  => '{}',
		'delivery_settings' => '{}',
	);

	/**
	 * All line-item statuses.
	 *
	 * @return array<int, string>
	 */
	public static function statuses(): array {
		return array( self::DRAFT, self::READY, self::SCHEDULED, self::LIVE, self::PAUSED, self::COMPLETED, self::CANCELLED );
	}

	/**
	 * Maps the legacy campaign lifecycle onto its compatibility line item.
	 *
	 * @param string $status Campaign status.
	 */
	public static function status_for_campaign( string $status ): string {
		return match ( $status ) {
			Post_Statuses::APPROVED  => self::READY,
			Post_Statuses::SCHEDULED => self::SCHEDULED,
			Post_Statuses::LIVE      => self::LIVE,
			Post_Statuses::PAUSED    => self::PAUSED,
			Post_Statuses::COMPLETE  => self::COMPLETED,
			Post_Statuses::CANCELLED => self::CANCELLED,
			default                  => self::DRAFT,
		};
	}

	/**
	 * Valid independent line-item edges for the multi-line-item phases.
	 *
	 * P1's default line item follows the campaign state machine, but declaring
	 * the complete graph now prevents later callers from inventing transitions.
	 *
	 * @param string $from Current status.
	 * @param string $to   Target status.
	 */
	public static function can_transition( string $from, string $to ): bool {
		$edges = array(
			self::DRAFT     => array( self::READY, self::CANCELLED ),
			self::READY     => array( self::DRAFT, self::SCHEDULED, self::LIVE, self::COMPLETED, self::CANCELLED ),
			self::SCHEDULED => array( self::LIVE, self::PAUSED, self::COMPLETED, self::CANCELLED ),
			self::LIVE      => array( self::PAUSED, self::COMPLETED, self::CANCELLED ),
			self::PAUSED    => array( self::SCHEDULED, self::LIVE, self::COMPLETED, self::CANCELLED ),
			self::COMPLETED => array(),
			self::CANCELLED => array(),
		);

		return in_array( $to, $edges[ $from ] ?? array(), true );
	}
}
