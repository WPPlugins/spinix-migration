<?php
/**
 * Streaming, resumable ZIP writer (ZIP64 capable).
 *
 * Does not depend on the ZipArchive extension and never rewrites the archive,
 * so it can produce multi-gigabyte ZIP files across many short requests.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Zip_Writer {

	const MAX32         = 4294967295;
	const DEFLATE_LIMIT = 16777216;
	const CHUNK         = 2097152;

	/** @var array */
	private $st;
	/** @var resource */
	private $h;
	/** @var array */
	private $nocomp;

	/**
	 * Create a new zip and return state.
	 *
	 * @param string $path Path.
	 * @return array
	 */
	public static function create( $path ) {
		$h = Spinix_Env::fopen( $path, 'wb' );
		Spinix_Env::close( $h );
		$cd = Spinix_Env::fopen( $path . '.cd', 'wb' );
		Spinix_Env::close( $cd );
		return array(
			'path'    => $path,
			'pos'     => 0,
			'cdpos'   => 0,
			'count'   => 0,
			'cur'     => null,
		);
	}

	/**
	 * @param array $state State.
	 */
	public function __construct( $state ) {
		$this->st = $state;
		$this->h  = Spinix_Env::fopen( $state['path'], 'r+b' );
		ftruncate( $this->h, (int) $state['pos'] );
		fseek( $this->h, 0, SEEK_END );
		$cd = Spinix_Env::fopen( $state['path'] . '.cd', 'r+b' );
		ftruncate( $cd, (int) $state['cdpos'] );
		Spinix_Env::close( $cd );
		$this->nocomp = array_flip( Spinix_Archive::no_compress_ext() );
	}

	/** @return array */
	public function state() {
		return $this->st;
	}

	/** Close. */
	public function close() {
		if ( $this->h ) {
			Spinix_Env::close( $this->h );
			$this->h = null;
		}
	}

	/**
	 * Write data.
	 *
	 * @param string $data Data.
	 */
	private function put( $data ) {
		Spinix_Env::write( $this->h, $data, $this->st['path'] );
		$this->st['pos'] += strlen( $data );
	}

	/**
	 * DOS date/time.
	 *
	 * @param int $ts Timestamp.
	 * @return array [time, date]
	 */
	private static function dos_time( $ts ) {
		$d = getdate( $ts > 315532800 ? $ts : 315532800 );
		return array(
			( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | ( $d['seconds'] >> 1 ),
			( ( $d['year'] - 1980 ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'],
		);
	}

	/**
	 * 64-bit little endian.
	 *
	 * @param float $n Number.
	 * @return string
	 */
	private static function le64( $n ) {
		$n  = (float) $n;
		$hi = (int) floor( $n / 4294967296 );
		$lo = (int) ( $n - $hi * 4294967296 );
		return pack( 'VV', $lo, $hi );
	}

	/**
	 * Write local header and remember central-directory data.
	 *
	 * @param string $name   Name in zip.
	 * @param int    $method 0 store / 8 deflate.
	 * @param int    $crc    CRC32.
	 * @param float  $csize  Compressed size.
	 * @param float  $usize  Uncompressed size.
	 * @param int    $mtime  Mtime.
	 * @param int    $attr   Unix mode (with type bits).
	 * @return array Entry record.
	 */
	private function local_header( $name, $method, $crc, $csize, $usize, $mtime, $attr ) {
		list( $t, $d ) = self::dos_time( $mtime );
		$zip64         = ( $usize >= self::MAX32 || $csize >= self::MAX32 );
		$extra         = $zip64 ? pack( 'vv', 1, 16 ) . self::le64( $usize ) . self::le64( $csize ) : '';
		$offset        = $this->st['pos'];
		$this->put(
			pack( 'VvvvvvVVVvv', 0x04034b50, $zip64 ? 45 : 20, 0x0800, $method, $t, $d, $crc, $zip64 ? self::MAX32 : $csize, $zip64 ? self::MAX32 : $usize, strlen( $name ), strlen( $extra ) ) . $name . $extra
		);
		return array(
			'name'   => $name,
			'method' => $method,
			'crc'    => $crc,
			'csize'  => $csize,
			'usize'  => $usize,
			't'      => $t,
			'd'      => $d,
			'attr'   => $attr,
			'offset' => $offset,
		);
	}

	/**
	 * Append the central directory record for a finished entry.
	 *
	 * @param array $r Record.
	 */
	private function central( $r ) {
		$extra = '';
		$us    = $r['usize'];
		$cs    = $r['csize'];
		$off   = $r['offset'];
		if ( $us >= self::MAX32 ) {
			$extra .= self::le64( $us );
			$us     = self::MAX32;
		}
		if ( $cs >= self::MAX32 ) {
			$extra .= self::le64( $cs );
			$cs     = self::MAX32;
		}
		if ( $off >= self::MAX32 ) {
			$extra .= self::le64( $off );
			$off    = self::MAX32;
		}
		if ( '' !== $extra ) {
			$extra = pack( 'vv', 1, strlen( $extra ) ) . $extra;
		}
		$rec = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 0x031E, '' !== $extra ? 45 : 20, 0x0800, $r['method'], $r['t'], $r['d'], $r['crc'], $cs, $us, strlen( $r['name'] ), strlen( $extra ), 0, 0, 0, ( $r['attr'] << 16 ) & 0xFFFFFFFF, $off ) . $r['name'] . $extra;
		$cd  = Spinix_Env::fopen( $this->st['path'] . '.cd', 'ab' );
		Spinix_Env::write( $cd, $rec, $this->st['path'] . '.cd' );
		Spinix_Env::close( $cd );
		$this->st['cdpos'] += strlen( $rec );
		$this->st['count']++;
	}

	/**
	 * Add a directory.
	 *
	 * @param string $name  Name (trailing slash added).
	 * @param int    $mtime Mtime.
	 */
	public function add_dir( $name, $mtime = 0 ) {
		$name = rtrim( $name, '/' ) . '/';
		$r    = $this->local_header( $name, 0, 0, 0, 0, $mtime ? $mtime : time(), 040755 );
		$this->central( $r );
	}

	/**
	 * Add a string as a file.
	 *
	 * @param string $name Name.
	 * @param string $data Data.
	 */
	public function add_string( $name, $data ) {
		$z = gzdeflate( $data, 6 );
		$r = $this->local_header( $name, 8, crc32( $data ), strlen( $z ), strlen( $data ), time(), 0100644 );
		$this->put( $z );
		$this->central( $r );
	}

	/**
	 * Add (part of) a file. Returns true when finished.
	 *
	 * @param string $src      Source.
	 * @param string $name     Name in zip.
	 * @param float  $deadline Deadline.
	 * @return bool
	 * @throws Spinix_Error On failure.
	 */
	public function add_file( $src, $name, $deadline ) {
		$cur = $this->st['cur'];
		if ( ! $cur || $cur['name'] !== $name ) {
			$size  = (float) @filesize( $src ); // phpcs:ignore
			$mtime = (int) @filemtime( $src ); // phpcs:ignore
			$perms = (int) ( @fileperms( $src ) & 0777 ); // phpcs:ignore
			$ext   = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
			if ( $size <= self::DEFLATE_LIMIT ) {
				$data = Spinix_Env::read( $src );
				if ( false === $data ) {
					throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $src ) ) );
				}
				$method = 0;
				$body   = $data;
				if ( ! isset( $this->nocomp[ $ext ] ) && strlen( $data ) > 64 ) {
					$z = gzdeflate( $data, 6 );
					if ( false !== $z && strlen( $z ) < strlen( $data ) ) {
						$method = 8;
						$body   = $z;
					}
				}
				$r = $this->local_header( $name, $method, crc32( $data ), strlen( $body ), strlen( $data ), $mtime, 0100000 | $perms );
				$this->put( $body );
				$this->central( $r );
				return true;
			}
			// Large file: stored, CRC computed natively first.
			$crc = hash_file( 'crc32b', $src );
			if ( false === $crc ) {
				throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $src ) ) );
			}
			$crc = (int) hexdec( $crc );
			$r   = $this->local_header( $name, 0, $crc, $size, $size, $mtime, 0100000 | $perms );
			$cur = array(
				'name' => $name,
				'rec'  => $r,
				'done' => 0,
				'size' => $size,
				'hdr'  => $r['offset'],
			);
		}
		$in = Spinix_Env::fopen( $src, 'rb' );
		fseek( $in, (int) $cur['done'] );
		while ( $cur['done'] < $cur['size'] ) {
			$want  = (int) min( self::CHUNK, $cur['size'] - $cur['done'] );
			$chunk = fread( $in, $want ); // phpcs:ignore
			if ( false === $chunk || '' === $chunk ) {
				// File shrank while reading: pad to declared size so the zip stays valid.
				$chunk = str_repeat( "\0", $want );
			}
			$this->put( $chunk );
			$cur['done'] += strlen( $chunk );
			if ( $cur['done'] < $cur['size'] && microtime( true ) > $deadline ) {
				Spinix_Env::close( $in );
				$this->st['cur'] = $cur;
				return false;
			}
		}
		Spinix_Env::close( $in );
		$this->central( $cur['rec'] );
		$this->st['cur'] = null;
		return true;
	}

	/**
	 * Write central directory and end records.
	 */
	public function finish() {
		$cd_off  = $this->st['pos'];
		$cd_path = $this->st['path'] . '.cd';
		$cd      = Spinix_Env::fopen( $cd_path, 'rb' );
		while ( ! feof( $cd ) ) {
			$chunk = fread( $cd, self::CHUNK ); // phpcs:ignore
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$this->put( $chunk );
		}
		Spinix_Env::close( $cd );
		@unlink( $cd_path ); // phpcs:ignore
		$cd_size = $this->st['pos'] - $cd_off;
		$count   = $this->st['count'];
		$need64  = $count >= 0xFFFF || $cd_off >= self::MAX32 || $cd_size >= self::MAX32;
		if ( $need64 ) {
			$z64_off = $this->st['pos'];
			$this->put( pack( 'V', 0x06064b50 ) . self::le64( 44 ) . pack( 'vvVV', 0x031E, 45, 0, 0 ) . self::le64( $count ) . self::le64( $count ) . self::le64( $cd_size ) . self::le64( $cd_off ) );
			$this->put( pack( 'VV', 0x07064b50, 0 ) . self::le64( $z64_off ) . pack( 'V', 1 ) );
		}
		$this->put( pack( 'VvvvvVVv', 0x06054b50, 0, 0, min( $count, 0xFFFF ), min( $count, 0xFFFF ), $cd_size >= self::MAX32 ? self::MAX32 : $cd_size, $cd_off >= self::MAX32 ? self::MAX32 : $cd_off, 0 ) );
		fflush( $this->h );
	}
}
