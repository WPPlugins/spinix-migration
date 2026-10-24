<?php
/**
 * Backup storage folder (wp-content/spinix-backups).
 *
 * Backups can be dropped into this folder with FTP and they show up
 * automatically on the Backups page.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Storage {

	const FOLDER = 'spinix-backups';

	/**
	 * Base storage directory.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$dir = defined( 'SPINIX_STORAGE_DIR' ) ? SPINIX_STORAGE_DIR : Spinix_Paths::content() . '/' . self::FOLDER;
		return Spinix_Env::norm( apply_filters( 'spinix_storage_dir', $dir ) );
	}

	/** @return string */
	public static function jobs_dir() {
		return self::base_dir() . '/.jobs';
	}

	/** @return string */
	public static function exports_dir() {
		return self::base_dir() . '/exports';
	}

	/** @return string */
	public static function rollback_dir() {
		return self::base_dir() . '/.rollback';
	}

	/** @return string */
	public static function logs_dir() {
		return self::base_dir() . '/.logs';
	}

	/**
	 * Create storage folders and protect them from public access.
	 *
	 * @throws Spinix_Error When the folder cannot be created.
	 */
	public static function ensure() {
		$base = self::base_dir();
		Spinix_Env::mkdir( $base );
		if ( ! wp_is_writable( $base ) ) {
			throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $base ) ) );
		}
		foreach ( array( self::jobs_dir(), self::exports_dir(), self::logs_dir() ) as $d ) {
			Spinix_Env::mkdir( $d );
		}
		self::protect( $base );
		foreach ( array( self::jobs_dir(), self::exports_dir(), self::logs_dir() ) as $d ) {
			self::protect( $d );
		}
	}

	/**
	 * Drop deny-all files so backups cannot be downloaded directly by URL.
	 * Downloads always go through an authenticated WordPress request.
	 *
	 * @param string $dir Directory.
	 */
	public static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'.htaccess'  => "# Spinix Migration & Backup: block direct access to backups\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<authorization>\n\t\t\t<deny users=\"*\" />\n\t\t</authorization>\n\t\t<directoryBrowse enabled=\"false\" />\n\t</system.webServer>\n</configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				@file_put_contents( $path, $content ); // phpcs:ignore
			}
		}
	}

	/**
	 * Is a file name a safe plain backup name inside the folder?
	 *
	 * @param string $name File name.
	 * @return bool
	 */
	public static function valid_name( $name ) {
		return is_string( $name )
			&& '' !== $name
			&& basename( $name ) === $name
			&& '.' !== $name[0]
			&& (bool) preg_match( '/\.spinix$/i', $name );
	}

	/**
	 * Full path of a backup by name (validated).
	 *
	 * @param string $name Name.
	 * @return string
	 * @throws Spinix_Error When invalid or missing.
	 */
	public static function backup_path( $name ) {
		if ( ! self::valid_name( $name ) ) {
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( __( 'Invalid backup file name.', 'spinix-migration' ) ) ) );
		}
		$path = self::base_dir() . '/' . $name;
		if ( ! is_file( $path ) ) {
			throw Spinix_Error::make( 'not_found', array( 'file' => esc_html( $name ) ) );
		}
		return $path;
	}

	/**
	 * Create a unique, hard-to-guess backup file name.
	 *
	 * @param string $suffix Optional label.
	 * @return string
	 */
	public static function new_backup_name( $suffix = '' ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? $host : 'site';
		$path = wp_parse_url( home_url(), PHP_URL_PATH );
		if ( $path && '/' !== $path ) {
			$host .= '-' . trim( $path, '/' );
		}
		$slug = sanitize_file_name( strtolower( str_replace( array( '.', '/' ), '-', $host ) ) );
		$name = $slug . '-' . gmdate( 'Ymd-His' ) . ( $suffix ? '-' . sanitize_file_name( $suffix ) : '' ) . '-' . substr( Spinix_Env::token( 4 ), 0, 6 ) . '.spinix';
		return $name;
	}

	/**
	 * Make a name unique in a directory.
	 *
	 * @param string $dir  Directory.
	 * @param string $name Desired name.
	 * @return string
	 */
	public static function unique_name( $dir, $name ) {
		if ( ! file_exists( $dir . '/' . $name ) ) {
			return $name;
		}
		$ext  = pathinfo( $name, PATHINFO_EXTENSION );
		$base = substr( $name, 0, -( strlen( $ext ) + 1 ) );
		$i    = 2;
		while ( file_exists( $dir . '/' . $base . '-' . $i . '.' . $ext ) ) {
			$i++;
		}
		return $base . '-' . $i . '.' . $ext;
	}

	/**
	 * List backups in the storage folder (including ones uploaded by FTP).
	 *
	 * @return array
	 */
	public static function list_backups() {
		$base = self::base_dir();
		$out  = array();
		if ( ! is_dir( $base ) ) {
			return $out;
		}
		$files = glob( $base . '/*.spinix' );
		$upper = glob( $base . '/*.SPINIX' );
		$files = array_unique( array_merge( $files ? $files : array(), $upper ? $upper : array() ) );
		foreach ( $files as $path ) {
			if ( ! is_file( $path ) ) {
				continue;
			}
			/**
			 * One backup in the list (add-ons can add details, e.g. cloud copies).
			 */
			$out[] = (array) apply_filters( 'spinix_backup_item', self::backup_info( $path ), $path );
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['created'] - $a['created'];
			}
		);
		return $out;
	}

	/**
	 * Summary information for one backup (cached by size+mtime).
	 *
	 * @param string $path Path.
	 * @return array
	 */
	public static function backup_info( $path ) {
		$size  = (float) filesize( $path );
		$mtime = (int) filemtime( $path );
		$name  = basename( $path );
		$cache = self::jobs_dir() . '/meta-' . md5( $name ) . '.json';
		$key   = $size . ':' . $mtime;
		if ( is_file( $cache ) ) {
			$c = Spinix_Env::read_json( $cache );
			if ( is_array( $c ) && isset( $c['key'] ) && $c['key'] === $key ) {
				return $c['info'];
			}
		}
		$info = array(
			'name'      => $name,
			'size'      => $size,
			'size_h'    => size_format( $size, 1 ),
			'created'   => $mtime,
			'status'    => 'ok',
			'encrypted' => false,
			'source'    => '',
			'contents'  => array(),
			'note'      => '',
			'error'     => null,
		);
		try {
			$reader            = new Spinix_Archive_Reader( $path );
			$info['encrypted'] = $reader->encrypted();
			$public            = $reader->public_info();
			if ( $public ) {
				$info['source']   = isset( $public['home'] ) ? $public['home'] : '';
				$info['created']  = isset( $public['created'] ) ? (int) $public['created'] : $mtime;
				$info['contents'] = isset( $public['includes'] ) ? $public['includes'] : array();
				$info['note']     = isset( $public['note'] ) ? $public['note'] : '';
				$info['kind']     = isset( $public['kind'] ) ? $public['kind'] : '';
				$info['meta']     = isset( $public['meta'] ) ? $public['meta'] : array();
				$info['wp']       = isset( $public['wp_version'] ) ? $public['wp_version'] : '';
				$info['auto']     = ! empty( $public['scheduled'] );
			}
			$reader->close();
		} catch ( Spinix_Error $e ) {
			$info['status'] = 'archive_incomplete' === $e->key ? 'incomplete' : 'invalid';
			$info['error']  = $e->to_array();
		}
		if ( is_dir( self::jobs_dir() ) ) {
			@file_put_contents( $cache, wp_json_encode( array( 'key' => $key, 'info' => $info ) ) ); // phpcs:ignore
		}
		return $info;
	}

	/**
	 * Total bytes used by backups.
	 *
	 * @return float
	 */
	public static function used_bytes() {
		$total = 0.0;
		foreach ( self::list_backups() as $b ) {
			$total += $b['size'];
		}
		return $total;
	}

	/**
	 * Stream a file to the browser with HTTP range support (resumable downloads).
	 *
	 * @param string $path      Path.
	 * @param string $name      Download name.
	 * @param string $mime      Mime type.
	 */
	public static function stream( $path, $name, $mime = 'application/octet-stream' ) {
		Spinix_Env::prepare_request();
		// A file download must be the only output of this request: buffered stray output
		// (or a compression buffer) would corrupt the binary file and hold it in memory.
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		$size  = (float) filesize( $path );
		$start = 0.0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( $range && preg_match( '/bytes=(\d*)-(\d*)/', $range, $m ) ) {
			if ( '' !== $m[1] ) {
				$start = (float) $m[1];
				if ( '' !== $m[2] ) {
					$end = min( (float) $m[2], $size - 1 );
				}
			} elseif ( '' !== $m[2] ) {
				$start = max( 0, $size - (float) $m[2] );
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . sprintf( '%.0f', $start ) . '-' . sprintf( '%.0f', $end ) . '/' . sprintf( '%.0f', $size ) );
		} else {
			status_header( 200 );
		}
		nocache_headers();
		header( 'Content-Type: ' . $mime );
		header( 'Content-Disposition: attachment; filename="' . str_replace( '"', '', $name ) . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Accept-Ranges: bytes' );
		header( 'Content-Length: ' . sprintf( '%.0f', $end - $start + 1 ) );
		header( 'X-Content-Type-Options: nosniff' );
		$h = fopen( $path, 'rb' ); // phpcs:ignore
		if ( $start > 0 ) {
			fseek( $h, (int) $start );
		}
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $h ) ) {
			$chunk = fread( $h, (int) min( 1048576, $left ) ); // phpcs:ignore
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput
			$left -= strlen( $chunk );
			flush();
			if ( connection_aborted() ) {
				break;
			}
		}
		Spinix_Env::close( $h );
		exit;
	}
}
