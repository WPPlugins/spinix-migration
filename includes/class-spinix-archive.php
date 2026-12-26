<?php
/**
 * The .spinix archive format.
 *
 * Layout:
 *   [64-byte header]
 *   [entry]...            data entries (files, directories, symlinks, database)
 *   [public entry]        small unencrypted JSON summary (for listings)
 *   [manifest entry]      full JSON manifest (encrypted when a password is set)
 *   [32-byte trailer]     "SPXTRAIL" + manifest offset + public offset + entry count
 *
 * Entry  = 32-byte header + path + blocks.
 * Block  = 13-byte header (stored len, raw len, crc32, flags) + payload.
 * Payload is optionally deflated and optionally encrypted. Each block carries its
 * own CRC32, so damaged files are detected precisely.
 *
 * Format 2 (plugin 1.0.4+) also masks every path, link target and unencrypted
 * payload with a fixed byte pattern. No readable text (domain names, paths, SQL)
 * appears anywhere in the file, so a host's "change domain" search-and-replace over
 * the site's files cannot find anything to change inside a backup. Everything is streamable and
 * resumable across many short PHP requests (no ZipArchive needed).
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Archive {

	const MAGIC        = "SPINIX\x1A\x0A";
	const VERSION      = 2;
	const HEADER_LEN   = 64;
	const ENTRY_MAGIC  = 'SPXE';
	const ENTRY_LEN    = 32;
	const BLOCK_HDR    = 13;
	const TRAILER      = 'SPXTRAIL';
	const TRAILER_LEN  = 32;
	const BLOCK_SIZE   = 1048576;
	const FLAG_ENC     = 1;
	const FLAG_MASK    = 2;

	const TYPE_FILE    = 'f';
	const TYPE_DIR     = 'd';
	const TYPE_LINK    = 'l';
	const TYPE_META    = 'm';

	const BF_DEFLATE   = 1;
	const BF_ENCRYPT   = 2;
	const BF_MASK      = 4;

	/**
	 * Mask or unmask bytes (XOR with a fixed pseudo-random pattern; its own inverse).
	 * This is not encryption: it only guarantees that no readable text is stored.
	 *
	 * @param string $s Bytes.
	 * @return string
	 */
	public static function mask( $s ) {
		static $key = null;
		if ( null === $key ) {
			$seed = '';
			for ( $i = 0; $i < 2048; $i++ ) {
				$seed .= hash( 'sha256', 'spinix-mask-' . $i, true );
			}
			$key = str_repeat( $seed, (int) ( self::BLOCK_SIZE / 65536 ) + 2 );
		}
		$len = strlen( $s );
		if ( $len <= strlen( $key ) ) {
			return $s ^ substr( $key, 0, $len );
		}
		$out = '';
		for ( $i = 0; $i < $len; $i += strlen( $key ) ) {
			$part = substr( $s, $i, strlen( $key ) );
			$out .= $part ^ substr( $key, 0, strlen( $part ) );
		}
		return $out;
	}

	/**
	 * Pack an unsigned 64-bit number (works on 32-bit PHP too).
	 *
	 * @param float|int $n Number.
	 * @return string
	 */
	public static function u64( $n ) {
		$n  = (float) $n;
		$hi = (int) floor( $n / 4294967296 );
		$lo = (int) ( $n - $hi * 4294967296 );
		return pack( 'NN', $hi, $lo );
	}

	/**
	 * Unpack an unsigned 64-bit number.
	 *
	 * @param string $s 8 bytes.
	 * @return float|int
	 */
	public static function r64( $s ) {
		$p = unpack( 'Nhi/Nlo', $s );
		$hi = $p['hi'] < 0 ? $p['hi'] + 4294967296 : $p['hi'];
		$lo = $p['lo'] < 0 ? $p['lo'] + 4294967296 : $p['lo'];
		$v  = $hi * 4294967296 + $lo;
		return ( $v <= PHP_INT_MAX ) ? (int) $v : $v;
	}

	/**
	 * Unsigned 32-bit from unpack.
	 *
	 * @param int $v Value.
	 * @return int|float
	 */
	public static function u32( $v ) {
		return $v < 0 ? $v + 4294967296 : $v;
	}

	/**
	 * Extensions that are already compressed (store as-is: faster, same size).
	 *
	 * @return array
	 */
	public static function no_compress_ext() {
		return array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'm4v', 'mov', 'avi', 'mkv', 'webm', 'wmv', 'flv', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'opus', 'flac', 'wav', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'zst', 'br', 'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'jar', 'apk', 'spinix', 'wpress', 'dmg', 'iso', 'ico' );
	}
}

