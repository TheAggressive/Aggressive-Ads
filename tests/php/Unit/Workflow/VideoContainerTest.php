<?php
/**
 * Resource bounds apply before the core parser can trust container entry counts.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Workflow;

use Aggressive\Ads\Workflow\Video_Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VideoContainerTest extends TestCase {

	public function test_accepts_a_structurally_bounded_self_contained_mp4(): void {
		( new Video_Container() )->validate( self::mp4(), 'video/mp4' );
		$this->addToAssertionCount( 1 );
	}

	#[DataProvider( 'hostile' )]
	public function test_refuses_unsafe_structure_before_metadata_parsing( string $bytes, string $mime ): void {
		$this->expectException( \RuntimeException::class );
		( new Video_Container() )->validate( $bytes, $mime );
	}

	/**
	 * Container fixtures assert preflight only; integration tests use real encoded media.
	 *
	 * @return array<string,array{string,string}>
	 */
	public static function hostile(): array {
		$mp4      = self::mp4();
		$dref     = strpos( $mp4, 'dref' );
		$external = substr_replace( $mp4, "\0", $dref + 23, 1 );
		$huge     = substr_replace( $mp4, pack( 'N', 0xffffffff ), strpos( $mp4, 'stsd' ) + 8, 4 );
		$deep     = self::box( 'udta', '' );
		for ( $i = 0; $i < 14; ++$i ) {
			$deep = self::box( 'udta', $deep );
		}
		return array(
			'external data reference'         => array( $external, 'video/mp4' ),
			'forged sample description count' => array( $huge, 'video/mp4' ),
			'forged edit count'               => array( $mp4 . self::box( 'elst', "\0\0\0\0" . pack( 'N', 0xffffffff ) ), 'video/mp4' ),
			'compressed movie'                => array( $mp4 . self::box( 'cmov', '' ), 'video/mp4' ),
			'encrypted track'                 => array( $mp4 . self::box( 'sinf', '' ), 'video/mp4' ),
			'executable reference movie'      => array( $mp4 . self::box( 'rmra', '' ), 'video/mp4' ),
			'deep metadata'                   => array( $mp4 . $deep, 'video/mp4' ),
			'oversized metadata'              => array( $mp4 . self::box( 'name', str_repeat( 'x', 65537 ) ), 'video/mp4' ),
			'truncated box'                   => array( $mp4 . pack( 'N', 500 ) . 'free', 'video/mp4' ),
			'linked WebM segment'             => array( hex2bin( '1a45dfa38018538067843eb92380' ), 'video/webm' ),
			'WebM attachments'                => array( hex2bin( '1a45dfa38018538067851941a46980' ), 'video/webm' ),
		);
	}

	/** Structural MP4 with one self-contained AVC sample description, not a decodable video. */
	private static function mp4(): string {
		$sample = str_repeat( "\0", 6 ) . "\0\1" . str_repeat( "\0", 70 );
		$dref   = self::box( 'dref', "\0\0\0\0\0\0\0\1" . self::box( 'url ', "\0\0\0\1" ) );
		$stsd   = self::box( 'stsd', "\0\0\0\0\0\0\0\1" . self::box( 'avc1', $sample ) );
		return self::box( 'ftyp', 'isom' . str_repeat( "\0", 4 ) ) . self::box( 'moov', self::box( 'trak', self::box( 'mdia', self::box( 'minf', self::box( 'dinf', $dref ) . self::box( 'stbl', $stsd ) ) ) ) ) . self::box( 'mdat', 'x' );
	}

	/**
	 * Encode one box with its actual payload length.
	 *
	 * @param string $type Box fourcc.
	 * @param string $body Actual payload.
	 */
	private static function box( string $type, string $body ): string {
		return pack( 'N', strlen( $body ) + 8 ) . $type . $body;
	}
}
