<?php
/**
 * Verify a backup's integrity (every block's checksum, and decryption when encrypted).
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Verify_Job extends Spinix_Job {

	/** @return string */
	public static function type() {
		return 'verify';
	}

	/** @return array */
	protected function stage_defs() {
		return array(
			'verify' => array( __( 'Verifying backup integrity', 'spinix-migration' ), 100 ),
		);
	}

	/**
	 * Init.
	 */
	protected function init() {
		$this->data['state'] = array(
			'off'   => Spinix_Archive::HEADER_LEN,
			'used'  => 0,
			'files' => 0,
		);
	}

	/**
	 * Work.
	 *
	 * @param float $deadline Deadline.
	 */
	protected function run( $deadline ) {
		$st = &$this->data['state'];
		$this->stage( 'verify', __( 'Verifying…', 'spinix-migration' ) );
		$r = new Spinix_Archive_Reader( Spinix_Storage::backup_path( $this->data['opt']['file'] ) );
		try {
			if ( $r->encrypted() ) {
				$r->unlock( $this->data['opt']['password'] );
			}
			$end = $r->data_end();
			while ( $st['off'] < $end ) {
				$e    = $r->entry_at( $st['off'] );
				$used = $st['used'];
				if ( ! $r->verify_entry( $e, $used, $deadline ) ) {
					$st['used'] = $used;
					break;
				}
				$st['used'] = 0;
				$st['off']  = $e['next'];
				if ( Spinix_Archive::TYPE_FILE === $e['type'] ) {
					$st['files']++;
				}
				if ( microtime( true ) > $deadline ) {
					break;
				}
			}
			$this->progress( $st['off'] / max( 1, $end ), sprintf( /* translators: %s count */ __( 'Checked %s files…', 'spinix-migration' ), number_format_i18n( $st['files'] ) ) );
			if ( $st['off'] >= $end ) {
				$r->manifest();
				$this->data['opt']['password'] = '';
				$this->complete(
					array(
						'files'   => $st['files'],
						'summary' => sprintf( /* translators: 1: file 2: count */ __( '%1$s is intact (%2$s files checked)', 'spinix-migration' ), $this->data['opt']['file'], number_format_i18n( $st['files'] ) ),
					)
				);
			}
		} finally {
			$r->close();
		}
	}
}