/**
 * Writes .spinix archives in resumable steps.
 */
class Spinix_Archive_Writer {

	/** @var array */
	private $st;
	/** @var resource */
	private $h;
	/** @var Spinix_Crypto|null */
	private $crypto = null;
	/** @var int */
	private $level;
	/** @var array */
	private $nocomp;

	/**
	 * Create a new archive file and return its initial state.
	 *
	 * @param string      $path     Path.
	 * @param string|null $password Password or null.
	 * @return array State.
	 * @throws Spinix_Error On failure.
	 */
	public static function create( $path, $password = null ) {
		$flags  = 0;
		$cipher = 0;
		$salt   = random_bytes( 16 );
		$check  = str_repeat( "\0", 32 );
		if ( null !== $password && '' !== $password ) {
			$cipher = Spinix_Crypto::best_cipher();
			if ( ! $cipher ) {
				throw Spinix_Error::make( 'php_extension_missing', array( 'ext' => esc_html( 'openssl' ) ) );
			}
			$crypto = new Spinix_Crypto( $password, $salt, $cipher );
			$check  = $crypto->key_check();
			$flags |= Spinix_Archive::FLAG_ENC;
		}
		$header = Spinix_Archive::MAGIC . pack( 'nnC', Spinix_Archive::VERSION, $flags, $cipher ) . "\0\0\0" . $salt . $check;
		$h      = Spinix_Env::fopen( $path, 'wb' );
		Spinix_Env::write( $h, $header, $path );
		Spinix_Env::close( $h );
		return array(
			'path'    => $path,
			'pos'     => Spinix_Archive::HEADER_LEN,
			'count'   => 0,
			'cur'     => null,
			'enc'     => $flags & Spinix_Archive::FLAG_ENC ? 1 : 0,
			'salt'    => bin2hex( $salt ),
			'cipher'  => $cipher,
			'raw'     => 0,
		);
	}

	/**
	 * Open an archive being written.
	 *
	 * @param array       $state    State from create()/state().
	 * @param string|null $password Password.
	 * @throws Spinix_Error On failure.
	 */
	public function __construct( $state, $password = null ) {
		$this->st = $state;
		$this->h  = Spinix_Env::fopen( $state['path'], 'r+b' );
		// Drop anything written after the last committed position (crash safety).
		ftruncate( $this->h, (int) $state['pos'] );
		fseek( $this->h, 0, SEEK_END );
		if ( ! empty( $state['enc'] ) ) {
			$this->crypto = new Spinix_Crypto( (string) $password, hex2bin( $state['salt'] ), $state['cipher'] );
		}
		$this->level  = (int) apply_filters( 'spinix_compression_level', 3 );
		$this->nocomp = array_flip( Spinix_Archive::no_compress_ext() );
	}

	/**
	 * Current state (persist between requests).
	 *
	 * @return array
	 */
	public function state() {
		return $this->st;
	}

	/**
	 * Close handle.
	 */
	public function close() {
		if ( $this->h ) {
			fflush( $this->h );
			Spinix_Env::close( $this->h );
			$this->h = null;
		}
	}

	/**
	 * Write raw bytes and advance the committed position.
	 *
	 * @param string $data Data.
	 */
	private function put( $data ) {
		Spinix_Env::write( $this->h, $data, $this->st['path'] );
		$this->st['pos'] += strlen( $data );
	}

	/**
	 * Build an entry header.
	 *
	 * @param string $type   Type.
	 * @param int    $flags  Flags.
	 * @param string $rel    Path in archive.
	 * @param float  $raw    Raw size.
	 * @param float  $stored Stored size.
	 * @param int    $mtime  Mtime.
	 * @param int    $perms  Perms.
	 * @return string
	 */
	private function entry_header( $type, $flags, $rel, $raw, $stored, $mtime, $perms ) {
		$flags |= Spinix_Archive::FLAG_MASK;
		return Spinix_Archive::ENTRY_MAGIC . $type . chr( $flags ) . pack( 'n', strlen( $rel ) ) . Spinix_Archive::u64( $raw ) . Spinix_Archive::u64( $stored ) . pack( 'NN', (int) $mtime, (int) $perms ) . Spinix_Archive::mask( $rel );
	}

