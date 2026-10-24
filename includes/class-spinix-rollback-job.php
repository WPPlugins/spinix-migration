<?php
/**
 * Undo the last restore (puts the previous database and files back).
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Rollback_Job extends Spinix_Job {

	const DEL_PREFIX = 'spxdel_';

	/** @return string */
	public static function type() {
		return 'rollback';
	}

	/** @return bool */
	public function cancellable() {
		return false;
	}

	/** @return array */
	protected function stage_defs() {
		return array(
			'database' => array( __( 'Restoring previous database', 'spinix-migration' ), 30 ),
			'files'    => array( __( 'Restoring previous files', 'spinix-migration' ), 60 ),
			'finalize' => array( __( 'Finishing up', 'spinix-migration' ), 10 ),
		);
	}

	/**
	 * Undo information, if an undo point exists.
	 *
	 * @return array|null
	 */
	public static function info() {
		$f = Spinix_Storage::rollback_dir() . '/rollback.json';
		if ( ! is_file( $f ) ) {
			return null;
		}
		$i = Spinix_Env::read_json( $f );
		if ( ! is_array( $i ) || empty( $i['complete'] ) ) {
			return null;
		}
		return $i;
	}

	/**
	 * Delete the undo point (tables and files).
	 */
	public static function purge() {
		try {
			$tables = Spinix_DB::tables_with_prefix( Spinix_Restore_Job::RB_PREFIX );
			if ( $tables ) {
				Spinix_DB::exec( 'SET foreign_key_checks = 0' );
				foreach ( $tables as $t ) {
					Spinix_DB::exec( 'DROP TABLE IF EXISTS ' . Spinix_DB::ident( $t ) );
				}
			}
		} catch ( Spinix_Error $e ) {
			Spinix_Log::add( 'Could not drop undo tables: ' . $e->getMessage(), 'warning' );
		}
		Spinix_Env::rrmdir( Spinix_Storage::rollback_dir() );
	}

	/**
	 * Init.
	 *
	 * @throws Spinix_Error When there is nothing to undo.
	 */
	protected function init() {
		$info = self::info();
		if ( ! $info ) {
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( __( 'There is no restore to undo.', 'spinix-migration' ) ) ) );
		}
		$this->data['state'] = array(
			'info'    => $info,
			'created' => 0,
			'moved'   => false,
		);
		if ( empty( $info['db_swapped'] ) ) {
			$this->skip_stage( 'database' );
			$this->data['stage'] = 'files';
		}
		Spinix_Restore_Job::install_guard( $this->data['token'] );
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 */
	protected function run( $deadline ) {
		$st   = &$this->data['state'];
		$info = $st['info'];
		while ( microtime( true ) < $deadline && 'running' === $this->data['status'] ) {
			switch ( $this->data['stage'] ) {
				case 'database':
					$this->stage( 'database', __( 'Restoring previous database…', 'spinix-migration' ) );
					$prefix  = $info['prefix'];
					$renames = array();
					$drop    = array();
					foreach ( Spinix_DB::tables_with_prefix( $prefix ) as $t ) {
						if ( 0 === strpos( $t, Spinix_Restore_Job::RB_PREFIX ) || 0 === strpos( $t, Spinix_DB_Importer::TMP_PREFIX ) ) {
							continue;
						}
						$del       = substr( self::DEL_PREFIX . substr( $t, strlen( $prefix ) ), 0, 56 ) . substr( md5( $t ), 0, 6 );
						$renames[] = Spinix_DB::ident( $t ) . ' TO ' . Spinix_DB::ident( $del );
						$drop[]    = $del;
					}
					foreach ( $info['tables'] as $rb => $orig ) {
						$renames[] = Spinix_DB::ident( $rb ) . ' TO ' . Spinix_DB::ident( $orig );
					}
					Spinix_DB::exec( 'SET foreign_key_checks = 0' );
					if ( $renames ) {
						Spinix_DB::exec( 'RENAME TABLE ' . implode( ', ', $renames ) );
					}
					foreach ( $drop as $d ) {
						Spinix_DB::exec( 'DROP TABLE IF EXISTS ' . Spinix_DB::ident( $d ) );
					}
					$this->progress( 1 );
					$this->stage( 'files', __( 'Restoring previous files…', 'spinix-migration' ) );
					break;

				case 'files':
					$this->stage( 'files', __( 'Restoring previous files…', 'spinix-migration' ) );
					$dir = $info['dir'];
					// 1) Remove files the restore created.
					$list = $dir . '/created.list';
					if ( is_file( $list ) ) {
						$lines = file( $list, FILE_IGNORE_NEW_LINES );
						$n     = count( $lines );
						for ( $i = $st['created']; $i < $n; $i++ ) {
							$p   = explode( "\t", $lines[ $i ], 2 );
							$abs = isset( $p[1] ) ? Spinix_File_Scanner::to_abs( $p[1] ) : null;
							if ( $abs && 'd' !== $p[0] && ( is_file( $abs ) || is_link( $abs ) ) ) {
								@unlink( $abs ); // phpcs:ignore
							}
							$st['created'] = $i + 1;
							if ( microtime( true ) > $deadline ) {
								return;
							}
						}
						// Folders the restore created (deepest first; only removed when empty).
						$dirs = array();
						foreach ( $lines as $l ) {
							$p = explode( "\t", $l, 2 );
							if ( 'd' === $p[0] && isset( $p[1] ) ) {
								$abs = Spinix_File_Scanner::to_abs( $p[1] );
								if ( $abs ) {
									$dirs[] = $abs;
								}
							}
						}
						rsort( $dirs );
						foreach ( $dirs as $d ) {
							@rmdir( $d ); // phpcs:ignore
						}
					}
					// 2) Put the original files back.
					if ( ! $st['moved'] ) {
						$done = $this->move_back( $dir . '/files', '', $deadline );
						if ( ! $done ) {
							$this->progress( 0.5 );
							return;
						}
						$st['moved'] = true;
					}
					$this->progress( 1 );
					$this->stage( 'finalize' );
					break;

				case 'finalize':
					Spinix_Restore_Job::remove_guard();
					if ( function_exists( 'wp_cache_flush' ) ) {
						wp_cache_flush();
					}
					self::purge();
					$this->complete(
						array(
							'home'    => home_url(),
							'login'   => wp_login_url(),
							'summary' => __( 'Previous site restored', 'spinix-migration' ),
						)
					);
					return;
			}
		}
	}

	/**
	 * Whether a file name ends with a suffix.
	 *
	 * @param string $name   Name.
	 * @param string $suffix Suffix.
	 * @return bool
	 */
	private static function ends_with( $name, $suffix ) {
		return strlen( $name ) > strlen( $suffix ) && substr( $name, -strlen( $suffix ) ) === $suffix;
	}

	/**
	 * Recursively move undo files back into place.
	 *
	 * @param string $base     Undo files root.
	 * @param string $rel      Relative path.
	 * @param float  $deadline Deadline.
	 * @return bool Finished.
	 */
	private function move_back( $base, $rel, $deadline ) {
		$abs_dir = '' === $rel ? $base : $base . '/' . $rel;
		$items   = @scandir( $abs_dir ); // phpcs:ignore
		if ( false === $items ) {
			return true;
		}
		foreach ( $items as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			$child_rel = '' === $rel ? $name : $rel . '/' . $name;
			$src       = $base . '/' . $child_rel;
			$is_dir    = is_dir( $src ) && ! is_link( $src );
			$gz        = ! $is_dir && self::ends_with( $name, Spinix_Restore_Job::UNDO_GZ );
			$orig_rel  = $child_rel;
			if ( $gz ) {
				$orig_rel = substr( $child_rel, 0, -strlen( Spinix_Restore_Job::UNDO_GZ ) );
			} elseif ( ! $is_dir && self::ends_with( $name, Spinix_Restore_Job::UNDO_FILE ) ) {
				$orig_rel = substr( $child_rel, 0, -strlen( Spinix_Restore_Job::UNDO_FILE ) );
			}
			$target = Spinix_File_Scanner::to_abs( $orig_rel );
			if ( null === $target ) {
				continue;
			}
			if ( $gz ) {
				// Compressed undo copy of a file that was rewritten in place.
				$data = gzdecode( (string) Spinix_Env::read( $src ) );
				if ( false === $data ) {
					throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $src ) ) );
				}
				Spinix_Env::mkdir( dirname( $target ) );
				Spinix_Env::put( $target, $data );
				@unlink( $src ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Undo copy inside the plugin's own folder.
				continue;
			}
			if ( $is_dir ) {
				if ( is_link( $target ) || ( file_exists( $target ) && ! is_dir( $target ) ) ) {
					// Something else now sits where the original folder was.
					@unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- File created by the restore that is being undone.
				}
				Spinix_Env::mkdir( $target );
				if ( ! $this->move_back( $base, $child_rel, $deadline ) ) {
					return false;
				}
				continue;
			}
			if ( is_dir( $target ) && ! is_link( $target ) ) {
				Spinix_Env::rrmdir( $target );
			} elseif ( file_exists( $target ) || is_link( $target ) ) {
				@unlink( $target ); // phpcs:ignore
			}
			Spinix_Env::mkdir( dirname( $target ) );
			Spinix_Env::move( $src, $target );
			if ( microtime( true ) > $deadline ) {
				return false;
			}
		}
		return true;
	}
}
