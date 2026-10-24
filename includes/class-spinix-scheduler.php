<?php
/**
 * Scheduled automatic backups, retention and email notifications.
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Spinix_Scheduler {

	const HOOK          = 'spinix_scheduled_backup';
	const CONTINUE_HOOK = 'spinix_continue_job';

	/**
	 * Default settings.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'schedule'     => 'off',
			'hour'         => 3,
			'retention'    => 5,
			'email'        => get_option( 'admin_email' ),
			'notify'       => 'failure',
			'exclude_cache' => true,
			'exclude_other_backups' => true,
			'exclude_spam' => true,
			'exclude_transients' => true,
		);
	}

	/**
	 * Current settings.
	 *
	 * @return array
	 */
	public static function settings() {
		$s = get_option( 'spinix_settings', array() );
		return wp_parse_args( is_array( $s ) ? $s : array(), self::defaults() );
	}

	/**
	 * Save settings.
	 *
	 * @param array $in Raw input.
	 * @return array
	 */
	public static function save( $in ) {
		$s              = self::settings();
		$s['schedule']  = in_array( isset( $in['schedule'] ) ? $in['schedule'] : '', array( 'off', 'daily', 'twicedaily', 'weekly' ), true ) ? $in['schedule'] : 'off';
		$s['hour']      = isset( $in['hour'] ) ? max( 0, min( 23, (int) $in['hour'] ) ) : 3;
		$s['retention'] = isset( $in['retention'] ) ? max( 1, min( 100, (int) $in['retention'] ) ) : 5;
		$s['email']     = isset( $in['email'] ) ? sanitize_email( $in['email'] ) : '';
		$s['notify']    = in_array( isset( $in['notify'] ) ? $in['notify'] : '', array( 'never', 'failure', 'always' ), true ) ? $in['notify'] : 'failure';
		foreach ( array( 'exclude_cache', 'exclude_other_backups', 'exclude_spam', 'exclude_transients', 'exclude_media', 'exclude_revisions' ) as $k ) {
			$s[ $k ] = ! empty( $in[ $k ] ) && 'false' !== $in[ $k ];
		}
		update_option( 'spinix_settings', $s, false );
		self::ensure();
		return $s;
	}

	/**
	 * Hooks.
	 */
	public static function hooks() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) ); // phpcs:ignore
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::CONTINUE_HOOK, array( __CLASS__, 'continue_job' ) );
		add_action( 'spinix_job_complete', array( __CLASS__, 'on_complete' ) );
	}

	/**
	 * Weekly schedule for older WordPress versions.
	 *
	 * @param array $s Schedules.
	 * @return array
	 */
	public static function cron_schedules( $s ) {
		if ( ! isset( $s['weekly'] ) ) {
			$s['weekly'] = array(
				'interval' => WEEK_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'spinix-migration' ),
			);
		}
		return $s;
	}

	/**
	 * Make sure the cron event matches the settings.
	 */
	public static function ensure() {
		$s    = self::settings();
		$next = wp_next_scheduled( self::HOOK );
		$sig  = $s['schedule'] . '@' . $s['hour'];
		if ( 'off' === $s['schedule'] ) {
			if ( $next ) {
				wp_clear_scheduled_hook( self::HOOK );
			}
			delete_option( 'spinix_schedule_sig' );
			return;
		}
		if ( $next && get_option( 'spinix_schedule_sig' ) === $sig ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		$tz   = function_exists( 'wp_timezone' ) ? wp_timezone() : new DateTimeZone( 'UTC' );
		$now  = new DateTime( 'now', $tz );
		$when = new DateTime( 'today ' . sprintf( '%02d:00', $s['hour'] ), $tz );
		if ( $when <= $now ) {
			$when->modify( '+1 day' );
		}
		wp_schedule_event( $when->getTimestamp(), $s['schedule'], self::HOOK );
		update_option( 'spinix_schedule_sig', $sig, false );
	}

	/**
	 * Cron: start a scheduled backup.
	 */
	public static function run_scheduled() {
		$active = Spinix_Job::active();
		if ( $active ) {
			$stale = time() - (int) $active->data['updated'] > HOUR_IN_SECONDS;
			if ( $stale && 'restore' !== $active->data['type'] && 'rollback' !== $active->data['type'] ) {
				$active->discard();
			} else {
				Spinix_Log::add( 'Scheduled backup skipped: another operation is running', 'warning' );
				return;
			}
		}
		$s   = self::settings();
		$opt = Spinix_Backup_Job::sanitize_options(
			array(
				'scheduled'             => true,
				'exclude_cache'         => $s['exclude_cache'],
				'exclude_other_backups' => $s['exclude_other_backups'],
				'exclude_spam'          => $s['exclude_spam'],
				'exclude_transients'    => $s['exclude_transients'],
				'exclude_media'         => ! empty( $s['exclude_media'] ),
				'exclude_revisions'     => ! empty( $s['exclude_revisions'] ),
				'note'                  => __( 'Automatic backup', 'spinix-migration' ),
			)
		);
		try {
			$job = Spinix_Backup_Job::start( $opt );
		} catch ( Spinix_Error $e ) {
			self::notify_failure( $e->to_array() );
			return;
		}
		self::drive( $job );
	}

	/**
	 * Cron: continue an unattended job.
	 */
	public static function continue_job() {
		$job = Spinix_Job::active();
		if ( $job && 'backup' === $job->data['type'] && ! empty( $job->data['opt']['scheduled'] ) ) {
			self::drive( $job );
		}
	}

	/**
	 * Run steps for ~40 seconds, then continue in a new cron request.
	 *
	 * @param Spinix_Job $job Job.
	 */
	private static function drive( $job ) {
		$until = microtime( true ) + 40;
		while ( microtime( true ) < $until ) {
			$s = $job->step();
			if ( 'done' === $s['status'] ) {
				return;
			}
			if ( 'paused' === $s['status'] ) {
				self::notify_failure( $s['error'] );
				$job->discard();
				return;
			}
		}
		wp_schedule_single_event( time() + 5, self::CONTINUE_HOOK );
		if ( function_exists( 'spawn_cron' ) ) {
			spawn_cron();
		}
	}

	/**
	 * After a scheduled backup: retention and notification.
	 *
	 * @param Spinix_Job $job Job.
	 */
	public static function on_complete( $job ) {
		if ( 'backup' !== $job->data['type'] || empty( $job->data['opt']['scheduled'] ) ) {
			return;
		}
		self::apply_retention();
		$s = self::settings();
		if ( 'always' === $s['notify'] && $s['email'] ) {
			wp_mail(
				$s['email'],
				/* translators: %s site */
				sprintf( __( '[%s] Automatic backup completed', 'spinix-migration' ), get_bloginfo( 'name' ) ),
				/* translators: 1: site 2: file */
				sprintf( __( "Your automatic backup of %1\$s completed successfully.\n\nBackup: %2\$s\n\n— Spinix Migration & Backup", 'spinix-migration' ), home_url(), $job->data['result']['summary'] )
			);
		}
	}

	/**
	 * Email about a failed scheduled backup.
	 *
	 * @param array $err Error.
	 */
	private static function notify_failure( $err ) {
		$s = self::settings();
		Spinix_Log::add( 'Scheduled backup failed: ' . $err['title'], 'error' );
		if ( 'never' === $s['notify'] || ! $s['email'] ) {
			return;
		}
		$body  = sprintf( /* translators: %s site */ __( "The automatic backup of %s failed.\n\n", 'spinix-migration' ), home_url() );
		$body .= $err['title'] . "\n" . $err['message'] . "\n\n" . __( 'How to fix:', 'spinix-migration' ) . "\n- " . implode( "\n- ", $err['fix'] ) . "\n\n" . __( 'Technical details:', 'spinix-migration' ) . "\n" . $err['details'] . "\n\n— Spinix Migration & Backup";
		wp_mail( $s['email'], sprintf( /* translators: %s site */ __( '[%s] Automatic backup FAILED', 'spinix-migration' ), get_bloginfo( 'name' ) ), $body );
	}

	/**
	 * Keep only the newest N automatic backups.
	 */
	public static function apply_retention() {
		$keep = (int) self::settings()['retention'];
		$auto = array();
		foreach ( Spinix_Storage::list_backups() as $b ) {
			if ( ! empty( $b['auto'] ) ) {
				$auto[] = $b;
			}
		}
		foreach ( array_slice( $auto, $keep ) as $b ) {
			@unlink( Spinix_Storage::base_dir() . '/' . $b['name'] ); // phpcs:ignore
			Spinix_Log::add( 'Retention: deleted old automatic backup ' . $b['name'] );
		}
	}
}
