<?php
/**
 * Chunked, resumable uploads — no upload size limit.
 *
 * Files are sent in small pieces (sized to fit this server's limits), so
 * upload_max_filesize / post_max_size never block large backups.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Uploader {

	/**
	 * Recommended chunk size for this server.
	 *
	 * @return int
	 */
	public static function chunk_size() {
		$limits = array( 8 * 1048576 );
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $k ) {
			$v = Spinix_Env::to_bytes( (string) ini_get( $k ) );
			if ( $v > 0 ) {
				$limits[] = $v;
			}
		}
		$size = min( $limits ) - 65536;
		return (int) max( 262144, $size );
	}

	/**
	 * Path of an upload in progress.
	 *
	 * @param string $id Upload id.
	 * @return string
	 * @throws Spinix_Error On invalid id.
	 */
	private static function part_path( $id ) {
		if ( ! preg_match( '/^[a-f0-9]{16,64}$/', $id ) ) {
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( 'Invalid upload id.' ) ) );
		}
		return Spinix_Storage::jobs_dir() . '/upload-' . $id . '.part';
	}

	/**
	 * How many bytes of an upload the server already has (for resuming).
	 *
	 * @param string $id Upload id.
	 * @return float
	 */
	public static function received( $id ) {
		$p = self::part_path( $id );
		clearstatcache( true, $p );
		return is_file( $p ) ? (float) filesize( $p ) : 0.0;
	}

	/**
	 * Store one chunk.
	 *
	 * @param string $id     Upload id.
	 * @param float  $offset Offset of this chunk.
	 * @param float  $total  Total file size.
	 * @param array  $file   $_FILES entry.
	 * @return array
	 * @throws Spinix_Error On problems.
	 */
	public static function chunk( $id, $offset, $total, $file ) {
		Spinix_Storage::ensure();
		$part = self::part_path( $id );
		if ( ! is_array( $file ) || ! isset( $file['error'] ) ) {
			throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( __( 'The server did not receive the file data.', 'spinix-migration' ) ) ) );
		}
		switch ( (int) $file['error'] ) {
			case UPLOAD_ERR_OK:
				break;
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return array( 'retry_smaller' => true );
			case UPLOAD_ERR_PARTIAL:
				return array( 'retry' => true );
			case UPLOAD_ERR_NO_TMP_DIR:
				throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( __( 'The server has no temporary folder for uploads (PHP "upload_tmp_dir" is missing). Ask your host to fix the PHP temporary folder.', 'spinix-migration' ) ) ) );
			case UPLOAD_ERR_CANT_WRITE:
				throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( __( 'The server could not save the uploaded data to its temporary folder. The disk may be full.', 'spinix-migration' ) ) ) );
			case UPLOAD_ERR_EXTENSION:
				throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( __( 'A PHP extension on the server blocked the upload. Ask your host to check upload restrictions.', 'spinix-migration' ) ) ) );
			default:
				throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( __( 'The upload failed on the server.', 'spinix-migration' ) ) ) );
		}
		$have = self::received( $id );
		if ( $offset > $have ) {
			return array(
				'received' => $have,
				'resync'   => true,
			);
		}
		// Only accept a file that PHP itself received through this HTTP upload.
		if ( empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( __( 'The uploaded part is missing. Please try again.', 'spinix-migration' ) ) ) );
		}
		if ( 0.0 === (float) $offset ) {
			$hh   = Spinix_Env::fopen( $file['tmp_name'], 'rb' );
			$head = (string) fread( $hh, 8 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Local temporary upload file.
			Spinix_Env::close( $hh );
			if ( 'SPINIX' !== substr( $head, 0, 6 ) ) {
				throw Spinix_Error::make( 'archive_invalid', array( 'file' => esc_html( __( 'the selected file', 'spinix-migration' ) ) ) );
			}
			Spinix_Env::require_space( Spinix_Storage::base_dir(), $total + 10 * 1048576 );
		}
		$out = Spinix_Env::fopen( $part, file_exists( $part ) ? 'r+b' : 'wb' );
		fseek( $out, (int) $offset );
		$in = Spinix_Env::fopen( $file['tmp_name'], 'rb' );
		while ( ! feof( $in ) ) {
			$buf = fread( $in, 1048576 ); // phpcs:ignore
			if ( false === $buf || '' === $buf ) {
				break;
			}
			Spinix_Env::write( $out, $buf, $part );
		}
		Spinix_Env::close( $in );
		Spinix_Env::close( $out );
		@unlink( $file['tmp_name'] ); // phpcs:ignore
		return array( 'received' => self::received( $id ) );
	}

	/**
	 * Complete an upload: move it into the backups folder and validate it.
	 *
	 * @param string $id    Upload id.
	 * @param string $name  Original name.
	 * @param float  $total Expected size.
	 * @return array Backup info.
	 * @throws Spinix_Error On problems.
	 */
	public static function finish( $id, $name, $total ) {
		$part = self::part_path( $id );
		$have = self::received( $id );
		if ( $have < $total ) {
			throw Spinix_Error::make( 'upload_failed', array( 'reason' => esc_html( sprintf( /* translators: 1: received 2: total */ __( 'Only %1$s of %2$s arrived on the server.', 'spinix-migration' ), size_format( $have ), size_format( $total ) ) ) ) );
		}
		$name = sanitize_file_name( $name );
		if ( ! preg_match( '/\.spinix$/i', $name ) ) {
			$name .= '.spinix';
		}
		$name  = Spinix_Storage::unique_name( Spinix_Storage::base_dir(), $name );
		$final = Spinix_Storage::base_dir() . '/' . $name;
		Spinix_Env::move( $part, $final );
		try {
			$r = new Spinix_Archive_Reader( $final );
			$r->close();
		} catch ( Spinix_Error $e ) {
			@unlink( $final ); // phpcs:ignore
			throw $e;
		}
		Spinix_Log::add( 'Uploaded backup ' . $name . ' (' . size_format( $have ) . ')' );
		return Spinix_Storage::backup_info( $final );
	}

	/**
	 * Remove stale partial uploads (older than 2 days).
	 */
	public static function gc() {
		foreach ( (array) glob( Spinix_Storage::jobs_dir() . '/upload-*.part' ) as $f ) {
			if ( is_file( $f ) && filemtime( $f ) < time() - 2 * DAY_IN_SECONDS ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
	}
}