	/**
	 * Encode one block.
	 *
	 * @param string $raw      Raw data.
	 * @param bool   $compress Try to compress.
	 * @param bool   $encrypt  Encrypt.
	 * @return string
	 */
	private function block( $raw, $compress, $encrypt ) {
		$flags   = 0;
		$payload = $raw;
		if ( $compress && strlen( $raw ) > 256 ) {
			$z = gzdeflate( $raw, $this->level );
			if ( false !== $z && strlen( $z ) < strlen( $raw ) * 0.95 ) {
				$payload = $z;
				$flags  |= Spinix_Archive::BF_DEFLATE;
			}
		}
		if ( $encrypt && $this->crypto ) {
			$payload = $this->crypto->encrypt( $payload );
			$flags  |= Spinix_Archive::BF_ENCRYPT;
		} else {
			$payload = Spinix_Archive::mask( $payload );
			$flags  |= Spinix_Archive::BF_MASK;
		}
		return pack( 'NNN', strlen( $payload ), strlen( $raw ), crc32( $raw ) ) . chr( $flags ) . $payload;
	}

	/**
	 * Append a complete, already-encoded entry copied from another archive
	 * (used to merge incremental backups without recompressing).
	 *
	 * @param string $bytes    Entry header + path + blocks (or a piece of them).
	 * @param float  $raw_len  Uncompressed size.
	 * @param bool   $complete False while more pieces of the same entry follow.
	 */
	public function append_raw( $bytes, $raw_len = 0, $complete = true ) {
		$this->put( $bytes );
		if ( $complete ) {
			$this->st['count']++;
			$this->st['raw'] += $raw_len;
		}
	}

	/**
	 * Add a directory entry.
	 *
	 * @param string $rel   Path.
	 * @param int    $mtime Mtime.
	 * @param int    $perms Perms.
	 */
	public function add_dir( $rel, $mtime = 0, $perms = 0755 ) {
		$this->put( $this->entry_header( Spinix_Archive::TYPE_DIR, 0, $rel, 0, 0, $mtime, $perms ) );
		$this->st['count']++;
	}

	/**
	 * Add a symlink entry.
	 *
	 * @param string $rel    Path.
	 * @param string $target Link target.
	 */
	public function add_link( $rel, $target ) {
		$this->put( $this->entry_header( Spinix_Archive::TYPE_LINK, 0, $rel, strlen( $target ), strlen( $target ), 0, 0777 ) . Spinix_Archive::mask( $target ) );
		$this->st['count']++;
	}

	/**
	 * Add an in-memory string as a file entry.
	 *
	 * @param string $rel     Path.
	 * @param string $data    Data.
	 * @param string $type    Entry type.
	 * @param bool   $encrypt Encrypt if archive is encrypted.
	 * @return float Offset of the entry.
	 */
	public function add_string( $rel, $data, $type = Spinix_Archive::TYPE_FILE, $encrypt = true ) {
		$off     = $this->st['pos'];
		$enc     = $encrypt && $this->crypto;
		$blocks  = '';
		$len     = strlen( $data );
		for ( $i = 0; $i < $len || 0 === $i; $i += Spinix_Archive::BLOCK_SIZE ) {
			$blocks .= $this->block( (string) substr( $data, $i, Spinix_Archive::BLOCK_SIZE ), true, $enc );
			if ( 0 === $len ) {
				break;
			}
		}
		$this->put( $this->entry_header( $type, $enc ? Spinix_Archive::FLAG_ENC : 0, $rel, $len, strlen( $blocks ), time(), 0644 ) . $blocks );
		$this->st['count']++;
		$this->st['raw'] += $len;
		return $off;
	}

	/**
	 * Add (part of) a file. Returns true when the file is complete, false when the
	 * deadline was reached and the call must be repeated in a later request.
	 *
	 * @param string $src      Source path.
	 * @param string $rel      Path in archive.
	 * @param float  $deadline Deadline.
	 * @return bool
	 * @throws Spinix_Error On read/write failure.
	 */
	public function add_file( $src, $rel, $deadline ) {
		$cur = $this->st['cur'];
		if ( ! $cur || $cur['rel'] !== $rel ) {
			$ext      = strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) );
			$compress = ! isset( $this->nocomp[ $ext ] );
			$size     = (float) @filesize( $src ); // phpcs:ignore
			$mtime    = (int) @filemtime( $src ); // phpcs:ignore
			$perms    = (int) ( @fileperms( $src ) & 0777 ); // phpcs:ignore
			$enc      = (bool) $this->crypto;

