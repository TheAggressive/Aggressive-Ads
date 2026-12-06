<?php
/**
 * Package persistence.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

use Aggressive\Ads\Core\Post_Types;
use WP_Error;

/**
 * Reads the shared package catalogue a campaign may select from.
 */
final class Package_Repository {

	public const META_PLACEMENT_ID    = '_aggr_placement_id';
	public const META_DURATION_DAYS   = '_aggr_duration_days';
	public const META_PRICE_CENTS     = '_aggr_price_cents';
	public const META_CURRENCY        = '_aggr_currency';
	public const META_IS_ACTIVE       = '_aggr_is_active';
	public const META_CUSTOM_DURATION = '_aggr_custom_duration';
	public const META_IS_DEFAULT      = '_aggr_is_default';

	/** JSON delivery terms a campaign on this package starts with; absent presets nothing. */
	public const META_LINE_ITEM_TERMS = '_aggr_line_item_terms';

	/** Increments on every change to the terms, so a campaign can record which it got. */
	public const META_TERMS_VERSION = '_aggr_terms_version';

	/**
	 * A bounded configuration catalogue, not an unbounded content query.
	 */
	public const MAX_PACKAGES = 100;

	/**
	 * Whether an id names a package.
	 *
	 * @param int $package_id Package post id.
	 * @return bool
	 */
	public function exists( int $package_id ): bool {
		return Post_Types::PACKAGE === get_post_type( $package_id );
	}

	/**
	 * Whether the package is currently offered.
	 *
	 * @param int $package_id Package post id.
	 * @return bool
	 */
	public function is_active( int $package_id ): bool {
		return $this->exists( $package_id ) && 1 === (int) get_post_meta( $package_id, self::META_IS_ACTIVE, true );
	}

