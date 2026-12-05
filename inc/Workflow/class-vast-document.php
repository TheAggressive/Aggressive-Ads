<?php
/**
 * The closed native VAST import profile; no URL is ever fetched by this parser.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHP defines the native DOM property names used throughout this closed tree walker.

/** Required tracking is either the native beacon or a refusal, never discarded. */
final class Vast_Document {

	/**
	 * Parse one bounded, local InLine/Linear document.
	 *
	 * @param string $xml Uploaded UTF-8 XML.
	 * @param string $beacon This site's native measurement endpoint.
	 * @param string $destination Reviewed native click destination.
	 * @return array{media:string,mime:string,width:int,height:int,duration:float,captions:string,language:string}
	 * @throws \RuntimeException Unsupported or malformed profile.
	 */
	public function parse( string $xml, string $beacon, string $destination ): array {
		if ( '' === $xml || strlen( $xml ) > 65536 || str_contains( $xml, "\0" ) || 1 !== preg_match( '//u', $xml ) || preg_match( '/<!\s*(?:DOCTYPE|ENTITY)/i', $xml ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		$previous = libxml_use_internal_errors( true );
		try {
			$document = new \DOMDocument();
			if ( ! $document->loadXML( $xml, LIBXML_NONET | LIBXML_NOBLANKS | LIBXML_COMPACT ) || null !== $document->doctype ) {
				throw new \RuntimeException( 'aggr_vast_profile' );
			}
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors( $previous );
		}
		foreach ( $document->childNodes as $child ) {
			if ( $child instanceof \DOMProcessingInstruction ) {
				throw new \RuntimeException( 'aggr_vast_profile' );
			}
		}
		$root = $document->documentElement;
		if ( ! $root instanceof \DOMElement || 'VAST' !== $root->tagName || '4.3' !== $root->getAttribute( 'version' ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		$allowed    = array(
			'VAST'               => array( 'Ad' ),
			'Ad'                 => array( 'InLine' ),
			'InLine'             => array( 'AdSystem', 'AdTitle', 'AdServingId', 'Impression', 'Creatives' ),
			'Creatives'          => array( 'Creative' ),
			'Creative'           => array( 'UniversalAdId', 'Linear' ),
			'Linear'             => array( 'Duration', 'MediaFiles', 'VideoClicks', 'TrackingEvents' ),
			'MediaFiles'         => array( 'MediaFile', 'ClosedCaptionFiles' ),
			'ClosedCaptionFiles' => array( 'ClosedCaptionFile' ),
			'VideoClicks'        => array( 'ClickThrough' ),
			'TrackingEvents'     => array( 'Tracking' ),
		);
		$attributes = array(
			'VAST'              => array( 'version' ),
			'Ad'                => array( 'id' ),
			'AdSystem'          => array( 'version' ),
			'Creative'          => array( 'id' ),
			'UniversalAdId'     => array( 'idRegistry' ),
			'MediaFile'         => array( 'delivery', 'type', 'width', 'height' ),
			'ClosedCaptionFile' => array( 'type', 'language' ),
			'Tracking'          => array( 'event' ),
		);
		$stack      = array( array( $root, 1 ) );
		$nodes      = array();
		$count      = 0;
		while ( array() !== $stack ) {
			list( $node, $depth ) = array_pop( $stack );
			if ( ++$count > 512 || $depth > 16 || null !== $node->namespaceURI ) {
				throw new \RuntimeException( 'aggr_vast_profile' );
			}
			$nodes[ $node->tagName ][] = $node;
			foreach ( $node->attributes as $attribute ) {
				if ( ! in_array( $attribute->nodeName, $attributes[ $node->tagName ] ?? array(), true ) || strlen( $attribute->nodeValue ?? '' ) > 128 ) {
					throw new \RuntimeException( 'aggr_vast_profile' );
				}
			}
			foreach ( $node->childNodes as $child ) {
				if ( $child instanceof \DOMElement ) {
					if ( ! in_array( $child->tagName, $allowed[ $node->tagName ] ?? array(), true ) ) {
						throw new \RuntimeException( 'aggr_vast_profile' );
					}
					$stack[] = array( $child, $depth + 1 );
				} elseif ( ! $child instanceof \DOMText && ! $child instanceof \DOMComment ) {
					throw new \RuntimeException( 'aggr_vast_profile' );
				} elseif ( $child instanceof \DOMText && isset( $allowed[ $node->tagName ] ) && '' !== trim( $child->textContent ) ) {
					throw new \RuntimeException( 'aggr_vast_profile' );
				}
			}
		}
		foreach ( array( 'Ad', 'InLine', 'AdSystem', 'AdTitle', 'AdServingId', 'Impression', 'Creatives', 'Creative', 'UniversalAdId', 'Linear', 'Duration', 'MediaFiles', 'MediaFile' ) as $name ) {
			if ( count( $nodes[ $name ] ?? array() ) !== 1 || '' === trim( $nodes[ $name ][0]->textContent ) ) {
				throw new \RuntimeException( 'aggr_vast_profile' );
			}
		}
		foreach ( array( 'VideoClicks', 'ClickThrough', 'TrackingEvents', 'ClosedCaptionFiles', 'ClosedCaptionFile' ) as $name ) {
			if ( count( $nodes[ $name ] ?? array() ) > 1 ) {
				throw new \RuntimeException( 'aggr_vast_profile' );
			}
		}
		if ( '' === trim( $nodes['UniversalAdId'][0]->getAttribute( 'idRegistry' ) ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		if ( trim( $nodes['Impression'][0]->textContent ) !== $beacon || ( isset( $nodes['ClickThrough'] ) && trim( $nodes['ClickThrough'][0]->textContent ) !== $destination ) ) {
			throw new \RuntimeException( 'aggr_vast_tracking' );
		}
		$events = array();
		foreach ( $nodes['Tracking'] ?? array() as $tracking ) {
			$event = $tracking->getAttribute( 'event' );
			if ( ! in_array( $event, array( 'start', 'complete' ), true ) || isset( $events[ $event ] ) || trim( $tracking->textContent ) !== $beacon ) {
				throw new \RuntimeException( 'aggr_vast_tracking' );
			}
			$events[ $event ] = true;
		}
		$duration = trim( $nodes['Duration'][0]->textContent );
		if ( 1 !== preg_match( '/\A00:(00:[0-5][0-9](?:\.[0-9]{1,3})?|01:00(?:\.0{1,3})?)\z/', $duration ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		$parts   = explode( ':', $duration );
		$seconds = (int) $parts[1] * 60 + (float) $parts[2];
		$media   = $nodes['MediaFile'][0];
		$mime    = $media->getAttribute( 'type' );
		if ( $seconds <= 0 || 'progressive' !== $media->getAttribute( 'delivery' ) || ! in_array( $mime, array( 'video/mp4', 'video/webm' ), true )
			|| 1 !== preg_match( '/\A[1-9][0-9]{0,3}\z/', $media->getAttribute( 'width' ) ) || 1 !== preg_match( '/\A[1-9][0-9]{0,3}\z/', $media->getAttribute( 'height' ) ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		$caption = $nodes['ClosedCaptionFile'][0] ?? null;
		if ( null !== $caption && ( 'text/vtt' !== $caption->getAttribute( 'type' ) || 1 !== preg_match( '/\A[a-z]{2,3}(?:-[A-Z]{2})?\z/', $caption->getAttribute( 'language' ) ) ) ) {
			throw new \RuntimeException( 'aggr_vast_profile' );
		}
		return array(
			'media'    => trim( $media->textContent ),
			'mime'     => $mime,
			'width'    => (int) $media->getAttribute( 'width' ),
			'height'   => (int) $media->getAttribute( 'height' ),
			'duration' => $seconds,
			'captions' => null !== $caption ? trim( $caption->textContent ) : '',
			'language' => null !== $caption ? $caption->getAttribute( 'language' ) : '',
		);
	}
}
