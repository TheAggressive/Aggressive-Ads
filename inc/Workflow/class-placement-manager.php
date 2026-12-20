<?php
/**
 * Authorized placement catalogue writes.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

use Aggressive\Ads\Audit\Audit_Event;
use Aggressive\Ads\Domain\Ad_Sizes;
use Aggressive\Ads\Domain\Campaign_Rules;
use Aggressive\Ads\Domain\Refresh_Policy;
use Aggressive\Ads\Domain\Upload_Rules;
use Aggressive\Ads\Repository\Audit_Repository;
use Aggressive\Ads\Repository\Placement_Repository;
use Aggressive\Ads\Security\Capabilities;
use WP_Error;

/**
 * Validates, persists, verifies, and audits one placement change.
 */
final class Placement_Manager {

	public const MAX_NAME_LENGTH = 120;
	public const MAX_SORT_ORDER  = 9999;

	/**
	 * Constructor.
	 *
	 * @param Placement_Repository $placements Placement persistence.
	 * @param Audit_Repository     $audit      Audit persistence.
	 * @param Fill_Cache           $cache      Native fill cache to bust.
	 */
	public function __construct(
		private readonly Placement_Repository $placements,
		private readonly Audit_Repository $audit,
		private readonly Fill_Cache $cache
	) {
	}