			// Small file: read, encode and write in one go (fast path).
			if ( $size <= Spinix_Archive::BLOCK_SIZE ) {
				$data = Spinix_Env::read( $src );
				if ( false === $data ) {
					throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $src ) ) );
				}
				$blocks = $this->block( $data, $compress, $enc );
				$this->put( $this->entry_header( Spinix_Archive::TYPE_FILE, $enc ? Spinix_Archive::FLAG_ENC : 0, $rel, strlen( $data ), strlen( $blocks ), $mtime, $perms ) . $blocks );
				$this->st['count']++;
				$this->st['raw'] += strlen( $data );
				return true;
			}
			$cur = array(
				'rel'      => $rel,
				'hdr'      => $this->st['pos'],
				'done'     => 0,
				'stored'   => 0,
				'compress' => $compress,
				'mtime'    => $mtime,
				'perms'    => $perms,
			);
			$this->put( $this->entry_header( Spinix_Archive::TYPE_FILE, $enc ? Spinix_Archive::FLAG_ENC : 0, $rel, 0, 0, $mtime, $perms ) );
			$this->st['cur'] = $cur;
		}

		$in = Spinix_Env::fopen( $src, 'rb' );
		if ( $cur['done'] > 0 ) {
			fseek( $in, (int) $cur['done'] );
		}
		$finished = false;
		while ( true ) {
			$raw = fread( $in, Spinix_Archive::BLOCK_SIZE ); // phpcs:ignore
			if ( false === $raw ) {
				Spinix_Env::close( $in );
				throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $src ) ) );
			}
			if ( '' === $raw ) {
				$finished = true;
				break;
			}
			$b = $this->block( $raw, $cur['compress'], (bool) $this->crypto );
			$this->put( $b );
			$cur['done']   += strlen( $raw );
			$cur['stored'] += strlen( $b );
			$this->st['raw'] += strlen( $raw );
			if ( strlen( $raw ) < Spinix_Archive::BLOCK_SIZE && feof( $in ) ) {
				$finished = true;
				break;
			}
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $in );
		$this->st['cur'] = $cur;
		if ( ! $finished ) {
			return false;
		}
		// Patch sizes into the entry header.
		fseek( $this->h, (int) $cur['hdr'] + 8 );
		Spinix_Env::write( $this->h, Spinix_Archive::u64( $cur['done'] ) . Spinix_Archive::u64( $cur['stored'] ), $this->st['path'] );
		fseek( $this->h, 0, SEEK_END );
		$this->st['cur'] = null;
		$this->st['count']++;
		return true;
	}

	/**
	 * Bytes of the current partially-written file (for progress).
	 *
	 * @return float
	 */
	public function current_done() {
		return $this->st['cur'] ? (float) $this->st['cur']['done'] : 0.0;
	}

	/**
	 * Abort the partial file currently in progress (e.g. source vanished).
	 */
	public function abort_current() {
		if ( $this->st['cur'] ) {
			$this->st['pos'] = $this->st['cur']['hdr'];
			ftruncate( $this->h, (int) $this->st['pos'] );
			fseek( $this->h, 0, SEEK_END );
			$this->st['raw'] -= $this->st['cur']['done'];
			$this->st['cur']  = null;
		}
	}

	/**
	 * Write public info, manifest and trailer. Archive is complete afterwards.
	 *
	 * @param array $manifest Manifest.
	 * @param array $public   Public info.
	 */
	public function finish( $manifest, $public ) {
		$public['encrypted'] = (bool) $this->crypto;
		$pub_off             = $this->add_string( 'spinix/public.json', wp_json_encode( $public ), Spinix_Archive::TYPE_META, false );
		$man_off             = $this->add_string( 'spinix/manifest.json', wp_json_encode( $manifest ), Spinix_Archive::TYPE_META, true );
		$this->put( Spinix_Archive::TRAILER . Spinix_Archive::u64( $man_off ) . Spinix_Archive::u64( $pub_off ) . Spinix_Archive::u64( $this->st['count'] ) );
		fflush( $this->h );
	}
}

