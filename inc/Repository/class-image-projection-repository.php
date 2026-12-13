<?php
/**
 * Schema qualification of image eligibility columns.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Repository;

/** Whether the assignment table carries the image eligibility columns. */
final class Image_Projection_Repository {

	/** Qualify actual columns so a failed upgrade can continue serving legacy image rows. */
	public function available(): bool {
		$columns = $this->columns();
		if ( null === $columns ) {
			return false;
		}
		$types   = array(
			'image_version' => '/^tinyint(?:\(\d+\))? unsigned$/',
			'image_sizes'   => '/^varchar\(191\)$/',
			'image_hash'    => '/^char\(64\)$/',
		);
		$matched = 0;
		foreach ( $columns as $column ) {
			$name = $column['Field'];
			if ( isset( $types[ $name ] ) && 1 === preg_match( $types[ $name ], strtolower( $column['Type'] ) ) && 'NO' === $column['Null'] && ( 'image_version' === $name ? '0' : '' ) === (string) $column['Default'] ) {
				++$matched;
			}
		}
		return 3 === $matched;
	}

	/**
	 * Share one schema read with table existence checks, keeping candidate reads within their budget.
	 *
	 * @return list<array{Field:string,Type:string,Null:string,Default:string|null}>|null
	 */
	public function columns(): ?array {
		global $wpdb;
		$key     = 'columns_' . get_current_blog_id();
		$columns = wp_cache_get( $key, 'aggr_image_schema', false, $found );
		if ( ! $found ) {
			$errors = $wpdb->suppress_errors( true );
			try {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed assignment schema metadata, shared and cached per site; actual DDL invalidates it.
				$columns = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', ( new Creative_Assignment_Repository() )->table_name() ), ARRAY_A );
				if ( '' !== $wpdb->last_error ) {
					$columns = false;
				}
			} finally {
				$wpdb->suppress_errors( $errors );
			}
		}
		if ( ! is_array( $columns ) || array() === $columns || count( $columns ) > 64 ) {
			wp_cache_set( $key, false, 'aggr_image_schema', 60 );
			return null;
		}
		$clean = array();
		foreach ( $columns as $column ) {
			if ( ! is_array( $column ) || ! is_string( $column['Field'] ?? null ) || ! is_string( $column['Type'] ?? null ) || ! is_string( $column['Null'] ?? null ) ) {
				return null;
			}
			$default = $column['Default'] ?? null;
			if ( null !== $default && ! is_string( $default ) && ! is_int( $default ) ) {
				return null;
			}
			$clean[] = array(
				'Field'   => $column['Field'],
				'Type'    => $column['Type'],
				'Null'    => $column['Null'],
				'Default' => null === $default ? null : (string) $default,
			);
		}
		if ( ! $found ) {
			wp_cache_set( $key, $clean, 'aggr_image_schema', 60 );
		}
		return $clean;
	}

	/**
	 * Verify failed DDL cannot advance the schema marker.
	 *
	 * @throws \RuntimeException When the image projection schema is incomplete.
	 */
	public function install(): void {
		( new Creative_Assignment_Repository() )->install_table();
		wp_cache_delete( 'columns_' . get_current_blog_id(), 'aggr_image_schema' );
		if ( ! $this->available() ) {
			throw new \RuntimeException( 'Image eligibility columns could not be installed.' );
		}
	}
}
