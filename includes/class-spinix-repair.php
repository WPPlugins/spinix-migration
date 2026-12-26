<?php
/**
 * Repair backups that a "change domain" or search-and-replace tool rewrote.
 *
 * Some hosting control panels replace the old domain with the new one in every
 * file of the site when the domain changes, including inside backup files. Backups
 * made before format 2 (plugin 1.0.4) kept small files, paths and some data as
 * readable text, so the tool could change them. The data itself is still there:
 * putting the original domain back restores the file byte for byte. Every block
 * carries a CRC32, so the result is checked completely before it replaces the file.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Repair {

	const CHUNK   = 4194304;
	const BF_MASK = 4;

	/**
	 * Read the original site address stored inside a (possibly damaged) backup.
	 * The manifest and the public summary are found by their names, so this works
	 * even when the offsets in the trailer no longer match.
	 *
	 * @param string $path Backup path.
	 * @return string Original home URL, or '' when it cannot be read.
	 */
	public static function original_home( $path ) {
		foreach ( array( 'spinix/manifest.json', 'spinix/public.json' ) as $name ) {
			$json = self::find_meta( $path, $name );
			if ( is_array( $json ) && ! empty( $json['home'] ) ) {
				return (string) $json['home'];
			}
			if ( is_array( $json ) && ! empty( $json['site']['home'] ) ) {
				return (string) $json['site']['home'];
			}
		}
		return '';
	}

	/**
	 * Find a metadata entry by name, scanning back from the end of the file.
	 *
	 * @param string $path Backup path.
	 * @param string $name Entry name.
	 * @return array|null
	 */
	private static function find_meta( $path, $name ) {
		$size = (float) filesize( $path );
		$h    = Spinix_Env::fopen( $path, 'rb' );
		$hits = array();
		$need = array( $name, Spinix_Archive_Mask::apply( $name ) );
		$step = 1048576;
		$end  = $size;
		$max  = 256 * 1048576;
		while ( $end > Spinix_Archive::HEADER_LEN && ( $size - $end ) < $max && ! $hits ) {
			$start = max( 0, $end - $step - 64 );
			fseek( $h, (int) $start );
			$buf = (string) fread( $h, (int) ( $end - $start ) ); // phpcs:ignore
			foreach ( $need as $n ) {
				$p = strrpos( $buf, $n );
				if ( false !== $p ) {
					$hits[] = $start + $p;
				}
			}
			$end = $start + 64;
			if ( 0 === $start ) {
				break;
			}
		}
		$out = null;
		foreach ( $hits as $p ) {
			$out = self::read_meta_at( $h, $p - Spinix_Archive::ENTRY_LEN, strlen( $name ), $size );
			if ( null !== $out ) {
				break;
			}
		}
		Spinix_Env::close( $h );
		return $out;
	}

	/**
	 * Decode a small unencrypted metadata entry at an offset.
	 *
	 * @param resource $h    Handle.
	 * @param float    $off  Entry offset.
	 * @param int      $plen Path length.
	 * @param float    $size File size.
	 * @return array|null
	 */
	private static function read_meta_at( $h, $off, $plen, $size ) {
		if ( $off < Spinix_Archive::HEADER_LEN ) {
			return null;
		}
		fseek( $h, (int) $off );
		$hdr = (string) fread( $h, Spinix_Archive::ENTRY_LEN ); // phpcs:ignore
		if ( strlen( $hdr ) < Spinix_Archive::ENTRY_LEN || Spinix_Archive::ENTRY_MAGIC !== substr( $hdr, 0, 4 ) || ( ord( $hdr[5] ) & Spinix_Archive::FLAG_ENC ) ) {
			return null;
		}
		$stored = Spinix_Archive::r64( substr( $hdr, 16, 8 ) );
		if ( $stored > 64 * 1048576 ) {
			return null;
		}
		fseek( $h, (int) ( $off + Spinix_Archive::ENTRY_LEN + $plen ) );
		$out  = '';
		$used = 0;
		while ( $used < $stored ) {
			$blk = self::read_block( $h );
			if ( ! $blk || null === $blk[0] ) {
				break;
			}
			$out  .= $blk[0];
			$used += $blk[1];
		}
		$data = json_decode( $out, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Read and check one block at the handle position.
	 *
	 * @param resource $h Handle.
	 * @return array|false [raw string or null when encrypted, bytes consumed, ok]; false when unreadable.
	 */
	private static function read_block( $h ) {
		$bh = (string) fread( $h, Spinix_Archive::BLOCK_HDR ); // phpcs:ignore
		if ( strlen( $bh ) < Spinix_Archive::BLOCK_HDR ) {
			return false;
		}
		$p     = unpack( 'Nslen/Nrlen/Ncrc', substr( $bh, 0, 12 ) );
		$slen  = Spinix_Archive::u32( $p['slen'] );
		$rlen  = Spinix_Archive::u32( $p['rlen'] );
		$crc   = Spinix_Archive::u32( $p['crc'] );
		$flags = ord( $bh[12] );
		if ( $slen > 2 * Spinix_Archive::BLOCK_SIZE + 4096 || $rlen > Spinix_Archive::BLOCK_SIZE || $flags > 7 ) {
			return false;
		}
		$total = Spinix_Archive::BLOCK_HDR + $slen;
		if ( $flags & Spinix_Archive::BF_ENCRYPT ) {
			// Cannot be checked without the password; the structure is still checked.
			fseek( $h, (int) $slen, SEEK_CUR );
			return array( null, $total, true );
		}
		$payload = $slen ? (string) fread( $h, (int) $slen ) : ''; // phpcs:ignore
		if ( strlen( $payload ) !== (int) $slen ) {
			return false;
		}
		if ( $flags & self::BF_MASK ) {
			$payload = Spinix_Archive_Mask::apply( $payload );
		}
		if ( $flags & Spinix_Archive::BF_DEFLATE ) {
			$payload = @gzinflate( $payload ); // phpcs:ignore
			if ( false === $payload ) {
				return false;
			}
		}
		$c = crc32( $payload );
		if ( $c < 0 ) {
			$c += 4294967296;
		}
		if ( strlen( $payload ) !== (int) $rlen || $c !== $crc ) {
			return false;
		}
		return array( $payload, $total, true );
	}

	/**
	 * Host name of a URL, lower case, without a port.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		$h = wp_parse_url( (string) $url, PHP_URL_HOST );
		return $h ? strtolower( $h ) : '';
	}

	/**
	 * Replacements to try, each [text now in the file, original text].
	 *
	 * @param string $path Backup path.
	 * @param string $from Optional: text a tool wrote into the file.
	 * @param string $to   Optional: original text.
	 * @return array
	 */
	public static function pairs( $path, $from = '', $to = '' ) {
		if ( '' !== $from && '' !== $to ) {
			return array( array( $from, $to ) );
		}
		$old = self::host( self::original_home( $path ) );
		if ( '' === $old ) {
			return array();
		}
		$pairs = array();
		$hosts = array( self::host( home_url() ), self::host( site_url() ) );
		/**
		 * Extra domains a tool may have written into old backups (for example the
		 * address the site had between the backup and now).
		 */
		$hosts = (array) apply_filters( 'spinix_repair_hosts', $hosts, $old, $path );
		foreach ( array_unique( array_filter( $hosts ) ) as $new ) {
			$new = strtolower( (string) $new );
			if ( $new === $old ) {
				continue;
			}
			$pairs[] = array( $new, $old );
			// "www." added or removed by the tool together with the domain.
			if ( 0 === strpos( $old, 'www.' ) && 0 !== strpos( $new, 'www.' ) ) {
				$pairs[] = array( 'www.' . $new, $old );
			}
		}
		return $pairs;
	}

	/**
	 * Copy $src to $dst, replacing $from with $to. Resumable.
	 *
	 * @param array  $st       In/out state: in, carry, n, done.
	 * @param string $src      Source.
	 * @param string $dst      Destination.
	 * @param string $from     Text to replace.
	 * @param string $to       Replacement.
	 * @param float  $deadline Deadline.
	 * @return bool True when finished.
	 */
	public static function rewrite( &$st, $src, $dst, $from, $to, $deadline ) {
		$st   = array_merge(
			array(
				'in'    => 0,
				'out'   => 0,
				'carry' => '',
				'n'     => 0,
			),
			(array) $st
		);
		$size = (float) filesize( $src );
		$in   = Spinix_Env::fopen( $src, 'rb' );
		$out  = Spinix_Env::fopen( $dst, $st['in'] > 0 ? 'r+b' : 'wb' );
		if ( $st['in'] > 0 ) {
			ftruncate( $out, (int) $st['out'] );
			fseek( $out, (int) $st['out'] );
		}
		fseek( $in, (int) $st['in'] );
		$keep  = strlen( $from ) - 1;
		$carry = base64_decode( $st['carry'] ); // phpcs:ignore
		$done  = false;
		while ( true ) {
			$chunk = (string) fread( $in, self::CHUNK ); // phpcs:ignore
			$st['in'] += strlen( $chunk );
			$eof  = $st['in'] >= $size || '' === $chunk;
			$buf  = $carry . $chunk;
			$len  = strlen( $buf );
			$res  = '';
			$pos  = 0;
			$flen = strlen( $from );
			while ( false !== ( $i = strpos( $buf, $from, $pos ) ) ) { // phpcs:ignore
				$res .= substr( $buf, $pos, $i - $pos ) . $to;
				$pos  = $i + $flen;
				$st['n']++;
			}
			$safe  = $eof ? $len : max( $pos, $len - $keep );
			$res  .= (string) substr( $buf, $pos, $safe - $pos );
			$carry = (string) substr( $buf, $safe );
			Spinix_Env::write( $out, $res, $dst );
			$st['out'] += strlen( $res );
			if ( $eof ) {
				$done = true;
				break;
			}
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		$st['carry'] = base64_encode( $carry ); // phpcs:ignore
		Spinix_Env::close( $in );
		Spinix_Env::close( $out );
		return $done;
	}

	/**
	 * Careful repair, used when undoing every replacement does not give a valid file
	 * (for example when the backup already contained the new domain somewhere).
	 * Walks the damaged file piece by piece. Every piece's original length is known
	 * from the binary headers, which a text replacement cannot change, and every
	 * unencrypted block has a CRC32. So for each piece, only the replacements that
	 * make it fit its length and checksum are undone. Resumable.
	 *
	 * @param array  $st       In/out state.
	 * @param string $src      Damaged file.
	 * @param string $dst      Output file.
	 * @param string $from     Text a tool wrote (new domain).
	 * @param string $to       Original text (old domain).
	 * @param float  $deadline Deadline.
	 * @return bool|null True when finished, false when not finished, null when it cannot be repaired.
	 */
	public static function guided( &$st, $src, $dst, $from, $to, $deadline ) {
		$size = (float) filesize( $src );
		$in   = Spinix_Env::fopen( $src, 'rb' );
		$fresh = empty( $st );
		$out  = Spinix_Env::fopen( $dst, $fresh ? 'wb' : 'r+b' );
		if ( $fresh ) {
			$head = (string) fread( $in, Spinix_Archive::HEADER_LEN ); // phpcs:ignore
			Spinix_Env::write( $out, $head, $dst );
			$st = array(
				'c'   => Spinix_Archive::HEADER_LEN,
				'out' => Spinix_Archive::HEADER_LEN,
				'rem' => 0,
				'n'   => 0,
			);
		} else {
			ftruncate( $out, (int) $st['out'] );
			fseek( $out, (int) $st['out'] );
		}
		$ctx    = array(
			'h'    => $in,
			'size' => $size,
			'from' => $from,
			'to'   => $to,
		);
		$result = false;
		while ( true ) {
			if ( $st['rem'] > 0 ) {
				// Next block of the current entry.
				$bh = self::peek( $ctx, $st['c'], Spinix_Archive::BLOCK_HDR );
				$b  = self::parse_bh( $bh );
				if ( ! $b ) {
					$result = null;
					break;
				}
				$enc   = (bool) ( $b['flags'] & Spinix_Archive::BF_ENCRYPT );
				$valid = function ( $payload, $next ) use ( $b, $enc, $ctx, $st ) {
					if ( $enc ) {
						return Spinix_Repair::next_ok( $ctx, $next, $st['rem'] - Spinix_Archive::BLOCK_HDR - $b['slen'] );
					}
					return Spinix_Repair::block_ok( $payload, $b );
				};
				$fit = self::fit( $ctx, $st['c'] + Spinix_Archive::BLOCK_HDR, $b['slen'], $valid, ! $enc );
				if ( ! $fit ) {
					$result = null;
					break;
				}
				$st['n'] += self::undone( $fit[1], $b['slen'], $from, $to );
				Spinix_Env::write( $out, $bh . $fit[0], $dst );
				$st['out'] += Spinix_Archive::BLOCK_HDR + $b['slen'];
				$st['c']   += Spinix_Archive::BLOCK_HDR + $fit[1];
				$st['rem'] -= Spinix_Archive::BLOCK_HDR + $b['slen'];
				if ( $st['rem'] < 0 ) {
					$result = null;
					break;
				}
			} else {
				$tag = self::peek( $ctx, $st['c'], 8 );
				if ( Spinix_Archive::TRAILER === $tag ) {
					if ( (float) ( $size - $st['c'] ) !== (float) Spinix_Archive::TRAILER_LEN ) {
						$result = null;
						break;
					}
					Spinix_Env::write( $out, self::peek( $ctx, $st['c'], Spinix_Archive::TRAILER_LEN ), $dst );
					$st['out'] += Spinix_Archive::TRAILER_LEN;
					$st['c']   += Spinix_Archive::TRAILER_LEN;
					$result     = true;
					break;
				}
				$hdr = self::peek( $ctx, $st['c'], Spinix_Archive::ENTRY_LEN );
				$e   = self::parse_eh( $hdr );
				if ( ! $e ) {
					$result = null;
					break;
				}
				$after = function ( $path, $next ) use ( $e, $ctx ) {
					return Spinix_Repair::after_path_ok( $ctx, $e, $next );
				};
				$fit = self::fit( $ctx, $st['c'] + Spinix_Archive::ENTRY_LEN, $e['plen'], $after, false );
				if ( ! $fit ) {
					$result = null;
					break;
				}
				$st['n'] += self::undone( $fit[1], $e['plen'], $from, $to );
				$c        = $st['c'] + Spinix_Archive::ENTRY_LEN + $fit[1];
				$w = $hdr . $fit[0];
				if ( Spinix_Archive::TYPE_LINK === $e['type'] ) {
					$tfit = self::fit(
						$ctx,
						$c,
						$e['stored'],
						function ( $t, $next ) use ( $ctx ) {
							return Spinix_Repair::next_ok( $ctx, $next, 0 );
						},
						false
					);
					if ( ! $tfit ) {
						$result = null;
						break;
					}
					$st['n'] += self::undone( $tfit[1], $e['stored'], $from, $to );
					$w       .= $tfit[0];
					$c += $tfit[1];
					$st['rem'] = 0;
				} else {
					$st['rem'] = Spinix_Archive::TYPE_DIR === $e['type'] ? 0 : $e['stored'];
				}
				Spinix_Env::write( $out, $w, $dst );
				$st['out'] += strlen( $w );
				$st['c']    = $c;
			}
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $in );
		Spinix_Env::close( $out );
		return $result;
	}

	/**
	 * Number of replacements undone in a piece.
	 *
	 * @param float  $damaged  Damaged length.
	 * @param float  $original Original length.
	 * @param string $from     New text.
	 * @param string $to       Original text.
	 * @return int
	 */
	private static function undone( $damaged, $original, $from, $to ) {
		$d = strlen( $from ) - strlen( $to );
		return $d ? (int) round( ( $damaged - $original ) / $d ) : 0;
	}

	/**
	 * Read bytes at an offset.
	 *
	 * @param array $ctx Context.
	 * @param float $off Offset.
	 * @param int   $len Length.
	 * @return string
	 */
	private static function peek( $ctx, $off, $len ) {
		if ( $off < 0 || $off >= $ctx['size'] || $len <= 0 ) {
			return '';
		}
		fseek( $ctx['h'], (int) $off );
		return (string) fread( $ctx['h'], (int) $len ); // phpcs:ignore
	}

	/**
	 * Parse a block header.
	 *
	 * @param string $bh 13 bytes.
	 * @return array|null
	 */
	private static function parse_bh( $bh ) {
		if ( strlen( $bh ) < Spinix_Archive::BLOCK_HDR ) {
			return null;
		}
		$p = unpack( 'Nslen/Nrlen/Ncrc', substr( $bh, 0, 12 ) );
		$b = array(
			'slen'  => Spinix_Archive::u32( $p['slen'] ),
			'rlen'  => Spinix_Archive::u32( $p['rlen'] ),
			'crc'   => Spinix_Archive::u32( $p['crc'] ),
			'flags' => ord( $bh[12] ),
		);
		if ( $b['slen'] > 2 * Spinix_Archive::BLOCK_SIZE + 4096 || $b['rlen'] > Spinix_Archive::BLOCK_SIZE || $b['flags'] > 7 ) {
			return null;
		}
		return $b;
	}

	/**
	 * Parse an entry header.
	 *
	 * @param string $hdr 32 bytes.
	 * @return array|null
	 */
	private static function parse_eh( $hdr ) {
		if ( strlen( $hdr ) < Spinix_Archive::ENTRY_LEN || Spinix_Archive::ENTRY_MAGIC !== substr( $hdr, 0, 4 ) ) {
			return null;
		}
		$plen = unpack( 'n', substr( $hdr, 6, 2 ) );
		return array(
			'type'   => $hdr[4],
			'plen'   => $plen[1],
			'raw'    => Spinix_Archive::r64( substr( $hdr, 8, 8 ) ),
			'stored' => Spinix_Archive::r64( substr( $hdr, 16, 8 ) ),
		);
	}

	/**
	 * Does a decoded block match its header (length and CRC32)?
	 *
	 * @param string $payload Stored payload.
	 * @param array  $b       Block header.
	 * @return bool
	 */
	public static function block_ok( $payload, $b ) {
		if ( $b['flags'] & self::BF_MASK ) {
			$payload = Spinix_Archive_Mask::apply( $payload );
		}
		if ( $b['flags'] & Spinix_Archive::BF_DEFLATE ) {
			$payload = @gzinflate( $payload ); // phpcs:ignore
			if ( false === $payload ) {
				return false;
			}
		}
		if ( strlen( $payload ) !== (int) $b['rlen'] ) {
			return false;
		}
		$c = crc32( $payload );
		if ( $c < 0 ) {
			$c += 4294967296;
		}
		return $c === $b['crc'];
	}

	/**
	 * Is the next thing at $off plausible: a block (when $rem > 0), an entry or the trailer?
	 *
	 * @param array $ctx Context.
	 * @param float $off Offset.
	 * @param float $rem Stored bytes left in the current entry.
	 * @return bool
	 */
	public static function next_ok( $ctx, $off, $rem ) {
		if ( $rem > 0 ) {
			return null !== self::parse_bh( self::peek( $ctx, $off, Spinix_Archive::BLOCK_HDR ) );
		}
		$tag = self::peek( $ctx, $off, 8 );
		return Spinix_Archive::TRAILER === $tag || Spinix_Archive::ENTRY_MAGIC === substr( $tag, 0, 4 );
	}

	/**
	 * After an entry's path, does the right thing follow?
	 *
	 * @param array $ctx  Context.
	 * @param array $e    Entry header.
	 * @param float $next Offset after the path.
	 * @return bool
	 */
	public static function after_path_ok( $ctx, $e, $next ) {
		if ( Spinix_Archive::TYPE_LINK === $e['type'] ) {
			return (bool) self::fit(
				$ctx,
				$next,
				$e['stored'],
				function ( $t, $n ) use ( $ctx ) {
					return Spinix_Repair::next_ok( $ctx, $n, 0 );
				},
				false
			);
		}
		if ( Spinix_Archive::TYPE_DIR === $e['type'] || 0 === (int) $e['stored'] ) {
			return self::next_ok( $ctx, $next, 0 );
		}
		$b = self::parse_bh( self::peek( $ctx, $next, Spinix_Archive::BLOCK_HDR ) );
		return $b && (float) $b['rlen'] === (float) min( $e['raw'], Spinix_Archive::BLOCK_SIZE );
	}

	/**
	 * Find how a piece of original length $len was rewritten: which occurrences of
	 * the new text inside it must be turned back so that it fits and validates.
	 *
	 * @param array    $ctx    Context.
	 * @param float    $off    Offset of the piece in the damaged file.
	 * @param int      $len    Original length.
	 * @param callable $valid  Validator ( original bytes, offset after the piece ).
	 * @param bool     $strong True when the validator is a checksum (try every combination).
	 * @return array|null [original bytes, damaged length]
	 */
	private static function fit( $ctx, $off, $len, $valid, $strong ) {
		$from = $ctx['from'];
		$to   = $ctx['to'];
		$fl   = strlen( $from );
		$d    = $fl - strlen( $to );
		$max  = 0 === $d ? 0 : 4096;
		$win   = self::peek( $ctx, $off, (int) ( $len + max( 0, $d ) * 16 + $fl ) );
		$tries = 0;
		for ( $m = 0; $m <= $max; $m++ ) {
			$seg_len = $len + $m * $d;
			if ( $seg_len < 0 ) {
				break;
			}
			if ( $seg_len > strlen( $win ) ) {
				$win = self::peek( $ctx, $off, (int) ( $seg_len * 2 + $fl ) );
				if ( $seg_len > strlen( $win ) ) {
					break;
				}
			}
			$seg = (string) substr( $win, 0, (int) $seg_len );
			$pos = array();
			$p   = 0;
			while ( false !== ( $i = strpos( $seg, $from, $p ) ) ) { // phpcs:ignore
				$pos[] = $i;
				$p     = $i + $fl;
			}
			$k = count( $pos );
			if ( 0 === $d ) {
				// Same length: try "all", then fewer (only a checksum can tell).
				for ( $mm = $k; $mm >= 0; $mm-- ) {
					foreach ( self::combos( $k, $mm, 2000 ) as $set ) {
						$cand = self::unreplace( $seg, $pos, $set, $fl, $to );
						if ( $valid( $cand, $off + $seg_len ) ) {
							return array( $cand, $seg_len );
						}
						if ( ! $strong || ++$tries > 20000 ) {
							break 2;
						}
					}
				}
				return null;
			}
			if ( $k < $m ) {
				// Each further step changes the piece by $d bytes (fewer than the length
				// of the new text), so it adds at most one occurrence: it cannot catch up.
				break;
			}
			foreach ( self::combos( $k, $m, 2000 ) as $set ) {
				$cand = self::unreplace( $seg, $pos, $set, $fl, $to );
				if ( strlen( $cand ) === (int) $len && $valid( $cand, $off + $seg_len ) ) {
					return array( $cand, $seg_len );
				}
				if ( ! $strong || ++$tries > 20000 ) {
					break;
				}
			}
		}
		return null;
	}

	/**
	 * Turn back the chosen occurrences.
	 *
	 * @param string $seg Damaged bytes.
	 * @param array  $pos Occurrence positions.
	 * @param array  $set Indexes into $pos to turn back.
	 * @param int    $fl  Length of the new text.
	 * @param string $to  Original text.
	 * @return string
	 */
	private static function unreplace( $seg, $pos, $set, $fl, $to ) {
		if ( ! $set ) {
			return $seg;
		}
		$out  = '';
		$last = 0;
		foreach ( $set as $idx ) {
			$out .= substr( $seg, $last, $pos[ $idx ] - $last ) . $to;
			$last = $pos[ $idx ] + $fl;
		}
		return $out . substr( $seg, $last );
	}

	/**
	 * Combinations of $m indexes out of $n, "all" first when $m = $n, at most $cap.
	 *
	 * @param int $n   Items.
	 * @param int $m   Chosen.
	 * @param int $cap Limit.
	 * @return array
	 */
	private static function combos( $n, $m, $cap ) {
		if ( $m > $n || $m < 0 ) {
			return array();
		}
		if ( 0 === $m ) {
			return array( array() );
		}
		$out = array();
		$c   = range( 0, $m - 1 );
		while ( count( $out ) < $cap ) {
			$out[] = $c;
			$i     = $m - 1;
			while ( $i >= 0 && $c[ $i ] === $n - $m + $i ) {
				$i--;
			}
			if ( $i < 0 ) {
				break;
			}
			$c[ $i ]++;
			for ( $j = $i + 1; $j < $m; $j++ ) {
				$c[ $j ] = $c[ $j - 1 ] + 1;
			}
		}
		return $out;
	}

	/**
	 * Check a whole backup: every entry in sequence, every unencrypted block's
	 * CRC32, and that the public summary and manifest sit where the trailer says.
	 * Resumable.
	 *
	 * @param array  $st       In/out state.
	 * @param string $path     Backup path.
	 * @param float  $deadline Deadline.
	 * @return bool|null True when intact, false when damaged, null when not finished.
	 */
	public static function check( &$st, $path, $deadline ) {
		$size = (float) filesize( $path );
		if ( $size < Spinix_Archive::HEADER_LEN + Spinix_Archive::TRAILER_LEN ) {
			return false;
		}
		$h = Spinix_Env::fopen( $path, 'rb' );
		if ( empty( $st ) ) {
			$head = (string) fread( $h, Spinix_Archive::HEADER_LEN ); // phpcs:ignore
			fseek( $h, (int) ( $size - Spinix_Archive::TRAILER_LEN ) );
			$tr = (string) fread( $h, Spinix_Archive::TRAILER_LEN ); // phpcs:ignore
			if ( Spinix_Archive::MAGIC !== substr( $head, 0, 8 ) || Spinix_Archive::TRAILER !== substr( $tr, 0, 8 ) ) {
				Spinix_Env::close( $h );
				return false;
			}
			$st = array(
				'off'  => Spinix_Archive::HEADER_LEN,
				'used' => 0,
				'man'  => Spinix_Archive::r64( substr( $tr, 8, 8 ) ),
				'pub'  => Spinix_Archive::r64( substr( $tr, 16, 8 ) ),
				'seen' => 0,
			);
		}
		$end    = $size - Spinix_Archive::TRAILER_LEN;
		$result = null;
		while ( null === $result ) {
			if ( $st['off'] === $end || (float) $st['off'] === (float) $end ) {
				$result = 2 === $st['seen'];
				break;
			}
			if ( $st['off'] > $end ) {
				$result = false;
				break;
			}
			fseek( $h, (int) $st['off'] );
			$hdr = (string) fread( $h, Spinix_Archive::ENTRY_LEN ); // phpcs:ignore
			if ( strlen( $hdr ) < Spinix_Archive::ENTRY_LEN || Spinix_Archive::ENTRY_MAGIC !== substr( $hdr, 0, 4 ) ) {
				$result = false;
				break;
			}
			$type   = $hdr[4];
			$plen   = unpack( 'n', substr( $hdr, 6, 2 ) );
			$plen   = $plen[1];
			$stored = Spinix_Archive::r64( substr( $hdr, 16, 8 ) );
			$data   = $st['off'] + Spinix_Archive::ENTRY_LEN + $plen;
			$next   = $data + $stored;
			if ( $next > $end ) {
				$result = false;
				break;
			}
			if ( 0 === $st['used'] && ( (float) $st['off'] === (float) $st['man'] || (float) $st['off'] === (float) $st['pub'] ) ) {
				$st['seen']++;
			}
			if ( Spinix_Archive::TYPE_FILE === $type || Spinix_Archive::TYPE_META === $type ) {
				fseek( $h, (int) ( $data + $st['used'] ) );
				$paused = false;
				while ( $st['used'] < $stored ) {
					$b = self::read_block( $h );
					if ( false === $b ) {
						$result = false;
						break 2;
					}
					$st['used'] += $b[1];
					if ( $st['used'] < $stored && microtime( true ) > $deadline ) {
						$paused = true;
						break;
					}
				}
				if ( $paused ) {
					break;
				}
				if ( (float) $st['used'] !== (float) $stored ) {
					$result = false;
					break;
				}
			}
			$st['used'] = 0;
			$st['off']  = $next;
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $h );
		return $result;
	}
}

/**
 * Masking helper that also works when an older Spinix_Archive class is loaded.
 */
class Spinix_Archive_Mask {

	/**
	 * Mask or unmask bytes.
	 *
	 * @param string $s Bytes.
	 * @return string
	 */
	public static function apply( $s ) {
		if ( method_exists( 'Spinix_Archive', 'mask' ) ) {
			return Spinix_Archive::mask( $s );
		}
		return $s;
	}
}