/**
 * Reads .spinix archives.
 */
class Spinix_Archive_Reader {

	/** @var string */
	private $path;
	/** @var resource */
	private $h;
	/** @var float */
	private $size;
	/** @var int */
	private $flags;
	/** @var int */
	private $cipher;
	/** @var string */
	private $salt;
	/** @var string */
	private $check;
	/** @var float */
	private $man_off;
	/** @var float */
	private $pub_off;
	/** @var float */
	public $count;
	/** @var Spinix_Crypto|null */
	private $crypto = null;

	/**
	 * @param string $path Path.
	 * @throws Spinix_Error When the file is not a valid/complete archive.
	 */
	public function __construct( $path ) {
		$this->path = $path;
		$this->h    = Spinix_Env::fopen( $path, 'rb' );
		$this->size = (float) filesize( $path );
		$file       = basename( $path );
		$head       = fread( $this->h, Spinix_Archive::HEADER_LEN ); // phpcs:ignore
		if ( strlen( (string) $head ) < Spinix_Archive::HEADER_LEN || substr( $head, 0, 6 ) !== 'SPINIX' ) {
			$this->close();
			throw Spinix_Error::make( 'archive_invalid', array( 'file' => esc_html( $file ) ) );
		}
		if ( substr( $head, 0, 8 ) !== Spinix_Archive::MAGIC ) {
			// Line endings were changed: the file was transferred in FTP ASCII mode.
			$this->close();
			throw Spinix_Error::make( 'archive_invalid', array( 'file' => esc_html( $file ) ), esc_html( 'Header line endings changed (FTP ASCII mode transfer).' ) );
		}
		$p = unpack( 'nver/nflags/Ccipher', substr( $head, 8, 5 ) );
		if ( $p['ver'] > Spinix_Archive::VERSION ) {
			$this->close();
			throw Spinix_Error::make( 'archive_newer' );
		}
		$this->flags  = $p['flags'];
		$this->cipher = $p['cipher'];
		$this->salt   = substr( $head, 16, 16 );
		$this->check  = substr( $head, 32, 32 );
		if ( $this->size < Spinix_Archive::HEADER_LEN + Spinix_Archive::TRAILER_LEN ) {
			$this->close();
			throw Spinix_Error::make( 'archive_incomplete', array( 'file' => esc_html( $file ) ) );
		}
		fseek( $this->h, (int) ( $this->size - Spinix_Archive::TRAILER_LEN ) );
		$tr = fread( $this->h, Spinix_Archive::TRAILER_LEN ); // phpcs:ignore
		if ( substr( (string) $tr, 0, 8 ) !== Spinix_Archive::TRAILER ) {
			$this->close();
			throw Spinix_Error::make( 'archive_incomplete', array( 'file' => esc_html( $file ) ) );
		}
		$this->man_off = Spinix_Archive::r64( substr( $tr, 8, 8 ) );
		$this->pub_off = Spinix_Archive::r64( substr( $tr, 16, 8 ) );
		$this->count   = Spinix_Archive::r64( substr( $tr, 24, 8 ) );
		if ( $this->man_off >= $this->size || $this->pub_off >= $this->size ) {
			$this->close();
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( $file ), 'where' => esc_html( 'trailer' ) ) );
		}
	}

	/** Close. */
	public function close() {
		if ( $this->h ) {
			Spinix_Env::close( $this->h );
			$this->h = null;
		}
	}

	/** @return bool */
	public function encrypted() {
		return (bool) ( $this->flags & Spinix_Archive::FLAG_ENC );
	}

	/** @return float */
	public function size() {
		return $this->size;
	}

	/**
	 * Unlock an encrypted archive.
	 *
	 * @param string $password Password.
	 * @throws Spinix_Error On wrong password.
	 */
	public function unlock( $password ) {
		if ( ! $this->encrypted() ) {
			return;
		}
		if ( null === $password || '' === $password ) {
			throw Spinix_Error::make( 'archive_password' );
		}
		$crypto = new Spinix_Crypto( $password, $this->salt, $this->cipher );
		if ( ! hash_equals( $this->check, $crypto->key_check() ) ) {
			throw Spinix_Error::make( 'archive_password' );
		}
		$this->crypto = $crypto;
	}

	/**
	 * Offset where data entries end.
	 *
	 * @return float
	 */
	public function data_end() {
		return min( $this->pub_off, $this->man_off );
	}

	/**
	 * Read an entry header at an offset.
	 *
	 * @param float $off Offset.
	 * @return array
	 * @throws Spinix_Error On corruption.
	 */
	public function entry_at( $off ) {
		fseek( $this->h, (int) $off );
		$hdr = fread( $this->h, Spinix_Archive::ENTRY_LEN ); // phpcs:ignore
		if ( strlen( (string) $hdr ) < Spinix_Archive::ENTRY_LEN || substr( $hdr, 0, 4 ) !== Spinix_Archive::ENTRY_MAGIC ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( 'entry at byte ' . $off ) ) );
		}
		$plen = unpack( 'n', substr( $hdr, 6, 2 ) );
		$plen = $plen[1];
		$path = $plen ? (string) fread( $this->h, $plen ) : ''; // phpcs:ignore
		if ( ord( $hdr[5] ) & Spinix_Archive::FLAG_MASK ) {
			$path = Spinix_Archive::mask( $path );
		}
		$mp   = unpack( 'Nmtime/Nperms', substr( $hdr, 24, 8 ) );
		$e    = array(
			'off'    => $off,
			'type'   => $hdr[4],
			'flags'  => ord( $hdr[5] ),
			'path'   => $path,
			'raw'    => Spinix_Archive::r64( substr( $hdr, 8, 8 ) ),
			'stored' => Spinix_Archive::r64( substr( $hdr, 16, 8 ) ),
			'mtime'  => Spinix_Archive::u32( $mp['mtime'] ),
			'perms'  => Spinix_Archive::u32( $mp['perms'] ) & 0777,
		);
		$e['data'] = $off + Spinix_Archive::ENTRY_LEN + $plen;
		$e['next'] = $e['data'] + $e['stored'];
		if ( $e['next'] > $this->size ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $path ) ) );
		}
		return $e;
	}

	/**
	 * Decode one block at the current handle position.
	 *
	 * @param array $e Entry (for error messages).
	 * @return array [raw string, total bytes consumed]
	 * @throws Spinix_Error On corruption / wrong password.
	 */
	private function read_block( $e ) {
		$bh = fread( $this->h, Spinix_Archive::BLOCK_HDR ); // phpcs:ignore
		if ( strlen( (string) $bh ) < Spinix_Archive::BLOCK_HDR ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] ) ) );
		}
		$p     = unpack( 'Nslen/Nrlen/Ncrc', substr( $bh, 0, 12 ) );
		$slen  = Spinix_Archive::u32( $p['slen'] );
		$rlen  = Spinix_Archive::u32( $p['rlen'] );
		$crc   = Spinix_Archive::u32( $p['crc'] );
		$flags = ord( $bh[12] );
		if ( $slen > 64 * 1048576 || $rlen > 64 * 1048576 ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] ) ) );
		}
		$payload = '';
		while ( strlen( $payload ) < $slen ) {
			$chunk = fread( $this->h, $slen - strlen( $payload ) ); // phpcs:ignore
			if ( false === $chunk || '' === $chunk ) {
				throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] ) ) );
			}
			$payload .= $chunk;
		}
		if ( $flags & Spinix_Archive::BF_MASK ) {
			$payload = Spinix_Archive::mask( $payload );
		}
		if ( $flags & Spinix_Archive::BF_ENCRYPT ) {
			if ( ! $this->crypto ) {
				throw Spinix_Error::make( 'archive_password' );
			}
			$payload = $this->crypto->decrypt( $payload );
			if ( false === $payload ) {
				throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] . ' (decryption)' ) ) );
			}
		}
		if ( $flags & Spinix_Archive::BF_DEFLATE ) {
			$payload = @gzinflate( $payload ); // phpcs:ignore
			if ( false === $payload ) {
				throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] . ' (decompression)' ) ) );
			}
		}
		$c = crc32( $payload );
		if ( $c < 0 ) {
			$c += 4294967296;
		}
		if ( strlen( $payload ) !== $rlen || $c !== $crc ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( $e['path'] ) ) );
		}
		return array( $payload, Spinix_Archive::BLOCK_HDR + $slen );
	}

	/**
	 * Read a whole (small) entry into memory.
	 *
	 * @param array $e Entry.
	 * @return string
	 */
	public function read_string( $e ) {
		if ( Spinix_Archive::TYPE_LINK === $e['type'] ) {
			fseek( $this->h, (int) $e['data'] );
			$t = (string) fread( $this->h, (int) $e['stored'] ); // phpcs:ignore
			return ( $e['flags'] & Spinix_Archive::FLAG_MASK ) ? Spinix_Archive::mask( $t ) : $t;
		}
		fseek( $this->h, (int) $e['data'] );
		$out  = '';
		$used = 0;
		while ( $used < $e['stored'] ) {
			list( $raw, $n ) = $this->read_block( $e );
			$out  .= $raw;
			$used += $n;
		}
		return $out;
	}

	/**
	 * Raw bytes of an entry (header to end), in pieces for large entries.
	 *
	 * @param array $e      Entry.
	 * @param float $offset Offset within the entry.
	 * @param int   $length Max bytes.
	 * @return string
	 */
	public function read_raw( $e, $offset, $length ) {
		$total = $e['next'] - $e['off'];
		if ( $offset >= $total ) {
			return '';
		}
		fseek( $this->h, (int) ( $e['off'] + $offset ) );
		return (string) fread( $this->h, (int) min( $length, $total - $offset ) ); // phpcs:ignore
	}

	/**
	 * Is the archive unlocked / readable without a password?
	 *
	 * @return bool
	 */
	public function unlocked() {
		return ! $this->encrypted() || null !== $this->crypto;
	}

	/**
	 * Public (unencrypted) summary.
	 *
	 * @return array|null
	 */
	public function public_info() {
		$e    = $this->entry_at( $this->pub_off );
		$data = json_decode( $this->read_string( $e ), true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Full manifest (requires unlock() when encrypted).
	 *
	 * @return array
	 * @throws Spinix_Error On problems.
	 */
	public function manifest() {
		$e    = $this->entry_at( $this->man_off );
		$data = json_decode( $this->read_string( $e ), true );
		if ( ! is_array( $data ) ) {
			throw Spinix_Error::make( 'archive_corrupt', array( 'file' => esc_html( basename( $this->path ) ), 'where' => esc_html( 'manifest' ) ) );
		}
		return $data;
	}

	/**
	 * Extract (part of) a file entry to $dest. Resumable via $st.
	 *
	 * @param array  $e        Entry.
	 * @param string $dest     Destination path.
	 * @param array  $st       In/out state: used (stored bytes consumed), out (raw bytes written).
	 * @param float  $deadline Deadline.
	 * @return bool True when complete.
	 * @throws Spinix_Error On failure.
	 */
	public function extract_to( $e, $dest, &$st, $deadline ) {
		if ( empty( $st ) ) {
			$st = array(
				'used' => 0,
				'out'  => 0,
			);
		}
		$out = Spinix_Env::fopen( $dest, $st['out'] > 0 ? 'r+b' : 'wb' );
		if ( $st['out'] > 0 ) {
			ftruncate( $out, (int) $st['out'] );
			fseek( $out, (int) $st['out'] );
		}
		fseek( $this->h, (int) ( $e['data'] + $st['used'] ) );
		while ( $st['used'] < $e['stored'] ) {
			list( $raw, $n ) = $this->read_block( $e );
			Spinix_Env::write( $out, $raw, $dest );
			$st['used'] += $n;
			$st['out']  += strlen( $raw );
			if ( $st['used'] < $e['stored'] && microtime( true ) > $deadline ) {
				Spinix_Env::close( $out );
				return false;
			}
		}
		Spinix_Env::close( $out );
		return true;
	}

	/**
	 * Verify (part of) an entry without writing. Resumable via $used.
	 *
	 * @param array $e        Entry.
	 * @param float $used     In/out: stored bytes consumed.
	 * @param float $deadline Deadline.
	 * @return bool True when complete.
	 */
	public function verify_entry( $e, &$used, $deadline ) {
		if ( Spinix_Archive::TYPE_FILE !== $e['type'] && Spinix_Archive::TYPE_META !== $e['type'] ) {
			return true;
		}
		fseek( $this->h, (int) ( $e['data'] + $used ) );
		while ( $used < $e['stored'] ) {
			list( , $n ) = $this->read_block( $e );
			$used       += $n;
			if ( $used < $e['stored'] && microtime( true ) > $deadline ) {
				return false;
			}
		}
		return true;
	}
}