	/**
	 * Creates a placement from a validated field set.
	 *
	 * @param array<string, mixed> $input Raw, already-allowlisted fields.
	 * @return int|WP_Error
	 */
	public function create( array $input ) {
		$fields = $this->validated( $input, 0 );

		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) ) {
			$this->record( 0, Audit_Event::OUTCOME_DENIED, 'Placement create denied.' );

			return new WP_Error(
				'aggr_forbidden',
				__( 'You do not have permission to manage placements.', 'aggressive-ads' )
			);
		}

		$placement_id = $this->placements->create( $fields['name'], $fields['slug'] );

		if ( is_wp_error( $placement_id ) ) {
			$code = $placement_id->get_error_code();

			if ( in_array( $code, array( 'aggr_placement_limit', 'aggr_placement_slug_taken', 'aggr_invalid_placement_slug' ), true ) ) {
				return $placement_id;
			}

			$this->record( 0, Audit_Event::OUTCOME_FAILED, 'Placement create failed.' );

			return new WP_Error(
				'aggr_placement_not_saved',
				__( 'The placement could not be created.', 'aggressive-ads' )
			);
		}

		if ( ! $this->placements->save( $placement_id, $fields ) ) {
			$this->placements->delete( $placement_id );
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement create failed.' );

			return new WP_Error(
				'aggr_placement_not_saved',
				__( 'The placement could not be created.', 'aggressive-ads' )
			);
		}

		$house = $this->apply_house( $placement_id, $input );

		if ( is_wp_error( $house ) ) {
			$this->placements->delete( $placement_id );

			return $house;
		}

		$refresh = $this->apply_refresh( $placement_id, $input, true );

		if ( is_wp_error( $refresh ) ) {
			$this->placements->delete( $placement_id );

			return $refresh;
		}

		$this->apply_max_bytes( $placement_id, $input, true );

		$sizes = $this->apply_breakpoints( $placement_id, $input );

		if ( is_wp_error( $sizes ) ) {
			$this->placements->delete( $placement_id );

			return $sizes;
		}

		$groups = $this->apply_groups( $placement_id, $input );

		if ( is_wp_error( $groups ) ) {
			$this->placements->delete( $placement_id );

			return $groups;
		}

		$policy = $this->placements->refresh_policy( $placement_id );

		$this->audit->insert(
			new Audit_Event(
				event: 'placement.created',
				object_type: 'placement',
				object_id: $placement_id,
				message: 'Placement created.',
				context: array(
					'slug'            => $fields['slug'],
					'size'            => $fields['size'],
					'is_active'       => $fields['is_active'],
					'refresh_enabled' => $policy->enabled,

					/*
					 * The limit decides what bytes the site will accept from an
					 * advertiser, so who raised it and when is a question the trail
					 * has to answer. Recorded as stored, after clamping, because
					 * what was asked for is not what is being enforced.
					 */
					'max_bytes'       => $this->placements->max_bytes( $placement_id ),
				),
				actor_user_id: get_current_user_id()
			)
		);

		return $placement_id;
	}

	/**
	 * Updates an existing placement. What is not sent stays as it is stored.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw, already-allowlisted fields.
	 * @return true|WP_Error
	 */
	public function update( int $placement_id, array $input ) {
		if ( ! current_user_can( Capabilities::MANAGE_PLACEMENTS ) || ! current_user_can( 'edit_aggr_placement', $placement_id ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_DENIED, 'Placement update denied.' );

			return new WP_Error(
				'aggr_forbidden',
				__( 'You do not have permission to manage placements.', 'aggressive-ads' )
			);
		}

		if ( ! $this->placements->exists( $placement_id ) ) {
			return new WP_Error(
				'aggr_placement_not_found',
				__( 'That placement could not be found.', 'aggressive-ads' )
			);
		}

		$input  = $this->with_stored( $placement_id, $input );
		$fields = $this->validated( $input, $placement_id );

		if ( is_wp_error( $fields ) ) {
			return $fields;
		}

		if ( ! $this->placements->save( $placement_id, $fields ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement update failed.' );

			return new WP_Error(
				'aggr_placement_not_saved',
				__( 'The placement could not be saved.', 'aggressive-ads' )
			);
		}

		$house = $this->apply_house( $placement_id, $input );

		if ( is_wp_error( $house ) ) {
			return $house;
		}

		$this->apply_max_bytes( $placement_id, $input, false );

		$refresh = $this->apply_refresh( $placement_id, $input, false );

		if ( is_wp_error( $refresh ) ) {
			return $refresh;
		}

		$sizes = $this->apply_breakpoints( $placement_id, $input );

		if ( is_wp_error( $sizes ) ) {
			return $sizes;
		}

		$groups = $this->apply_groups( $placement_id, $input );

		if ( is_wp_error( $groups ) ) {
			return $groups;
		}

		$this->cache->delete( $placement_id );

		$policy = $this->placements->refresh_policy( $placement_id );

		$this->audit->insert(
			new Audit_Event(
				event: 'placement.updated',
				object_type: 'placement',
				object_id: $placement_id,
				message: 'Placement updated.',
				context: array(
					'slug'            => $fields['slug'],
					'size'            => $fields['size'],
					'is_active'       => $fields['is_active'],
					'refresh_enabled' => $policy->enabled,

					/*
					 * The limit decides what bytes the site will accept from an
					 * advertiser, so who raised it and when is a question the trail
					 * has to answer. Recorded as stored, after clamping, because
					 * what was asked for is not what is being enforced.
					 */
					'max_bytes'       => $this->placements->max_bytes( $placement_id ),
				),
				actor_user_id: get_current_user_id()
			)
		);

		return true;
	}

	/**
	 * The sent fields, with what is stored standing in for the rest.
	 *
	 * Read here at the moment of the write, so switching a placement off never
	 * puts back a name or a size the page opened earlier still showed. A size,
	 * a house advertisement and a refresh policy are each one decision made of
	 * several fields, so a group nobody mentioned is left out entirely and one
	 * partly sent is completed.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Fields sent.
	 * @return array<string, mixed>
	 */
	private function with_stored( int $placement_id, array $input ): array {
		$sent   = static fn ( string ...$keys ): bool => array() !== array_intersect_key( $input, array_flip( $keys ) );
		$stored = array(
			'name'       => $this->placements->name( $placement_id ),
			'slug'       => $this->placements->slug( $placement_id ),
			'sort_order' => $this->placements->sort_order( $placement_id ),
			'is_active'  => $this->placements->is_active( $placement_id ),
		);

		if ( ! $sent( 'size', 'size_preset', 'size_width', 'size_height' ) ) {
			$stored['size'] = $this->placements->size( $placement_id );
		}

		if ( $sent( 'house_attachment_id', 'house_click_url', 'house_alt', 'house_same_tab' ) ) {
			$stored['house_attachment_id'] = $this->placements->house_attachment_id( $placement_id );
			$stored['house_click_url']     = $this->placements->house_click_url( $placement_id );
			$stored['house_alt']           = $this->placements->house_alt( $placement_id );
			$stored['house_same_tab']      = $this->placements->house_same_tab( $placement_id );
		}

		if ( $sent( 'refresh_enabled', 'refresh_seconds', 'refresh_max_per_view' ) ) {
			$policy                         = $this->placements->refresh_policy( $placement_id );
			$stored['refresh_enabled']      = $policy->enabled;
			$stored['refresh_seconds']      = $policy->interval_seconds;
			$stored['refresh_max_per_view'] = $policy->max_per_view;
		}

		return $input + $stored;
	}

	/**
	 * Normalizes catalogue fields. House is applied separately.
	 *
	 * @param array<string, mixed> $input        Raw fields.
	 * @param int                  $placement_id Existing id, or 0 on create.
	 * @return array{name: string, slug: string, size: string, is_active: bool, sort_order: int}|WP_Error
	 */
	private function validated( array $input, int $placement_id ) {
		$name = trim( sanitize_text_field( isset( $input['name'] ) && is_string( $input['name'] ) ? $input['name'] : '' ) );

		if ( '' === $name || strlen( $name ) > self::MAX_NAME_LENGTH ) {
			return new WP_Error(
				'aggr_invalid_placement_name',
				__( 'Enter a placement name.', 'aggressive-ads' )
			);
		}

		// A new placement left without one is named after itself. An existing
		// one keeps its own unless another is typed: pages render into it.
		$typed = isset( $input['slug'] ) && is_string( $input['slug'] ) ? trim( $input['slug'] ) : '';
		$slug  = sanitize_title( '' === $typed && 0 === $placement_id ? $name : $typed );

		if ( '' === $slug ) {
			return new WP_Error(
				'aggr_invalid_placement_slug',
				__( 'Enter a slot slug.', 'aggressive-ads' )
			);
		}

		$taken = $this->placements->id_by_slug( $slug );

		if ( $taken > 0 && $taken !== $placement_id ) {
			return new WP_Error(
				'aggr_placement_slug_taken',
				__( 'That slot slug is already in use.', 'aggressive-ads' )
			);
		}

		$size = $this->size_from_input( $input );

		if ( null === $size ) {
			return new WP_Error(
				'aggr_invalid_placement_size',
				__( 'Choose a common size or enter a custom width and height in pixels.', 'aggressive-ads' )
			);
		}

		$sort = isset( $input['sort_order'] ) ? (int) $input['sort_order'] : 0;

		if ( $sort < 0 || $sort > self::MAX_SORT_ORDER ) {
			return new WP_Error(
				'aggr_invalid_placement_sort',
				__( 'Sort order must be between 0 and 9999.', 'aggressive-ads' )
			);
		}

		return array(
			'name'       => $name,
			'slug'       => $slug,
			'size'       => $size,
			'is_active'  => ! empty( $input['is_active'] ),
			'sort_order' => $sort,
		);
	}

	/**
	 * Resolves the stored size from a preset or custom dimensions.
	 *
	 * @param array<string, mixed> $input Raw fields.
	 */
	private function size_from_input( array $input ): ?string {
		$preset = isset( $input['size_preset'] ) && is_string( $input['size_preset'] ) ? $input['size_preset'] : '';

		if ( Ad_Sizes::CUSTOM === $preset ) {
			$width  = isset( $input['size_width'] ) ? (int) $input['size_width'] : 0;
			$height = isset( $input['size_height'] ) ? (int) $input['size_height'] : 0;
			$size   = Ad_Sizes::from_dimensions( $width, $height );

			return Ad_Sizes::is_valid( $size ) ? $size : null;
		}

		if ( Ad_Sizes::is_listed( $preset ) && Ad_Sizes::is_valid( $preset ) ) {
			return $preset;
		}

		$size = isset( $input['size'] ) && is_string( $input['size'] ) ? $input['size'] : '';

		return Ad_Sizes::is_valid( $size ) ? $size : null;
	}

	/**
	 * Records the publisher's refresh policy.
	 *
	 * **Create always writes one.** A placement nobody has decided about is
	 * refresh-off, and that decision has to be a stored value rather than
	 * absent meta: the upgrade backfill treats an empty flag as "existed
	 * before the policy" and would grant the legacy 100-refresh permit to
	 * a placement created afterwards if it ever ran again.
	 *
	 * Update writes only when the form sent a field, matching house: an
	 * older client that does not know the keys must not reset the policy.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw fields.
	 * @param bool                 $creating     Whether this is a new placement.
	 * @return true|WP_Error
	 */
	private function apply_refresh( int $placement_id, array $input, bool $creating ) {
		$present = array_key_exists( 'refresh_enabled', $input )
			|| array_key_exists( 'refresh_seconds', $input )
			|| array_key_exists( 'refresh_max_per_view', $input );

		if ( ! $present && ! $creating ) {
			return true;
		}

		$defaults = Refresh_Policy::defaults();
		$enabled  = $present ? ! empty( $input['refresh_enabled'] ) : $defaults->enabled;
		$seconds  = $present && isset( $input['refresh_seconds'] )
			? (int) $input['refresh_seconds']
			: $defaults->interval_seconds;
		$max      = $present && isset( $input['refresh_max_per_view'] )
			? (int) $input['refresh_max_per_view']
			: $defaults->max_per_view;

		if ( ! $this->placements->set_refresh_policy( $placement_id, $enabled, $seconds, $max ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement refresh policy write failed.' );

			return new WP_Error(
				'aggr_refresh_not_saved',
				__( 'The refresh policy could not be saved.', 'aggressive-ads' )
			);
		}

		$this->cache->delete( $placement_id );

		return true;
	}

	/**
	 * Records the largest creative this placement accepts.
	 *
	 * Same omitted-means-unchanged rule as refresh, and create always writes
	 * one so the stored number and the enforced number are the same thing.
	 * Leaving it absent on create would work — the read resolves an unset
	 * value to the default — but then the screen would show a limit that
	 * exists nowhere, and the first save of an unrelated field would look like
	 * it had introduced one.
	 *
	 * There is no failure branch: the repository clamps rather than refuses,
	 * so there is no value a form can send that has no safe answer.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw fields.
	 * @param bool                 $creating     Whether this is a new placement.
	 */
	private function apply_max_bytes( int $placement_id, array $input, bool $creating ): void {
		if ( ! array_key_exists( 'max_bytes', $input ) && ! $creating ) {
			return;
		}

		$this->placements->set_max_bytes(
			$placement_id,
			isset( $input['max_bytes'] ) ? (int) $input['max_bytes'] : Upload_Rules::DEFAULT_MAX_BYTES
		);

		$this->cache->delete( $placement_id );
	}

	/**
	 * Stores responsive breakpoints when the form sent them.
	 *
	 * Same rule as refresh and house: an absent key means "unchanged", never
	 * "cleared". Clearing on omission would turn a publisher's responsive
	 * placement into a fixed one on any unrelated save — it would serve its
	 * base size everywhere while the screen still listed the breakpoints they
	 * had configured, which is the kind of disagreement nobody thinks to check.
	 *
	 * The map is normalised by the domain on the way in, so a breakpoint list
	 * that could not survive being read is never stored.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw fields.
	 * @return true|WP_Error
	 */
	private function apply_breakpoints( int $placement_id, array $input ) {
		if ( ! array_key_exists( 'breakpoints', $input ) ) {
			return true;
		}

		$breakpoints = is_array( $input['breakpoints'] ) ? $input['breakpoints'] : array();

		if ( ! $this->placements->set_size_map( $placement_id, $breakpoints ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement size map write failed.' );

			return new WP_Error(
				'aggr_size_map_not_saved',
				__( 'The responsive sizes could not be saved.', 'aggressive-ads' )
			);
		}

		$this->cache->delete( $placement_id );

		return true;
	}

	/**
	 * Files a placement into groups when the form sent them.
	 *
	 * Same omitted-means-unchanged rule as breakpoints, refresh and house.
	 *
	 * A group is organisational only — nothing in the decision path reads one —
	 * so a failure here does not make delivery wrong. It is still reported
	 * rather than swallowed, because a publisher who files a placement and is
	 * told it worked will not look again, and the roll-up that quietly omits it
	 * is the thing they will eventually not trust.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw fields.
	 * @return true|WP_Error
	 */
	private function apply_groups( int $placement_id, array $input ) {
		if ( ! array_key_exists( 'groups', $input ) ) {
			return true;
		}

		$groups = is_array( $input['groups'] ) ? $input['groups'] : array();

		if ( ! $this->placements->set_groups( $placement_id, $groups ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement group write failed.' );

			return new WP_Error(
				'aggr_groups_not_saved',
				__( 'The placement groups could not be saved.', 'aggressive-ads' )
			);
		}

		$this->cache->delete( $placement_id );

		return true;
	}

	/**
	 * Stores house creative when the form sent those fields.
	 *
	 * @param int                  $placement_id Placement post id.
	 * @param array<string, mixed> $input        Raw fields.
	 * @return true|WP_Error
	 */
	private function apply_house( int $placement_id, array $input ) {
		if ( ! array_key_exists( 'house_attachment_id', $input ) ) {
			return true;
		}

		$attachment_id = isset( $input['house_attachment_id'] ) ? (int) $input['house_attachment_id'] : 0;
		$click_url     = isset( $input['house_click_url'] ) && is_string( $input['house_click_url'] ) ? trim( $input['house_click_url'] ) : '';
		$alt           = isset( $input['house_alt'] ) && is_string( $input['house_alt'] ) ? sanitize_text_field( $input['house_alt'] ) : '';
		$same_tab      = ! empty( $input['house_same_tab'] );

		if ( $attachment_id < 0 ) {
			$attachment_id = 0;
		}

		if ( $attachment_id > 0 ) {
			$type = $this->placements->attachment_type( $attachment_id );

			if (
				null === $type
				|| ! Upload_Rules::is_allowed_mime( $type['mime'] )
				|| ( '' !== $type['extension'] && ! Upload_Rules::is_allowed_extension( $type['extension'] ) )
			) {
				return new WP_Error(
					'aggr_invalid_house_attachment',
					$this->house_type_message()
				);
			}

			$file = $this->placements->attachment_file( $attachment_id );

			if ( '' === $file || ! is_readable( $file ) ) {
				return new WP_Error(
					'aggr_invalid_house_attachment',
					$this->house_type_message()
				);
			}

			$dimensions = getimagesize( $file );

			if ( ! is_array( $dimensions ) ) {
				return new WP_Error(
					'aggr_invalid_house_attachment',
					$this->house_type_message()
				);
			}

			$detected = (string) $dimensions['mime'];

			if (
				! Upload_Rules::is_allowed_mime( $detected )
				|| Upload_Rules::exceeds_pixels( (int) $dimensions[0], (int) $dimensions[1] )
			) {
				return new WP_Error(
					'aggr_invalid_house_attachment',
					$this->house_type_message()
				);
			}
		}

		/*
		 * Outside the attachment block on purpose.
		 *
		 * The destination used to be checked only when an image came with it,
		 * so clearing the image while editing the URL wrote whatever was typed
		 * straight to post meta. Nothing served it — house_is_servable() and
		 * esc_url() both re-check downstream — but the admin got no error and
		 * the row sat there looking saved. Validate whenever there is a URL to
		 * validate; an empty one with no attachment is how house is cleared.
		 */
		if ( ( $attachment_id > 0 || '' !== $click_url )
			&& ( ! Campaign_Rules::is_valid_click_url( $click_url ) || false === wp_http_validate_url( $click_url ) )
		) {
			return new WP_Error(
				'aggr_invalid_house_url',
				__( 'House destination must be an http or https URL without credentials.', 'aggressive-ads' )
			);
		}

		if (
			$this->placements->house_attachment_id( $placement_id ) === $attachment_id
			&& $this->placements->house_click_url( $placement_id ) === $click_url
			&& $this->placements->house_alt( $placement_id ) === $alt
			&& $this->placements->house_same_tab( $placement_id ) === $same_tab
		) {
			return true;
		}

		if ( ! $this->placements->set_house( $placement_id, $attachment_id, $click_url, $alt, $same_tab ) ) {
			$this->record( $placement_id, Audit_Event::OUTCOME_FAILED, 'Placement house write failed.' );

			return new WP_Error(
				'aggr_house_not_saved',
				__( 'The house creative could not be saved.', 'aggressive-ads' )
			);
		}

		$this->cache->delete( $placement_id );

		return true;
	}

	/**
	 * Records a denied or failed change without request payloads.
	 *
	 * @param int    $placement_id Placement post id.
	 * @param string $outcome      Audit outcome.
	 * @param string $message      Fixed summary.
	 */
	private function record( int $placement_id, string $outcome, string $message ): void {
		$this->audit->insert(
			new Audit_Event(
				event: 'placement.write_failed',
				outcome: $outcome,
				object_type: 'placement',
				object_id: max( 0, $placement_id ),
				message: $message,
				actor_user_id: get_current_user_id()
			)
		);
	}

	/**
	 * Why a house attachment was refused. One sentence for the four checks
	 * that can refuse it, since the fix is the same for each.
	 *
	 * @return string
	 */
	private function house_type_message(): string {
		return sprintf(
			/* translators: %s: the accepted image formats, e.g. JPEG, PNG, GIF. */
			__( 'House creative must be an image in one of these formats: %s.', 'aggressive-ads' ),
			Upload_Rules::type_list()
		);
	}
}
