<?php
/**
 * Native VAST cannot silently acquire external tracking or execution authority.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Workflow;

use Aggressive\Ads\Workflow\Vast_Document;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class VastDocumentTest extends TestCase {

	public function test_reads_one_native_inline_without_confusing_intrinsic_and_display_sizes(): void {
		$parsed = ( new Vast_Document() )->parse( self::xml(), 'https://publisher.test/wp-json/aggr/v1/i', 'https://advertiser.test/' );
		$this->assertSame( 560, $parsed['width'] );
		$this->assertSame( 320, $parsed['height'] );
		$this->assertSame( 5.568, $parsed['duration'] );
		$this->assertSame( 'video/mp4', $parsed['mime'] );
	}

	#[DataProvider( 'unsupported' )]
	public function test_refuses_unsupported_required_behavior( string $xml ): void {
		$this->expectException( \RuntimeException::class );
		( new Vast_Document() )->parse( $xml, 'https://publisher.test/wp-json/aggr/v1/i', 'https://advertiser.test/' );
	}

	/**
	 * Actual unsupported documents, including trackers that must not be discarded.
	 *
	 * @return array<string,array{string}>
	 */
	public static function unsupported(): array {
		$xml = self::xml();
		return array(
			'missing identity registry'  => array( str_replace( ' idRegistry="unknown"', '', $xml ) ),
			'wrapper'                    => array( str_replace( array( 'InLine', '<Creatives>' ), array( 'Wrapper', '<VASTAdTagURI>https://vendor.test/vast</VASTAdTagURI><Creatives>' ), $xml ) ),
			'pod sequence'               => array( str_replace( '<Ad>', '<Ad sequence="1">', $xml ) ),
			'external impression'        => array( str_replace( 'https://publisher.test/wp-json/aggr/v1/i', 'https://vendor.test/impression', $xml ) ),
			'executable verification'    => array( str_replace( '</InLine>', '<AdVerifications><Verification/></AdVerifications></InLine>', $xml ) ),
			'interactive media'          => array( str_replace( '<MediaFile ', '<MediaFile apiFramework="VPAID" ', $xml ) ),
			'external required tracking' => array( str_replace( '</Linear>', '<TrackingEvents><Tracking event="start">https://vendor.test/start</Tracking></TrackingEvents></Linear>', $xml ) ),
			'unsupported native event'   => array( str_replace( '</Linear>', '<TrackingEvents><Tracking event="firstQuartile">https://publisher.test/wp-json/aggr/v1/i</Tracking></TrackingEvents></Linear>', $xml ) ),
			'changed click destination'  => array( str_replace( '</Linear>', '<VideoClicks><ClickThrough>https://other.test/</ClickThrough></VideoClicks></Linear>', $xml ) ),
			'DTD entity'                 => array( '<!DOCTYPE VAST [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $xml ),
			'unknown required extension' => array( str_replace( '</InLine>', '<Extensions><Extension required="true"/></Extensions></InLine>', $xml ) ),
			'oversized XML'              => array( str_replace( 'Example ad', str_repeat( 'x', 65536 ), $xml ) ),
			'duplicate media'            => array( str_replace( '</MediaFiles>', '<MediaFile delivery="progressive" type="video/mp4" width="560" height="320">https://publisher.test/other.mp4</MediaFile></MediaFiles>', $xml ) ),
			'too long'                   => array( str_replace( '00:00:05.568', '00:01:00.001', $xml ) ),
			'zero duration'              => array( str_replace( '00:00:05.568', '00:00:00', $xml ) ),
			'nonlinear creative'         => array( str_replace( 'Linear', 'NonLinearAds', $xml ) ),
		);
	}

	/** One declared native import profile, not a general VAST conformance fixture. */
	private static function xml(): string {
		return '<VAST version="4.3"><Ad><InLine><AdSystem>Publisher</AdSystem><AdTitle>Example ad</AdTitle><AdServingId>native-example</AdServingId><Impression>https://publisher.test/wp-json/aggr/v1/i</Impression><Creatives><Creative><UniversalAdId idRegistry="unknown">unknown</UniversalAdId><Linear><Duration>00:00:05.568</Duration><MediaFiles><MediaFile delivery="progressive" type="video/mp4" width="560" height="320">https://publisher.test/uploads/source.mp4</MediaFile></MediaFiles></Linear></Creative></Creatives></InLine></Ad></VAST>';
	}
}
