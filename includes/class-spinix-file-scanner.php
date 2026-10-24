<?php
/**
 * Resumable file system scanner.
 *
 * Walks the WordPress root and wp-content (wherever it lives) and writes a list
 * of every file, folder and symlink to back up — including dotfiles such as
 * .htaccess, .user.ini and .well-known/.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_File_Scanner {

	/**
	 * Roots: archive prefix => absolute path.
	 *
	 * @return array
	 */
	public static function roots() {
		/**
		 * Folders mapped to the "root/" and "wp-content/" parts of a backup
		 * (add-ons change them to back up e.g. a staging copy).
		 */
		return (array) apply_filters(
			'spinix_scan_roots',
			array(
				'root'       => Spinix_Paths::root(),
				'wp-content' => Spinix_Paths::content(),
			)
		);
	}

	/**
	 * Map an archive path to an absolute path on THIS site.
	 *
	 * @param string $rel Archive path.
	 * @return string|null
	 */
	public static function to_abs( $rel ) {
		$roots = self::roots();
		$pos   = strpos( $rel, '/' );
		$key   = false === $pos ? $rel : substr( $rel, 0, $pos );
		if ( ! isset( $roots[ $key ] ) ) {
			return null;
		}
		$sub = false === $pos ? '' : substr( $rel, $pos + 1 );
		if ( 'root' === $key && 'wp-config.php' === $sub ) {
			return Spinix_Paths::root() === $roots['root'] ? self::config_path() : $roots['root'] . '/wp-config.php';
		}
		return '' === $sub ? $roots[ $key ] : $roots[ $key ] . '/' . $sub;
	}

	/**
	 * Location of wp-config.php (WordPress allows it one level up).
	 *
	 * @return string
	 */
	public static function config_path() {
		$root = Spinix_Paths::root();
		if ( file_exists( $root . '/wp-config.php' ) ) {
			return $root . '/wp-config.php';
		}
		$up = dirname( $root ) . '/wp-config.php';
		if ( @file_exists( $up ) && ! @file_exists( dirname( $root ) . '/wp-settings.php' ) ) { // phpcs:ignore
			return $up;
		}
		return $root . '/wp-config.php';
	}

	/**
	 * Build absolute exclusion list from backup options.
	 *
	 * @param array $opt Options.
	 * @return array [ 'paths' => [abs => true], 'names' => [name => true], 'max' => bytes ]
	 */
	public static function exclusions( $opt ) {
		$content = Spinix_Paths::content();
		$paths   = array();
		$names   = array();

		$paths[ Spinix_Storage::base_dir() ] = true;

		if ( ! empty( $opt['exclude_media'] ) ) {
			$up = wp_upload_dir( null, false );
			if ( ! empty( $up['basedir'] ) ) {
				$paths[ Spinix_Env::norm( $up['basedir'] ) ] = true;
			}
		}
		if ( ! empty( $opt['exclude_plugins'] ) ) {
			$paths[ Spinix_Paths::plugins() ] = true;
		}
		if ( ! empty( $opt['exclude_themes'] ) ) {
			$paths[ Spinix_Paths::themes() ] = true;
		}
		if ( ! empty( $opt['exclude_cache'] ) ) {
			foreach ( array( 'cache', 'et-cache', 'wphb-cache', 'wpo-cache', 'litespeed', 'boost-cache', 'uploads/cache', 'uploads/wpo-cache' ) as $d ) {
				$paths[ $content . '/' . $d ] = true;
			}
		}
		if ( ! empty( $opt['exclude_other_backups'] ) ) {
			foreach ( array( 'ai1wm-backups', 'updraft', 'backups-dup-lite', 'backups-dup-pro', 'wpvividbackups', 'backup-guard', 'backups', 'uploads/backwpup', 'uploads/wp-migrate-db', 'wp-snapshots', 'backupbuddy_backups', 'uploads/backupbuddy_backups', 'uploads/ithemes-security/backups' ) as $d ) {
				$paths[ $content . '/' . $d ] = true;
			}
		}
		if ( ! empty( $opt['exclude_core'] ) ) {
			$root = Spinix_Paths::root();
			foreach ( array( 'wp-admin', 'wp-includes' ) as $d ) {
				$paths[ $root . '/' . $d ] = true;
			}
		}
		if ( ! empty( $opt['exclude_vcs'] ) ) {
			foreach ( array( '.git', '.svn', '.hg', 'node_modules' ) as $n ) {
				$names[ $n ] = true;
			}
		}
		if ( ! empty( $opt['exclude_paths'] ) && is_array( $opt['exclude_paths'] ) ) {
			foreach ( $opt['exclude_paths'] as $p ) {
				$p = trim( Spinix_Env::norm( $p ), '/' );
				if ( '' === $p || false !== strpos( $p, '..' ) ) {
					continue;
				}
				$paths[ Spinix_Paths::root() . '/' . $p ] = true;
				if ( 0 === strpos( $p, 'wp-content/' ) ) {
					$paths[ $content . '/' . substr( $p, 11 ) ] = true;
				}
			}
		}
		/**
		 * Absolute paths excluded from backups (add-ons add e.g. staging copies).
		 */
		$paths = (array) apply_filters( 'spinix_scan_exclusions', $paths, $opt );
		$max   = ! empty( $opt['max_file_mb'] ) ? (float) $opt['max_file_mb'] * 1048576 : 0;
		return array(
			'paths' => $paths,
			'names' => $names,
			'max'   => $max,
		);
	}

	/**
	 * Initial scan state.
	 *
	 * @param array $opt Options.
	 * @return array
	 */
	public static function init_state( $opt ) {
		if ( ! empty( $opt['include_paths'] ) ) {
			return self::init_include( $opt['include_paths'] );
		}
		$roots   = self::roots();
		$stack   = array( array( 'root', '' ) );
		$content = $roots['wp-content'];
		$root    = $roots['root'];
		// wp-content is scanned under its own prefix wherever it lives.
		$stack[] = array( 'wp-content', '' );
		return array(
			'stack'    => $stack,
			'skip'     => array( $content => true ),
			'files'    => 0,
			'dirs'     => 0,
			'bytes'    => 0,
			'warnings' => array(),
			'cfg_done' => false,
			'external' => 0 !== strpos( $content . '/', $root . '/' ),
		);
	}

	/**
	 * Scan only some paths (relative to the WordPress folder, or wp-content/...).
	 *
	 * @param array $paths Paths.
	 * @return array
	 */
	public static function init_include( $paths ) {
		$roots = self::roots();
		$stack = array();
		$queue = array();
		foreach ( $paths as $p ) {
			$p = trim( Spinix_Env::norm( $p ), '/' );
			if ( '' === $p || false !== strpos( $p, '..' ) ) {
				continue;
			}
			if ( 0 === strpos( $p, 'wp-content/' ) || 'wp-content' === $p ) {
				$key = 'wp-content';
				$sub = ltrim( substr( $p, 10 ), '/' );
			} else {
				$key = 'root';
				$sub = $p;
				$abs = $roots['root'] . '/' . $p;
				if ( 0 === strpos( $abs . '/', $roots['wp-content'] . '/' ) ) {
					$key = 'wp-content';
					$sub = ltrim( substr( $abs, strlen( $roots['wp-content'] ) ), '/' );
				}
			}
			$abs = '' === $sub ? $roots[ $key ] : $roots[ $key ] . '/' . $sub;
			if ( is_dir( $abs ) && ! is_link( $abs ) ) {
				$stack[] = array( $key, $sub );
				if ( '' !== $sub ) {
					$queue[] = array( 'd', 0, $key . '/' . $sub );
				}
			} elseif ( is_file( $abs ) || is_link( $abs ) ) {
				$queue[] = array( is_link( $abs ) ? 'l' : 'f', (float) @filesize( $abs ), $key . '/' . $sub ); // phpcs:ignore
			}
		}
		return array(
			'stack'    => $stack,
			'queue'    => $queue,
			'skip'     => array(),
			'files'    => 0,
			'dirs'     => 0,
			'bytes'    => 0,
			'warnings' => array(),
			'cfg_done' => true,
			'external' => false,
		);
	}

	/**
	 * Scan state for arbitrary folders (used for ZIP exports).
	 *
	 * @param array $roots prefix => absolute folder.
	 * @return array
	 */
	public static function init_custom( $roots ) {
		$stack = array();
		foreach ( $roots as $k => $dir ) {
			$stack[] = array( $k, '' );
		}
		$skip = array();
		if ( isset( $roots['root'], $roots['wp-content'] ) ) {
			$skip[ $roots['wp-content'] ] = true; // Scanned under its own prefix.
		}
		return array(
			'roots'    => $roots,
			'stack'    => $stack,
			'skip'     => $skip,
			'files'    => 0,
			'dirs'     => 0,
			'bytes'    => 0,
			'warnings' => array(),
			'cfg_done' => true,
			'external' => false,
		);
	}

	/**
	 * Scan for a while. Returns true when finished.
	 *
	 * @param array  $st       State (in/out).
	 * @param array  $ex       Exclusions.
	 * @param string $list     List file path.
	 * @param float  $deadline Deadline.
	 * @return bool
	 * @throws Spinix_Error On write failure.
	 */
	public static function step( &$st, $ex, $list, $deadline ) {
		$roots = isset( $st['roots'] ) ? $st['roots'] : self::roots();
		$out   = Spinix_Env::fopen( $list, 'ab' );
		$buf   = '';

		if ( ! empty( $st['queue'] ) ) {
			foreach ( $st['queue'] as $q ) {
				$buf .= $q[0] . "\t" . $q[1] . "\t" . $q[2] . "\n";
				if ( 'd' === $q[0] ) {
					$st['dirs']++;
				} else {
					$st['files']++;
					$st['bytes'] += $q[1];
				}
			}
			$st['queue'] = array();
		}
		if ( ! $st['cfg_done'] ) {
			$st['cfg_done'] = true;
			$cfg            = self::config_path();
			if ( Spinix_Paths::root() === $roots['root'] && dirname( $cfg ) !== $roots['root'] && is_readable( $cfg ) ) {
				$size        = (float) filesize( $cfg );
				$buf        .= "f\t" . $size . "\troot/wp-config.php\n";
				$st['files']++;
				$st['bytes'] += $size;
			}
		}

		while ( ! empty( $st['stack'] ) ) {
			list( $key, $rel ) = array_pop( $st['stack'] );
			$base              = $roots[ $key ];
			$abs               = '' === $rel ? $base : $base . '/' . $rel;
			$items             = @scandir( $abs ); // phpcs:ignore
			if ( false === $items ) {
				$st['warnings'][] = sprintf( /* translators: %s folder */ __( 'Folder could not be read (permission denied): %s', 'spinix-migration' ), $abs );
				continue;
			}
			sort( $items, SORT_STRING );
			foreach ( $items as $name ) {
				if ( '.' === $name || '..' === $name ) {
					continue;
				}
				if ( isset( $ex['names'][ $name ] ) ) {
					continue;
				}
				$child_abs = $abs . '/' . $name;
				$child_rel = '' === $rel ? $name : $rel . '/' . $name;
				if ( isset( $ex['paths'][ $child_abs ] ) || isset( $st['skip'][ $child_abs ] ) ) {
					continue;
				}
				$apath = $key . '/' . $child_rel;
				if ( strlen( $apath ) > 65000 || false !== strpos( $apath, "\n" ) || false !== strpos( $apath, "\t" ) ) {
					$st['warnings'][] = sprintf( /* translators: %s path */ __( 'Skipped a file with an unsupported name: %s', 'spinix-migration' ), $child_abs );
					continue;
				}
				if ( is_link( $child_abs ) ) {
					$target = function_exists( 'readlink' ) && ! Spinix_Env::is_disabled( 'readlink' ) ? @readlink( $child_abs ) : false; // phpcs:ignore
					if ( false !== $target ) {
						$buf .= "l\t0\t" . $apath . "\n";
						$st['files']++;
						$st['links'] = isset( $st['links'] ) ? $st['links'] + 1 : 1;
						continue;
					}
					if ( is_file( $child_abs ) && is_readable( $child_abs ) ) {
						// Link cannot be read as a link: keep the content as a normal file.
						$size        = (float) @filesize( $child_abs ); // phpcs:ignore
						$buf        .= "f\t" . $size . "\t" . $apath . "\n";
						$st['files']++;
						$st['bytes'] += $size;
						$st['warnings'][] = sprintf( /* translators: %s path */ __( 'Symbolic link saved as a normal file (readlink is disabled on this server): %s', 'spinix-migration' ), $child_abs );
					} else {
						$st['warnings'][] = sprintf( /* translators: %s path */ __( 'Symbolic link to a folder could not be backed up (readlink is disabled on this server): %s', 'spinix-migration' ), $child_abs );
					}
					continue;
				}
				if ( is_dir( $child_abs ) ) {
					$buf .= "d\t0\t" . $apath . "\n";
					$st['dirs']++;
					$st['stack'][] = array( $key, $child_rel );
					continue;
				}
				if ( ! is_file( $child_abs ) ) {
					continue; // Sockets, pipes, devices.
				}
				if ( ! is_readable( $child_abs ) ) {
					$st['warnings'][] = sprintf( /* translators: %s file */ __( 'File could not be read (permission denied) and was skipped: %s', 'spinix-migration' ), $child_abs );
					continue;
				}
				$size = (float) @filesize( $child_abs ); // phpcs:ignore
				if ( $ex['max'] > 0 && $size > $ex['max'] ) {
					continue;
				}
				$buf        .= "f\t" . $size . "\t" . $apath . "\n";
				$st['files']++;
				$st['bytes'] += $size;
			}
			if ( strlen( $buf ) > 262144 ) {
				Spinix_Env::write( $out, $buf, $list );
				$buf = '';
			}
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::write( $out, $buf, $list );
		Spinix_Env::close( $out );
		if ( count( $st['warnings'] ) > 500 ) {
			$st['warnings'] = array_slice( $st['warnings'], 0, 500 );
		}
		return empty( $st['stack'] );
	}
}