	/**
	 * Active packages in deterministic title/id order.
	 *
	 * @return array<int, int>
	 */
	public function active_ids(): array {
		$ids = get_posts(
			array(
				'post_type'              => Post_Types::PACKAGE,
				'post_status'            => 'any',
				'numberposts'            => self::MAX_PACKAGES,
				'fields'                 => 'ids',
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded shared configuration set, read once per catalogue request.
					array(
						'key'   => self::META_IS_ACTIVE,
						'value' => 1,
					),
				),
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Loads several packages and their meta in two queries, ahead of reading them.
	 *
	 * A list builds each row from a post and its meta. Read one post at a time
	 * that is a query per post and another per post's meta; loaded together it
	 * is two queries for the whole page, and every later read is a cache hit.
	 *
	 * @param array<int, int> $ids Post ids.
	 * @return void
	 */
	public function prime( array $ids ): void {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );

		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, true );
		}
	}

	/**
	 * Package display name.
	 *
	 * @param int $package_id Package post id.
	 * @return string
	 */
	public function name( int $package_id ): string {
		return Post_Title::plain( $this->raw_name( $package_id ) );
	}

	/**
	 * The package's title exactly as stored, for verifying a write.
	 *
	 * @param int $package_id Package post id.
	 * @return string
	 */
	private function raw_name( int $package_id ): string {
		$title = get_post_field( 'post_title', $package_id, 'raw' );

		return is_string( $title ) ? $title : '';
	}

	/**
	 * Placements included by the package.
	 *
	 * @param int $package_id Package post id.
	 * @return array<int, int>
	 */
	public function placement_ids( int $package_id ): array {
		$ids = get_post_meta( $package_id, self::META_PLACEMENT_ID, false );

		return is_array( $ids )
			? array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) )
			: array();
	}

	/**
	 * Contract duration in days.
	 *
	 * @param int $package_id Package post id.
	 * @return int
	 */
	public function duration_days( int $package_id ): int {
		return (int) get_post_meta( $package_id, self::META_DURATION_DAYS, true );
	}

	/**
	 * Whether advertisers choose this package's schedule rather than receiving
	 * a fixed contract duration.
	 *
	 * @param int $package_id Package post id.
	 * @return bool
	 */
	public function has_custom_duration( int $package_id ): bool {
		return $this->exists( $package_id ) && 1 === (int) get_post_meta( $package_id, self::META_CUSTOM_DURATION, true );
	}

	/**
	 * The first active package explicitly designated as the catalogue default.
	 *
	 * A deterministic first match contains accidental duplicate flags without
	 * making the entire catalogue disappear. save() clears every other flag
	 * when assigning a new default.
	 *
	 * @return int
	 */
	public function default_id(): int {
		foreach ( $this->active_ids() as $package_id ) {
			if ( 1 === (int) get_post_meta( $package_id, self::META_IS_DEFAULT, true ) ) {
				return $package_id;
			}
		}

		return 0;
	}

	/**
	 * Package price in integer cents.
	 *
	 * @param int $package_id Package post id.
	 * @return int
	 */
	public function price_cents( int $package_id ): int {
		return (int) get_post_meta( $package_id, self::META_PRICE_CENTS, true );
	}

	/**
	 * ISO 4217 currency code.
	 *
	 * @param int $package_id Package post id.
	 * @return string
	 */
	public function currency( int $package_id ): string {
		return strtoupper( (string) get_post_meta( $package_id, self::META_CURRENCY, true ) );
	}

	/**
	 * The delivery terms as stored, or empty when the package presets nothing.
	 *
	 * Not proof of what wrote them: `Workflow\Package_Terms` validates these
	 * again before they reach a line item.
	 *
	 * @param int $package_id Package post id.
	 * @return array<mixed>
	 */
	public function line_item_terms( int $package_id ): array {
		$raw     = get_post_meta( $package_id, self::META_LINE_ITEM_TERMS, true );
		$decoded = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true, 4 ) : null;

		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * How many times the terms have changed; zero for a package that never had any.
	 *
	 * @param int $package_id Package post id.
	 */
	public function terms_version( int $package_id ): int {
		return max( 0, (int) get_post_meta( $package_id, self::META_TERMS_VERSION, true ) );
	}

	/**
	 * Replaces the delivery terms, versioning a change and only a change.
	 *
	 * Saving the same terms again keeps the version, so re-saving a package
	 * for an unrelated field does not make every draft on it look out of date.
	 * Clearing terms is a change: the version moves and the terms go.
	 *
	 * @param int                  $package_id Package post id.
	 * @param array<string, mixed> $terms      Validated terms, or empty to clear.
	 * @return int|false The version now stored, or false when the write did not read back.
	 */
	public function save_terms( int $package_id, array $terms ): int|false {
		if ( ! $this->exists( $package_id ) ) {
			return false;
		}

		ksort( $terms );

		$encoded = array() === $terms ? '' : (string) wp_json_encode( $terms );
		$version = $this->terms_version( $package_id );

		$stored = (string) get_post_meta( $package_id, self::META_LINE_ITEM_TERMS, true );

		if ( $stored === $encoded ) {
			return $version;
		}

		if ( '' === $encoded ) {
			delete_post_meta( $package_id, self::META_LINE_ITEM_TERMS );
		} else {
			// Slashed: the policy fields are JSON text inside JSON, and update_post_meta() unslashes.
			update_post_meta( $package_id, self::META_LINE_ITEM_TERMS, wp_slash( $encoded ) );
		}

		update_post_meta( $package_id, self::META_TERMS_VERSION, $version + 1 );

		$stored = (string) get_post_meta( $package_id, self::META_LINE_ITEM_TERMS, true );

		return $stored === $encoded
			&& $this->terms_version( $package_id ) === $version + 1
			? $version + 1
			: false;
	}

	/**
	 * Every package, including inactive catalogue rows.
	 *
	 * @return array<int, int>
	 */
	public function all_ids(): array {
		$ids = get_posts(
			array(
				'post_type'              => Post_Types::PACKAGE,
				'post_status'            => 'any',
				'numberposts'            => self::MAX_PACKAGES,
				'fields'                 => 'ids',
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Creates a catalogue row. Meta is applied by save().
	 *
	 * @param string $name Display title.
	 * @return int|WP_Error
	 */
	public function create( string $name ) {
		if ( count( $this->all_ids() ) >= self::MAX_PACKAGES ) {
			return new WP_Error( 'aggr_package_limit', 'The package catalogue is full.' );
		}

		// Slashed: `wp_insert_post()` unslashes. See Post_Title.
		$package_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'   => Post_Types::PACKAGE,
					'post_status' => 'publish',
					'post_title'  => $name,
				)
			),
			true
		);

		return is_wp_error( $package_id ) ? $package_id : (int) $package_id;
	}

	/**
	 * Hard-deletes a package. Compensating rollback for a failed create only.
	 *
	 * @param int $package_id Package post id.
	 */
	public function delete( int $package_id ): bool {
		if ( ! $this->exists( $package_id ) ) {
			return false;
		}

		return null !== wp_delete_post( $package_id, true );
	}

	/**
	 * Writes one package and read-backs every field.
	 *
	 * @param int                  $package_id Package post id.
	 * @param array<string, mixed> $fields     Validated catalogue fields.
	 *
	 * @phpstan-param array{name: string, placement_ids: array<int, int>, duration_days: int, custom_duration: bool, price_cents: int, currency: string, is_active: bool, is_default: bool} $fields
	 *
	 * @return bool
	 */
	public function save( int $package_id, array $fields ): bool {
		if ( ! $this->exists( $package_id ) ) {
			return false;
		}

		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'         => $package_id,
					'post_title' => $fields['name'],
				)
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return false;
		}

		delete_post_meta( $package_id, self::META_PLACEMENT_ID );

		foreach ( $fields['placement_ids'] as $placement_id ) {
			add_post_meta( $package_id, self::META_PLACEMENT_ID, $placement_id, false );
		}

		update_post_meta( $package_id, self::META_DURATION_DAYS, $fields['custom_duration'] ? 0 : $fields['duration_days'] );
		update_post_meta( $package_id, self::META_CUSTOM_DURATION, $fields['custom_duration'] ? 1 : 0 );
		update_post_meta( $package_id, self::META_PRICE_CENTS, $fields['price_cents'] );
		update_post_meta( $package_id, self::META_CURRENCY, $fields['currency'] );
		update_post_meta( $package_id, self::META_IS_ACTIVE, $fields['is_active'] ? 1 : 0 );

		if ( $fields['is_default'] ) {
			$this->clear_default_flags( $package_id );
			update_post_meta( $package_id, self::META_IS_DEFAULT, 1 );
		} else {
			update_post_meta( $package_id, self::META_IS_DEFAULT, 0 );
		}

		clean_post_cache( $package_id );

		$expected_duration = $fields['custom_duration'] ? 0 : $fields['duration_days'];

		// Against the stored form: see the same check in Placement_Repository::save().
		return $this->raw_name( $package_id ) === Post_Title::as_stored( $fields['name'] )
			&& $this->placement_ids( $package_id ) === $fields['placement_ids']
			&& $this->duration_days( $package_id ) === $expected_duration
			&& $this->has_custom_duration( $package_id ) === $fields['custom_duration']
			&& $this->price_cents( $package_id ) === $fields['price_cents']
			&& $this->currency( $package_id ) === $fields['currency']
			&& $this->is_active( $package_id ) === $fields['is_active']
			&& ( $fields['is_default'] ? $package_id === $this->default_id() : $package_id !== $this->default_id() );
	}

	/**
	 * One catalogue default. Clears every other flag so duplicates cannot accumulate.
	 *
	 * @param int $keep_id Package that will become the default.
	 */
	private function clear_default_flags( int $keep_id ): void {
		foreach ( $this->all_ids() as $package_id ) {
			if ( $keep_id !== $package_id && 1 === (int) get_post_meta( $package_id, self::META_IS_DEFAULT, true ) ) {
				update_post_meta( $package_id, self::META_IS_DEFAULT, 0 );
			}
		}
	}
}
