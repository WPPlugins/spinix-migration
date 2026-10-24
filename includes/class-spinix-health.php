<?php
/**
 * System health / pre-flight checks.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Health {

	/**
	 * Run all checks.
	 *
	 * @return array
	 */
	public static function checks() {
		$c = array();

		$c[] = self::row(
			'php',
			__( 'PHP version', 'spinix-migration' ),
			version_compare( PHP_VERSION, '7.4', '>=' ) ? 'ok' : 'fail',
			PHP_VERSION,
			__( 'Spinix supports PHP 7.4 up to the latest PHP 8.x.', 'spinix-migration' )
		);

		global $wp_version;
		$c[] = self::row( 'wp', __( 'WordPress version', 'spinix-migration' ), version_compare( $wp_version, '5.6', '>=' ) ? 'ok' : 'warn', $wp_version, __( 'WordPress 5.6 or newer is recommended.', 'spinix-migration' ) );

		$exts = array(
			'zlib'    => array( 'fail', __( 'Needed to compress backups.', 'spinix-migration' ) ),
			'mysqli'  => array( 'fail', __( 'Needed to read and write the database.', 'spinix-migration' ) ),
			'json'    => array( 'fail', __( 'Needed for backup information.', 'spinix-migration' ) ),
			'hash'    => array( 'fail', __( 'Needed for integrity checks.', 'spinix-migration' ) ),
			'openssl' => array( 'warn', __( 'Needed only for password-protected (encrypted) backups.', 'spinix-migration' ) ),
			'mbstring' => array( 'warn', __( 'Recommended for correct handling of international text.', 'spinix-migration' ) ),
		);
		foreach ( $exts as $ext => $meta ) {
			$ok = extension_loaded( $ext );
			if ( 'openssl' === $ext && ! $ok && Spinix_Crypto::supports( Spinix_Crypto::CIPHER_XCHACHA ) ) {
				$ok = true;
			}
			$c[] = self::row(
				'ext_' . $ext,
				/* translators: %s extension */
				sprintf( __( 'PHP extension: %s', 'spinix-migration' ), $ext ),
				$ok ? 'ok' : $meta[0],
				$ok ? __( 'Installed', 'spinix-migration' ) : __( 'Missing', 'spinix-migration' ),
				$ok ? $meta[1] : sprintf( /* translators: %s extension */ __( 'Enable the "%s" extension in your hosting control panel ("Select PHP Version" → Extensions) or ask your host.', 'spinix-migration' ), $ext )
			);
		}

		$mem = Spinix_Env::memory_limit();
		$c[] = self::row( 'memory', __( 'PHP memory limit', 'spinix-migration' ), ( $mem < 0 || $mem >= 128 * 1048576 ) ? 'ok' : ( $mem >= 64 * 1048576 ? 'warn' : 'fail' ), $mem < 0 ? __( 'Unlimited', 'spinix-migration' ) : size_format( $mem ), __( '128M or more is recommended. Spinix works in small chunks, so even 64M usually works.', 'spinix-migration' ) );

		$met = (int) ini_get( 'max_execution_time' );
		$c[] = self::row( 'time', __( 'PHP time limit', 'spinix-migration' ), ( 0 === $met || $met >= 20 ) ? 'ok' : 'warn', 0 === $met ? __( 'Unlimited', 'spinix-migration' ) : $met . 's', __( 'Spinix splits work into short steps, so low limits are fine. 30s or more is ideal.', 'spinix-migration' ) );

		$base = Spinix_Storage::base_dir();
		$ok   = true;
		$msg  = __( 'Backups are stored here. You can also upload .spinix files to this folder with FTP.', 'spinix-migration' );
		try {
			Spinix_Storage::ensure();
		} catch ( Spinix_Error $e ) {
			$ok  = false;
			$msg = $e->explanation . ' ' . implode( ' ', $e->fix );
		}
		$c[] = self::row( 'storage', __( 'Backup folder is writable', 'spinix-migration' ), $ok ? 'ok' : 'fail', $base, $msg );

		$root_w    = wp_is_writable( Spinix_Paths::root() );
		$content_w = wp_is_writable( Spinix_Paths::content() );
		$c[]       = self::row( 'root_write', __( 'Website folder is writable (needed for restore)', 'spinix-migration' ), ( $root_w && $content_w ) ? 'ok' : 'warn', ( $root_w ? '✓ ' : '✗ ' ) . Spinix_Paths::root() . ' · ' . ( $content_w ? '✓ ' : '✗ ' ) . Spinix_Paths::content(), __( 'Restoring a backup replaces files, so the web server must be able to write to your website folder. Backups work without this.', 'spinix-migration' ) );

		$free = Spinix_Env::free_space( is_dir( $base ) ? $base : Spinix_Paths::content() );
		$c[]  = self::row( 'disk', __( 'Free disk space', 'spinix-migration' ), ( null === $free || $free > 1073741824 ) ? 'ok' : ( $free > 209715200 ? 'warn' : 'fail' ), null === $free ? __( 'Unknown', 'spinix-migration' ) : size_format( $free, 1 ), __( 'A backup needs roughly as much free space as your site uses (less with compression).', 'spinix-migration' ) );

		$basedir = (string) ini_get( 'open_basedir' );
		$c[]     = self::row( 'basedir', __( 'open_basedir restriction', 'spinix-migration' ), '' === $basedir ? 'ok' : 'warn', '' === $basedir ? __( 'None', 'spinix-migration' ) : $basedir, __( 'If enabled, it must include your website folder.', 'spinix-migration' ) );

		$dbv = Spinix_DB::server_version();
		$c[] = self::row( 'mysql', __( 'Database server', 'spinix-migration' ), $dbv ? 'ok' : 'warn', $dbv ? $dbv : __( 'Unknown', 'spinix-migration' ), __( 'MySQL 5.6+ or MariaDB 10.1+ is supported.', 'spinix-migration' ) );

		$packet = Spinix_DB::max_packet();
		$c[]    = self::row( 'packet', __( 'MySQL max_allowed_packet', 'spinix-migration' ), $packet >= 4 * 1048576 ? 'ok' : 'warn', size_format( $packet ), __( '4M or more recommended. Spinix keeps statements at 1MB, so 2M usually works.', 'spinix-migration' ) );

		$c[] = self::row( 'driver', __( 'Database driver', 'spinix-migration' ), Spinix_DB::dbh() ? 'ok' : 'warn', Spinix_DB::dbh() ? 'mysqli' : __( 'Custom (db.php drop-in)', 'spinix-migration' ), __( 'Spinix falls back to WordPress\' database API when a custom driver is used (slower).', 'spinix-migration' ) );

		$disabled = array();
		foreach ( array( 'set_time_limit', 'ignore_user_abort', 'disk_free_space', 'scandir', 'readlink', 'hash_file' ) as $fn ) {
			if ( Spinix_Env::is_disabled( $fn ) || ! function_exists( $fn ) ) {
				$disabled[] = $fn;
			}
		}
		$c[] = self::row( 'functions', __( 'Disabled PHP functions', 'spinix-migration' ), $disabled ? 'warn' : 'ok', $disabled ? implode( ', ', $disabled ) : __( 'None that matter', 'spinix-migration' ), $disabled ? __( 'Spinix works around these, but some operations may be slower or less complete. Ask your host to remove them from "disable_functions" if you see problems.', 'spinix-migration' ) : '' );

		$links = Spinix_Env::symlinks_supported();
		$c[]   = self::row(
			'symlink',
			__( 'Symbolic links (symlink)', 'spinix-migration' ),
			$links ? 'ok' : 'info',
			$links ? __( 'Supported', 'spinix-migration' ) : __( 'Not available', 'spinix-migration' ),
			$links ? __( 'Backups that contain symbolic links can be restored exactly.', 'spinix-migration' ) : __( 'Nothing to do for normal websites. This is only needed to restore a backup that contains symbolic links (shortcut files). Spinix checks every backup and will tell you before a restore starts if this matters.', 'spinix-migration' )
		);

		$c[] = self::row( 'multisite', __( 'Site type', 'spinix-migration' ), ( is_multisite() && ! Spinix_Plugin::multisite_supported() ) ? 'warn' : 'ok', is_multisite() ? __( 'Multisite', 'spinix-migration' ) : __( 'Single site', 'spinix-migration' ), ( is_multisite() && ! Spinix_Plugin::multisite_supported() ) ? __( 'Multisite networks are not supported yet.', 'spinix-migration' ) : '' );

		$c[] = self::row( 'server', __( 'Web server', 'spinix-migration' ), 'ok', Spinix_Env::server_software(), '' );

		$cron = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
		$c[]  = self::row( 'cron', __( 'WP-Cron (for scheduled backups)', 'spinix-migration' ), $cron ? 'ok' : 'warn', $cron ? __( 'Enabled', 'spinix-migration' ) : __( 'Disabled (DISABLE_WP_CRON)', 'spinix-migration' ), $cron ? '' : __( 'Make sure a real server cron calls wp-cron.php, otherwise scheduled backups will not run.', 'spinix-migration' ) );

		return $c;
	}

	/**
	 * Summarize checks.
	 *
	 * @param array $checks Checks.
	 * @return array
	 */
	public static function summary( $checks ) {
		$s = array(
			'ok'   => 0,
			'warn' => 0,
			'fail' => 0,
			'info' => 0,
		);
		foreach ( $checks as $c ) {
			$s[ $c['status'] ]++;
		}
		// Informational rows never lower the score.
		$s['score'] = (int) round( 100 * ( $s['ok'] + $s['info'] + 0.5 * $s['warn'] ) / max( 1, count( $checks ) ) );
		return $s;
	}

	/**
	 * Fail fast before an operation with a plain-English error.
	 *
	 * @param string $op backup|restore|export.
	 * @throws Spinix_Error When a hard requirement is missing.
	 */
	public static function require_for( $op ) {
		foreach ( array( 'zlib', 'json', 'hash' ) as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				throw Spinix_Error::make( 'php_extension_missing', array( 'ext' => esc_html( $ext ) ) );
			}
		}
		if ( ! function_exists( 'mysqli_init' ) && ! Spinix_DB::dbh() ) {
			global $wpdb;
			if ( ! is_object( $wpdb ) ) {
				throw Spinix_Error::make( 'php_extension_missing', array( 'ext' => esc_html( 'mysqli' ) ) );
			}
		}
		Spinix_Storage::ensure();
		if ( is_multisite() && ! Spinix_Plugin::multisite_supported() ) {
			throw Spinix_Error::make( 'multisite', array( 'reason' => esc_html( __( 'This site is part of a WordPress Multisite network.', 'spinix-migration' ) ) ) );
		}
		if ( 'restore' === $op ) {
			foreach ( array( Spinix_Paths::root(), Spinix_Paths::content() ) as $dir ) {
				if ( ! wp_is_writable( $dir ) ) {
					throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $dir ) ) );
				}
			}
		}
	}

	/**
	 * Row helper.
	 *
	 * @param string $id     Id.
	 * @param string $label  Label.
	 * @param string $status Status.
	 * @param string $value  Value.
	 * @param string $help   Help.
	 * @return array
	 */
	private static function row( $id, $label, $status, $value, $help ) {
		return array(
			'id'     => $id,
			'label'  => $label,
			'status' => $status,
			'value'  => (string) $value,
			'help'   => $help,
		);
	}
}
