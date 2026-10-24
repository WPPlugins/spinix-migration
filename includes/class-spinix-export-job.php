<?php
/**
 * Exports: database dump (.sql / .sql.gz), website files ZIP, single plugin or theme ZIP.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Export_Job extends Spinix_Job {

	/** @return string */
	public static function type() {
		return 'export';
	}

	/** @return array */
	protected function stage_defs() {
		$kind = isset( $this->data['opt']['kind'] ) ? $this->data['opt']['kind'] : 'database';
		if ( 'database' === $kind ) {
			return array(
				'database' => array( __( 'Exporting database', 'spinix-migration' ), 85 ),
				'compress' => array( __( 'Compressing', 'spinix-migration' ), 10 ),
				'finalize' => array( __( 'Preparing download', 'spinix-migration' ), 5 ),
			);
		}
		return array(
			'scan'     => array( __( 'Scanning files', 'spinix-migration' ), 5 ),
			'zip'      => array( __( 'Creating ZIP file', 'spinix-migration' ), 90 ),
			'finalize' => array( __( 'Preparing download', 'spinix-migration' ), 5 ),
		);
	}

	/**
	 * Sanitize options.
	 *
	 * @param array $in Raw.
	 * @return array
	 * @throws Spinix_Error On invalid input.
	 */
	public static function sanitize_options( $in ) {
		$kind = isset( $in['kind'] ) ? sanitize_key( $in['kind'] ) : '';
		if ( ! in_array( $kind, array( 'database', 'files', 'plugin', 'theme' ), true ) ) {
			throw Spinix_Error::make( 'invalid_request', array( 'reason' => esc_html( 'Unknown export type.' ) ) );
		}
		$out = array(
			'kind'  => $kind,
			'gzip'  => ! empty( $in['gzip'] ) && 'false' !== $in['gzip'],
			'scope' => isset( $in['scope'] ) ? sanitize_key( $in['scope'] ) : 'all',
			'slug'  => isset( $in['slug'] ) ? sanitize_text_field( wp_unslash( $in['slug'] ) ) : '',
		);
		$out['exclude_spam']       = ! empty( $in['exclude_spam'] ) && 'false' !== $in['exclude_spam'];
		$out['exclude_revisions']  = ! empty( $in['exclude_revisions'] ) && 'false' !== $in['exclude_revisions'];
		$out['exclude_transients'] = ! empty( $in['exclude_transients'] ) && 'false' !== $in['exclude_transients'];
		$out['exclude_cache']      = ! empty( $in['exclude_cache'] ) && 'false' !== $in['exclude_cache'];
		$pairs                     = array();
		if ( ! empty( $in['replace'] ) && is_array( $in['replace'] ) ) {
			foreach ( $in['replace'] as $p ) {
				if ( is_array( $p ) && isset( $p[0], $p[1] ) && '' !== (string) $p[0] ) {
					$pairs[] = array( (string) wp_unslash( $p[0] ), (string) wp_unslash( $p[1] ) );
				}
			}
		}
		$out['replace'] = $pairs;
		/**
		 * Export options (add-ons can add keys such as anonymization).
		 */
		return (array) apply_filters( 'spinix_export_options', $out, $in );
	}

	/**
	 * Roots to zip for a files/plugin/theme export.
	 *
	 * @return array [ roots map, single file or null, download base name ]
	 * @throws Spinix_Error When not found.
	 */
	private function targets() {
		$o    = $this->data['opt'];
		$host = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		if ( 'plugin' === $o['kind'] ) {
			$slug = $o['slug'];
			if ( ! function_exists( 'get_plugins' ) ) {
				require_once ABSPATH . 'wp-admin/includes/plugin.php';
			}
			$all = get_plugins();
			if ( ! isset( $all[ $slug ] ) ) {
				throw Spinix_Error::make( 'not_found', array( 'file' => esc_html( $slug ) ) );
			}
			$dir = dirname( $slug );
			if ( '.' === $dir ) {
				return array( array(), Spinix_Paths::plugin( $slug ), sanitize_file_name( basename( $slug, '.php' ) ) );
			}
			$ver = sanitize_file_name( $all[ $slug ]['Version'] );
			return array( array( $dir => Spinix_Paths::plugin( $dir ) ), null, $dir . ( $ver ? '.' . $ver : '' ) );
		}
		if ( 'theme' === $o['kind'] ) {
			$theme = wp_get_theme( $o['slug'] );
			if ( ! $theme->exists() ) {
				throw Spinix_Error::make( 'not_found', array( 'file' => esc_html( $o['slug'] ) ) );
			}
			$ver = sanitize_file_name( $theme->get( 'Version' ) );
			return array( array( $theme->get_stylesheet() => Spinix_Env::norm( $theme->get_stylesheet_directory() ) ), null, $theme->get_stylesheet() . ( $ver ? '.' . $ver : '' ) );
		}
		switch ( $o['scope'] ) {
			case 'wp-content':
				return array( array( 'wp-content' => Spinix_Paths::content() ), null, $host . '-wp-content' );
			case 'uploads':
				$up = wp_upload_dir( null, false );
				return array( array( 'uploads' => Spinix_Env::norm( $up['basedir'] ) ), null, $host . '-uploads' );
			case 'plugins':
				return array( array( 'plugins' => Spinix_Paths::plugins() ), null, $host . '-plugins' );
			case 'themes':
				return array( array( 'themes' => Spinix_Paths::themes() ), null, $host . '-themes' );
			default:
				$roots = Spinix_File_Scanner::roots();
				return array( $roots, null, $host . '-files' );
		}
	}

	/**
	 * Init.
	 */
	protected function init() {
		$o = $this->data['opt'];
		$this->data['state'] = array(
			'stamp' => gmdate( 'Ymd-His' ),
			'rand'  => substr( Spinix_Env::token( 4 ), 0, 6 ),
			'list'  => $this->dir() . '/files.list',
			'scan'  => null,
			'zip'   => null,
			'off'   => 0,
			'db'    => null,
			'gz'    => 0,
			'bytes' => 0,
		);
		if ( 'database' === $o['kind'] && ! $o['gzip'] ) {
			$this->skip_stage( 'compress' );
		}
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 */
	protected function run( $deadline ) {
		$st = &$this->data['state'];
		$o  = $this->data['opt'];
		while ( microtime( true ) < $deadline && 'running' === $this->data['status'] ) {
			switch ( $this->data['stage'] ) {
				case 'database':
					$this->stage( 'database', __( 'Exporting database…', 'spinix-migration' ) );
					if ( null === $st['db'] ) {
						Spinix_Health::require_for( 'export' );
						$host       = sanitize_file_name( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
						$st['name'] = $host . '-database-' . $st['stamp'] . '-' . $st['rand'] . '.sql';
						$st['path'] = Spinix_Storage::exports_dir() . '/' . $st['name'];
						$st['db']   = Spinix_DB_Exporter::init_state( $st['path'], $o );
					}
					$done = Spinix_DB_Exporter::step( $st['db'], $deadline );
					$t    = $st['db']['i'] < count( $st['db']['tables'] ) ? $st['db']['tables'][ $st['db']['i'] ]['name'] : '';
					$this->progress( Spinix_DB_Exporter::progress( $st['db'] ), $t ? sprintf( /* translators: %s table */ __( 'Exporting table %s…', 'spinix-migration' ), $t ) : '' );
					if ( $done ) {
						$this->stage( $o['gzip'] ? 'compress' : 'finalize' );
					}
					break;

				case 'compress':
					$this->stage( 'compress', __( 'Compressing…', 'spinix-migration' ) );
					$gz   = $st['path'] . '.gz';
					$size = (float) filesize( $st['path'] );
					$in   = Spinix_Env::fopen( $st['path'], 'rb' );
					$out  = Spinix_Env::fopen( $gz, $st['gz'] > 0 ? 'r+b' : 'wb' );
					if ( $st['gz'] > 0 ) {
						ftruncate( $out, (int) $st['gz_pos'] );
						fseek( $out, 0, SEEK_END );
					}
					fseek( $in, (int) $st['gz'] );
					while ( ! feof( $in ) ) {
						$chunk = fread( $in, 8388608 ); // phpcs:ignore
						if ( false === $chunk || '' === $chunk ) {
							break;
						}
						Spinix_Env::write( $out, gzencode( $chunk, 6 ), $gz );
						$st['gz']     = ftell( $in );
						$st['gz_pos'] = ftell( $out );
						if ( microtime( true ) > $deadline ) {
							break;
						}
					}
					$eof = feof( $in ) || $st['gz'] >= $size;
					Spinix_Env::close( $in );
					Spinix_Env::close( $out );
					$this->progress( $size > 0 ? $st['gz'] / $size : 1 );
					if ( $eof ) {
						@unlink( $st['path'] ); // phpcs:ignore
						$st['path'] = $gz;
						$st['name'] = $st['name'] . '.gz';
						$this->stage( 'finalize' );
					}
					break;

				case 'scan':
					$this->stage( 'scan', __( 'Scanning files…', 'spinix-migration' ) );
					list( $roots, $single, $base ) = $this->targets();
					$st['name'] = $base . ( 'files' === $o['kind'] ? '-' . $st['stamp'] : '' ) . '-' . $st['rand'] . '.zip';
					$st['path'] = Spinix_Storage::exports_dir() . '/' . $st['name'];
					if ( null !== $single ) {
						$st['single'] = $single;
						$st['total']  = (float) filesize( $single );
						$this->stage( 'zip' );
						break;
					}
					if ( null === $st['scan'] ) {
						Spinix_Health::require_for( 'export' );
						$st['scan'] = Spinix_File_Scanner::init_custom( $roots );
						@unlink( $st['list'] ); // phpcs:ignore
					}
					$ex   = Spinix_File_Scanner::exclusions( array( 'exclude_cache' => $o['exclude_cache'] ) );
					$done = Spinix_File_Scanner::step( $st['scan'], $ex, $st['list'], $deadline );
					$this->progress( $done ? 1 : 0.5, sprintf( /* translators: %s count */ __( 'Found %s files…', 'spinix-migration' ), number_format_i18n( $st['scan']['files'] ) ) );
					if ( $done ) {
						foreach ( $st['scan']['warnings'] as $w ) {
							$this->warn( $w );
						}
						$st['scan']['warnings'] = array();
						$st['total']            = max( 1, (float) $st['scan']['bytes'] );
						Spinix_Env::require_space( Spinix_Storage::exports_dir(), $st['total'] + 20 * 1048576 );
						$this->stage( 'zip' );
					}
					break;

				case 'zip':
					$this->stage( 'zip', __( 'Creating ZIP file…', 'spinix-migration' ) );
					$this->zip_step( $deadline );
					break;

				case 'finalize':
					$size = (float) filesize( $st['path'] );
					$this->remove_work_files();
					$this->complete(
						array(
							'download' => $st['name'],
							'size'     => $size,
							'size_h'   => size_format( $size, 1 ),
							'summary'  => $st['name'] . ' (' . size_format( $size, 1 ) . ')',
						)
					);
					return;
			}
		}
	}

	/**
	 * Add files to the ZIP.
	 *
	 * @param float $deadline Deadline.
	 */
	private function zip_step( $deadline ) {
		$st = &$this->data['state'];
		if ( null === $st['zip'] ) {
			$st['zip'] = Spinix_Zip_Writer::create( $st['path'] );
		}
		$z = new Spinix_Zip_Writer( $st['zip'] );
		try {
			if ( ! empty( $st['single'] ) ) {
				$done = $z->add_file( $st['single'], basename( $st['single'] ), $deadline );
				if ( $done ) {
					$z->finish();
					$st['zip'] = $z->state();
					$this->stage( 'finalize' );
				}
				return;
			}
			$roots  = $st['scan']['roots'];
			$strip  = ( 'files' === $this->data['opt']['kind'] && 'all' === $this->data['opt']['scope'] );
			$in     = Spinix_Env::fopen( $st['list'], 'rb' );
			fseek( $in, (int) $st['off'] );
			$paused = false;
			while ( ( $line = fgets( $in ) ) !== false ) { // phpcs:ignore
				$p = explode( "\t", rtrim( $line, "\n" ), 3 );
				if ( count( $p ) < 3 ) {
					$st['off'] = ftell( $in );
					continue;
				}
				list( $type, $size, $rel ) = $p;
				$pos  = strpos( $rel, '/' );
				$key  = substr( $rel, 0, $pos );
				$abs  = $roots[ $key ] . substr( $rel, $pos );
				$name = $strip && 0 === strpos( $rel, 'root/' ) ? substr( $rel, 5 ) : $rel;
				if ( 'd' === $type ) {
					$z->add_dir( $name, (int) @filemtime( $abs ) ); // phpcs:ignore
				} elseif ( 'f' === $type || ( 'l' === $type && is_file( $abs ) ) ) {
					if ( ! is_readable( $abs ) ) {
						$this->warn( sprintf( /* translators: %s file */ __( 'File could not be read and was skipped: %s', 'spinix-migration' ), $abs ) );
						$st['off'] = ftell( $in );
						continue;
					}
					$cur_before = $z->state()['cur'] ? $z->state()['cur']['done'] : 0;
					if ( ! $z->add_file( $abs, $name, $deadline ) ) {
						$st['bytes'] += $z->state()['cur']['done'] - $cur_before;
						$paused       = true;
						break;
					}
					$st['bytes'] += max( 0, (float) $size - $cur_before );
				}
				$st['off'] = ftell( $in );
				if ( microtime( true ) > $deadline ) {
					$paused = true;
					break;
				}
			}
			Spinix_Env::close( $in );
			$this->progress( min( 1, $st['bytes'] / max( 1, $st['total'] ) ), sprintf( /* translators: 1: done 2: total */ __( 'Zipped %1$s of %2$s…', 'spinix-migration' ), size_format( $st['bytes'], 1 ), size_format( $st['total'], 1 ) ) );
			if ( ! $paused ) {
				$z->finish();
				$this->stage( 'finalize' );
			}
		} finally {
			$st['zip'] = $z->state();
			$z->close();
		}
	}

	/**
	 * Cancel cleanup.
	 */
	protected function cleanup_on_cancel() {
		$st = $this->data['state'];
		foreach ( array( 'path' ) as $k ) {
			if ( ! empty( $st[ $k ] ) ) {
				@unlink( $st[ $k ] ); // phpcs:ignore
				@unlink( $st[ $k ] . '.gz' ); // phpcs:ignore
				@unlink( $st[ $k ] . '.cd' ); // phpcs:ignore
			}
		}
		parent::cleanup_on_cancel();
	}
}
