<?php
/**
 * AJAX endpoints.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Ajax {

	const NONCE = 'spinix_admin';

	/** @var int|null Output buffer level before our own buffer was opened. */
	private static $ob = null;

	/**
	 * Open our own output buffer (catches stray notices from other code).
	 * It is closed again in send(), before the JSON answer is printed.
	 */
	private static function begin() {
		self::$ob = ob_get_level();
		ob_start();
	}

	/**
	 * Register endpoints.
	 */
	public static function hooks() {
		$admin = array( 'overview', 'backups', 'backup_delete', 'inspect', 'start', 'step', 'cancel', 'discard', 'status', 'health', 'settings_save', 'upload_chunk', 'upload_finish', 'upload_status', 'items', 'log', 'rollback_discard' );
		foreach ( $admin as $a ) {
			add_action( 'wp_ajax_spinix_' . $a, array( __CLASS__, 'dispatch' ) );
		}
		// Restore/undo steps authenticate with a job token: the admin is logged out
		// as soon as the database is switched, but the restore must finish.
		foreach ( array( 'restore_step', 'restore_abort' ) as $a ) {
			add_action( 'wp_ajax_spinix_' . $a, array( __CLASS__, 'dispatch_token' ) );
			add_action( 'wp_ajax_nopriv_spinix_' . $a, array( __CLASS__, 'dispatch_token' ) );
		}
		add_action( 'admin_post_spinix_download', array( __CLASS__, 'download' ) );
	}

	/**
	 * Capability required.
	 *
	 * @return string
	 */
	public static function cap() {
		return apply_filters( 'spinix_capability', 'manage_options' );
	}

	/**
	 * Read a request var.
	 *
	 * @param string $k       Key.
	 * @param mixed  $default Default.
	 * @return mixed
	 */
	private static function req( $k, $default = '' ) {
		// The nonce (or restore token) is verified in dispatch()/dispatch_token() before any handler runs.
		// Each handler sanitizes the specific field it reads (sanitize_file_name, sanitize_key, casts, JSON
		// decoding followed by per-option sanitizing); passwords must stay byte-for-byte unchanged.
		return isset( $_POST[ $k ] ) ? wp_unslash( $_POST[ $k ] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Send JSON, discarding any stray PHP output (notices from other plugins etc.).
	 *
	 * @param bool  $ok   Success.
	 * @param mixed $data Data.
	 */
	public static function send( $ok, $data ) {
		// Close only the buffer this request opened (see begin()), never other buffers.
		if ( null !== self::$ob ) {
			while ( ob_get_level() > self::$ob ) {
				ob_end_clean();
			}
			self::$ob = null;
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			nocache_headers();
		}
		echo wp_json_encode(
			array(
				'success' => $ok,
				'data'    => $data,
			)
		);
		exit;
	}

	/**
	 * Admin endpoints.
	 */
	/**
	 * Run an add-on's admin AJAX handler with the same checks and error format.
	 *
	 * @param callable $cb Handler returning data.
	 */
	public static function guarded( $cb ) {
		self::begin();
		try {
			if ( ! current_user_can( self::cap() ) || ! check_ajax_referer( self::NONCE, '_nonce', false ) ) {
				throw Spinix_Error::make( 'not_allowed' );
			}
			self::send( true, call_user_func( $cb ) );
		} catch ( Throwable $e ) {
			self::send( false, array( 'error' => Spinix_Error::describe( $e ) ) );
		}
	}

	public static function dispatch() {
		self::begin();
		try {
			if ( ! current_user_can( self::cap() ) || ! check_ajax_referer( self::NONCE, '_nonce', false ) ) {
				throw Spinix_Error::make( 'not_allowed' );
			}
			$action = substr( current_action(), strlen( 'wp_ajax_spinix_' ) );
			$method = 'a_' . $action;
			self::send( true, self::$method() );
		} catch ( Throwable $e ) {
			self::send( false, array( 'error' => Spinix_Error::describe( $e ) ) );
		}
	}

	/**
	 * Token endpoints (restore/undo).
	 */
	public static function dispatch_token() {
		self::begin();
		try {
			$job = Spinix_Job::load( (string) self::req( 'id' ) );
			if ( ! $job ) {
				throw Spinix_Error::make( 'job_missing' );
			}
			if ( ! in_array( $job->data['type'], array( 'restore', 'rollback' ), true ) || ! $job->check_token( (string) self::req( 'spinix_token' ) ) ) {
				throw Spinix_Error::make( 'not_allowed' );
			}
			$action = substr( current_action(), strlen( is_user_logged_in() ? 'wp_ajax_spinix_' : 'wp_ajax_nopriv_spinix_' ) );
			if ( 'restore_abort' === $action ) {
				self::send( true, $job instanceof Spinix_Restore_Job ? $job->abort() : $job->status() );
			}
			self::send( true, $job->step() );
		} catch ( Throwable $e ) {
			self::send( false, array( 'error' => Spinix_Error::describe( $e ) ) );
		}
	}

	/** @return array */
	private static function a_overview() {
		Spinix_Job::gc();
		Spinix_Uploader::gc();
		$backups = Spinix_Storage::list_backups();
		$checks  = Spinix_Health::checks();
		$active  = Spinix_Job::active();
		$rb      = Spinix_Rollback_Job::info();
		$total   = 0;
		foreach ( $backups as $b ) {
			$total += $b['size'];
		}
		return array(
			'backups'  => $backups,
			'count'    => count( $backups ),
			'used_h'   => size_format( $total, 1 ),
			'last'     => $backups ? $backups[0] : null,
			'health'   => Spinix_Health::summary( $checks ),
			'checks'   => $checks,
			'active'   => $active ? array_merge( $active->status(), array( 'token' => in_array( $active->data['type'], array( 'restore', 'rollback' ), true ) ? $active->data['token'] : null ) ) : null,
			'rollback' => $rb ? array(
				'time' => $rb['time'],
				'from' => $rb['from'],
				'file' => $rb['file'],
			) : null,
			'history'  => array_slice( Spinix_Log::history(), 0, 10 ),
			'settings' => Spinix_Scheduler::settings(),
			'next_run' => wp_next_scheduled( Spinix_Scheduler::HOOK ),
			'folder'   => Spinix_Storage::base_dir(),
		);
	}

	/** @return array */
	private static function a_backups() {
		return array( 'backups' => Spinix_Storage::list_backups() );
	}

	/** @return array */
	private static function a_backup_delete() {
		$path = Spinix_Storage::backup_path( (string) self::req( 'name' ) );
		if ( ! @unlink( $path ) ) { // phpcs:ignore
			throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( dirname( $path ) ) ) );
		}
		Spinix_Log::add( 'Deleted backup ' . basename( $path ) );
		return array( 'backups' => Spinix_Storage::list_backups() );
	}

	/**
	 * Inspect a backup before restoring: contents, compatibility, what will change.
	 *
	 * @return array
	 */
	private static function a_inspect() {
		global $wpdb, $wp_version;
		$name = (string) self::req( 'name' );
		$path = Spinix_Storage::backup_path( $name );
		$r    = new Spinix_Archive_Reader( $path );
		$pub  = $r->public_info();
		if ( $r->encrypted() ) {
			$pw = (string) self::req( 'password' );
			if ( '' === $pw ) {
				$r->close();
				return array(
					'needs_password' => true,
					'public'         => $pub,
					'name'           => $name,
				);
			}
			$r->unlock( $pw );
		}
		$man   = $r->manifest();
		$links = Spinix_Restore_Job::backup_links( $r, $man );
		$r->close();
		$site = $man['site'];
		$warn = array();
		$info = array();
		if ( ! empty( $site['multisite'] ) !== is_multisite() ) {
			$warn[] = array( 'fail', is_multisite() ? __( 'This backup is from a single site, but this website is a Multisite network.', 'spinix-migration' ) : __( 'This backup is from a Multisite network, but this website is a single site.', 'spinix-migration' ) );
		} elseif ( ! empty( $site['multisite'] ) && ! Spinix_Plugin::multisite_supported() ) {
			$warn[] = array( 'fail', __( 'This backup is from a Multisite network, which is not supported yet.', 'spinix-migration' ) );
		}
		$src_php = isset( $site['php_version'] ) ? $site['php_version'] : '';
		if ( $src_php && version_compare( substr( $src_php, 0, 3 ), substr( PHP_VERSION, 0, 3 ), '>' ) ) {
			/* translators: 1: source php 2: this php */
			$warn[] = array( 'warn', sprintf( __( 'The original site ran on PHP %1$s but this server has PHP %2$s. Some plugins or themes may require the newer PHP version. Consider upgrading PHP on this server first.', 'spinix-migration' ), $src_php, PHP_VERSION ) );
		}
		if ( ! empty( $man['includes']['core'] ) && ! empty( $site['wp_version'] ) && version_compare( $site['wp_version'], $wp_version, '!=' ) ) {
			/* translators: 1: version 2: version */
			$info[] = sprintf( __( 'WordPress %1$s from the backup will replace WordPress %2$s on this site.', 'spinix-migration' ), $site['wp_version'], $wp_version );
		} elseif ( empty( $man['includes']['core'] ) && ! empty( $site['wp_version'] ) && version_compare( $site['wp_version'], $wp_version, '>' ) ) {
			/* translators: 1: version 2: version */
			$warn[] = array( 'warn', sprintf( __( 'The backup comes from WordPress %1$s, newer than this site (%2$s). Update WordPress here first.', 'spinix-migration' ), $site['wp_version'], $wp_version ) );
		}
		if ( untrailingslashit( $site['home'] ) !== untrailingslashit( get_option( 'home' ) ) ) {
			/* translators: 1: old 2: new */
			$info[] = sprintf( __( 'All links will be changed from %1$s to %2$s automatically.', 'spinix-migration' ), $site['home'], get_option( 'home' ) );
		}
		if ( $site['table_prefix'] !== $wpdb->base_prefix ) {
			/* translators: 1: old 2: new */
			$info[] = sprintf( __( 'The database table prefix will be adapted from "%1$s" to "%2$s".', 'spinix-migration' ), $site['table_prefix'], $wpdb->base_prefix );
		}
		if ( ! empty( $site['permalink_structure'] ) ) {
			/* translators: %s structure */
			$info[] = sprintf( __( 'Permalinks (%s) will be kept exactly as on the original site.', 'spinix-migration' ), $site['permalink_structure'] );
			$sw     = strtolower( Spinix_Env::server_software() );
			if ( false !== strpos( $sw, 'nginx' ) && false === strpos( strtolower( (string) $site['server'] ), 'nginx' ) ) {
				$warn[] = array( 'warn', __( 'This server runs Nginx, which ignores .htaccess. Pretty permalinks need Nginx rewrite rules (most hosts set them up by default).', 'spinix-migration' ) );
			}
		}
		$need = (float) $man['stats']['bytes'] + (float) $man['stats']['db_bytes'];
		$free = Spinix_Env::free_space( Spinix_Storage::base_dir() );
		if ( null !== $free && $free < $need * 1.1 ) {
			/* translators: 1: needed 2: free */
			$warn[] = array( 'fail', sprintf( __( 'Not enough disk space: the restore needs about %1$s, but only %2$s is free.', 'spinix-migration' ), size_format( $need * 1.1, 1 ), size_format( $free, 1 ) ) );
		}
		foreach ( array( Spinix_Paths::root(), Spinix_Paths::content() ) as $d ) {
			if ( ! wp_is_writable( $d ) ) {
				/* translators: %s path */
				$warn[] = array( 'fail', sprintf( __( 'The folder %s is not writable, so files cannot be restored. Set its permissions to 755.', 'spinix-migration' ), $d ) );
			}
		}
		$result = array(
			'name'      => $name,
			'encrypted' => $r->encrypted(),
			'manifest'  => array(
				'created'  => $man['created'],
				'note'     => $man['note'],
				'kind'     => isset( $man['kind'] ) ? $man['kind'] : '',
				'meta'     => isset( $man['meta'] ) ? $man['meta'] : array(),
				'site'     => array(
					'home'        => $site['home'],
					'name'        => $site['name'],
					'wp_version'  => $site['wp_version'],
					'php_version' => $site['php_version'],
					'db_version'  => $site['db_version'],
					'theme'       => $site['theme'],
					'plugins'     => $site['plugins'],
					'permalinks'  => $site['permalink_structure'],
				),
				'includes' => $man['includes'],
				'stats'    => $man['stats'] + array(
					'bytes_h'    => size_format( $man['stats']['bytes'], 1 ),
					'db_bytes_h' => size_format( $man['stats']['db_bytes'], 1 ),
				),
			),
			'target'    => get_option( 'home' ),
			'symlinks'  => array(
				'count'     => $links['count'],
				'items'     => array_slice( $links['items'], 0, 50 ),
				'supported' => Spinix_Env::symlinks_supported(),
				'disabled'  => (string) ini_get( 'disable_functions' ),
			),
			'warnings'  => $warn,
			'info'      => $info,
		);
		/**
		 * Restore preview (add-ons can add warnings/info).
		 */
		$result            = (array) apply_filters( 'spinix_inspect', $result, $man );
		$result['blocked'] = (bool) array_filter(
			$result['warnings'],
			function ( $w ) {
				return 'fail' === $w[0];
			}
		);
		return $result;
	}

	/**
	 * Start a job.
	 *
	 * @return array
	 * @throws Spinix_Error On invalid input.
	 */
	private static function a_start() {
		$type  = sanitize_key( (string) self::req( 'type' ) );
		$raw   = self::req( 'options', array() );
		$raw   = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$raw   = is_array( $raw ) ? $raw : array();
		$force = (bool) self::req( 'force', false );
		switch ( $type ) {
			case 'backup':
				$job = Spinix_Backup_Job::start( Spinix_Backup_Job::sanitize_options( $raw ), $force );
				break;
			case 'restore':
				$opt = Spinix_Restore_Job::sanitize_options( $raw );
				// Validate file and password up front, before anything starts.
				$r = new Spinix_Archive_Reader( Spinix_Storage::backup_path( $opt['file'] ) );
				if ( $r->encrypted() ) {
					$r->unlock( $opt['password'] );
				}
				Spinix_Restore_Job::require_symlinks( $r, $r->manifest(), $opt );
				$r->close();
				$job = Spinix_Restore_Job::start( $opt, $force );
				break;
			case 'rollback':
				$job = Spinix_Rollback_Job::start( array(), $force );
				break;
			case 'export':
				$job = Spinix_Export_Job::start( Spinix_Export_Job::sanitize_options( $raw ), $force );
				break;
			case 'verify':
				$opt = array(
					'file'     => sanitize_file_name( isset( $raw['file'] ) ? $raw['file'] : '' ),
					'password' => isset( $raw['password'] ) ? (string) $raw['password'] : '',
				);
				$r   = new Spinix_Archive_Reader( Spinix_Storage::backup_path( $opt['file'] ) );
				if ( $r->encrypted() ) {
					$r->unlock( $opt['password'] );
				}
				$r->close();
				$job = Spinix_Verify_Job::start( $opt, $force );
				break;
			case 'repair':
				$opt = array(
					'file' => sanitize_file_name( isset( $raw['file'] ) ? $raw['file'] : '' ),
					'from' => '',
					'to'   => '',
				);
				Spinix_Storage::backup_path( $opt['file'] );
				$job = Spinix_Repair_Job::start( $opt, $force );
				break;
			default:
				throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( 'Unknown operation.' ) ) );
		}
		$status = $job->status();
		if ( in_array( $type, array( 'restore', 'rollback' ), true ) ) {
			$status['token'] = $job->data['token'];
		}
		return $status;
	}

	/**
	 * Load job by request id.
	 *
	 * @return Spinix_Job
	 * @throws Spinix_Error When missing.
	 */
	private static function job() {
		$job = Spinix_Job::load( (string) self::req( 'id' ) );
		if ( ! $job ) {
			throw Spinix_Error::make( 'job_missing' );
		}
		return $job;
	}

	/** @return array */
	private static function a_step() {
		$job = self::job();
		if ( in_array( $job->data['type'], array( 'restore', 'rollback' ), true ) ) {
			throw Spinix_Error::make( 'not_allowed' );
		}
		return $job->step();
	}

	/** @return array */
	private static function a_cancel() {
		return self::job()->cancel();
	}

	/** @return array */
	private static function a_discard() {
		$job = self::job();
		if ( 'restore' === $job->data['type'] ) {
			return $job->abort();
		}
		if ( 'rollback' === $job->data['type'] ) {
			return $job->status();
		}
		$job->discard();
		return $job->status();
	}

	/** @return array */
	private static function a_status() {
		$job = self::job();
		$s   = $job->status();
		if ( in_array( $job->data['type'], array( 'restore', 'rollback' ), true ) ) {
			$s['token'] = $job->data['token'];
		}
		return $s;
	}

	/** @return array */
	private static function a_health() {
		$c = Spinix_Health::checks();
		return array(
			'checks'  => $c,
			'summary' => Spinix_Health::summary( $c ),
		);
	}

	/** @return array */
	private static function a_settings_save() {
		$raw = self::req( 'settings', array() );
		$raw = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$s   = Spinix_Scheduler::save( is_array( $raw ) ? $raw : array() );
		return array(
			'settings' => $s,
			'next_run' => wp_next_scheduled( Spinix_Scheduler::HOOK ),
		);
	}

	/** @return array */
	private static function a_upload_chunk() {
		// Nonce verified in dispatch(). The chunk is validated in Spinix_Uploader::chunk() (upload error codes,
		// .spinix file signature on the first chunk) and stored only inside the protected backups folder.
		$file = isset( $_FILES['chunk'] ) ? $_FILES['chunk'] : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
		return Spinix_Uploader::chunk( (string) self::req( 'upload_id' ), (float) self::req( 'offset', 0 ), (float) self::req( 'total', 0 ), $file );
	}

	/** @return array */
	private static function a_upload_status() {
		return array( 'received' => Spinix_Uploader::received( (string) self::req( 'upload_id' ) ) );
	}

	/** @return array */
	private static function a_upload_finish() {
		return Spinix_Uploader::finish( (string) self::req( 'upload_id' ), (string) self::req( 'name' ), (float) self::req( 'total', 0 ) );
	}

	/**
	 * Plugins and themes (for individual ZIP downloads).
	 *
	 * @return array
	 */
	private static function a_items() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = array();
		foreach ( get_plugins() as $file => $p ) {
			$plugins[] = array(
				'slug'    => $file,
				'name'    => $p['Name'],
				'version' => $p['Version'],
				'active'  => is_plugin_active( $file ),
			);
		}
		$themes = array();
		$cur    = get_stylesheet();
		foreach ( wp_get_themes() as $slug => $t ) {
			$themes[] = array(
				'slug'    => $slug,
				'name'    => $t->get( 'Name' ),
				'version' => $t->get( 'Version' ),
				'active'  => $slug === $cur,
			);
		}
		return array(
			'plugins' => $plugins,
			'themes'  => $themes,
		);
	}

	/** @return array */
	private static function a_log() {
		return array(
			'log'     => Spinix_Log::tail( 300 ),
			'history' => Spinix_Log::history(),
		);
	}

	/** @return array */
	private static function a_rollback_discard() {
		Spinix_Rollback_Job::purge();
		Spinix_Log::add( 'Undo data deleted by user' );
		return array( 'ok' => true );
	}

	/**
	 * Authenticated, resumable download of backups and exports.
	 */
	public static function download() {
		try {
			if ( ! current_user_can( self::cap() ) ) {
				throw Spinix_Error::make( 'not_allowed' );
			}
			check_admin_referer( 'spinix_download' );
			$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
			$name = isset( $_GET['name'] ) ? sanitize_file_name( wp_unslash( $_GET['name'] ) ) : '';
			if ( 'backup' === $kind ) {
				$path = Spinix_Storage::backup_path( $name );
				Spinix_Storage::stream( $path, $name );
			} elseif ( 'export' === $kind ) {
				if ( basename( $name ) !== $name || ! preg_match( '/\.(sql|sql\.gz|zip)$/i', $name ) ) {
					throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( 'Invalid file.' ) ) );
				}
				$path = Spinix_Storage::exports_dir() . '/' . $name;
				if ( ! is_file( $path ) ) {
					throw Spinix_Error::make( 'not_found', array( 'file' => esc_html( $name ) ) );
				}
				$mime = preg_match( '/\.zip$/i', $name ) ? 'application/zip' : ( preg_match( '/\.gz$/i', $name ) ? 'application/gzip' : 'application/sql' );
				Spinix_Storage::stream( $path, $name, $mime );
			}
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( 'Unknown download.' ) ) );
		} catch ( Spinix_Error $e ) {
			wp_die( '<h1>' . esc_html( $e->title ) . '</h1><p>' . esc_html( $e->explanation ) . '</p><ul><li>' . implode( '</li><li>', array_map( 'esc_html', $e->fix ) ) . '</li></ul>', esc_html( $e->title ), array( 'response' => 400, 'back_link' => true ) );
		}
	}
}
