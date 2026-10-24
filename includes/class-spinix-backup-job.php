<?php
/**
 * Full site backup into a single .spinix file.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Backup_Job extends Spinix_Job {

	/** @return string */
	public static function type() {
		return 'backup';
	}

	/** @return array */
	protected function stage_defs() {
		return array(
			'scan'     => array( __( 'Scanning files', 'spinix-migration' ), 5 ),
			'database' => array( __( 'Backing up database', 'spinix-migration' ), 25 ),
			'files'    => array( __( 'Backing up files', 'spinix-migration' ), 65 ),
			'finalize' => array( __( 'Finalizing backup', 'spinix-migration' ), 5 ),
		);
	}

	/**
	 * Normalize options.
	 *
	 * @param array $in Raw.
	 * @return array
	 */
	public static function sanitize_options( $in ) {
		$bools = array( 'exclude_db', 'exclude_media', 'exclude_plugins', 'exclude_themes', 'exclude_cache', 'exclude_other_backups', 'exclude_core', 'exclude_vcs', 'exclude_spam', 'exclude_revisions', 'exclude_transients', 'scheduled' );
		$out   = array();
		foreach ( $bools as $b ) {
			$out[ $b ] = ! empty( $in[ $b ] ) && 'false' !== $in[ $b ] && '0' !== $in[ $b ];
		}
		$out['password']    = isset( $in['password'] ) ? (string) $in['password'] : '';
		$out['note']        = isset( $in['note'] ) ? sanitize_text_field( $in['note'] ) : '';
		$out['max_file_mb'] = isset( $in['max_file_mb'] ) ? max( 0, (float) $in['max_file_mb'] ) : 0;
		$paths              = isset( $in['exclude_paths'] ) ? $in['exclude_paths'] : array();
		if ( is_string( $paths ) ) {
			$paths = preg_split( '/[\r\n,]+/', $paths );
		}
		$out['exclude_paths'] = array_values( array_filter( array_map( 'trim', (array) $paths ) ) );
		$out['kind']          = isset( $in['kind'] ) ? sanitize_key( $in['kind'] ) : ( $out['scheduled'] ? 'scheduled' : 'manual' );
		$out['label']         = isset( $in['label'] ) ? sanitize_file_name( (string) $in['label'] ) : '';
		$inc                  = isset( $in['include_paths'] ) ? $in['include_paths'] : array();
		if ( is_string( $inc ) ) {
			$inc = preg_split( '/[\r\n,]+/', $inc );
		}
		$out['include_paths'] = array_values( array_filter( array_map( 'trim', (array) $inc ) ) );
		$out['meta']          = array();
		/**
		 * Backup options (add-ons can add their own keys, e.g. cloud destinations).
		 *
		 * @param array $out Sanitized options.
		 * @param array $in  Raw input.
		 */
		return (array) apply_filters( 'spinix_backup_options', $out, $in );
	}

	/**
	 * Init.
	 */
	protected function init() {
		$opt                  = $this->data['opt'];
		$name                 = Spinix_Storage::new_backup_name( ! empty( $opt['label'] ) ? $opt['label'] : ( ! empty( $opt['scheduled'] ) ? 'auto' : '' ) );
		$this->data['state']  = array(
			'name'     => $name,
			'part'     => Spinix_Storage::base_dir() . '/' . $name . '.part',
			'list'     => $this->dir() . '/files.list',
			'sql'      => $this->dir() . '/database.sql',
			'scan'     => null,
			'db'       => null,
			'writer'   => null,
			'list_off' => 0,
			'bytes'    => 0,
			'total'    => 0,
			'db_added' => false,
		);
		if ( ! empty( $opt['exclude_db'] ) ) {
			$this->skip_stage( 'database' );
		}
		$this->data['message'] = __( 'Preparing backup…', 'spinix-migration' );
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 */
	protected function run( $deadline ) {
		$st  = &$this->data['state'];
		$opt = $this->data['opt'];
		while ( microtime( true ) < $deadline && 'running' === $this->data['status'] ) {
			switch ( $this->data['stage'] ) {
				case 'scan':
					$this->stage( 'scan', __( 'Scanning files…', 'spinix-migration' ) );
					if ( null === $st['scan'] ) {
						Spinix_Health::require_for( 'backup' );
						$st['scan'] = Spinix_File_Scanner::init_state( $opt );
						@unlink( $st['list'] ); // phpcs:ignore
					}
					$ex   = Spinix_File_Scanner::exclusions( $opt );
					$done = Spinix_File_Scanner::step( $st['scan'], $ex, $st['list'], $deadline );
					$this->progress( $done ? 1 : 0.5, sprintf( /* translators: 1: files 2: size */ __( 'Found %1$s files (%2$s)…', 'spinix-migration' ), number_format_i18n( $st['scan']['files'] ), size_format( $st['scan']['bytes'], 1 ) ) );
					if ( $done ) {
						/**
						 * File list is complete (add-ons can inspect it, e.g. for incremental backups).
						 */
						do_action( 'spinix_backup_scanned', $this, $st['list'] );
						foreach ( $st['scan']['warnings'] as $w ) {
							$this->warn( $w );
						}
						$st['scan']['warnings'] = array();
						// Make sure there is room for the backup (compressed, roughly).
						Spinix_Env::require_space( Spinix_Storage::base_dir(), $st['scan']['bytes'] * 0.6 + 50 * 1048576 );
						$this->stage( empty( $opt['exclude_db'] ) ? 'database' : 'files' );
					}
					break;

				case 'database':
					if ( null === $st['db'] ) {
						@unlink( $st['sql'] ); // phpcs:ignore
						/**
						 * Database export options for a backup (add-ons can add tables, where, rename).
						 */
						$db_opt   = (array) apply_filters(
							'spinix_backup_db_options',
							array(
								'exclude_spam'       => $opt['exclude_spam'],
								'exclude_revisions'  => $opt['exclude_revisions'],
								'exclude_transients' => $opt['exclude_transients'],
							),
							$this
						);
						$st['db'] = Spinix_DB_Exporter::init_state( $st['sql'], $db_opt );
						$this->rebalance();
					}
					$done = Spinix_DB_Exporter::step( $st['db'], $deadline );
					$t    = $st['db']['i'] < count( $st['db']['tables'] ) ? $st['db']['tables'][ $st['db']['i'] ]['name'] : '';
					$this->progress(
						Spinix_DB_Exporter::progress( $st['db'] ),
						$t ? sprintf( /* translators: 1: table 2: rows */ __( 'Exporting table %1$s (%2$s rows done)…', 'spinix-migration' ), $t, number_format_i18n( $st['db']['rows_done'] ) ) : ''
					);
					if ( $done ) {
						$this->stage( 'files' );
					}
					break;

				case 'files':
					$this->stage( 'files' );
					$this->archive_files( $deadline );
					break;

				case 'finalize':
					$this->finalize();
					return;
			}
		}
	}

	/**
	 * Adjust stage weights to the real sizes.
	 */
	private function rebalance() {
		$st    = $this->data['state'];
		$fb    = (float) $st['scan']['bytes'];
		$db    = $st['db'] ? (float) $st['db']['bytes_est'] : 0;
		$total = max( 1, $fb + $db );
		if ( isset( $this->data['stages']['database'] ) && 'skipped' !== $this->data['stages']['database']['status'] ) {
			$this->data['stages']['database']['weight'] = max( 5, round( 90 * $db / $total ) );
		}
		$this->data['stages']['files']['weight'] = max( 5, round( 90 * $fb / $total ) );
	}

	/**
	 * Add files to the archive.
	 *
	 * @param float $deadline Deadline.
	 */
	private function archive_files( $deadline ) {
		$st  = &$this->data['state'];
		$opt = $this->data['opt'];
		if ( null === $st['writer'] ) {
			$st['writer'] = Spinix_Archive_Writer::create( $st['part'], '' !== $opt['password'] ? $opt['password'] : null );
			$st['total']  = (float) $st['scan']['bytes'] + ( is_file( $st['sql'] ) ? (float) filesize( $st['sql'] ) : 0 );
			$st['bytes']  = 0;
		}
		$w   = new Spinix_Archive_Writer( $st['writer'], '' !== $opt['password'] ? $opt['password'] : null );
		$pfilter = has_filter( 'spinix_archive_path' );
		$filter = has_filter( 'spinix_archive_include' );
		$in  = Spinix_Env::fopen( $st['list'], 'rb' );
		fseek( $in, (int) $st['list_off'] );
		$paused = false;
		$last   = '';
		try {
			while ( true ) {
				$line = fgets( $in );
				if ( false === $line ) {
					break;
				}
				$parts = explode( "\t", rtrim( $line, "\n" ), 3 );
				if ( count( $parts ) < 3 ) {
					$st['list_off'] = ftell( $in );
					continue;
				}
				list( $type, $size, $rel ) = $parts;
				$abs  = Spinix_File_Scanner::to_abs( $rel );
				$last = $rel;
				if ( $filter && ! apply_filters( 'spinix_archive_include', true, $rel, $abs, (float) $size, $this, $type ) ) {
					$st['bytes']   += 'f' === $type ? (float) $size : 0;
					$st['list_off'] = ftell( $in );
					continue;
				}
				$arel = $pfilter ? (string) apply_filters( 'spinix_archive_path', $rel, $this ) : $rel;
				if ( 'd' === $type ) {
					$w->add_dir( $arel, (int) @filemtime( $abs ), (int) ( @fileperms( $abs ) & 0777 ) ); // phpcs:ignore
				} elseif ( 'l' === $type ) {
					$target = @readlink( $abs ); // phpcs:ignore
					if ( false !== $target ) {
						$w->add_link( $arel, $target );
						if ( ! isset( $st['links'] ) ) {
							$st['links'] = array();
						}
						if ( count( $st['links'] ) < 200 ) {
							$st['links'][] = array( $rel, $target );
						}
						$st['link_count'] = isset( $st['link_count'] ) ? $st['link_count'] + 1 : 1;
					}
				} else {
					if ( ! is_file( $abs ) ) {
						$this->warn( sprintf( /* translators: %s file */ __( 'File disappeared during backup and was skipped: %s', 'spinix-migration' ), $abs ) );
						$st['list_off'] = ftell( $in );
						continue;
					}
					$before = $w->current_done();
					try {
						$finished = $w->add_file( $abs, $arel, $deadline );
					} catch ( Spinix_Error $e ) {
						if ( 'file_not_readable' === $e->key || 'not_found' === $e->key ) {
							$w->abort_current();
							$this->warn( sprintf( /* translators: %s file */ __( 'File could not be read and was skipped: %s', 'spinix-migration' ), $abs ) );
							$st['list_off'] = ftell( $in );
							continue;
						}
						throw $e;
					}
					if ( ! $finished ) {
						$st['bytes'] += $w->current_done() - $before;
						$paused       = true;
						break;
					}
					$st['bytes'] += max( 0, (float) $size - $before );
				}
				$st['list_off'] = ftell( $in );
				if ( microtime( true ) > $deadline ) {
					$paused = true;
					break;
				}
			}
			Spinix_Env::close( $in );

			if ( ! $paused && empty( $opt['exclude_db'] ) && ! $st['db_added'] ) {
				$before   = $w->current_done();
				$finished = $w->add_file( $st['sql'], 'spinix/database.sql', $deadline );
				if ( $finished ) {
					$st['db_added'] = true;
					$st['bytes']   += max( 0, (float) filesize( $st['sql'] ) - $before );
				} else {
					$st['bytes'] += $w->current_done() - $before;
					$paused       = true;
					$last         = 'database.sql';
				}
			}
		} finally {
			$st['writer'] = $w->state();
			$w->close();
		}
		$this->progress(
			$st['total'] > 0 ? min( 1, $st['bytes'] / $st['total'] ) : 1,
			sprintf(
				/* translators: 1: done 2: total 3: file */
				__( 'Backed up %1$s of %2$s · %3$s', 'spinix-migration' ),
				size_format( $st['bytes'], 1 ),
				size_format( $st['total'], 1 ),
				$last
			)
		);
		if ( ! $paused ) {
			$this->stage( 'finalize', __( 'Finalizing backup…', 'spinix-migration' ) );
		}
	}

	/**
	 * Write the manifest and publish the backup file.
	 */
	private function finalize() {
		global $wpdb, $wp_version;
		$st   = &$this->data['state'];
		$opt  = $this->data['opt'];
		$w    = new Spinix_Archive_Writer( $st['writer'], '' !== $opt['password'] ? $opt['password'] : null );
		$up   = wp_upload_dir( null, false );
		$cfg  = Spinix_File_Scanner::config_path();
		$includes = array(
			'database' => empty( $opt['exclude_db'] ),
			'media'    => empty( $opt['exclude_media'] ),
			'plugins'  => empty( $opt['exclude_plugins'] ),
			'themes'   => empty( $opt['exclude_themes'] ),
			'core'     => empty( $opt['exclude_core'] ),
		);
		$plugins = array();
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		foreach ( (array) get_option( 'active_plugins', array() ) as $p ) {
			$plugins[] = array(
				'file'    => $p,
				'name'    => isset( $all[ $p ] ) ? $all[ $p ]['Name'] : $p,
				'version' => isset( $all[ $p ] ) ? $all[ $p ]['Version'] : '',
			);
		}
		$theme    = wp_get_theme();
		$manifest = array(
			'format'         => Spinix_Archive::VERSION,
			'plugin_version' => SPINIX_VERSION,
			'created'        => time(),
			'note'           => $opt['note'],
			'scheduled'      => ! empty( $opt['scheduled'] ),
			'site'           => array(
				'home'                => get_option( 'home' ),
				'siteurl'             => get_option( 'siteurl' ),
				'name'                => get_option( 'blogname' ),
				'abspath'             => Spinix_Paths::root(),
				'content_dir'         => Spinix_Paths::content(),
				'uploads_dir'         => isset( $up['basedir'] ) ? Spinix_Env::norm( $up['basedir'] ) : '',
				'table_prefix'        => $wpdb->base_prefix,
				'wp_version'          => $wp_version,
				'php_version'         => PHP_VERSION,
				'db_version'          => Spinix_DB::server_version(),
				'db_charset'          => defined( 'DB_CHARSET' ) ? DB_CHARSET : '',
				'multisite'           => is_multisite(),
				'permalink_structure' => get_option( 'permalink_structure' ),
				'theme'               => $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ),
				'plugins'             => $plugins,
				'locale'              => get_locale(),
				'config_location'     => dirname( $cfg ) === Spinix_Paths::root() ? 'root' : 'parent',
				'spinix_dir'          => dirname( SPINIX_BASENAME ),
				'server'              => Spinix_Env::server_software(),
			),
			'includes'       => $includes,
			'stats'          => array(
				'files'    => $st['scan']['files'],
				'dirs'     => $st['scan']['dirs'],
				'bytes'    => $st['scan']['bytes'],
				'db_rows'  => $st['db'] ? $st['db']['rows_done'] : 0,
				'db_bytes' => is_file( $st['sql'] ) ? filesize( $st['sql'] ) : 0,
				'tables'   => $st['db'] ? count( $st['db']['tables'] ) : 0,
				'symlinks' => isset( $st['link_count'] ) ? $st['link_count'] : 0,
			),
			'symlinks'       => isset( $st['links'] ) ? $st['links'] : array(),
			'warnings'       => count( $this->data['warnings'] ),
		);
		$manifest['kind'] = isset( $opt['kind'] ) ? $opt['kind'] : 'manual';
		$manifest['meta'] = isset( $opt['meta'] ) ? $opt['meta'] : array();
		/**
		 * Manifest stored inside the backup.
		 */
		$manifest = (array) apply_filters( 'spinix_backup_manifest', $manifest, $this );
		$public   = array(
			'kind'       => $manifest['kind'],
			'meta'       => $manifest['meta'],
			'created'    => $manifest['created'],
			'home'       => $manifest['site']['home'],
			'wp_version' => $wp_version,
			'includes'   => $includes,
			'note'       => $opt['note'],
			'scheduled'  => ! empty( $opt['scheduled'] ),
			'stats'      => $manifest['stats'],
		);
		$w->finish( $manifest, $public );
		$st['writer'] = $w->state();
		$w->close();

		$final = Spinix_Storage::base_dir() . '/' . Spinix_Storage::unique_name( Spinix_Storage::base_dir(), $st['name'] );
		Spinix_Env::move( $st['part'], $final );
		$size = (float) filesize( $final );
		$this->remove_work_files();
		// Never keep the password on disk.
		$this->data['opt']['password'] = '' !== $opt['password'] ? '***' : '';
		$this->complete(
			array(
				'file'      => basename( $final ),
				'size'      => $size,
				'size_h'    => size_format( $size, 1 ),
				'files'     => $st['scan']['files'],
				'db_rows'   => $manifest['stats']['db_rows'],
				'encrypted' => '' !== $opt['password'],
				'summary'   => sprintf( /* translators: 1: file 2: size */ __( '%1$s (%2$s)', 'spinix-migration' ), basename( $final ), size_format( $size, 1 ) ),
			)
		);
	}

	/**
	 * Cancel cleanup: remove the partial backup.
	 */
	protected function cleanup_on_cancel() {
		$st = $this->data['state'];
		if ( ! empty( $st['part'] ) && is_file( $st['part'] ) ) {
			@unlink( $st['part'] ); // phpcs:ignore
		}
		$this->data['opt']['password'] = '';
		parent::cleanup_on_cancel();
	}
}
