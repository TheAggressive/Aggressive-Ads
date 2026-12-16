<?php
/**
 * Identity of this plugin's REST surface.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\REST;

/**
 * Where every route this plugin registers lives.
 *
 * The namespace, and the helper every controller registers its routes
 * through, used to live on `Creative_File_Controller`, where they were first
 * needed. Every other controller then depended on that one for something that
 * has nothing to do with creative files.
 */
final class Api {

	/**
	 * REST namespace, versioned.
	 *
	 * The version is part of the namespace rather than a route prefix because
	 * that is how WordPress separates one plugin's surface from another's, and
	 * how a future v2 can exist beside v1 rather than replacing it.
	 */
	public const NAMESPACE = 'aggr/v1';

	/**
	 * Registers a route on the plugin namespace.
	 *
	 * Every controller registers through here, so no route can land outside
	 * `aggr/v1` by a typo in a namespace string.
	 *
	 * @param non-falsy-string         $route Route pattern.
	 * @param array<int|string, mixed> $args  register_rest_route() arguments.
	 * @return void
	 */
	public static function register_route( string $route, array $args ): void {
		register_rest_route( self::NAMESPACE, $route, $args );
	}
}
