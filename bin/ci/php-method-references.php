<?php
/**
 * Tokenized PHP method declarations and candidate calls for the hygiene check.
 *
 * This is not a type resolver. Same-named instance calls remain conservative
 * candidates; PHPStan and review own their receiver types and reachability.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

$input  = stream_get_contents( STDIN );
$files  = json_decode( $input, true, 512, JSON_THROW_ON_ERROR );
$output = array();

foreach ( $files as $path => $source ) {
	$tokens  = array_values( array_filter( token_get_all( $source ), static fn ( $token ): bool => ! is_array( $token ) || ! in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) );
	$methods = array();
	$calls   = array();
	$count   = count( $tokens );

	for ( $i = 0; $i < $count; ++$i ) {
		$token = $tokens[ $i ];
		if ( ! is_array( $token ) ) {
			continue;
		}
		list( $id, $text, $line ) = $token;
		$previous                 = $tokens[ $i - 1 ] ?? null;
		$next                     = $tokens[ $i + 1 ] ?? null;

		if ( T_FUNCTION === $id ) {
			$name = $next;
			if ( '&' === $name ) {
				$name = $tokens[ $i + 2 ] ?? null;
			}
			if ( ! is_array( $name ) || T_STRING !== $name[0] ) {
				continue;
			}
			for ( $j = $i - 1; $j >= 0; --$j ) {
				if ( ! is_array( $tokens[ $j ] ) ) {
					break;
				}
				if ( T_PUBLIC === $tokens[ $j ][0] ) {
					$methods[] = array(
						'name' => strtolower( $name[1] ),
						'line' => $line,
					);
					break;
				}
				if ( ! in_array( $tokens[ $j ][0], array( T_STATIC, T_FINAL, T_ABSTRACT ), true ) ) {
					break;
				}
			}
		}

		if ( T_STRING === $id && '(' === $next && is_array( $previous ) && in_array( $previous[0], array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON ), true ) ) {
			$calls[] = strtolower( $text );
		}

		if ( T_CONSTANT_ENCAPSED_STRING === $id ) {
			$value = substr( $text, 1, -1 );
			// Named static callables, or the second member of a callable array.
			if ( preg_match( '/::([a-z_][a-z0-9_]*)$/i', $value, $match ) ) {
				$calls[] = strtolower( $match[1] );
			} elseif ( ',' === $previous && in_array( $next, array( ')', ']' ), true ) ) {
				$receiver  = $tokens[ $i - 2 ] ?? null;
				$opening   = $tokens[ $i - 3 ] ?? null;
				$is_object = is_array( $receiver ) && T_VARIABLE === $receiver[0] && in_array( $opening, array( '(', '[' ), true );
				$is_class  = is_array( $receiver ) && T_CLASS === $receiver[0];
				if ( $is_object || $is_class ) {
					$calls[] = strtolower( $value );
				}
			}
		}
	}
	$output[ $path ] = array(
		'methods' => $methods,
		'calls'   => array_values( array_unique( $calls ) ),
	);
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone CLI tokenizer runs without WordPress; serializes only local source inventory.
echo json_encode( $output, JSON_THROW_ON_ERROR );
