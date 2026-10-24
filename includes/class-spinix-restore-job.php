<?php
/**
 * Safe restore / migration.
 *
 * 1. check       Validate the backup, capture this site's details.
 * 2. extract     Unpack files into a private staging folder (live site untouched).
 * 3. database    Import tables under a temporary prefix (live site untouched).
 * 4. replace     Change URLs/paths/table prefix in the temporary tables.
 * 5. permissions Make sure every file can be moved into place BEFORE changing anything.
 * 6. swap        Move files into place (old files kept for undo) and switch the
 *                database in ONE atomic RENAME TABLE statement.
 * 7. finalize    wp-config.php, .htaccess, drop-ins, caches, permalinks.
 *
 * Steps 6-7 take seconds. Everything before them can fail or be interrupted without
 * touching the live site.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Restore_Job extends Spinix_Job {

	/** Suffix of compressed undo copies of files that are rewritten in place (wp-config.php, .htaccess…). */
	const UNDO_GZ = '.spinix-undo.gz';

	/** Suffix of original files moved aside for undo (so they are never run as .php from the undo folder). */
	const UNDO_FILE = '.spinix-undo';

	const RB_PREFIX = 'spxrb_';

	/** @return string */
	public static function type() {
		return 'restore';
	}

	/** @return bool No cancel once a restore has started. */
	public function cancellable() {
		return false;
	}

	/**
	 * Can the restore still be aborted without touching the live site?
	 *
	 * @return bool
	 */
	public function abortable() {
		return in_array( $this->data['stage'], array( 'check', 'extract', 'database', 'replace', 'permissions' ), true ) && in_array( $this->data['status'], array( 'paused', 'running' ), true );
	}

	/** @return array */
	public function status() {
		$s              = parent::status();
		$s['abortable'] = $this->abortable();
		$s['token']     = null;
		return $s;
	}

	/** @return array */
	protected function stage_defs() {
		return array(
			'check'       => array( __( 'Checking backup', 'spinix-migration' ), 3 ),
			'extract'     => array( __( 'Extracting files', 'spinix-migration' ), 40 ),
			'database'    => array( __( 'Importing database', 'spinix-migration' ), 30 ),
			'replace'     => array( __( 'Updating URLs & paths', 'spinix-migration' ), 12 ),
			'permissions' => array( __( 'Checking permissions', 'spinix-migration' ), 2 ),
			'swap'        => array( __( 'Activating restored site', 'spinix-migration' ), 10 ),
			'finalize'    => array( __( 'Finishing up', 'spinix-migration' ), 3 ),
			'selftest'    => array( __( 'Testing the restored site', 'spinix-migration' ), 3 ),
		);
	}

	/**
	 * Normalize options.
	 *
	 * @param array $in Raw.
	 * @return array
	 */
	public static function sanitize_options( $in ) {
		$out = array(
			'file'     => isset( $in['file'] ) ? sanitize_file_name( $in['file'] ) : '',
			'password' => isset( $in['password'] ) ? (string) $in['password'] : '',
		);
		foreach ( array( 'restore_db', 'restore_media', 'restore_plugins', 'restore_themes', 'restore_other' ) as $k ) {
			$out[ $k ] = ! isset( $in[ $k ] ) || ( ! empty( $in[ $k ] ) && 'false' !== $in[ $k ] && '0' !== $in[ $k ] );
		}
		foreach ( array( 'keep_config', 'discourage_search' ) as $k ) {
			$out[ $k ] = ! empty( $in[ $k ] ) && 'false' !== $in[ $k ] && '0' !== $in[ $k ];
		}
		/**
		 * Restore options (add-ons can add their own keys).
		 */
		return (array) apply_filters( 'spinix_restore_options', $out, $in );
	}

	/**
	 * Init.
	 */
	protected function init() {
		$this->data['secret']  = Spinix_Env::token( 16 );
		$this->data['state']   = array(
			'staging'  => $this->dir() . '/staging-' . $this->data['secret'],
			'staged'   => $this->dir() . '/staged.list',
			'sql'      => $this->dir() . '/database.sql',
			'off'      => 0,
			'est'      => null,
			'done'     => 0,
			'total'    => 1,
			'import'   => null,
			'sr'       => null,
			'perm_off' => 0,
			'swap_off' => 0,
			'db_swapped' => false,
		);
		$this->data['message'] = __( 'Checking backup…', 'spinix-migration' );
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 */
	protected function run( $deadline ) {
		while ( microtime( true ) < $deadline && 'running' === $this->data['status'] ) {
			switch ( $this->data['stage'] ) {
				case 'check':
					$this->do_check();
					break;
				case 'extract':
					$this->do_extract( $deadline );
					break;
				case 'database':
					$this->do_database( $deadline );
					break;
				case 'replace':
					$this->do_replace( $deadline );
					break;
				case 'permissions':
					$this->do_permissions( $deadline );
					break;
				case 'swap':
					$this->do_swap( $deadline );
					break;
				case 'finalize':
					$this->do_finalize();
					break;
				case 'selftest':
					$this->do_selftest();
					break;
				default:
					return;
			}
		}
	}

	/**
	 * Open the archive.
	 *
	 * @return Spinix_Archive_Reader
	 */
	private function reader() {
		$r = new Spinix_Archive_Reader( Spinix_Storage::backup_path( $this->data['opt']['file'] ) );
		if ( $r->encrypted() ) {
			$r->unlock( $this->data['opt']['password'] );
		}
		return $r;
	}

	/**
	 * Stage 1: checks and capture of this site's details.
	 */
	private function do_check() {
		global $wpdb;
		$this->stage( 'check', __( 'Checking backup…', 'spinix-migration' ) );
		Spinix_Health::require_for( 'restore' );
		$opt = $this->data['opt'];
		$r   = $this->reader();
		$man = $r->manifest();
		$r->close();
		if ( ! empty( $man['site']['multisite'] ) !== is_multisite() ) {
			throw Spinix_Error::make( 'multisite', array( 'reason' => esc_html( is_multisite() ? __( 'This backup is from a single site, but this website is a Multisite network.', 'spinix-migration' ) : __( 'This backup was made from a Multisite network, but this website is a single site.', 'spinix-migration' ) ) ) );
		}
		if ( ! empty( $man['site']['multisite'] ) && ! Spinix_Plugin::multisite_supported() ) {
			throw Spinix_Error::make( 'multisite', array( 'reason' => esc_html( __( 'This backup was made from a Multisite network.', 'spinix-migration' ) ) ) );
		}
		if ( ! $opt['restore_db'] && ! $opt['restore_media'] && ! $opt['restore_plugins'] && ! $opt['restore_themes'] && ! $opt['restore_other'] ) {
			throw Spinix_Error::make( 'nothing_selected' );
		}
		if ( empty( $man['includes']['database'] ) ) {
			$this->data['opt']['restore_db'] = false;
		}
		$r = $this->reader();
		self::require_symlinks( $r, $man, $this->data['opt'] );
		$r->close();
		$need = (float) $man['stats']['bytes'] + (float) $man['stats']['db_bytes'];
		Spinix_Env::require_space( Spinix_Storage::base_dir(), $need * 1.1 + 50 * 1048576 );

		$up                         = wp_upload_dir( null, false );
		$this->data['manifest']     = $man;
		$this->data['target']       = array(
			'home'        => get_option( 'home' ),
			'siteurl'     => get_option( 'siteurl' ),
			'abspath'     => Spinix_Paths::root(),
			'content_dir' => Spinix_Paths::content(),
			'uploads_dir' => isset( $up['basedir'] ) ? Spinix_Env::norm( $up['basedir'] ) : '',
			'ajax'        => admin_url( 'admin-ajax.php' ),
			'prefix'      => $wpdb->base_prefix,
			'settings'    => get_option( 'spinix_settings', null ),
			'config'      => Spinix_File_Scanner::config_path(),
			'db'          => array(
				'DB_NAME'     => DB_NAME,
				'DB_USER'     => DB_USER,
				'DB_PASSWORD' => DB_PASSWORD,
				'DB_HOST'     => DB_HOST,
				'DB_CHARSET'  => defined( 'DB_CHARSET' ) ? DB_CHARSET : 'utf8mb4',
				'DB_COLLATE'  => defined( 'DB_COLLATE' ) ? DB_COLLATE : '',
			),
		);
		$this->data['state']['total'] = max( 1, $need );

		// A new restore replaces the previous undo point.
		Spinix_Rollback_Job::purge();
		Spinix_DB_Importer::drop_temp_tables();
		Spinix_Env::rrmdir( $this->data['state']['staging'] );
		Spinix_Env::mkdir( $this->data['state']['staging'] );
		Spinix_Env::mkdir( $this->rollback_dir() . '/files' );
		// Deny direct web access (Apache, LiteSpeed, IIS) on top of the random names (nginx).
		foreach ( array( Spinix_Storage::rollback_dir(), $this->rollback_dir(), $this->rollback_dir() . '/files', $this->data['state']['staging'] ) as $spinix_dir ) {
			Spinix_Storage::protect( $spinix_dir );
		}
		@unlink( $this->data['state']['staged'] ); // phpcs:ignore
		self::install_guard( $this->data['token'] );
		$this->progress( 1 );
		$this->stage( 'extract', __( 'Extracting files…', 'spinix-migration' ) );
	}

	/**
	 * Symbolic links in a backup, with the restore category of each.
	 *
	 * Uses the list stored in the manifest; older backups are scanned entry by entry.
	 *
	 * @param Spinix_Archive_Reader $r   Open (and unlocked) reader.
	 * @param array                 $man Manifest.
	 * @return array [ 'count' => int, 'items' => [ [rel, target, category], ... ] ]
	 */
	public static function backup_links( $r, $man ) {
		$probe       = new self();
		$probe->data = array( 'manifest' => $man );
		$items       = array();
		$count       = 0;
		if ( isset( $man['symlinks'] ) && is_array( $man['symlinks'] ) ) {
			foreach ( $man['symlinks'] as $l ) {
				$items[] = array( $l[0], $l[1], $probe->category( $l[0] ) );
			}
			$count = isset( $man['stats']['symlinks'] ) ? (int) $man['stats']['symlinks'] : count( $items );
			return array(
				'count' => $count,
				'items' => $items,
			);
		}
		// Backup made before link tracking existed: walk the entry headers (fast, no data read).
		$off = Spinix_Archive::HEADER_LEN;
		$end = $r->data_end();
		while ( $off < $end ) {
			$e = $r->entry_at( $off );
			if ( Spinix_Archive::TYPE_LINK === $e['type'] ) {
				$count++;
				if ( count( $items ) < 200 ) {
					$items[] = array( $e['path'], $r->read_string( $e ), $probe->category( $e['path'] ) );
				}
			}
			$off = $e['next'];
		}
		return array(
			'count' => $count,
			'items' => $items,
		);
	}

	/**
	 * Stop before restoring when the backup has symbolic links this server cannot create.
	 *
	 * @param Spinix_Archive_Reader $r   Reader.
	 * @param array                 $man Manifest.
	 * @param array                 $opt Restore options (selection).
	 * @throws Spinix_Error When links cannot be recreated.
	 */
	public static function require_symlinks( $r, $man, $opt ) {
		if ( Spinix_Env::symlinks_supported() ) {
			return;
		}
		$links = self::backup_links( $r, $man );
		if ( ! $links['count'] ) {
			return;
		}
		$probe       = new self();
		$probe->data = array(
			'manifest' => $man,
			'opt'      => $opt,
		);
		$hit = array();
		foreach ( $links['items'] as $l ) {
			if ( 'skip' !== $l[2] && $probe->selected( $l[2] ) ) {
				$hit[] = $l;
			}
		}
		if ( ! $hit && count( $links['items'] ) >= $links['count'] ) {
			return; // Every link is in a part the user chose not to restore.
		}
		$sample = $hit ? $hit[0] : $links['items'][0];
		$lines  = array();
		foreach ( array_slice( $hit ? $hit : $links['items'], 0, 30 ) as $l ) {
			$lines[] = preg_replace( '#^root/#', '', $l[0] ) . '  ->  ' . $l[1];
		}
		throw Spinix_Error::make(
			'symlink_unavailable',
			array(
				'count'   => esc_html( max( count( $hit ), 1 ) ),
				'example' => esc_html( preg_replace( '#^root/#', '', $sample[0] ) . ' → ' . $sample[1] ),
			),
			esc_html( "Symbolic links in this backup:\n" . implode( "\n", $lines ) . "\n\nsymlink() is disabled or blocked on this server (disable_functions = " . ini_get( 'disable_functions' ) . ')' )
		);
	}

	/** @return string */
	private function rollback_dir() {
		// Random, unguessable folder name: the undo copy contains PHP files (wp-config.php etc.).
		return Spinix_Storage::rollback_dir() . '/' . $this->data['id'] . ( ! empty( $this->data['secret'] ) ? '-' . $this->data['secret'] : '' );
	}

	/**
	 * Category of an archive path.
	 *
	 * @param string $rel Path.
	 * @return string database|media|plugins|themes|other|skip
	 */
	private function category( $rel ) {
		if ( 'spinix/database.sql' === $rel ) {
			return 'database';
		}
		if ( 0 === strpos( $rel, 'spinix/' ) ) {
			return 'skip';
		}
		$man     = $this->data['manifest'];
		$content = 'wp-content/';
		if ( 0 === strpos( $rel, $content ) ) {
			$sub   = substr( $rel, strlen( $content ) );
			$first = strtok( $sub, '/' );
			$src_spinix = isset( $man['site']['spinix_dir'] ) ? $man['site']['spinix_dir'] : 'spinix-migration';
			if ( 'plugins' === $first ) {
				$second = (string) strtok( '/' );
				if ( '' !== $second && ( $second === $src_spinix || $second === dirname( SPINIX_BASENAME ) ) ) {
					return 'skip'; // Never overwrite the running copy of Spinix.
				}
				/**
				 * Plugin folders that a restore must never overwrite (e.g. a running add-on).
				 */
				if ( '' !== $second && in_array( $second, (array) apply_filters( 'spinix_restore_protected_plugins', array() ), true ) ) {
					return 'skip';
				}
				return 'plugins';
			}
			if ( Spinix_Storage::FOLDER === $first ) {
				return 'skip';
			}
			if ( 'mu-plugins' === $first ) {
				if ( 'mu-plugins/spinix-restore-guard.php' === $sub ) {
					return 'skip';
				}
				return 'plugins';
			}
			if ( 'themes' === $first ) {
				return 'themes';
			}
			$uploads_rel = 'uploads';
			if ( ! empty( $man['site']['uploads_dir'] ) && ! empty( $man['site']['content_dir'] ) && 0 === strpos( $man['site']['uploads_dir'], $man['site']['content_dir'] . '/' ) ) {
				$uploads_rel = substr( $man['site']['uploads_dir'], strlen( $man['site']['content_dir'] ) + 1 );
			}
			if ( $sub === $uploads_rel || 0 === strpos( $sub, $uploads_rel . '/' ) ) {
				return 'media';
			}
			return 'other';
		}
		return 'other';
	}

	/**
	 * Is the category selected?
	 *
	 * @param string $cat Category.
	 * @return bool
	 */
	private function selected( $cat ) {
		$o = $this->data['opt'];
		switch ( $cat ) {
			case 'database':
				return $o['restore_db'];
			case 'media':
				return $o['restore_media'];
			case 'plugins':
				return $o['restore_plugins'];
			case 'themes':
				return $o['restore_themes'];
			case 'other':
				return $o['restore_other'];
		}
		return false;
	}

	/**
	 * Reject unsafe archive paths (zip-slip).
	 *
	 * @param string $rel Path.
	 * @return bool
	 */
	private static function safe_rel( $rel ) {
		if ( '' === $rel || '/' === $rel[0] || false !== strpos( $rel, '\\' ) || false !== strpos( $rel, "\0" ) || preg_match( '/^[A-Za-z]:/', $rel ) ) {
			return false;
		}
		foreach ( explode( '/', $rel ) as $seg ) {
			if ( '..' === $seg || '.' === $seg ) {
				return false;
			}
		}
		return 0 === strpos( $rel, 'root/' ) || 0 === strpos( $rel, 'wp-content/' ) || 0 === strpos( $rel, 'spinix/' ) || 'root' === $rel || 'wp-content' === $rel;
	}

	/**
	 * Stage 2: extract to staging.
	 *
	 * @param float $deadline Deadline.
	 */
	private function do_extract( $deadline ) {
		$st  = &$this->data['state'];
		$r   = $this->reader();
		$end = $r->data_end();
		if ( 0 === $st['off'] ) {
			$st['off'] = Spinix_Archive::HEADER_LEN;
		}
		$list = Spinix_Env::fopen( $st['staged'], 'ab' );
		$buf  = '';
		$last = '';
		try {
			while ( $st['off'] < $end ) {
				$e   = $r->entry_at( $st['off'] );
				$rel = $e['path'];
				$cat = self::safe_rel( $rel ) ? $this->category( $rel ) : 'skip';
				if ( 'skip' === $cat || ! $this->selected( $cat ) ) {
					if ( ! self::safe_rel( $rel ) ) {
						$this->warn( sprintf( /* translators: %s path */ __( 'Skipped an unsafe path in the backup: %s', 'spinix-migration' ), $rel ) );
					}
					$st['done'] += $e['raw'];
					$st['off']   = $e['next'];
					continue;
				}
				$last = $rel;
				if ( 'database' === $cat ) {
					$dest = $st['sql'];
				} else {
					$dest = $st['staging'] . '/' . $rel;
				}
				if ( Spinix_Archive::TYPE_DIR === $e['type'] ) {
					Spinix_Env::mkdir( $dest );
					$buf .= "d\t" . $rel . "\n";
				} elseif ( Spinix_Archive::TYPE_LINK === $e['type'] ) {
					$target = $r->read_string( $e );
					$buf   .= "l\t" . $rel . "\t" . $target . "\n";
				} elseif ( Spinix_Archive::TYPE_FILE === $e['type'] ) {
					Spinix_Env::mkdir( dirname( $dest ) );
					$before = $st['est'] ? $st['est']['out'] : 0;
					$est    = $st['est'];
					$ok     = $r->extract_to( $e, $dest, $est, $deadline );
					$st['est']   = $est;
					$st['done'] += $est['out'] - $before;
					if ( ! $ok ) {
						break;
					}
					$st['est'] = null;
					if ( $e['mtime'] ) {
						@touch( $dest, $e['mtime'] ); // phpcs:ignore
					}
					if ( 'database' !== $cat ) {
						$buf .= "f\t" . $rel . "\n";
					}
				}
				$st['off'] = $e['next'];
				if ( strlen( $buf ) > 131072 ) {
					Spinix_Env::write( $list, $buf, $st['staged'] );
					$buf = '';
				}
				if ( microtime( true ) > $deadline ) {
					break;
				}
			}
		} finally {
			Spinix_Env::write( $list, $buf, $st['staged'] );
			Spinix_Env::close( $list );
			$r->close();
		}
		$this->progress(
			min( 1, $st['done'] / $st['total'] ),
			sprintf( /* translators: 1: done 2: total 3: file */ __( 'Extracted %1$s of %2$s · %3$s', 'spinix-migration' ), size_format( $st['done'], 1 ), size_format( $st['total'], 1 ), $last )
		);
		if ( $st['off'] >= $end ) {
			if ( $this->data['opt']['restore_db'] && is_file( $st['sql'] ) ) {
				$this->stage( 'database', __( 'Importing database…', 'spinix-migration' ) );
			} else {
				$this->data['opt']['restore_db'] = false;
				$this->skip_stage( 'database' );
				$this->skip_stage( 'replace' );
				$this->stage( 'permissions', __( 'Checking file permissions…', 'spinix-migration' ) );
			}
		}
	}

	/**
	 * Stage 3: import into temporary tables.
	 *
	 * @param float $deadline Deadline.
	 */
	private function do_database( $deadline ) {
		$st = &$this->data['state'];
		if ( null === $st['import'] ) {
			$st['import'] = Spinix_DB_Importer::init_state( $st['sql'], $this->data['manifest']['site']['table_prefix'] );
		}
		$done = Spinix_DB_Importer::step( $st['import'], $deadline );
		$this->progress(
			$st['import']['size'] > 0 ? $st['import']['offset'] / $st['import']['size'] : 1,
			sprintf( /* translators: 1: tables 2: statements */ __( 'Imported %1$d tables (%2$s statements)…', 'spinix-migration' ), count( $st['import']['tables'] ), number_format_i18n( $st['import']['stmts'] ) )
		);
		if ( $done ) {
			$this->stage( 'replace', __( 'Updating URLs and paths…', 'spinix-migration' ) );
		}
	}

	/**
	 * Stage 4: search & replace + table prefix + options in temp tables.
	 *
	 * @param float $deadline Deadline.
	 */
	private function do_replace( $deadline ) {
		$st  = &$this->data['state'];
		$man = $this->data['manifest'];
		$tg  = $this->data['target'];
		if ( null === $st['sr'] ) {
			$pairs     = Spinix_Search_Replace::migration_pairs( $man['site'], $tg );
			/**
			 * URL/path replacement pairs used for this restore.
			 */
			$pairs = (array) apply_filters( 'spinix_restore_pairs', $pairs, $this );
			$st['sr']  = array(
				'pairs'  => $pairs,
				'tables' => array_values( $st['import']['tables'] ),
				'i'      => 0,
				'cur'    => null,
				'rows'   => 0,
				'fixed'  => false,
			);
			Spinix_Log::add( 'Replacing ' . count( $pairs ) . ' URL/path variants', 'info', $this->data['id'] );
		}
		$sr = &$st['sr'];
		if ( $sr['pairs'] ) {
			$engine = new Spinix_Search_Replace( $sr['pairs'] );
			while ( $sr['i'] < count( $sr['tables'] ) ) {
				$table = $sr['tables'][ $sr['i'] ];
				$done  = $this->replace_table( $engine, $table, $sr, $deadline );
				if ( $done ) {
					$sr['i']++;
					$sr['cur'] = null;
				}
				$this->progress( $sr['i'] / max( 1, count( $sr['tables'] ) ), sprintf( /* translators: %s table */ __( 'Updating URLs in %s…', 'spinix-migration' ), $table ) );
				$this->save();
				if ( microtime( true ) > $deadline ) {
					return;
				}
			}
		}
		if ( ! $sr['fixed'] ) {
			$this->fix_prefix_and_options();
			/**
			 * Imported tables are ready (still under temporary names, see tmp_table()).
			 */
			do_action( 'spinix_restore_tables_ready', $this );
			$sr['fixed'] = true;
		}
		$this->progress( 1 );
		$this->stage( 'permissions', __( 'Checking file permissions…', 'spinix-migration' ) );
	}

	/**
	 * Search & replace in one temp table. Returns true when the table is done.
	 *
	 * @param Spinix_Search_Replace $engine   Engine.
	 * @param string                $table    Table.
	 * @param array                 $sr       State.
	 * @param float                 $deadline Deadline.
	 * @return bool
	 */
	private function replace_table( $engine, $table, &$sr, $deadline ) {
		if ( null === $sr['cur'] ) {
			$cols = Spinix_DB::columns( $table );
			$text = array();
			foreach ( $cols as $c ) {
				if ( preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|json)/', $c['type'] ) ) {
					$text[] = $c['name'];
				}
			}
			// Keep GUIDs unchanged (WordPress recommendation).
			if ( substr( $table, -6 ) === '_posts' ) {
				$text = array_values( array_diff( $text, array( 'guid' ) ) );
			}
			$pk         = Spinix_DB::primary_key( $table );
			$sr['cur']  = array(
				'text' => $text,
				'pk'   => $pk,
				'last' => null,
				'off'  => 0,
				'all'  => array_map( function ( $c ) {
					return $c['name'];
				}, $cols ),
			);
		}
		$cur = &$sr['cur'];
		if ( empty( $cur['text'] ) ) {
			return true;
		}
		$single = 1 === count( $cur['pk'] );
		$needles = $engine->needles();
		$like    = array();
		foreach ( $cur['text'] as $c ) {
			foreach ( $needles as $n ) {
				$like[] = Spinix_DB::ident( $c ) . " LIKE '%" . Spinix_DB::like( $n ) . "%'";
			}
		}
		$where_like = '(' . implode( ' OR ', $like ) . ')';
		$batch      = 500;
		while ( true ) {
			if ( $single ) {
				$pk   = $cur['pk'][0];
				$cols = array_unique( array_merge( array( $pk ), $cur['text'] ) );
				$sql  = 'SELECT ' . implode( ',', array_map( array( 'Spinix_DB', 'ident' ), $cols ) ) . ' FROM ' . Spinix_DB::ident( $table ) . ' WHERE ' . $where_like;
				if ( null !== $cur['last'] ) {
					$sql .= ' AND ' . Spinix_DB::ident( $pk ) . " > '" . Spinix_DB::esc( $cur['last'] ) . "'";
				}
				$sql .= ' ORDER BY ' . Spinix_DB::ident( $pk ) . ' LIMIT ' . $batch;
			} else {
				// Composite / no primary key: page through all rows in a stable order.
				$cols  = $cur['pk'] ? array_unique( array_merge( $cur['pk'], $cur['text'] ) ) : $cur['all'];
				$order = $cur['pk'] ? ' ORDER BY ' . implode( ',', array_map( array( 'Spinix_DB', 'ident' ), $cur['pk'] ) ) : '';
				$sql   = 'SELECT ' . implode( ',', array_map( array( 'Spinix_DB', 'ident' ), $cols ) ) . ' FROM ' . Spinix_DB::ident( $table ) . $order . ' LIMIT ' . (int) $cur['off'] . ',' . $batch;
			}
			$rows = Spinix_DB::assoc( $sql );
			Spinix_DB::exec( 'START TRANSACTION' );
			foreach ( $rows as $row ) {
				$set = array();
				foreach ( $cur['text'] as $c ) {
					if ( null === $row[ $c ] ) {
						continue;
					}
					$new = $engine->replace( $row[ $c ] );
					if ( $new !== $row[ $c ] ) {
						$set[] = Spinix_DB::ident( $c ) . " = '" . Spinix_DB::esc( $new ) . "'";
					}
				}
				if ( $set ) {
					$where = array();
					$keys  = $cur['pk'] ? $cur['pk'] : $cur['all'];
					foreach ( $keys as $k ) {
						$where[] = null === $row[ $k ] ? Spinix_DB::ident( $k ) . ' IS NULL' : Spinix_DB::ident( $k ) . " = '" . Spinix_DB::esc( $row[ $k ] ) . "'";
					}
					Spinix_DB::exec( 'UPDATE ' . Spinix_DB::ident( $table ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . ( $cur['pk'] ? '' : ' LIMIT 1' ) );
					$sr['rows']++;
				}
			}
			Spinix_DB::exec( 'COMMIT' );
			$n = count( $rows );
			if ( $single && $n ) {
				$cur['last'] = $rows[ $n - 1 ][ $cur['pk'][0] ];
			} else {
				$cur['off'] += $n;
			}
			if ( $n < $batch ) {
				return true;
			}
			if ( microtime( true ) > $deadline ) {
				return false;
			}
		}
	}

	/**
	 * Temp table name for an original table suffix.
	 *
	 * @param string $suffix Suffix without prefix (e.g. "options").
	 * @return string|null
	 */
	public function tmp_table( $suffix ) {
		$old = $this->data['manifest']['site']['table_prefix'];
		$map = $this->data['state']['import']['tables'];
		return isset( $map[ $old . $suffix ] ) ? $map[ $old . $suffix ] : null;
	}

	/**
	 * Fix table-prefix dependent keys and patch key options.
	 */
	private function fix_prefix_and_options() {
		$old  = $this->data['manifest']['site']['table_prefix'];
		$new  = $this->data['target']['prefix'];
		$opts = $this->tmp_table( 'options' );
		$um   = $this->tmp_table( 'usermeta' );
		if ( $old !== $new ) {
			if ( $opts ) {
				Spinix_DB::exec( 'UPDATE ' . Spinix_DB::ident( $opts ) . " SET option_name = '" . Spinix_DB::esc( $new . 'user_roles' ) . "' WHERE option_name = '" . Spinix_DB::esc( $old . 'user_roles' ) . "'" );
			}
			if ( $um ) {
				Spinix_DB::exec( 'UPDATE ' . Spinix_DB::ident( $um ) . " SET meta_key = CONCAT('" . Spinix_DB::esc( $new ) . "', SUBSTRING(meta_key, " . ( strlen( $old ) + 1 ) . ")) WHERE meta_key LIKE '" . Spinix_DB::like( $old ) . "%'" );
			}
		}
		if ( ! $opts ) {
			return;
		}
		$t   = Spinix_DB::ident( $opts );
		$set = function ( $name, $value ) use ( $t ) {
			$exists = Spinix_DB::value( 'SELECT COUNT(*) FROM ' . $t . " WHERE option_name = '" . Spinix_DB::esc( $name ) . "'" );
			if ( (int) $exists > 0 ) {
				Spinix_DB::exec( 'UPDATE ' . $t . " SET option_value = '" . Spinix_DB::esc( $value ) . "' WHERE option_name = '" . Spinix_DB::esc( $name ) . "'" );
			} else {
				Spinix_DB::exec( 'INSERT INTO ' . $t . " (option_name, option_value, autoload) VALUES ('" . Spinix_DB::esc( $name ) . "', '" . Spinix_DB::esc( $value ) . "', 'yes')" );
			}
		};
		$tg = $this->data['target'];
		$set( 'home', $tg['home'] );
		$set( 'siteurl', $tg['siteurl'] );

		// Keep this copy of Spinix active (and only one copy).
		$raw     = Spinix_DB::value( 'SELECT option_value FROM ' . $t . " WHERE option_name = 'active_plugins'" );
		$plugins = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
		$plugins = is_array( $plugins ) ? $plugins : array();
		$clean   = array();
		foreach ( $plugins as $p ) {
			if ( is_string( $p ) && 'spinix-migration.php' !== basename( $p ) ) {
				$clean[] = $p;
			}
		}
		$clean[] = SPINIX_BASENAME;
		$set( 'active_plugins', serialize( array_values( array_unique( $clean ) ) ) ); // phpcs:ignore

		// This site's Spinix settings survive the restore.
		if ( null !== $tg['settings'] ) {
			$set( 'spinix_settings', maybe_serialize( $tg['settings'] ) );
		}
		if ( ! empty( $this->data['opt']['discourage_search'] ) ) {
			$set( 'blog_public', '0' );
		}
		// Rewrite rules are rebuilt by WordPress on the next page load (with all plugins active).
		Spinix_DB::exec( 'DELETE FROM ' . $t . " WHERE option_name = 'rewrite_rules'" );
		$set(
			'spinix_post_restore',
			serialize( // phpcs:ignore
				array(
					'time' => time(),
					'job'  => $this->data['id'],
					'from' => $this->data['manifest']['site']['home'],
				)
			)
		);
	}

	/**
	 * Absolute target path for a staged item, or null.
	 *
	 * @param string $rel Archive path.
	 * @return string|null
	 */
	private function target_of( $rel ) {
		return Spinix_File_Scanner::to_abs( $rel );
	}

	/**
	 * Files handled in the finalize step (after the database switch).
	 *
	 * @param string $rel Path.
	 * @return bool
	 */
	private static function deferred( $rel ) {
		static $set = array(
			'root/wp-config.php'           => 1,
			'root/.htaccess'               => 1,
			'root/.user.ini'               => 1,
			'root/php.ini'                 => 1,
			'wp-content/object-cache.php'  => 1,
			'wp-content/advanced-cache.php' => 1,
			'wp-content/db.php'            => 1,
		);
		return isset( $set[ $rel ] ) || ( 0 === strpos( $rel, 'wp-content/mu-plugins/' ) && 'wp-content/mu-plugins/' !== $rel );
	}

	/**
	 * Stage 5: make sure we can write everywhere before touching anything.
	 *
	 * @param float $deadline Deadline.
	 */
	private function do_permissions( $deadline ) {
		$st   = &$this->data['state'];
		$fail = isset( $st['perm_fail'] ) ? $st['perm_fail'] : array();
		$ok   = array();
		if ( ! is_file( $st['staged'] ) ) {
			Spinix_Env::put( $st['staged'], '' );
		}
		$size = filesize( $st['staged'] );
		$in   = Spinix_Env::fopen( $st['staged'], 'rb' );
		fseek( $in, (int) $st['perm_off'] );
		while ( ( $line = fgets( $in ) ) !== false ) { // phpcs:ignore
			$p   = explode( "\t", rtrim( $line, "\n" ), 3 );
			$abs = $this->target_of( $p[1] );
			if ( null !== $abs ) {
				$dir = 'd' === $p[0] ? dirname( $abs ) : dirname( $abs );
				if ( 'root/wp-config.php' === $p[1] ) {
					$dir = dirname( $this->data['target']['config'] );
				}
				if ( ! isset( $ok[ $dir ] ) ) {
					$check = $dir;
					while ( ! is_dir( $check ) && dirname( $check ) !== $check ) {
						$check = dirname( $check );
					}
					if ( ! wp_is_writable( $check ) ) {
						$fail[ $check ] = true;
					}
					$ok[ $dir ] = true;
				}
			}
			$st['perm_off'] = ftell( $in );
			if ( count( $fail ) >= 25 || microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $in );
		$st['perm_fail'] = $fail;
		$this->progress( $size > 0 ? $st['perm_off'] / $size : 1 );
		if ( $fail ) {
			$st['perm_off']  = 0;
			$st['perm_fail'] = array();
			$list            = array_keys( $fail );
			throw Spinix_Error::make( 'dir_not_writable', array( 'path' => esc_html( $list[0] . ( count( $list ) > 1 ? ' ' . sprintf( /* translators: %d count */ __( '(and %d more folders)', 'spinix-migration' ), count( $list ) - 1 ) : '' ) ) ), esc_html( "Not writable:\n" . implode( "\n", $list ) . "\n\nYour live site has NOT been changed. Fix the permissions and click Try again." ) );
		}
		if ( $st['perm_off'] >= $size ) {
			$this->stage( 'swap', __( 'Activating the restored site — do not close this tab…', 'spinix-migration' ) );
		}
	}

	/**
	 * Move one staged item into place, keeping the old one for undo.
	 *
	 * @param string $type   d|f|l.
	 * @param string $rel    Archive path.
	 * @param string $target Link target for l.
	 * @param resource $created Handle of created.list.
	 */
	private function place( $type, $rel, $target, $created ) {
		$abs = $this->target_of( $rel );
		if ( null === $abs ) {
			return;
		}
		$staged = $this->data['state']['staging'] . '/' . $rel;
		$rb     = $this->rollback_dir() . '/files/' . $rel;
		if ( 'd' === $type ) {
			if ( is_dir( $abs ) && ! is_link( $abs ) ) {
				return;
			}
			if ( file_exists( $abs ) || is_link( $abs ) ) {
				Spinix_Env::mkdir( dirname( $rb ) );
				Spinix_Env::move( $abs, $rb . self::UNDO_FILE );
			}
			Spinix_Env::mkdir( $abs );
			fwrite( $created, 'd' . "\t" . $rel . "\n" ); // phpcs:ignore
			return;
		}
		$existed = file_exists( $abs ) || is_link( $abs );
		if ( $existed ) {
			if ( is_dir( $abs ) && ! is_link( $abs ) ) {
				// A folder is in the way of a file: move the whole folder aside.
				Spinix_Env::mkdir( dirname( $rb ) );
				Spinix_Env::move( $abs, $rb );
			} else {
				Spinix_Env::mkdir( dirname( $rb ) );
				Spinix_Env::move( $abs, $rb . self::UNDO_FILE );
			}
		} else {
			Spinix_Env::mkdir( dirname( $abs ) );
		}
		if ( 'l' === $type ) {
			if ( ! @symlink( $target, $abs ) ) { // phpcs:ignore
				$this->warn( sprintf( /* translators: %s path */ __( 'A symbolic link could not be recreated: %s', 'spinix-migration' ), $abs ) );
			}
		} else {
			Spinix_Env::move( $staged, $abs );
		}
		if ( ! $existed ) {
			fwrite( $created, 'f' . "\t" . $rel . "\n" ); // phpcs:ignore
		}
	}

	/**
	 * Move an existing file or folder out of the way (into the undo folder), so the
	 * restored copy replaces it completely (e.g. rolling back a plugin update).
	 *
	 * @param string $rel Archive path, e.g. wp-content/plugins/akismet.
	 * @return bool
	 */
	public function set_aside( $rel ) {
		if ( ! self::safe_rel( $rel ) ) {
			return false;
		}
		$abs = $this->target_of( $rel );
		if ( null === $abs || ( ! file_exists( $abs ) && ! is_link( $abs ) ) ) {
			return false;
		}
		$rb = $this->rollback_dir() . '/files/' . $rel;
		Spinix_Env::mkdir( dirname( $rb ) );
		Spinix_Env::move( $abs, $rb );
		Spinix_Log::add( 'Moved aside before restore: ' . $rel, 'info', $this->data['id'] );
		return true;
	}

	/**
	 * Stage 6: move files into place, then switch the database atomically.
	 *
	 * @param float $deadline Deadline.
	 */
	private function do_swap( $deadline ) {
		$st      = &$this->data['state'];
		$size    = filesize( $st['staged'] );
		$created = Spinix_Env::fopen( $this->rollback_dir() . '/created.list', 'ab' );
		if ( 0 === (int) $st['swap_off'] && empty( $st['before_swap'] ) ) {
			$st['before_swap'] = true;
			/**
			 * Right before files are moved into place (add-ons can move folders aside, see set_aside()).
			 */
			do_action( 'spinix_restore_before_swap', $this );
			$this->save();
		}
		$in      = Spinix_Env::fopen( $st['staged'], 'rb' );
		fseek( $in, (int) $st['swap_off'] );
		$this->write_rollback_info();
		while ( ( $line = fgets( $in ) ) !== false ) { // phpcs:ignore
			$p = explode( "\t", rtrim( $line, "\n" ), 3 );
			if ( count( $p ) >= 2 && ! self::deferred( $p[1] ) ) {
				$this->place( $p[0], $p[1], isset( $p[2] ) ? $p[2] : '', $created );
			}
			$st['swap_off'] = ftell( $in );
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $in );
		Spinix_Env::close( $created );
		$this->progress( $size > 0 ? 0.9 * $st['swap_off'] / $size : 0.9 );
		if ( $st['swap_off'] < $size ) {
			return;
		}
		if ( $this->data['opt']['restore_db'] && ! $st['db_swapped'] ) {
			$this->switch_database();
			$st['db_swapped'] = true;
			$this->write_rollback_info();
		}
		$this->progress( 1 );
		$this->stage( 'finalize', __( 'Finishing up…', 'spinix-migration' ) );
	}

	/**
	 * One atomic RENAME TABLE: live -> undo copy, temp -> live.
	 */
	private function switch_database() {
		$new_prefix = $this->data['target']['prefix'];
		$old_prefix = $this->data['manifest']['site']['table_prefix'];
		$imported   = $this->data['state']['import']['tables'];
		$existing   = array();
		foreach ( Spinix_DB::tables_with_prefix( self::RB_PREFIX ) as $t ) {
			$existing[ $t ] = true;
		}
		$live    = Spinix_DB::tables_with_prefix( $new_prefix );
		$renames = array();
		$rb_map  = array();
		foreach ( $live as $t ) {
			if ( 0 === strpos( $t, Spinix_DB_Importer::TMP_PREFIX ) || 0 === strpos( $t, self::RB_PREFIX ) ) {
				continue;
			}
			$suffix = substr( $t, strlen( $new_prefix ) );
			$rb     = self::RB_PREFIX . $suffix;
			if ( strlen( $rb ) > 64 ) {
				$rb = self::RB_PREFIX . substr( $suffix, 0, 48 ) . substr( md5( $suffix ), 0, 8 );
			}
			if ( isset( $existing[ $rb ] ) ) {
				Spinix_DB::exec( 'DROP TABLE ' . Spinix_DB::ident( $rb ) );
			}
			$renames[]     = Spinix_DB::ident( $t ) . ' TO ' . Spinix_DB::ident( $rb );
			$rb_map[ $rb ] = $t;
		}
		foreach ( $imported as $orig => $tmp ) {
			$suffix = ( '' !== $old_prefix && 0 === strpos( $orig, $old_prefix ) ) ? substr( $orig, strlen( $old_prefix ) ) : $orig;
			$final  = $new_prefix . $suffix;
			if ( strlen( $final ) > 64 ) {
				$this->warn( sprintf( /* translators: %s table */ __( 'Table name too long for this site\'s prefix, table skipped: %s', 'spinix-migration' ), $final ) );
				continue;
			}
			$renames[] = Spinix_DB::ident( $tmp ) . ' TO ' . Spinix_DB::ident( $final );
		}
		$this->data['rollback_tables'] = $rb_map;
		$this->save();
		if ( $renames ) {
			Spinix_DB::exec( 'SET foreign_key_checks = 0' );
			Spinix_DB::exec( 'RENAME TABLE ' . implode( ', ', $renames ) );
		}
		Spinix_Log::add( 'Database switched (' . count( $renames ) . ' renames)', 'info', $this->data['id'] );
	}

	/**
	 * Record what is needed to undo this restore.
	 */
	private function write_rollback_info( $complete = false ) {
		Spinix_Env::put(
			Spinix_Storage::rollback_dir() . '/rollback.json',
			wp_json_encode(
				array(
					'job'        => $this->data['id'],
					'time'       => time(),
					'dir'        => $this->rollback_dir(),
					'prefix'     => $this->data['target']['prefix'],
					'tables'     => isset( $this->data['rollback_tables'] ) ? $this->data['rollback_tables'] : array(),
					'db_swapped' => ! empty( $this->data['state']['db_swapped'] ),
					'config'     => $this->data['target']['config'],
					'from'       => $this->data['manifest']['site']['home'],
					'file'       => $this->data['opt']['file'],
					'complete'   => $complete,
				)
			)
		);
	}

	/**
	 * Stage 7: config, .htaccess, drop-ins, caches.
	 */
	private function do_finalize() {
		$st      = &$this->data['state'];
		$created = Spinix_Env::fopen( $this->rollback_dir() . '/created.list', 'ab' );
		$special = array();
		$in      = Spinix_Env::fopen( $st['staged'], 'rb' );
		while ( ( $line = fgets( $in ) ) !== false ) { // phpcs:ignore
			$p = explode( "\t", rtrim( $line, "\n" ), 3 );
			if ( count( $p ) < 2 || ! self::deferred( $p[1] ) ) {
				continue;
			}
			if ( in_array( $p[1], array( 'root/wp-config.php', 'root/.htaccess', 'root/.user.ini', 'root/php.ini' ), true ) ) {
				$special[ $p[1] ] = $st['staging'] . '/' . $p[1];
				continue;
			}
			$this->place( $p[0], $p[1], isset( $p[2] ) ? $p[2] : '', $created );
		}
		Spinix_Env::close( $in );
		Spinix_Env::close( $created );

		$man = $this->data['manifest']['site'];
		$tg  = $this->data['target'];
		$sr  = new Spinix_Search_Replace( Spinix_Search_Replace::migration_pairs( $man, $tg ) );

		// wp-config.php: keep THIS server's database credentials and table prefix.
		if ( isset( $special['root/wp-config.php'] ) && empty( $this->data['opt']['keep_config'] ) && is_file( $special['root/wp-config.php'] ) ) {
			$merged = self::merge_config( (string) Spinix_Env::read( $special['root/wp-config.php'] ), $tg['db'], $tg['prefix'], $sr );
			if ( false !== $merged ) {
				$merged = (string) apply_filters( 'spinix_restore_config', $merged, $this );
			}
			if ( false !== $merged ) {
				$this->replace_file( $tg['config'], $merged, 'root/wp-config.php' );
			} else {
				$this->warn( __( 'The wp-config.php in the backup looked unusual, so this site\'s current wp-config.php was kept.', 'spinix-migration' ) );
			}
		}
		$current_ht = is_file( $tg['abspath'] . '/.htaccess' ) ? (string) Spinix_Env::read( $tg['abspath'] . '/.htaccess' ) : '';
		if ( isset( $special['root/.htaccess'] ) && is_file( $special['root/.htaccess'] ) ) {
			$ht = self::sanitize_htaccess( (string) Spinix_Env::read( $special['root/.htaccess'] ), $current_ht, $man, $tg, $sr );
			$this->replace_file( $tg['abspath'] . '/.htaccess', $ht, 'root/.htaccess' );
		}
		foreach ( array( 'root/.user.ini' => '.user.ini', 'root/php.ini' => 'php.ini' ) as $rel => $name ) {
			if ( isset( $special[ $rel ] ) && is_file( $special[ $rel ] ) ) {
				$this->replace_file( $tg['abspath'] . '/' . $name, $sr->replace( (string) Spinix_Env::read( $special[ $rel ] ) ), $rel );
			}
		}

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		if ( function_exists( 'opcache_reset' ) && ! Spinix_Env::is_disabled( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore
		}
		Spinix_Env::rrmdir( $st['staging'] );
		@unlink( $st['sql'] ); // phpcs:ignore
		$this->write_rollback_info( true );
		$this->data['opt']['password'] = '';
		$this->progress( 1 );
		$this->stage( 'selftest', __( 'Testing the restored site…', 'spinix-migration' ) );
	}

	/**
	 * Stage 8: load the restored site like a visitor and an admin would. If a plugin,
	 * theme or drop-in crashes on THIS server (for example a hosting company's own
	 * plugin that only works on their servers), switch it off and test again, so the
	 * site and wp-admin are always reachable after a restore.
	 */
	private function do_selftest() {
		$st = &$this->data['state'];
		if ( ! isset( $st['probe'] ) ) {
			$st['probe'] = array(
				'round'    => 0,
				'passed'   => 0,
				'disabled' => array(),
				'dropins'  => false,
			);
		}
		$p    = &$st['probe'];
		$tg   = $this->data['target'];
		$base = rtrim( $tg['siteurl'], '/' );
		$urls = array(
			rtrim( $tg['home'], '/' ) . '/',
			$base . '/wp-login.php',
			add_query_arg( 'action', 'spinix_selftest', ! empty( $tg['ajax'] ) ? $tg['ajax'] : admin_url( 'admin-ajax.php' ) ),
		);
		if ( $p['passed'] >= count( $urls ) || $p['round'] >= 15 ) {
			if ( $p['passed'] < count( $urls ) ) {
				$this->warn( __( 'Spinix could not confirm that the restored site loads without errors. Please open the site and wp-admin to check.', 'spinix-migration' ) );
			}
			$this->finish_restore();
			return;
		}
		$url   = $urls[ $p['passed'] ];
		$probe = Spinix_Storage::jobs_dir() . '/probe.json';
		@unlink( $probe ); // phpcs:ignore
		$res = wp_remote_get(
			add_query_arg( 'spinix_probe', $this->data['token'], $url ),
			array(
				'timeout'     => 30,
				'redirection' => 0,
				'sslverify'   => false,
				'headers'     => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		$p['round']++;
		$data = is_file( $probe ) ? Spinix_Env::read_json( $probe ) : null;
		$this->progress( min( 0.95, $p['round'] / 6 ), __( 'Testing the restored site…', 'spinix-migration' ) );

		if ( is_array( $data ) && ! empty( $data['ok'] ) ) {
			$p['passed']++;
			return;
		}
		if ( is_array( $data ) && ! empty( $data['fatal'] ) ) {
			$fixed = $this->disable_culprit( $data['fatal'] );
			if ( ! $fixed ) {
				$this->warn( sprintf( /* translators: %s error */ __( 'The restored site shows a PHP error that Spinix could not fix automatically: %s', 'spinix-migration' ), self::short_error( $data['fatal'] ) ) );
				$p['passed'] = count( $urls );
			}
			return;
		}
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 500 && ! $p['dropins'] ) {
			// Crashed before plugins loaded: the usual suspects are host-specific drop-ins.
			$p['dropins'] = true;
			foreach ( array( 'advanced-cache.php', 'object-cache.php', 'db.php' ) as $f ) {
				if ( is_file( Spinix_Paths::content() . '/' . $f ) ) {
					$this->disable_file( Spinix_Paths::content() . '/' . $f, sprintf( /* translators: %s file */ __( 'Drop-in %s', 'spinix-migration' ), $f ) );
				}
			}
			return;
		}
		if ( is_wp_error( $res ) ) {
			// The server cannot call itself (common on some local setups): nothing to test with.
			Spinix_Log::add( 'Self-test skipped: ' . $res->get_error_message(), 'info', $this->data['id'] );
			$p['passed'] = count( $urls );
			return;
		}
		if ( $code >= 500 ) {
			$this->warn( sprintf( /* translators: %d HTTP code */ __( 'The restored site answered with a server error (HTTP %d). Check your PHP error log for details.', 'spinix-migration' ), $code ) );
			$p['passed'] = count( $urls );
			return;
		}
		$p['passed']++; // Answered normally but the probe did not run (e.g. cached page): treat as OK.
	}

	/**
	 * Short readable error line.
	 *
	 * @param array $e error_get_last() array.
	 * @return string
	 */
	private static function short_error( $e ) {
		$msg = strtok( (string) $e['message'], "\n" );
		return trim( $msg ) . ' (' . str_replace( Spinix_Paths::root(), '', Spinix_Env::norm( $e['file'] ) ) . ':' . $e['line'] . ')';
	}

	/**
	 * Switch off the plugin / theme / mu-plugin / drop-in that caused a fatal error.
	 *
	 * @param array $e error_get_last() array.
	 * @return bool True when something was switched off.
	 */
	private function disable_culprit( $e ) {
		global $wpdb;
		$plugins_dir = Spinix_Paths::plugins() . '/';
		$mu_dir      = Spinix_Paths::mu_plugins() . '/';
		$themes_dir  = Spinix_Paths::themes() . '/';
		$content     = Spinix_Paths::content() . '/';
		$why         = self::short_error( $e );

		// The failing file first, then every file mentioned in the stack trace (deepest = the plugin WordPress loaded).
		// The plugin WordPress was loading (deepest stack frame) is the most precise culprit;
		// the file that threw is the fallback (it may be a shared library inside another plugin).
		$files = array();
		if ( preg_match_all( '/#\d+ (.+?)\(\d+\)/', (string) $e['message'], $m ) ) {
			foreach ( array_reverse( $m[1] ) as $f ) {
				$files[] = Spinix_Env::norm( $f );
			}
		}
		$files[] = Spinix_Env::norm( $e['file'] );

		$raw    = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" ); // phpcs:ignore
		$active = is_string( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
		$active = is_array( $active ) ? array_values( $active ) : array();

		foreach ( $files as $file ) {
			if ( 0 === strpos( $file, $plugins_dir ) ) {
				$rel  = substr( $file, strlen( $plugins_dir ) );
				$slug = strtok( $rel, '/' );
				foreach ( $active as $i => $bn ) {
					if ( $bn === $slug || 0 === strpos( $bn, $slug . '/' ) ) {
						if ( SPINIX_BASENAME === $bn ) {
							continue 2;
						}
						unset( $active[ $i ] );
						$wpdb->update( $wpdb->options, array( 'option_value' => serialize( array_values( $active ) ) ), array( 'option_name' => 'active_plugins' ) ); // phpcs:ignore
						wp_cache_delete( 'alloptions', 'options' );
						wp_cache_delete( 'active_plugins', 'options' );
						$name = $slug;
						if ( ! function_exists( 'get_plugin_data' ) ) {
							require_once ABSPATH . 'wp-admin/includes/plugin.php';
						}
						if ( is_file( $plugins_dir . $bn ) ) {
							$d    = get_plugin_data( $plugins_dir . $bn, false, false );
							$name = ! empty( $d['Name'] ) ? $d['Name'] : $slug;
						}
						$this->record_disabled( 'plugin', $name, $why );
						return true;
					}
				}
			}
		}
		foreach ( $files as $file ) {
			if ( 0 === strpos( $file, $themes_dir ) ) {
				$theme = strtok( substr( $file, strlen( $themes_dir ) ), '/' );
				$fallback = null;
				foreach ( wp_get_themes() as $slug => $t ) {
					if ( $slug !== $theme && 0 === strpos( $slug, 'twenty' ) && ! $t->parent() ) {
						$fallback = $slug;
					}
				}
				if ( ! $fallback ) {
					return false;
				}
				foreach ( array( 'template', 'stylesheet' ) as $opt ) {
					$wpdb->update( $wpdb->options, array( 'option_value' => $fallback ), array( 'option_name' => $opt ) ); // phpcs:ignore
				}
				wp_cache_delete( 'alloptions', 'options' );
				$this->record_disabled( 'theme', $theme, $why . ' — ' . sprintf( /* translators: %s theme */ __( 'switched to %s', 'spinix-migration' ), $fallback ) );
				return true;
			}
			if ( 0 === strpos( $file, $mu_dir ) ) {
				$rel   = substr( $file, strlen( $mu_dir ) );
				$first = strtok( $rel, '/' );
				if ( false === strpos( $rel, '/' ) ) {
					$this->disable_file( $file, sprintf( /* translators: %s file */ __( 'Must-use plugin %s', 'spinix-migration' ), $first ), $why );
					return true;
				}
				// Folder-based mu-plugin: disable the loader file(s) that include it.
				$done = false;
				foreach ( (array) glob( $mu_dir . '*.php' ) as $loader ) {
					if ( false !== strpos( (string) Spinix_Env::read( $loader ), $first ) && 'spinix-restore-guard.php' !== basename( $loader ) ) {
						$this->disable_file( $loader, sprintf( /* translators: %s file */ __( 'Must-use plugin %s', 'spinix-migration' ), basename( $loader ) ), $why );
						$done = true;
					}
				}
				if ( $done ) {
					return true;
				}
			}
			if ( dirname( $file ) . '/' === $content && in_array( basename( $file ), array( 'advanced-cache.php', 'object-cache.php', 'db.php' ), true ) ) {
				$this->disable_file( $file, sprintf( /* translators: %s file */ __( 'Drop-in %s', 'spinix-migration' ), basename( $file ) ), $why );
				return true;
			}
		}
		return false;
	}

	/**
	 * Rename a file so WordPress stops loading it.
	 *
	 * @param string $file  File.
	 * @param string $label Label.
	 * @param string $why   Reason.
	 */
	private function disable_file( $file, $label, $why = '' ) {
		$to = $file . '.spinix-disabled';
		if ( @rename( $file, $to ) ) { // phpcs:ignore
			$rel = 0 === strpos( Spinix_Env::norm( $to ), Spinix_Paths::content() . '/' ) ? 'wp-content/' . substr( Spinix_Env::norm( $to ), strlen( Spinix_Paths::content() ) + 1 ) : '';
			if ( $rel ) {
				$h = @fopen( $this->rollback_dir() . '/created.list', 'ab' ); // phpcs:ignore
				if ( $h ) {
					fwrite( $h, "f\t" . $rel . "\n" ); // phpcs:ignore
					Spinix_Env::close( $h );
				}
			}
			$this->record_disabled( 'file', $label, $why ? $why : __( 'The site crashed before plugins were loaded.', 'spinix-migration' ) );
		}
	}

	/**
	 * Remember what was switched off (shown to the user).
	 *
	 * @param string $kind plugin|theme|file.
	 * @param string $name Name.
	 * @param string $why  Error.
	 */
	private function record_disabled( $kind, $name, $why ) {
		$this->data['state']['probe']['disabled'][] = array(
			'kind' => $kind,
			'name' => $name,
			'why'  => $why,
		);
		Spinix_Log::add( 'Self-test: switched off ' . $kind . ' "' . $name . '" because it crashed on this server: ' . $why, 'warning', $this->data['id'] );
	}

	/**
	 * Complete the restore.
	 */
	private function finish_restore() {
		self::remove_guard();
		@unlink( Spinix_Storage::jobs_dir() . '/probe.json' ); // phpcs:ignore
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		$tg  = $this->data['target'];
		$man = $this->data['manifest']['site'];
		$this->complete(
			array(
				'home'     => $tg['home'],
				'login'    => rtrim( $tg['siteurl'], '/' ) . '/wp-login.php',
				'from'     => $man['home'],
				'db'       => $this->data['opt']['restore_db'],
				'disabled' => isset( $this->data['state']['probe']['disabled'] ) ? $this->data['state']['probe']['disabled'] : array(),
				'summary'  => sprintf( /* translators: 1: file 2: from url */ __( 'Restored %1$s (from %2$s)', 'spinix-migration' ), $this->data['opt']['file'], $man['home'] ),
			)
		);
	}

	/**
	 * Write a file in place, keeping the old version for undo.
	 *
	 * @param string $path    Target path.
	 * @param string $content Content.
	 * @param string $rel     Archive rel (for undo storage).
	 */
	private function replace_file( $path, $content, $rel ) {
		// The previous version is kept compressed, under a name that is not .php, so
		// the undo copy (for example of wp-config.php) can never be run or read as code.
		$rb = $this->rollback_dir() . '/files/' . $rel . self::UNDO_GZ;
		if ( file_exists( $path ) ) {
			Spinix_Env::mkdir( dirname( $rb ) );
			if ( ! file_exists( $rb ) ) {
				$old = Spinix_Env::read( $path );
				if ( false === $old ) {
					throw Spinix_Error::make( 'file_not_readable', array( 'path' => esc_html( $path ) ) );
				}
				Spinix_Env::put( $rb, (string) gzencode( $old, 6 ) );
			}
		} else {
			$h = Spinix_Env::fopen( $this->rollback_dir() . '/created.list', 'ab' );
			fwrite( $h, "f\t" . $rel . "\n" ); // phpcs:ignore
			Spinix_Env::close( $h );
		}
		Spinix_Env::put( $path, $content );
	}

	/**
	 * Merge a backup's wp-config.php with this server's DB credentials and prefix.
	 *
	 * @param string                $cfg    Backup config.
	 * @param array                 $db     DB constants of this server.
	 * @param string                $prefix Table prefix of this server.
	 * @param Spinix_Search_Replace $sr     URL/path replacer.
	 * @return string|false
	 */
	public static function merge_config( $cfg, $db, $prefix, $sr ) {
		if ( false === strpos( $cfg, 'wp-settings.php' ) || false === strpos( $cfg, '<?php' ) ) {
			return false;
		}
		$cfg = $sr->replace( $cfg );
		foreach ( $db as $const => $value ) {
			$repl  = "define( '" . $const . "', " . var_export( (string) $value, true ) . ' );'; // phpcs:ignore
			$found = false;
			$cfg   = self::replace_define( $cfg, $const, $repl, $found );
			if ( ! $found ) {
				$cfg = self::insert_before_settings( $cfg, $repl . "\n" );
			}
		}
		$line  = '$table_prefix = ' . var_export( $prefix, true ) . ';'; // phpcs:ignore
		$count = 0;
		$cfg   = preg_replace( '/\$table_prefix\s*=\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*")\s*;/', str_replace( '$', '\\$', $line ), $cfg, 1, $count );
		if ( ! $count ) {
			$cfg = self::insert_before_settings( $cfg, $line . "\n" );
		}
		return $cfg;
	}

	/**
	 * Replace define('CONST', ...); using the tokenizer (handles any value safely).
	 *
	 * @param string $cfg   Config.
	 * @param string $const Constant.
	 * @param string $repl  Replacement statement.
	 * @param bool   $found Out: found.
	 * @return string
	 */
	private static function replace_define( $cfg, $const, $repl, &$found ) {
		$found = false;
		if ( function_exists( 'token_get_all' ) ) {
			$tokens = token_get_all( $cfg );
			$out    = '';
			$n      = count( $tokens );
			for ( $i = 0; $i < $n; $i++ ) {
				$t = $tokens[ $i ];
				if ( ! $found && is_array( $t ) && T_STRING === $t[0] && 'define' === strtolower( $t[1] ) ) {
					// Look ahead: ( 'CONST'
					$j = $i + 1;
					while ( $j < $n && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) {
						$j++;
					}
					if ( $j < $n && '(' === $tokens[ $j ] ) {
						$k = $j + 1;
						while ( $k < $n && is_array( $tokens[ $k ] ) && T_WHITESPACE === $tokens[ $k ][0] ) {
							$k++;
						}
						if ( $k < $n && is_array( $tokens[ $k ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $k ][0] && trim( $tokens[ $k ][1], '\'"' ) === $const ) {
							// Find matching ")" then ";".
							$depth = 0;
							for ( $m = $j; $m < $n; $m++ ) {
								$tok = $tokens[ $m ];
								if ( '(' === $tok ) {
									$depth++;
								} elseif ( ')' === $tok ) {
									$depth--;
									if ( 0 === $depth ) {
										break;
									}
								}
							}
							$m++;
							while ( $m < $n && is_array( $tokens[ $m ] ) && T_WHITESPACE === $tokens[ $m ][0] ) {
								$m++;
							}
							if ( $m < $n && ';' === $tokens[ $m ] ) {
								$out  .= $repl;
								$i     = $m;
								$found = true;
								continue;
							}
						}
					}
				}
				$out .= is_array( $t ) ? $t[1] : $t;
			}
			return $out;
		}
		$q   = preg_quote( $const, '/' );
		$re  = '/define\s*\(\s*([\'"])' . $q . '\1\s*,\s*(\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"|[^;]*?)\s*\)\s*;/';
		$cnt = 0;
		$cfg = preg_replace_callback(
			$re,
			function () use ( $repl ) {
				return $repl;
			},
			$cfg,
			1,
			$cnt
		);
		$found = $cnt > 0;
		return $cfg;
	}

	/**
	 * Insert a line before "That's all, stop editing" / wp-settings require.
	 *
	 * @param string $cfg  Config.
	 * @param string $line Line.
	 * @return string
	 */
	private static function insert_before_settings( $cfg, $line ) {
		foreach ( array( "/* That's all, stop editing!", '/** Absolute path to the WordPress directory', 'require_once ABSPATH', "require_once( ABSPATH . 'wp-settings.php' )" ) as $marker ) {
			$pos = strpos( $cfg, $marker );
			if ( false !== $pos ) {
				return substr( $cfg, 0, $pos ) . $line . substr( $cfg, $pos );
			}
		}
		return preg_replace( '/<\?php/', "<?php\n" . $line, $cfg, 1 );
	}

	/**
	 * Make a backup's .htaccess safe for this server.
	 *
	 * - Fixes absolute paths (e.g. Wordfence auto_prepend_file).
	 * - Disables the old host's PHP handler lines (a classic cause of "500 errors" after migration)
	 *   and re-applies this server's handler lines.
	 * - Fixes RewriteBase when moving between root and sub-folder installs.
	 *
	 * @param string                $ht      Backup .htaccess.
	 * @param string                $current Current .htaccess on this server.
	 * @param array                 $old     Source site info.
	 * @param array                 $new     Target site info.
	 * @param Spinix_Search_Replace $sr      Replacer.
	 * @return string
	 */
	public static function sanitize_htaccess( $ht, $current, $old, $new, $sr ) {
		$ht      = $sr->replace( $ht );
		$is_hdl  = function ( $line ) {
			return (bool) preg_match( '/^\s*(AddHandler|SetHandler|AddType|Action)\b.*(php|x-httpd)/i', $line );
		};
		$lines = preg_split( '/\r\n|\n|\r/', $ht );
		foreach ( $lines as $i => $line ) {
			if ( $is_hdl( $line ) ) {
				$lines[ $i ] = '# [Spinix: disabled old host PHP handler] ' . $line;
			}
		}
		$ht = implode( "\n", $lines );

		// Re-apply this server's own PHP handler block/lines.
		$keep = array();
		if ( preg_match( '/# php -- BEGIN cPanel-generated handler.*?# php -- END cPanel-generated handler[^\n]*/s', $current, $m ) ) {
			$keep[] = $m[0];
		} else {
			foreach ( preg_split( '/\r\n|\n|\r/', $current ) as $line ) {
				if ( $is_hdl( $line ) ) {
					$keep[] = $line;
				}
			}
		}
		if ( $keep ) {
			$ht = rtrim( $ht ) . "\n\n# Spinix: PHP handler of this server\n" . implode( "\n", $keep ) . "\n";
		}

		// RewriteBase for sub-folder changes.
		$op = wp_parse_url( $old['home'], PHP_URL_PATH );
		$np = wp_parse_url( $new['home'], PHP_URL_PATH );
		$op = '/' . trim( (string) $op, '/' ) . '/';
		$np = '/' . trim( (string) $np, '/' ) . '/';
		$op = '//' === $op ? '/' : $op;
		$np = '//' === $np ? '/' : $np;
		if ( $op !== $np ) {
			$ht = preg_replace_callback(
				'/(# BEGIN WordPress.*?# END WordPress)/s',
				function ( $m ) use ( $op, $np ) {
					$b = str_replace( 'RewriteBase ' . $op, 'RewriteBase ' . $np, $m[1] );
					$b = str_replace( 'RewriteRule . ' . $op . 'index.php', 'RewriteRule . ' . $np . 'index.php', $b );
					return $b;
				},
				$ht
			);
		}
		return $ht;
	}

	/**
	 * The restore guard: a tiny must-use plugin that, ONLY for authenticated restore
	 * requests, stops other plugins and the theme from loading. This keeps the restore
	 * running even if a restored plugin is incompatible with this server.
	 *
	 * @param string $token Job token.
	 */
	public static function install_guard( $token ) {
		$dir     = Spinix_Paths::mu_plugins();
		$created = ! is_dir( $dir );
		try {
			Spinix_Env::mkdir( $dir );
		} catch ( Spinix_Error $e ) {
			return; // Optional safety net.
		}
		$hash    = hash( 'sha256', $token );
		$expires = time() + 2 * DAY_IN_SECONDS;
		$jobs    = Spinix_Storage::jobs_dir();
		// Remembered so remove_guard() can tidy up an mu-plugins folder it created.
		Spinix_Env::put( $jobs . '/guard.json', wp_json_encode( array( 'made_dir' => $created ) ) );
		// The guard needs no files or database: everything it checks is written into it.
		$code = "<?php\n/**\n * Plugin Name: Spinix Restore Guard (temporary)\n * Description: Added by Spinix Migration & Backup during a restore. It is removed automatically when the restore finishes.\n */\n"
			. "if ( ! defined( 'ABSPATH' ) ) { exit; }\n"
			. "( function () {\n"
			. "\t\$hash = " . var_export( $hash, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
			. "\t\$expires = " . (int) $expires . ";\n"
			. "\t\$base = " . var_export( SPINIX_BASENAME, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
			. "\t\$out = " . var_export( $jobs . '/probe.json', true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- Writes a PHP string literal.
			. "\tif ( \$expires < time() ) { return; }\n"
			. "\t\$pt = isset( \$_GET['spinix_probe'] ) ? (string) \$_GET['spinix_probe'] : '';\n"
			. "\tif ( '' !== \$pt ) {\n"
			. "\t\tif ( hash_equals( \$hash, hash( 'sha256', \$pt ) ) ) {\n"
			. "\t\t\tregister_shutdown_function( function () use ( \$out ) {\n"
			. "\t\t\t\t\$e = error_get_last();\n"
			. "\t\t\t\t\$fatal = \$e && in_array( \$e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true );\n"
			. "\t\t\t\t\$h = @fopen( \$out, 'wb' );\n"
			. "\t\t\t\tif ( \$h ) { fwrite( \$h, wp_json_encode( \$fatal ? array( 'fatal' => \$e ) : array( 'ok' => true ) ) ); fclose( \$h ); }\n"
			. "\t\t\t} );\n"
			. "\t\t}\n"
			. "\t\treturn;\n"
			. "\t}\n"
			. "\t\$act = isset( \$_REQUEST['action'] ) ? (string) \$_REQUEST['action'] : '';\n"
			. "\tif ( 0 !== strpos( \$act, 'spinix_restore' ) && 0 !== strpos( \$act, 'spinix_rollback' ) ) { return; }\n"
			. "\t\$tok = isset( \$_REQUEST['spinix_token'] ) ? (string) \$_REQUEST['spinix_token'] : '';\n"
			. "\tif ( '' === \$tok || ! hash_equals( \$hash, hash( 'sha256', \$tok ) ) ) { return; }\n"
			. "\tadd_filter( 'option_active_plugins', function () use ( \$base ) { return array( \$base ); }, 9999 );\n"
			. "\tadd_filter( 'pre_option_active_plugins', function () use ( \$base ) { return array( \$base ); }, 9999 );\n"
			. "\tadd_filter( 'site_option_active_sitewide_plugins', function () { return array(); }, 9999 );\n"
			. "\tadd_filter( 'pre_option_template', function () { return 'spinix-restore-no-theme'; }, 9999 );\n"
			. "\tadd_filter( 'pre_option_stylesheet', function () { return 'spinix-restore-no-theme'; }, 9999 );\n"
			. "\tif ( ! defined( 'SPINIX_RESTORE_GUARD' ) ) { define( 'SPINIX_RESTORE_GUARD', true ); }\n"
			. "} )();\n";
		try {
			Spinix_Env::put( $dir . '/spinix-restore-guard.php', $code );
		} catch ( Spinix_Error $e ) { // phpcs:ignore
			// Optional safety net.
		}
	}

	/**
	 * Remove the restore guard.
	 */
	public static function remove_guard() {
		$dir  = Spinix_Paths::mu_plugins();
		$file = Spinix_Storage::jobs_dir() . '/guard.json';
		$cfg  = is_file( $file ) ? Spinix_Env::read_json( $file ) : null;
		@unlink( $dir . '/spinix-restore-guard.php' ); // phpcs:ignore
		@unlink( $file ); // phpcs:ignore
		if ( is_array( $cfg ) && ! empty( $cfg['made_dir'] ) ) {
			@rmdir( $dir ); // phpcs:ignore -- only if empty.
		}
	}

	/**
	 * Abort (only possible before the live site is touched).
	 *
	 * @return array Status.
	 */
	public function abort() {
		if ( ! $this->abortable() ) {
			return $this->status();
		}
		try {
			Spinix_DB_Importer::drop_temp_tables();
		} catch ( Spinix_Error $e ) { // phpcs:ignore
			// Best effort.
		}
		Spinix_Env::rrmdir( $this->data['state']['staging'] );
		Spinix_Env::rrmdir( $this->rollback_dir() );
		@unlink( Spinix_Storage::rollback_dir() . '/rollback.json' ); // phpcs:ignore
		self::remove_guard();
		$this->remove_work_files();
		$this->data['status']          = 'cancelled';
		$this->data['opt']['password'] = '';
		$this->save();
		$this->release();
		Spinix_Log::add( 'Restore aborted before any change to the live site', 'info', $this->data['id'] );
		return $this->status();
	}
}
