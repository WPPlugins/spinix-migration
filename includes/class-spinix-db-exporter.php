<?php
/**
 * Resumable database exporter (pure PHP, no mysqldump/exec needed).
 *
 * Output format: one SQL statement per line, so the importer can stream the
 * file with constant memory. The file is also a valid MySQL dump that can be
 * imported with phpMyAdmin, Adminer or the mysql command line.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_DB_Exporter {

	const MAX_STMT = 1048576;

	/**
	 * Build the initial export state.
	 *
	 * @param string $file Output .sql path.
	 * @param array  $opt  Options: exclude_spam, exclude_revisions, exclude_transients, exclude_tables, replace (pairs).
	 * @return array
	 * @throws Spinix_Error On DB errors.
	 */
	public static function init_state( $file, $opt ) {
		global $wpdb;
		$prefix  = $wpdb->base_prefix;
		$tables  = Spinix_DB::tables_with_prefix( $prefix );
		if ( ! empty( $opt['tables'] ) && is_array( $opt['tables'] ) ) {
			// Explicit table list (used by add-ons, e.g. exporting one multisite subsite).
			$tables = array_values( array_intersect( $opt['tables'], Spinix_DB::tables_with_prefix( '' ) ) );
		}
		$exclude = isset( $opt['exclude_tables'] ) && is_array( $opt['exclude_tables'] ) ? array_flip( $opt['exclude_tables'] ) : array();
		$info    = array();
		try {
			$rows = Spinix_DB::assoc( "SELECT TABLE_NAME, TABLE_ROWS, AVG_ROW_LENGTH, DATA_LENGTH FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE '" . Spinix_DB::like( $prefix ) . "%'" );
			foreach ( $rows as $r ) {
				$info[ $r['TABLE_NAME'] ] = $r;
			}
		} catch ( Spinix_Error $e ) { // phpcs:ignore
			// information_schema not accessible; estimates fall back to zero.
		}
		$list  = array();
		$total = 0;
		$bytes = 0;
		foreach ( $tables as $t ) {
			if ( isset( $exclude[ $t ] ) ) {
				continue;
			}
			$est     = isset( $info[ $t ] ) ? (int) $info[ $t ]['TABLE_ROWS'] : 0;
			$avg     = isset( $info[ $t ] ) ? (int) $info[ $t ]['AVG_ROW_LENGTH'] : 0;
			$bytes  += isset( $info[ $t ] ) ? (float) $info[ $t ]['DATA_LENGTH'] : 0;
			$total  += max( 1, $est );
			$list[]  = array(
				'name' => $t,
				'est'  => max( 1, $est ),
				'avg'  => $avg,
			);
		}
		return array(
			'file'       => $file,
			'tables'     => $list,
			'i'          => 0,
			'cur'        => null,
			'rows_total' => $total,
			'rows_done'  => 0,
			'bytes_est'  => $bytes,
			'header'     => false,
			'prefix'     => $prefix,
			'opt'        => $opt,
			'done'       => false,
		);
	}

	/**
	 * Row filters for optional exclusions.
	 *
	 * @param string $table Table.
	 * @param array  $st    State.
	 * @return string SQL condition or ''.
	 */
	private static function filter( $table, $st ) {
		$p   = $st['prefix'];
		$opt = $st['opt'];
		$conds = array();
		if ( ! empty( $opt['exclude_transients'] ) && $table === $p . 'options' ) {
			$conds[] = "`option_name` NOT LIKE '\\_transient\\_%' AND `option_name` NOT LIKE '\\_site\\_transient\\_%'";
		}
		if ( ! empty( $opt['exclude_revisions'] ) && $table === $p . 'posts' ) {
			$conds[] = "`post_type` <> 'revision'";
		}
		if ( ! empty( $opt['exclude_spam'] ) && $table === $p . 'comments' ) {
			$conds[] = "`comment_approved` <> 'spam'";
		}
		if ( ! empty( $opt['where'][ $table ] ) ) {
			$conds[] = '(' . $opt['where'][ $table ] . ')';
		}
		return implode( ' AND ', $conds );
	}

	/**
	 * Export for a while. Returns true when done.
	 *
	 * @param array $st       State (in/out).
	 * @param float $deadline Deadline.
	 * @return bool
	 * @throws Spinix_Error On failure.
	 */
	public static function step( &$st, $deadline ) {
		$out = Spinix_Env::fopen( $st['file'], 'ab' );
		$sr  = ! empty( $st['opt']['replace'] ) ? new Spinix_Search_Replace( $st['opt']['replace'] ) : null;

		if ( ! $st['header'] ) {
			$h  = '/* Spinix Migration & Backup ' . SPINIX_VERSION . ' database export. Site: ' . str_replace( '*/', '', home_url() ) . ' Date: ' . gmdate( 'c' ) . " */\n";
			$h .= "SET NAMES utf8mb4;\n";
			$h .= "SET FOREIGN_KEY_CHECKS = 0;\n";
			$h .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n";
			$h .= "SET time_zone = '+00:00';\n";
			Spinix_Env::write( $out, $h, $st['file'] );
			$st['header'] = true;
			try {
				Spinix_DB::exec( "SET time_zone = '+00:00'" );
			} catch ( Spinix_Error $e ) { // phpcs:ignore
				// Ignore: named time zones may be unavailable.
			}
		}

		while ( $st['i'] < count( $st['tables'] ) ) {
			$t = $st['tables'][ $st['i'] ];
			if ( ! $st['cur'] ) {
				$st['cur'] = self::start_table( $t['name'], $out, $st );
			}
			$cur = &$st['cur'];
			$finished_table = false;
			while ( true ) {
				$batch = $cur['batch'];
				$cond  = array();
				$f     = self::filter( $t['name'], $st );
				if ( $f ) {
					$cond[] = $f;
				}
				$sql = 'SELECT ' . $cur['select'] . ' FROM ' . Spinix_DB::ident( $t['name'] );
				if ( 'key' === $cur['mode'] ) {
					if ( null !== $cur['last'] ) {
						$cond[] = Spinix_DB::ident( $cur['pk'] ) . " > '" . Spinix_DB::esc( $cur['last'] ) . "'";
					}
					$sql .= $cond ? ' WHERE ' . implode( ' AND ', $cond ) : '';
					$sql .= ' ORDER BY ' . Spinix_DB::ident( $cur['pk'] ) . ' LIMIT ' . $batch;
				} else {
					$sql .= $cond ? ' WHERE ' . implode( ' AND ', $cond ) : '';
					if ( $cur['order'] ) {
						$sql .= ' ORDER BY ' . $cur['order'];
					}
					$sql .= ' LIMIT ' . (int) $cur['offset'] . ', ' . $batch;
				}
				$rows = Spinix_DB::rows( $sql );
				$n    = count( $rows );
				if ( $n > 0 ) {
					self::write_rows( $out, $st['file'], $t['name'], $cur, $rows, $sr, $st['opt'] );
					$st['rows_done'] += $n;
					if ( 'key' === $cur['mode'] ) {
						$cur['last'] = $rows[ $n - 1 ][ $cur['pk_index'] ];
					} else {
						$cur['offset'] += $n;
					}
				}
				unset( $rows );
				if ( $n < $batch ) {
					$finished_table = true;
					break;
				}
				if ( microtime( true ) > $deadline ) {
					break;
				}
			}
			unset( $cur );
			if ( $finished_table ) {
				// Keep the progress estimate honest once the real count is known.
				$st['i']++;
				$st['cur'] = null;
			}
			if ( microtime( true ) > $deadline ) {
				break;
			}
		}
		if ( $st['i'] >= count( $st['tables'] ) ) {
			Spinix_Env::write( $out, "SET FOREIGN_KEY_CHECKS = 1;\n", $st['file'] );
			$st['done'] = true;
		}
		Spinix_Env::close( $out );
		return $st['done'];
	}

	/**
	 * Write DROP/CREATE and prepare row paging for a table.
	 *
	 * @param string   $table Table.
	 * @param resource $out   Handle.
	 * @param array    $st    State.
	 * @return array
	 */
	private static function start_table( $table, $out, $st ) {
		$create = Spinix_DB::rows( 'SHOW CREATE TABLE ' . Spinix_DB::ident( $table ) );
		$ddl    = isset( $create[0][1] ) ? $create[0][1] : '';
		$ddl    = str_replace( array( "\r\n", "\n", "\r" ), ' ', $ddl );
		$rename = ! empty( $st['opt']['rename'] ) && is_array( $st['opt']['rename'] ) ? $st['opt']['rename'] : array();
		$as     = isset( $rename[ $table ] ) ? $rename[ $table ] : $table;
		if ( $rename ) {
			// Exported under another name (e.g. a multisite subsite exported as a standalone site).
			$ddl = preg_replace_callback(
				'/(CREATE TABLE|REFERENCES) `((?:[^`]|``)+)`/',
				function ( $m ) use ( $rename ) {
					$n = str_replace( '``', '`', $m[2] );
					return $m[1] . ' ' . Spinix_DB::ident( isset( $rename[ $n ] ) ? $rename[ $n ] : $n );
				},
				$ddl
			);
		}
		Spinix_Env::write( $out, 'DROP TABLE IF EXISTS ' . Spinix_DB::ident( $as ) . ";\n" . $ddl . ";\n", $st['file'] );

		$cols   = Spinix_DB::columns( $table );
		$names  = array();
		$kinds  = array();
		foreach ( $cols as $c ) {
			if ( false !== strpos( $c['extra'], 'generated' ) || false !== strpos( $c['extra'], 'virtual' ) || false !== strpos( $c['extra'], 'stored' ) ) {
				continue; // Generated columns cannot be inserted.
			}
			$names[] = $c['name'];
			$type    = $c['type'];
			if ( preg_match( '/^(tinyblob|blob|mediumblob|longblob|binary|varbinary|bit|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)/', $type ) ) {
				$kinds[] = 'bin';
			} elseif ( preg_match( '/^(tinyint|smallint|mediumint|int|integer|bigint|float|double|decimal|real)/', $type ) ) {
				$kinds[] = 'num';
			} elseif ( preg_match( '/^(char|varchar|tinytext|text|mediumtext|longtext|json|enum|set)/', $type ) ) {
				$kinds[] = 'text';
			} else {
				$kinds[] = 'other';
			}
		}
		$pk      = Spinix_DB::primary_key( $table );
		$mode    = 'offset';
		$pk_col  = null;
		$pk_idx  = null;
		$order   = '';
		if ( 1 === count( $pk ) ) {
			$idx = array_search( $pk[0], $names, true );
			if ( false !== $idx ) {
				$mode   = 'key';
				$pk_col = $pk[0];
				$pk_idx = $idx;
			}
		} elseif ( count( $pk ) > 1 ) {
			$order = implode( ', ', array_map( array( 'Spinix_DB', 'ident' ), $pk ) );
		}
		$select = array();
		foreach ( $names as $i => $n ) {
			$select[] = Spinix_DB::ident( $n );
		}
		$avg   = 0;
		foreach ( $st['tables'] as $t ) {
			if ( $t['name'] === $table ) {
				$avg = (int) $t['avg'];
			}
		}
		$batch = 2000;
		if ( $avg > 0 ) {
			$batch = (int) max( 50, min( 5000, floor( 8388608 / max( 1, $avg ) ) ) );
		}
		return array(
			'mode'     => $mode,
			'pk'       => $pk_col,
			'pk_index' => $pk_idx,
			'last'     => null,
			'offset'   => 0,
			'order'    => $order,
			'select'   => $select ? implode( ', ', $select ) : '*',
			'cols'     => implode( ', ', $select ),
			'kinds'    => $kinds,
			'names'    => $names,
			'as'       => $as,
			'batch'    => $batch,
		);
	}

	/**
	 * Write rows as multi-row INSERT statements (one per line).
	 *
	 * @param resource                  $out   Handle.
	 * @param string                    $file  File.
	 * @param string                    $table Table.
	 * @param array                     $cur   Table state.
	 * @param array                     $rows  Rows.
	 * @param Spinix_Search_Replace|null $sr   Replacer.
	 */
	private static function write_rows( $out, $file, $table, $cur, $rows, $sr, $opt = array() ) {
		$head   = 'INSERT INTO ' . Spinix_DB::ident( isset( $cur['as'] ) ? $cur['as'] : $table ) . ' (' . $cur['cols'] . ') VALUES ';
		$kinds  = $cur['kinds'];
		$stmt   = '';
		$buf    = '';
		$filter = has_filter( 'spinix_export_row' );
		foreach ( $rows as $row ) {
			if ( $filter ) {
				/**
				 * Change or drop (return false) a row before it is written, e.g. to anonymize data.
				 *
				 * @param array  $row   Values (numeric keys, same order as $names).
				 * @param string $table Table.
				 * @param array  $names Column names.
				 * @param array  $opt   Export options.
				 */
				$row = apply_filters( 'spinix_export_row', $row, $table, isset( $cur['names'] ) ? $cur['names'] : array(), $opt );
				if ( false === $row ) {
					continue;
				}
			}
			$vals = array();
			foreach ( $row as $i => $v ) {
				if ( null === $v ) {
					$vals[] = 'NULL';
				} elseif ( 'bin' === $kinds[ $i ] ) {
					$vals[] = '' === $v ? "''" : '0x' . bin2hex( $v );
				} elseif ( 'num' === $kinds[ $i ] && is_numeric( $v ) ) {
					$vals[] = $v;
				} else {
					if ( $sr && 'text' === $kinds[ $i ] ) {
						$v = $sr->replace( $v );
					}
					$vals[] = "'" . Spinix_DB::esc( $v ) . "'";
				}
			}
			$tuple = '(' . implode( ',', $vals ) . ')';
			if ( '' !== $stmt && strlen( $stmt ) + strlen( $tuple ) > self::MAX_STMT ) {
				$buf .= $stmt . ";\n";
				$stmt = '';
				if ( strlen( $buf ) > 4194304 ) {
					Spinix_Env::write( $out, $buf, $file );
					$buf = '';
				}
			}
			$stmt .= ( '' === $stmt ? $head : ',' ) . $tuple;
		}
		if ( '' !== $stmt ) {
			$buf .= $stmt . ";\n";
		}
		Spinix_Env::write( $out, $buf, $file );
	}

	/**
	 * Progress 0..1.
	 *
	 * @param array $st State.
	 * @return float
	 */
	public static function progress( $st ) {
		if ( ! empty( $st['done'] ) ) {
			return 1.0;
		}
		$n = count( $st['tables'] );
		if ( 0 === $n ) {
			return 1.0;
		}
		$by_rows   = $st['rows_total'] > 0 ? min( 0.99, $st['rows_done'] / $st['rows_total'] ) : 0;
		$by_tables = $st['i'] / $n;
		return max( $by_rows, $by_tables * 0.98 );
	}
}
