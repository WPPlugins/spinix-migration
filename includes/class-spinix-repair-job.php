<?php
/**
 * Repair a backup that a domain-change or search-and-replace tool rewrote.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Repair_Job extends Spinix_Job {

	/** @return string */
	public static function type() {
		return 'repair';
	}

	/** @return array */
	protected function stage_defs() {
		return array(
			'find'   => array( __( 'Finding what was changed', 'spinix-migration' ), 5 ),
			'repair' => array( __( 'Repairing the backup', 'spinix-migration' ), 50 ),
			'check'  => array( __( 'Checking the repaired backup', 'spinix-migration' ), 45 ),
		);
	}

	/**
	 * Init.
	 */
	protected function init() {
		$this->data['state'] = array(
			'phase' => 'find',
			'pairs' => array(),
			'pi'    => 0,
			'rw'    => array(),
			'ck'    => array(),
		);
	}

	/**
	 * Temporary output path (inside the backups folder, so the final move is a rename).
	 *
	 * @return string
	 */
	private function tmp() {
		return $this->dir() . '/repaired.spinix';
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 * The original file is only replaced after the repaired copy passed every check;
	 * when no repair works, it is left exactly as it was.
	 *
	 * @throws Spinix_Error When the backup cannot be repaired.
	 */
	protected function run( $deadline ) {
		$st   = &$this->data['state'];
		$file = $this->data['opt']['file'];
		$src  = Spinix_Storage::backup_path( $file );

		if ( 'find' === $st['phase'] ) {
			$this->stage( 'find', __( 'Reading the original site address…', 'spinix-migration' ) );
			$healthy = false;
			try {
				$r       = new Spinix_Archive_Reader( $src );
				$healthy = is_array( $r->public_info() ) && ( $r->encrypted() || is_array( $r->manifest() ) );
				$r->close();
			} catch ( Spinix_Error $e ) {
				$healthy = false;
			}
			if ( $healthy ) {
				$this->release();
				throw Spinix_Error::make( 'repair_not_needed', array( 'file' => esc_html( $file ) ) );
			}
			$st['pairs'] = Spinix_Repair::pairs( $src, (string) $this->data['opt']['from'], (string) $this->data['opt']['to'] );
			if ( ! $st['pairs'] ) {
				$this->release();
				throw Spinix_Error::make( 'repair_failed', array( 'file' => esc_html( $file ) ), esc_html( 'No domain change found to undo.' ) );
			}
			Spinix_Env::require_space( Spinix_Storage::jobs_dir(), (float) filesize( $src ) + 52428800 );
			$st['phase'] = 'repair';
		}

		while ( microtime( true ) < $deadline ) {
			if ( $st['pi'] >= count( $st['pairs'] ) ) {
				if ( is_file( $this->tmp() ) ) {
					wp_delete_file( $this->tmp() );
				}
				$tried = array();
				foreach ( $st['pairs'] as $p ) {
					$tried[] = $p[0] . ' → ' . $p[1];
				}
				// Nothing to retry: free the lock so other operations can run.
				$this->release();
				throw Spinix_Error::make( 'repair_failed', array( 'file' => esc_html( $file ) ), esc_html( 'Tried: ' . implode( ', ', $tried ) ) );
			}
			$pair = $st['pairs'][ $st['pi'] ];
			if ( 'repair' === $st['phase'] ) {
				/* translators: 1: domain now in the file 2: original domain */
				$this->stage( 'repair', sprintf( __( 'Putting back %2$s where %1$s was written…', 'spinix-migration' ), $pair[0], $pair[1] ) );
				$rw   = $st['rw'];
				$done = Spinix_Repair::rewrite( $rw, $src, $this->tmp(), $pair[0], $pair[1], $deadline );
				$st['rw'] = $rw;
				$this->progress( $rw['in'] / max( 1, filesize( $src ) ) );
				if ( ! $done ) {
					return;
				}
				$st['phase'] = 'check';
				$st['ck']    = array();
			}
			if ( 'check' === $st['phase'] ) {
				$this->stage( 'check', __( 'Checking every part of the repaired backup…', 'spinix-migration' ) );
				$ck  = $st['ck'];
				$res = Spinix_Repair::check( $ck, $this->tmp(), $deadline );
				$st['ck'] = $ck;
				if ( null === $res ) {
					$this->progress( ( isset( $ck['off'] ) ? $ck['off'] : 0 ) / max( 1, filesize( $this->tmp() ) ) );
					return;
				}
				if ( true === $res ) {
					$this->finish( $src, $pair );
					return;
				}
				if ( empty( $st['careful'] ) ) {
					// Undoing every replacement did not work (the backup probably
					// contained the new domain already): repair piece by piece.
					$st['careful'] = 1;
					$st['rw']      = array();
					$st['phase']   = 'careful';
					continue;
				}
				// This replacement did not restore the file: try the next one.
				$st['pi']++;
				$st['careful'] = 0;
				$st['rw']      = array();
				$st['phase']   = 'repair';
			}
			if ( 'careful' === $st['phase'] ) {
				/* translators: 1: domain now in the file 2: original domain */
				$this->stage( 'repair', sprintf( __( 'Repairing piece by piece (%1$s → %2$s)…', 'spinix-migration' ), $pair[0], $pair[1] ) );
				$rw  = $st['rw'];
				$res = Spinix_Repair::guided( $rw, $src, $this->tmp(), $pair[0], $pair[1], $deadline );
				$st['rw'] = $rw;
				if ( false === $res ) {
					$this->progress( ( isset( $rw['c'] ) ? $rw['c'] : 0 ) / max( 1, filesize( $src ) ) );
					return;
				}
				if ( null === $res ) {
					$st['pi']++;
					$st['careful'] = 0;
					$st['rw']      = array();
					$st['phase']   = 'repair';
					continue;
				}
				$st['phase'] = 'check';
				$st['ck']    = array();
			}
		}
	}

	/**
	 * Swap the repaired file in.
	 *
	 * @param string $src  Original path.
	 * @param array  $pair Replacement used.
	 */
	private function finish( $src, $pair ) {
		$mtime = (int) filemtime( $src );
		$old   = $this->dir() . '/damaged.spinix';
		Spinix_Env::move( $src, $old );
		Spinix_Env::move( $this->tmp(), $src );
		if ( $mtime ) {
			@touch( $src, $mtime ); // phpcs:ignore
		}
		wp_delete_file( $old );
		$n = isset( $this->data['state']['rw']['n'] ) ? (int) $this->data['state']['rw']['n'] : 0;
		Spinix_Log::add( 'Repaired ' . basename( $src ) . ': ' . $n . ' x ' . $pair[0] . ' -> ' . $pair[1], 'info', $this->data['id'] );
		$this->complete(
			array(
				'file'    => basename( $src ),
				'changes' => $n,
				'from'    => $pair[0],
				'to'      => $pair[1],
				/* translators: 1: file 2: number of changes 3: domain */
				'summary' => sprintf( __( '%1$s is repaired and intact (%2$s changes undone, %3$s put back).', 'spinix-migration' ), basename( $src ), number_format_i18n( $n ), $pair[1] ),
			)
		);
	}
}
