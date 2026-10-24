<?php
/**
 * Resumable SQL importer.
 *
 * Imports a Spinix SQL file into TEMPORARY tables (prefix "spxtmp_") so the
 * live site keeps working until the very last step of the restore.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_DB_Importer {

	const TMP_PREFIX = 'spxtmp_';

	/**
	 * Initial state.
	 *
	 * @param string $file       SQL file.
	 * @param string $old_prefix Table prefix in the backup.
	 * @return array
	 */
	public static function init_state( $file, $old_prefix ) {
		return array(
			'file'       => $file,
			'size'       => (float) filesize( $file ),
			'offset'     => 0,
			'old_prefix' => $old_prefix,
			'tables'     => array(),
			'stmts'      => 0,
			'done'       => false,
			'collations' => self::collation_map(),
			'cid'        => substr( Spinix_Env::token( 3 ), 0, 5 ),
		);
	}

	/**
	 * Temp name for an original table.
	 *
	 * @param string $orig       Original name.
	 * @param string $old_prefix Old prefix.
	 * @return string
	 */
	public static function tmp_name( $orig, $old_prefix ) {
		$suffix = ( '' !== $old_prefix && 0 === strpos( $orig, $old_prefix ) ) ? substr( $orig, strlen( $old_prefix ) ) : $orig;
		$name   = self::TMP_PREFIX . $suffix;
		if ( strlen( $name ) > 64 ) {
			$name = self::TMP_PREFIX . substr( $suffix, 0, 48 ) . substr( md5( $suffix ), 0, 8 );
		}
		return $name;
	}

	/**
	 * Map unsupported collations/charsets to ones this server supports
	 * (e.g. MySQL 8 utf8mb4_0900_ai_ci -> MariaDB).
	 *
	 * @return array
	 */
	public static function collation_map() {
		$have = array();
		try {
			foreach ( Spinix_DB::rows( 'SHOW COLLATION' ) as $r ) {
				$have[ strtolower( $r[0] ) ] = true;
			}
		} catch ( Spinix_Error $e ) {
			return array();
		}
		$map  = array();
		$want = array(
			'utf8mb4_0900_ai_ci'      => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', 'utf8_general_ci' ),
			'utf8mb4_0900_as_ci'      => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', 'utf8_general_ci' ),
			'utf8mb4_0900_as_cs'      => array( 'utf8mb4_bin', 'utf8_bin' ),
			'utf8mb4_0900_bin'        => array( 'utf8mb4_bin', 'utf8_bin' ),
			'utf8mb4_unicode_520_ci'  => array( 'utf8mb4_unicode_ci', 'utf8_general_ci' ),
			'utf8mb4_uca1400_ai_ci'   => array( 'utf8mb4_unicode_520_ci', 'utf8mb4_unicode_ci', 'utf8_general_ci' ),
			'utf8mb4_general_ci'      => array( 'utf8_general_ci' ),
			'utf8mb4_unicode_ci'      => array( 'utf8_unicode_ci', 'utf8_general_ci' ),
			'utf8mb4_bin'             => array( 'utf8_bin' ),
		);
		foreach ( $want as $c => $alts ) {
			if ( isset( $have[ $c ] ) ) {
				continue;
			}
			foreach ( $alts as $a ) {
				if ( isset( $have[ $a ] ) ) {
					$map[ $c ] = $a;
					break;
				}
			}
		}
		// MariaDB 11.x writes "uca1400" variants with other names too.
		return $map;
	}

	/**
	 * Rewrite a statement: table names -> temp names, collations, constraint names.
	 *
	 * @param string $sql SQL line.
	 * @param array  $st  State (tables map updated).
	 * @return string
	 */
	public static function rewrite( $sql, &$st ) {
		$old = $st['old_prefix'];
		if ( preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE(?: IF NOT EXISTS)?|INSERT INTO|INSERT IGNORE INTO|REPLACE INTO|LOCK TABLES|ALTER TABLE)\s+`((?:[^`]|``)+)`/i', $sql, $m ) ) {
			$orig = str_replace( '``', '`', $m[2] );
			$tmp  = self::tmp_name( $orig, $old );
			if ( ! isset( $st['tables'][ $orig ] ) ) {
				$st['tables'][ $orig ] = $tmp;
			}
			$verb = $m[1];
			if ( 0 === stripos( $verb, 'INSERT INTO' ) ) {
				// Idempotent: a step replayed after a crash cannot create duplicates.
				$verb = 'REPLACE INTO';
			}
			$sql = $verb . ' `' . str_replace( '`', '``', $tmp ) . '`' . substr( $sql, strlen( $m[0] ) );
			if ( 0 === stripos( $m[1], 'CREATE' ) ) {
				// Foreign keys reference other tables in the backup.
				$sql = preg_replace_callback(
					'/REFERENCES `((?:[^`]|``)+)`/i',
					function ( $r ) use ( $old ) {
						return 'REFERENCES `' . self::tmp_name( str_replace( '``', '`', $r[1] ), $old ) . '`';
					},
					$sql
				);
				// Constraint names must be unique per database.
				$cid = $st['cid'];
				$sql = preg_replace_callback(
					'/CONSTRAINT `((?:[^`]|``)+)`/i',
					function ( $r ) use ( $cid ) {
						return 'CONSTRAINT `' . substr( 'spx' . $cid . '_' . $r[1], 0, 64 ) . '`';
					},
					$sql
				);
				foreach ( $st['collations'] as $from => $to ) {
					$sql = str_ireplace( $from, $to, $sql );
				}
				if ( isset( $st['collations']['utf8mb4_general_ci'] ) ) {
					// Server without utf8mb4 at all.
					$sql = preg_replace( '/\butf8mb4\b/i', 'utf8', $sql );
				}
			}
		}
		return $sql;
	}

	/**
	 * Import for a while. Returns true when finished.
	 *
	 * @param array $st       State (in/out).
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws Spinix_Error On SQL error.
	 */
	public static function step( &$st, $deadline ) {
		Spinix_DB::relaxed_session();
		$h = Spinix_Env::fopen( $st['file'], 'rb' );
		fseek( $h, (int) $st['offset'] );
		$in_tx = false;
		try {
			Spinix_DB::exec( 'SET autocommit = 0' );
			$in_tx = true;
		} catch ( Spinix_Error $e ) { // phpcs:ignore
			// Non-transactional is fine.
		}
		$pending = '';
		while ( true ) {
			$line = fgets( $h );
			if ( false === $line ) {
				if ( '' !== trim( $pending ) ) {
					self::run( $pending, $st );
				}
				$st['offset'] = $st['size'];
				$st['done']   = true;
				break;
			}
			$pending .= $line;
			$trim     = rtrim( $pending );
			if ( '' === $trim ) {
				$pending      = '';
				$st['offset'] = ftell( $h );
				continue;
			}
			// Spinix writes one statement per line; foreign dumps may span lines.
			if ( ';' !== substr( $trim, -1 ) ) {
				continue;
			}
			self::run( $trim, $st );
			$pending      = '';
			$st['offset'] = ftell( $h );
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		Spinix_Env::close( $h );
		if ( $in_tx ) {
			Spinix_DB::exec( 'COMMIT' );
			Spinix_DB::exec( 'SET autocommit = 1' );
		}
		return $st['done'];
	}

	/**
	 * Execute one statement.
	 *
	 * @param string $sql SQL.
	 * @param array  $st  State.
	 * @throws Spinix_Error On error.
	 */
	private static function run( $sql, &$st ) {
		if ( 0 === strpos( $sql, '/*' ) && '*/' === substr( rtrim( $sql, "; \n" ), -2 ) ) {
			return; // Comment.
		}
		if ( 0 === strpos( $sql, '--' ) || 0 === strpos( $sql, '#' ) ) {
			return;
		}
		if ( preg_match( '/^SET\s+(NAMES|FOREIGN_KEY_CHECKS|SQL_MODE|time_zone|UNIQUE_CHECKS)/i', $sql ) ) {
			try {
				Spinix_DB::exec( $sql );
			} catch ( Spinix_Error $e ) { // phpcs:ignore
				// Session settings are best effort.
			}
			return;
		}
		if ( ! empty( $st['only'] ) && preg_match( '/^(?:DROP TABLE IF EXISTS|CREATE TABLE(?: IF NOT EXISTS)?|INSERT INTO|INSERT IGNORE INTO|REPLACE INTO|LOCK TABLES|ALTER TABLE)\s+`((?:[^`]|``)+)`/i', $sql, $m ) && ! in_array( str_replace( '``', '`', $m[1] ), (array) $st['only'], true ) ) {
			return; // Importing selected tables only.
		}
		if ( ! empty( $st['only'] ) && preg_match( '/^(?:UNLOCK TABLES|LOCK TABLES)/i', $sql ) ) {
			return;
		}
		$sql = self::rewrite( $sql, $st );
		Spinix_DB::exec( $sql );
		$st['stmts']++;
	}

	/**
	 * Drop all temporary import tables (cleanup / retry).
	 */
	public static function drop_temp_tables() {
		$tables = Spinix_DB::tables_with_prefix( self::TMP_PREFIX );
		Spinix_DB::exec( 'SET foreign_key_checks = 0' );
		foreach ( $tables as $t ) {
			Spinix_DB::exec( 'DROP TABLE IF EXISTS ' . Spinix_DB::ident( $t ) );
		}
	}
}
