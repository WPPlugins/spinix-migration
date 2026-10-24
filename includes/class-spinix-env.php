<?php
/**
 * Environment and filesystem helpers.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Env {

	/** Default number of seconds of work per request. */
	const DEFAULT_BUDGET = 20;

	/**
	 * Prepare PHP for a long-running step.
	 */
	public static function prepare_request() {
		if ( function_exists( 'ignore_user_abort' ) && ! self::is_disabled( 'ignore_user_abort' ) ) {
			@ignore_user_abort( true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}
		if ( function_exists( 'set_time_limit' ) && ! self::is_disabled( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		if ( function_exists( 'session_write_close' ) && PHP_SESSION_ACTIVE === session_status() ) {
			session_write_close();
		}
	}

	/**
	 * Seconds of work a single request may do safely.
	 *
	 * @return float
	 */
	public static function budget() {
		$limit = (int) ini_get( 'max_execution_time' );
		$cap   = (float) apply_filters( 'spinix_step_budget', self::DEFAULT_BUDGET );
		if ( $limit <= 0 ) {
			return $cap;
		}
		// If we could not raise the limit, stay well below it.
		return max( 3.0, min( $cap, $limit * 0.5 ) );
	}

	/**
	 * Deadline (microtime) for the current request.
	 *
	 * @param float|null $seconds Override.
	 * @return float
	 */
	public static function deadline( $seconds = null ) {
		if ( null === $seconds ) {
			$seconds = self::budget();
		}
		return microtime( true ) + (float) $seconds;
	}

	/**
	 * Is a PHP function disabled?
	 *
	 * @param string $fn Function name.
	 * @return bool
	 */
	public static function is_disabled( $fn ) {
		$disabled = array_map( 'trim', explode( ',', strtolower( (string) ini_get( 'disable_functions' ) ) ) );
		return in_array( strtolower( $fn ), $disabled, true );
	}

	/**
	 * Memory limit in bytes (-1 = unlimited).
	 *
	 * @return int
	 */
	public static function memory_limit() {
		$v = trim( (string) ini_get( 'memory_limit' ) );
		if ( '' === $v || '-1' === $v ) {
			return -1;
		}
		return self::to_bytes( $v );
	}

	/**
	 * Is memory getting tight?
	 *
	 * @return bool
	 */
	public static function memory_tight() {
		$limit = self::memory_limit();
		if ( $limit <= 0 ) {
			return false;
		}
		return memory_get_usage( true ) > $limit * 0.7;
	}

	/**
	 * Convert php.ini shorthand to bytes.
	 *
	 * @param string $v Value.
	 * @return int
	 */
	public static function to_bytes( $v ) {
		$v    = trim( (string) $v );
		$unit = strtolower( substr( $v, -1 ) );
		$num  = (float) $v;
		switch ( $unit ) {
			case 'g':
				$num *= 1024;
				// Fall through.
			case 'm':
				$num *= 1024;
				// Fall through.
			case 'k':
				$num *= 1024;
		}
		return (int) $num;
	}

	/**
	 * Free disk space in bytes or null if unknown.
	 *
	 * @param string $dir Directory.
	 * @return float|null
	 */
	public static function free_space( $dir ) {
		if ( ! function_exists( 'disk_free_space' ) || self::is_disabled( 'disk_free_space' ) ) {
			return null;
		}
		$free = @disk_free_space( $dir ); // phpcs:ignore
		return false === $free ? null : (float) $free;
	}

	/**
	 * Require a minimum of free space.
	 *
	 * @param string $dir    Directory.
	 * @param float  $needed Bytes.
	 * @throws Spinix_Error When not enough space.
	 */
	public static function require_space( $dir, $needed ) {
		$free = self::free_space( $dir );
		if ( null !== $free && $free < $needed ) {
			throw Spinix_Error::make(
				'disk_space_low',
				array(
					'needed' => esc_html( size_format( $needed, 1 ) ),
					'free'   => esc_html( size_format( $free, 1 ) ),
				)
			);
		}
	}

	/**
	 * Create a directory (recursive) or throw a plain-English error.
	 *
	 * @param string $dir Directory.
	 * @throws Spinix_Error On failure.
	 */
	public static function mkdir( $dir ) {
		if ( is_dir( $dir ) ) {
			return;
		}
		if ( ! @mkdir( $dir, 0755, true ) && ! is_dir( $dir ) ) { // phpcs:ignore
			$e      = error_get_last();
			$parent = dirname( $dir );
			while ( ! is_dir( $parent ) && dirname( $parent ) !== $parent ) {
				$parent = dirname( $parent );
			}
			if ( is_dir( $parent ) && ! wp_is_writable( $parent ) ) {
				throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $parent ) ), esc_html( $e ? $e['message'] : '' ) );
			}
			throw Spinix_Error::make( 'dir_create_failed', array( 'path' => esc_html( $dir ) ), esc_html( $e ? $e['message'] : '' ) );
		}
	}

	/**
	 * WordPress Filesystem API object (direct method) for reading local files.
	 *
	 * Spinix only reads files that are on this server (backups, job state, the
	 * site's own files). The direct method is used on purpose: backups and restores
	 * run in background requests where FTP credentials cannot be asked for.
	 *
	 * @return WP_Filesystem_Direct
	 */
	public static function fs() {
		static $fs = null;
		if ( null === $fs ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
			$fs = new WP_Filesystem_Direct( null );
		}
		return $fs;
	}

	/**
	 * Read a local file.
	 *
	 * @param string $path Absolute path of a local file.
	 * @return string|false Contents, or false when the file cannot be read.
	 */
	public static function read( $path ) {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return false;
		}
		return self::fs()->get_contents( $path );
	}

	/**
	 * Read a local JSON file.
	 *
	 * @param string $path Absolute path of a local file.
	 * @return array|null Decoded array, or null when missing or invalid.
	 */
	public static function read_json( $path ) {
		$c = self::read( $path );
		if ( false === $c ) {
			return null;
		}
		$d = json_decode( $c, true );
		return is_array( $d ) ? $d : null;
	}

	/**
	 * Open a file or throw.
	 *
	 * @param string $path Path.
	 * @param string $mode Mode.
	 * @return resource
	 * @throws Spinix_Error On failure.
	 */
	public static function fopen( $path, $mode ) {
		$h = @fopen( $path, $mode ); // phpcs:ignore
		if ( ! $h ) {
			$e   = error_get_last();
			$msg = $e ? $e['message'] : '';
			if ( 'r' === $mode[0] ) {
				if ( ! file_exists( $path ) ) {
					throw Spinix_Error::make( 'not_found', array( 'file' => esc_html( $path ) ), esc_html( $msg ) );
				}
				throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $path ) ), esc_html( $msg ) );
			}
			$dir = dirname( $path );
			if ( ! wp_is_writable( $dir ) ) {
				throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $dir ) ), esc_html( $msg ) );
			}
			throw Spinix_Error::make( 'file_write_failed', array( 'path' => esc_html( $path ) ), esc_html( $msg ) );
		}
		return $h;
	}

	/**
	 * fwrite that detects short writes (disk full).
	 *
	 * @param resource $h    Handle.
	 * @param string   $data Data.
	 * @param string   $path Path for error message.
	 * @throws Spinix_Error On failure.
	 */
	public static function write( $h, $data, $path ) {
		$len = strlen( $data );
		if ( 0 === $len ) {
			return;
		}
		$written = @fwrite( $h, $data ); // phpcs:ignore
		if ( false === $written || $written < $len ) {
			$e    = error_get_last();
			$free = self::free_space( dirname( $path ) );
			if ( null !== $free && $free < 4 * 1048576 ) {
				throw Spinix_Error::make( 'disk_full', array( 'path' => esc_html( dirname( $path ) ) ), esc_html( $e ? $e['message'] : '' ) );
			}
			throw Spinix_Error::make( 'file_write_failed', array( 'path' => esc_html( $path ) ), esc_html( $e ? $e['message'] : '' ) );
		}
	}

	/**
	 * Atomically write a file.
	 *
	 * @param string $path Path.
	 * @param string $data Data.
	 * @throws Spinix_Error On failure.
	 */
	public static function put( $path, $data ) {
		$tmp = $path . '.tmp' . wp_rand( 1000, 9999 );
		$h   = self::fopen( $tmp, 'wb' );
		self::write( $h, $data, $path );
		Spinix_Env::close( $h );
		if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore
			// Windows cannot rename over an existing file.
			@unlink( $path ); // phpcs:ignore
			if ( ! @rename( $tmp, $path ) ) { // phpcs:ignore
				@unlink( $tmp ); // phpcs:ignore
				throw Spinix_Error::make( 'file_write_failed', array( 'path' => esc_html( $path ) ) );
			}
		}
	}

	/**
	 * Move a file, falling back to copy+delete across filesystems.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @throws Spinix_Error On failure.
	 */
	public static function move( $from, $to ) {
		if ( @rename( $from, $to ) ) { // phpcs:ignore
			return;
		}
		$e = error_get_last();
		if ( is_link( $from ) ) {
			$target = readlink( $from );
			if ( @symlink( $target, $to ) ) { // phpcs:ignore
				@unlink( $from ); // phpcs:ignore
				return;
			}
		} elseif ( is_file( $from ) && @copy( $from, $to ) ) { // phpcs:ignore
			@unlink( $from ); // phpcs:ignore
			return;
		}
		$dir = dirname( $to );
		if ( is_dir( $dir ) && ! wp_is_writable( $dir ) ) {
			throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $dir ) ), esc_html( $e ? $e['message'] : '' ) );
		}
		throw Spinix_Error::make(
			'rename_failed',
			array(
				'from' => esc_html( $from ),
				'to'   => esc_html( $to ),
			),
			esc_html( $e ? $e['message'] : '' )
		);
	}

	/**
	 * Recursively delete a directory (best effort).
	 *
	 * @param string   $dir      Directory.
	 * @param float|null $deadline Optional deadline; returns false if not finished.
	 * @return bool True when fully removed.
	 */
	public static function rrmdir( $dir, $deadline = null ) {
		if ( is_link( $dir ) || is_file( $dir ) ) {
			@unlink( $dir ); // phpcs:ignore
			return true;
		}
		if ( ! is_dir( $dir ) ) {
			return true;
		}
		$items = @scandir( $dir ); // phpcs:ignore
		if ( false === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . '/' . $item;
			if ( is_dir( $path ) && ! is_link( $path ) ) {
				if ( ! self::rrmdir( $path, $deadline ) ) {
					return false;
				}
			} else {
				@unlink( $path ); // phpcs:ignore
			}
			if ( null !== $deadline && microtime( true ) > $deadline ) {
				return false;
			}
		}
		return @rmdir( $dir ); // phpcs:ignore
	}

	/**
	 * Close a stream opened with self::fopen().
	 *
	 * Backups and restores stream multi-gigabyte files in chunks across many requests,
	 * which the WP_Filesystem API cannot do (it only reads/writes whole files in memory),
	 * so native stream functions are used deliberately here.
	 *
	 * @param resource $h Handle.
	 */
	public static function close( $h ) {
		if ( is_resource( $h ) ) {
			fclose( $h ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Streaming large files; WP_Filesystem has no stream API.
		}
	}

	/**
	 * Can this server create symbolic links? Tested for real (not just "not disabled"),
	 * because some hosts block it at the filesystem level.
	 *
	 * @return bool
	 */
	public static function symlinks_supported() {
		static $result = null;
		if ( null !== $result ) {
			return $result;
		}
		$result = false;
		if ( ! function_exists( 'symlink' ) || self::is_disabled( 'symlink' ) ) {
			return $result;
		}
		$dir = is_dir( Spinix_Storage::jobs_dir() ) ? Spinix_Storage::jobs_dir() : sys_get_temp_dir();
		$tgt = $dir . '/spinix-symlink-test-target.txt';
		$lnk = $dir . '/spinix-symlink-test-' . self::token( 4 );
		@file_put_contents( $tgt, 'x' ); // phpcs:ignore
		$result = @symlink( $tgt, $lnk ) && is_link( $lnk ); // phpcs:ignore
		@unlink( $lnk ); // phpcs:ignore
		@unlink( $tgt ); // phpcs:ignore
		return $result;
	}

	/**
	 * Normalize a filesystem path (forward slashes, no trailing slash).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function norm( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '#/+#', '/', $path );
		return ( '/' === $path ) ? $path : rtrim( $path, '/' );
	}

	/**
	 * Random token.
	 *
	 * @param int $bytes Bytes of entropy.
	 * @return string
	 */
	public static function token( $bytes = 16 ) {
		return bin2hex( random_bytes( $bytes ) );
	}

	/**
	 * Server software summary.
	 *
	 * @return string
	 */
	public static function server_software() {
		return isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : 'unknown';
	}
}
