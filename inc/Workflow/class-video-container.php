<?php
/**
 * Structural bounds before WordPress's metadata parser handles native media.
 *
 * @package Aggressive\Ads
 */

declare(strict_types=1);

namespace Aggressive\Ads\Workflow;

/** No decoding, remote data references, encryption, linked segments or attachments. */
final class Video_Container {

	/**
	 * Structural item budget across the whole file.
	 *
	 * @var int
	 */
	private int $nodes = 0;
	/**
	 * Non-packet metadata bytes.
	 *
	 * @var int
	 */
	private int $metadata = 0;
	/**
	 * Inspected codec entries.
	 *
	 * @var array<string,int>
	 */
	private array $codecs = array();
	/**
	 * Refuse unsupported structure before trusting any metadata entry count.
	 *
	 * @param string $bytes Bounded local media.
	 * @param string $mime Declared, subsequently detected MIME.
	 * @throws \RuntimeException Malformed or unsupported media container.
	 */
	public function validate( string $bytes, string $mime ): void {
		if ( '' === $bytes || strlen( $bytes ) > \Aggressive\Ads\Domain\Video_Profile::MAX_MEDIA ) {
			$this->refuse();
		}
		$this->nodes    = 0;
		$this->metadata = 0;
		$this->codecs   = array();
		if ( 'video/mp4' === $mime ) {
			$this->mp4( $bytes, 0, strlen( $bytes ), 0 );
		} elseif ( 'video/webm' === $mime ) {
			$this->webm( $bytes, 0, strlen( $bytes ), 0, 0 );
		} else {
			$this->refuse();
		}
	}

	/**
	 * Progressive MP4 boxes and bounded sample tables; no general QuickTime importer.
	 *
	 * @param string $bytes Input snapshot.
	 * @param int    $start First box.
	 * @param int    $end Parent end.
	 * @param int    $depth Nesting depth.
	 * @param string $parent_type Parent box type.
	 */
	private function mp4( string $bytes, int $start, int $end, int $depth, string $parent_type = '' ): void {
		$seen       = array();
		$containers = array( 'moov', 'trak', 'mdia', 'minf', 'dinf', 'stbl', 'edts', 'udta', 'ilst' );
		$leaves     = array( 'ftyp', 'mdat', 'free', 'skip', 'mvhd', 'iods', 'tkhd', 'mdhd', 'hdlr', 'vmhd', 'smhd', 'dref', 'stts', 'ctts', 'stsz', 'stsc', 'stco', 'co64', 'stss', 'sdtp', 'elst', 'avcC', 'btrt', 'pasp', 'colr', 'clap', 'esds', 'name', 'data', 'mean' );
		while ( $start < $end ) {
			if ( ++$this->nodes > 16384 || $depth > 12 || $end - $start < 8 ) {
				$this->refuse();
			}
			$size   = $this->uint( $bytes, $start );
			$type   = substr( $bytes, $start + 4, 4 );
			$header = 8;
			if ( 1 === $size ) {
				if ( $end - $start < 16 || 0 !== $this->uint( $bytes, $start + 8 ) ) {
					$this->refuse();
				}
				$size   = $this->uint( $bytes, $start + 12 );
				$header = 16;
			}
			if ( 0 === $size && 0 === $depth && 'mdat' === $type ) {
				$size = $end - $start;
			}
			if ( $size < $header || $size > $end - $start ) {
				$this->refuse();
			}
			$body          = $start + $header;
			$length        = $size - $header;
			$seen[ $type ] = ( $seen[ $type ] ?? 0 ) + 1;
			if ( in_array( $type, $containers, true ) || ( 'ilst' === $parent_type && ( str_starts_with( $type, "\xa9" ) || 'covr' === $type ) ) ) {
				$this->mp4( $bytes, $body, $start + $size, $depth + 1, $type );
			} elseif ( 'meta' === $type ) {
				if ( $length < 4 || 0 !== $this->uint( $bytes, $body ) ) {
					$this->refuse();
				}
				$this->mp4( $bytes, $body + 4, $start + $size, $depth + 1, $type );
			} elseif ( 'stsd' === $type ) {
				if ( $length < 8 || 1 !== $this->uint( $bytes, $body + 4 ) ) {
					$this->refuse();
				}
				$this->mp4( $bytes, $body + 8, $start + $size, $depth + 1, $type );
			} elseif ( in_array( $type, array( 'avc1', 'mp4a' ), true ) ) {
				$prefix = 'avc1' === $type ? 78 : 28;
				if ( $length < $prefix || substr( $bytes, $body + 6, 2 ) !== "\0\1" || ( 'mp4a' === $type && substr( $bytes, $body + 8, 2 ) !== "\0\0" ) ) {
					$this->refuse();
				}
				$this->codecs[ $type ] = ( $this->codecs[ $type ] ?? 0 ) + 1;
				$this->mp4( $bytes, $body + $prefix, $start + $size, $depth + 1, $type );
			} elseif ( ! in_array( $type, $leaves, true ) && ! str_starts_with( $type, "\xa9" ) ) {
				$this->refuse();
			} else {
				if ( 'ftyp' === $type && ( $length < 8 || ! in_array( substr( $bytes, $body, 4 ), array( 'isom', 'iso2', 'iso3', 'iso4', 'iso5', 'iso6', 'mp41', 'mp42', 'avc1' ), true ) ) ) {
					$this->refuse();
				}
				if ( ! in_array( $type, array( 'mdat', 'free', 'skip' ), true ) ) {
					$this->metadata += $length;
					if ( $length > 65536 || $this->metadata > 2097152 ) {
						$this->refuse();
					}
				}
				if ( 'dref' === $type && ( ! in_array( $length, array( 20, 21 ), true ) || substr( $bytes, $body, 8 ) !== "\0\0\0\0\0\0\0\1" || $this->uint( $bytes, $body + 8 ) !== $length - 8 || substr( $bytes, $body + 12, 8 ) !== "url \0\0\0\1" || ( 21 === $length && "\0" !== $bytes[ $body + 20 ] ) ) ) {
					$this->refuse();
				}
				if ( 'elst' === $type && ( $length < 8 || 0 !== $this->uint( $bytes, $body ) || $this->uint( $bytes, $body + 4 ) > 16 || 8 + $this->uint( $bytes, $body + 4 ) * 12 !== $length ) ) {
					$this->refuse();
				}
				$rows = array(
					'stts' => 8,
					'ctts' => 8,
					'stsc' => 12,
					'stco' => 4,
					'co64' => 8,
					'stss' => 4,
				);
				if ( isset( $rows[ $type ] ) && ( $length < 8 || $this->uint( $bytes, $body + 4 ) > 8192 || 8 + $this->uint( $bytes, $body + 4 ) * $rows[ $type ] !== $length ) ) {
					$this->refuse();
				}
				if ( 'stsz' === $type && ( $length < 12 || $this->uint( $bytes, $body + 8 ) > 8192 || 12 + ( 0 === $this->uint( $bytes, $body + 4 ) ? $this->uint( $bytes, $body + 8 ) * 4 : 0 ) !== $length ) ) {
					$this->refuse();
				}
			}
			$start += $size;
		}
		if ( 0 === $depth && ( ( $seen['ftyp'] ?? 0 ) !== 1 || ( $seen['moov'] ?? 0 ) !== 1 || ( $seen['mdat'] ?? 0 ) < 1 || ( $this->codecs['avc1'] ?? 0 ) !== 1 || ( $this->codecs['mp4a'] ?? 0 ) > 1 ) ) {
			$this->refuse();
		}
	}

