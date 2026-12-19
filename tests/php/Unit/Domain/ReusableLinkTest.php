<?php
/**
 * What an earlier campaign's link offers the next one.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Tests\Unit\Domain;

use Aggressive\Ads\Domain\Reusable_Link;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Only the tags go; everything else is the advertiser's, byte for byte.
 */
final class ReusableLinkTest extends TestCase {

	/**
	 * Stored links and what is offered again.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function links(): array {
		return array(
			'no query'               => array( 'https://example.com/spring', 'https://example.com/spring' ),
			'only tags'              => array( 'https://example.com/?utm_source=laao&utm_campaign=autumn-sale', 'https://example.com/' ),
			'tags among parameters'  => array( 'https://example.com/shop?id=7&utm_medium=display&ref=a%20b', 'https://example.com/shop?id=7&ref=a%20b' ),
			'a click-time value'     => array( 'https://example.com/?utm_content=%7Bcreative_id%7D&x=1', 'https://example.com/?x=1' ),
			'capitals'               => array( 'https://example.com/?UTM_Source=a&b=2', 'https://example.com/?b=2' ),
			'the fragment stays'     => array( 'https://example.com/?utm_term=a#tickets', 'https://example.com/#tickets' ),
			'a question in fragment' => array( 'https://example.com/#/show?utm_source=a', 'https://example.com/#/show?utm_source=a' ),
			'repeated names'         => array( 'https://example.com/?a=1&a=2&a.b=3', 'https://example.com/?a=1&a=2&a.b=3' ),
			'a lookalike'            => array( 'https://example.com/?my_utm_source=a&utmost=b', 'https://example.com/?my_utm_source=a&utmost=b' ),
			'nothing stored'         => array( '', '' ),
		);
	}

	/**
	 * Each stored link, and the one offered.
	 *
	 * @param string $stored  As saved.
	 * @param string $offered As offered.
	 * @return void
	 */
	#[DataProvider( 'links' )]
	public function test_only_the_tags_are_dropped( string $stored, string $offered ): void {
		$this->assertSame( $offered, Reusable_Link::without_tags( $stored ) );
	}
}