	/**
	 * EBML structure is walked before getID3; packet payloads are skipped by length.
	 *
	 * @param string $bytes Input snapshot.
	 * @param int    $start First child.
	 * @param int    $end Parent end.
	 * @param int    $depth Nesting depth.
	 * @param int    $parent_type Parent id.
	 * @param bool   $unknown Whether an unknown-sized cluster may end at a sibling.
	 * @return int First unconsumed byte.
	 */
	private function webm( string $bytes, int $start, int $end, int $depth, int $parent_type, bool $unknown = false ): int {
		$masters = array( 0x1A45DFA3, 0x18538067, 0x114D9B74, 0x4DBB, 0x1549A966, 0x1654AE6B, 0xAE, 0xE0, 0xE1, 0x55B0, 0x1F43B675, 0xA0, 0x1C53BB6B, 0xBB, 0xB7, 0x1254C367, 0x7373, 0x63C0, 0x67C8 );
		$leaves  = array( 0x4286, 0x42F7, 0x42F2, 0x42F3, 0x4282, 0x4287, 0x4285, 0xEC, 0xBF, 0x53AB, 0x53AC, 0x73A4, 0x2AD7B1, 0x4489, 0x4461, 0x7BA9, 0x4D80, 0x5741, 0xD7, 0x73C5, 0x83, 0xB9, 0x88, 0x55AA, 0x55EE, 0x9C, 0x6DE7, 0x6DF8, 0x23E383, 0x23314F, 0x536E, 0x22B59C, 0x86, 0x63A2, 0x258688, 0x56AA, 0x56BB, 0x9A, 0x53B8, 0x53C0, 0x53B9, 0xB0, 0xBA, 0x54B0, 0x54BA, 0x54B2, 0x54B3, 0x2383E3, 0xB5, 0x78B5, 0x9F, 0x6264, 0xE7, 0xA7, 0xAB, 0xA3, 0xA1, 0x9B, 0xFA, 0xFB, 0x75A2, 0xB3, 0xF7, 0xF1, 0xF0, 0xB2, 0x5378, 0xEA, 0xEB, 0x535F, 0x63CA, 0x68CA, 0x63C5, 0x63C4, 0x63C6, 0x45A3, 0x447A, 0x4484, 0x4487, 0x4485, 0x4481 );
		$seen    = array();
		while ( $start < $end ) {
			$position = $start;
			$id       = $this->vint( $bytes, $start, $end, true );
			if ( $unknown && 0x1F43B675 === $parent_type && in_array( $id, array( 0x1F43B675, 0x1C53BB6B, 0x1254C367, 0x1654AE6B, 0x1549A966 ), true ) ) {
				return $position;
			}
			$length = $this->vint( $bytes, $start, $end, false );
			if ( ++$this->nodes > 16384 || $depth > 12 || ( ! in_array( $id, $masters, true ) && ! in_array( $id, $leaves, true ) ) ) {
				$this->refuse();
			}
			$open = -1 === $length;
			if ( $open && ! in_array( $id, array( 0x18538067, 0x1F43B675 ), true ) ) {
				$this->refuse();
			}
			$limit = $open ? $end : $start + $length;
			if ( $limit > $end ) {
				$this->refuse();
			}
			$seen[ $id ] = ( $seen[ $id ] ?? 0 ) + 1;
			if ( in_array( $id, $masters, true ) ) {
				$start = $this->webm( $bytes, $start, $limit, $depth + 1, $id, $open );
			} else {
				if ( ! in_array( $id, array( 0xA3, 0xA1, 0xEC ), true ) ) {
					$this->metadata += $length;
					if ( $length > 65536 || $this->metadata > 2097152 ) {
						$this->refuse();
					}
				}
				if ( 0x4282 === $id && substr( $bytes, $start, $length ) !== 'webm' ) {
					$this->refuse();
				}
				if ( 0x86 === $id ) {
					$codec = substr( $bytes, $start, $length );
					if ( ! in_array( $codec, array( 'V_VP8', 'V_VP9', 'A_OPUS', 'A_VORBIS' ), true ) ) {
						$this->refuse();
					}
					$this->codecs[ $codec ] = ( $this->codecs[ $codec ] ?? 0 ) + 1;
				}
				$start = $limit;
			}
		}
		if ( 0 === $parent_type && ( ( $seen[0x1A45DFA3] ?? 0 ) !== 1 || ( $seen[0x18538067] ?? 0 ) !== 1 || ( $this->codecs['V_VP8'] ?? 0 ) + ( $this->codecs['V_VP9'] ?? 0 ) !== 1 || ( $this->codecs['A_OPUS'] ?? 0 ) + ( $this->codecs['A_VORBIS'] ?? 0 ) > 1 ) ) {
			$this->refuse();
		}
		return $start;
	}

	/**
	 * Read one bounded EBML integer; -1 represents an explicitly unknown size.
	 *
	 * @param string $bytes Snapshot.
	 * @param int    $offset Current offset, advanced on success.
	 * @param int    $end Parent end.
	 * @param bool   $id Preserve the marker for element ids.
	 */
	private function vint( string $bytes, int &$offset, int $end, bool $id ): int {
		if ( $offset >= $end ) {
			$this->refuse();
		}
		$first  = ord( $bytes[ $offset ] );
		$mask   = 128;
		$length = 1;
		while ( $length <= 8 && 0 === ( $first & $mask ) ) {
			++$length;
			$mask >>= 1;
		}
		if ( $length > ( $id ? 4 : 8 ) || $offset + $length > $end ) {
			$this->refuse();
		}
		$value = $id ? $first : $first & ( $mask - 1 );
		++$offset;
		for ( $i = 1; $i < $length; ++$i ) {
			$value = ( $value << 8 ) | ord( $bytes[ $offset++ ] );
		}
		return ! $id && ( 1 << ( $length * 7 ) ) - 1 === $value ? -1 : $value;
	}

	/**
	 * Read a big-endian box integer after its enclosing bounds have been checked.
	 *
	 * @param string $bytes Snapshot.
	 * @param int    $offset Field offset.
	 */
	private function uint( string $bytes, int $offset ): int {
		$value = unpack( 'Nvalue', substr( $bytes, $offset, 4 ) );
		if ( ! is_array( $value ) ) {
			$this->refuse();
		}
		return $value['value'];
	}

	/**
	 * Fixed diagnostics contain no source bytes or local paths.
	 *
	 * @throws \RuntimeException Unsupported or malformed structure.
	 */
	private function refuse(): never {
		throw new \RuntimeException( 'aggr_video_container' );
	}
}
