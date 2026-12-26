<?php
/**
 * Base class for resumable, step-driven jobs.
 *
 * State lives in a JSON file (not the database) so a restore can keep going
 * while the database is being replaced. Every request does a few seconds of work
 * and saves its position; if anything goes wrong, the job pauses with a
 * plain-English error and can be resumed with "Try again".
 *
 * @package Spinix_Migration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class Spinix_Job {

	/** @var array */
	public $data;
	/** @var bool */
	private $in_step = false;
	/** @var string */
	private static $current_file = '';

	/** @return string Job type. */
	abstract public static function type();

	/** @return array stage key => [label, weight] */
	abstract protected function stage_defs();

	/**
	 * Do work until the deadline.
	 *
	 * @param float $deadline Deadline.
	 */
	abstract protected function run( $deadline );

	/** @return bool */
	public function cancellable() {
		return true;
	}

	/**
	 * Called when a job is cancelled or discarded.
	 */
	protected function cleanup_on_cancel() {
		$this->remove_work_files();
	}

	/**
	 * Job class for a type.
	 *
	 * @param string $type Type.
	 * @return string
	 */
	public static function class_for( $type ) {
		$map = array(
			'backup'   => 'Spinix_Backup_Job',
			'restore'  => 'Spinix_Restore_Job',
			'rollback' => 'Spinix_Rollback_Job',
			'export'   => 'Spinix_Export_Job',
			'verify'   => 'Spinix_Verify_Job',
			'repair'   => 'Spinix_Repair_Job',
		);
		$class = isset( $map[ $type ] ) ? $map[ $type ] : '';
		/**
		 * Job class for a job type (add-ons register their own job types).
		 */
		$class = (string) apply_filters( 'spinix_job_class', $class, $type );
		return ( $class && class_exists( $class ) && is_subclass_of( $class, 'Spinix_Job' ) ) ? $class : '';
	}

	/**
	 * Start a new job.
	 *
	 * @param array $opt   Options.
	 * @param bool  $force Discard a stale active job.
	 * @return static
	 * @throws Spinix_Error When another job is running.
	 */
	public static function start( $opt, $force = false ) {
		Spinix_Storage::ensure();
		$active = self::active();
		if ( $active ) {
			if ( $force && 'restore' !== $active->data['type'] ) {
				$active->discard();
			} else {
				throw Spinix_Error::make( 'job_locked', array( 'job' => esc_html( $active->label() ) ) );
			}
		}
		$job       = new static();
		$job->data = array( 'opt' => $opt );
		$id        = gmdate( 'YmdHis' ) . '-' . substr( Spinix_Env::token( 4 ), 0, 6 );
		$stages    = array();
		foreach ( $job->stage_defs() as $k => $def ) {
			$stages[ $k ] = array(
				'label'    => $def[0],
				'weight'   => $def[1],
				'progress' => 0,
				'status'   => 'pending',
			);
		}
		$job->data = array(
			'id'        => $id,
			'type'      => static::type(),
			'status'    => 'running',
			'stage'     => key( $stages ),
			'stages'    => $stages,
			'message'   => '',
			'created'   => time(),
			'updated'   => time(),
			'token'     => Spinix_Env::token( 24 ),
			'user'      => get_current_user_id(),
			'opt'       => $opt,
			'error'     => null,
			'warnings'  => array(),
			'result'    => null,
			'state'     => array(),
			'started'   => microtime( true ),
		);
		Spinix_Env::mkdir( $job->dir() );
		$job->init();
		$job->save();
		Spinix_Env::put(
			Spinix_Storage::jobs_dir() . '/active.json',
			wp_json_encode(
				array(
					'id'   => $id,
					'type' => static::type(),
				)
			)
		);
		Spinix_Log::add( 'Started ' . static::type() . ' job', 'info', $id );
		return $job;
	}

	/**
	 * Job-specific initialization.
	 */
	protected function init() {
	}

	/**
	 * Load a job by id.
	 *
	 * @param string $id Id.
	 * @return Spinix_Job|null
	 */
	public static function load( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[0-9]{14}-[a-f0-9]{6}$/', $id ) ) {
			return null;
		}
		$file = Spinix_Storage::jobs_dir() . '/' . $id . '/job.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$data = Spinix_Env::read_json( $file );
		if ( ! is_array( $data ) || empty( $data['type'] ) ) {
			return null;
		}
		$class = self::class_for( $data['type'] );
		if ( ! $class ) {
			return null;
		}
		$job       = new $class();
		$job->data = $data;
		return $job;
	}

	/**
	 * The currently active job, if any.
	 *
	 * @return Spinix_Job|null
	 */
	public static function active() {
		$file = Spinix_Storage::jobs_dir() . '/active.json';
		if ( ! is_file( $file ) ) {
			return null;
		}
		$a = Spinix_Env::read_json( $file );
		if ( ! is_array( $a ) || empty( $a['id'] ) ) {
			return null;
		}
		$job = self::load( $a['id'] );
		if ( ! $job || in_array( $job->data['status'], array( 'done', 'cancelled', 'failed' ), true ) ) {
			@unlink( $file ); // phpcs:ignore
			return null;
		}
		return $job;
	}

	/** @return string */
	public function dir() {
		return Spinix_Storage::jobs_dir() . '/' . $this->data['id'];
	}

	/** @return string */
	public function label() {
		$labels = array(
			'backup'   => __( 'Backup', 'spinix-migration' ),
			'restore'  => __( 'Restore', 'spinix-migration' ),
			'rollback' => __( 'Undo restore', 'spinix-migration' ),
			'export'   => __( 'Export', 'spinix-migration' ),
			'verify'   => __( 'Verify backup', 'spinix-migration' ),
			'repair'   => __( 'Repair backup', 'spinix-migration' ),
		);
		$label  = isset( $labels[ $this->data['type'] ] ) ? $labels[ $this->data['type'] ] : $this->data['type'];
		/**
		 * Human label of a job type (add-on job types).
		 */
		return (string) apply_filters( 'spinix_job_label', $label, $this->data['type'] );
	}

	/**
	 * Persist state.
	 */
	public function save() {
		$this->data['updated'] = time();
		Spinix_Env::put( $this->dir() . '/job.json', wp_json_encode( $this->data ) );
	}

	/**
	 * Check a token (used by restore steps that run while the user is logged out).
	 *
	 * @param string $token Token.
	 * @return bool
	 */
	public function check_token( $token ) {
		return is_string( $token ) && '' !== $token && hash_equals( $this->data['token'], $token );
	}

	/**
	 * Run one step (one HTTP request worth of work).
	 *
	 * @param float|null $seconds Optional budget override.
	 * @return array Status.
	 */
	public function step( $seconds = null ) {
		if ( 'running' !== $this->data['status'] && 'paused' !== $this->data['status'] ) {
			return $this->status();
		}
		Spinix_Env::prepare_request();
		$deadline = Spinix_Env::deadline( $seconds );
		$this->data['status'] = 'running';
		$this->data['error']  = null;
		$this->in_step        = true;
		self::$current_file   = $this->dir() . '/job.json';
		register_shutdown_function( array( $this, 'on_shutdown' ) );
		try {
			/**
			 * Before a job does work in this request.
			 */
			do_action( 'spinix_job_before_step', $this );
			$this->run( $deadline );
		} catch ( Throwable $e ) {
			$this->pause_with( Spinix_Error::describe( $e ) );
			if ( ! $e instanceof Spinix_Error ) {
				Spinix_Log::add( get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine(), 'error', $this->data['id'] );
			}
		}
		$this->in_step = false;
		$this->recalc();
		$this->save();
		return $this->status();
	}

	/**
	 * Capture fatal errors (memory, timeouts) so the user sees them in plain English.
	 */
	public function on_shutdown() {
		if ( ! $this->in_step ) {
			return;
		}
		$err = error_get_last();
		if ( ! $err || ! in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
			return;
		}
		$e = Spinix_Error::from_php_message( $err['message'], $err['file'], $err['line'] );
		// Reload from disk: in-memory state may be ahead of what was written.
		$file = $this->dir() . '/job.json';
		$data = is_file( $file ) ? Spinix_Env::read_json( $file ) : null;
		if ( is_array( $data ) ) {
			$this->data = $data;
		}
		$this->pause_with( $e->to_array() );
		try {
			$this->save();
		} catch ( Throwable $t ) { // phpcs:ignore
			// Nothing else we can do.
		}
	}

	/**
	 * Pause the job with an error the user can fix and retry.
	 *
	 * @param array $err Error array.
	 */
	protected function pause_with( $err ) {
		$this->data['status'] = 'paused';
		$this->data['error']  = $err;
		Spinix_Log::add( 'Paused: ' . $err['title'] . ' — ' . $err['message'] . ( $err['details'] ? ' | ' . $err['details'] : '' ), 'error', $this->data['id'] );
	}

	/**
	 * Move to a stage.
	 *
	 * @param string $stage Stage key.
	 * @param string $msg   Message.
	 */
	protected function stage( $stage, $msg = '' ) {
		$cur = $this->data['stage'];
		if ( $cur !== $stage && isset( $this->data['stages'][ $cur ] ) && 'active' === $this->data['stages'][ $cur ]['status'] ) {
			$this->data['stages'][ $cur ]['status']   = 'done';
			$this->data['stages'][ $cur ]['progress'] = 100;
		}
		$this->data['stage'] = $stage;
		if ( isset( $this->data['stages'][ $stage ] ) && 'pending' === $this->data['stages'][ $stage ]['status'] ) {
			$this->data['stages'][ $stage ]['status'] = 'active';
		}
		if ( $msg ) {
			$this->data['message'] = $msg;
		}
	}

	/**
	 * Update stage progress.
	 *
	 * @param float  $fraction 0..1.
	 * @param string $msg      Message.
	 */
	protected function progress( $fraction, $msg = '' ) {
		$s = $this->data['stage'];
		if ( isset( $this->data['stages'][ $s ] ) ) {
			$this->data['stages'][ $s ]['progress'] = (int) floor( max( 0, min( 1, $fraction ) ) * 100 );
			$this->data['stages'][ $s ]['status']   = 'active';
		}
		if ( $msg ) {
			$this->data['message'] = $msg;
		}
	}

	/**
	 * Mark a stage as skipped.
	 *
	 * @param string $stage Stage.
	 */
	protected function skip_stage( $stage ) {
		if ( isset( $this->data['stages'][ $stage ] ) ) {
			$this->data['stages'][ $stage ]['status']   = 'skipped';
			$this->data['stages'][ $stage ]['progress'] = 100;
		}
	}

	/**
	 * Overall progress.
	 */
	protected function recalc() {
		$total = 0;
		$done  = 0;
		foreach ( $this->data['stages'] as $s ) {
			$total += $s['weight'];
			$done  += $s['weight'] * $s['progress'] / 100;
		}
		$this->data['percent'] = $total > 0 ? round( 100 * $done / $total, 1 ) : 0;
		if ( 'done' === $this->data['status'] ) {
			$this->data['percent'] = 100;
		}
	}

	/**
	 * Add a warning shown at the end.
	 *
	 * @param string $w Warning.
	 */
	protected function warn( $w ) {
		if ( count( $this->data['warnings'] ) < 200 ) {
			$this->data['warnings'][] = $w;
		}
		Spinix_Log::add( $w, 'warning', $this->data['id'] );
	}

	/**
	 * Finish successfully.
	 *
	 * @param array $result Result info.
	 */
	protected function complete( $result ) {
		foreach ( $this->data['stages'] as $k => $s ) {
			if ( 'skipped' !== $s['status'] ) {
				$this->data['stages'][ $k ]['status']   = 'done';
				$this->data['stages'][ $k ]['progress'] = 100;
			}
		}
		$this->data['status']   = 'done';
		$this->data['result']   = $result;
		$this->data['duration'] = round( microtime( true ) - $this->data['started'], 1 );
		$this->data['message']  = '';
		$this->release();
		Spinix_Log::add( 'Completed in ' . $this->data['duration'] . 's', 'info', $this->data['id'] );
		Spinix_Log::history_add(
			array(
				'type'     => $this->data['type'],
				'status'   => 'done',
				'duration' => $this->data['duration'],
				'summary'  => isset( $result['summary'] ) ? $result['summary'] : '',
				'warnings' => count( $this->data['warnings'] ),
			)
		);
		do_action( 'spinix_job_complete', $this );
	}

	/**
	 * Cancel (user request).
	 *
	 * @return array Status.
	 */
	public function cancel() {
		if ( ! $this->cancellable() ) {
			return $this->status();
		}
		$this->cleanup_on_cancel();
		$this->data['status'] = 'cancelled';
		$this->save();
		$this->release();
		Spinix_Log::add( 'Cancelled by user', 'info', $this->data['id'] );
		Spinix_Log::history_add(
			array(
				'type'   => $this->data['type'],
				'status' => 'cancelled',
			)
		);
		return $this->status();
	}

	/**
	 * Discard an abandoned job.
	 */
	public function discard() {
		$this->cleanup_on_cancel();
		$this->data['status'] = 'cancelled';
		$this->save();
		$this->release();
	}

	/**
	 * Release the active lock.
	 */
	protected function release() {
		$file = Spinix_Storage::jobs_dir() . '/active.json';
		if ( is_file( $file ) ) {
			$a = Spinix_Env::read_json( $file );
			if ( is_array( $a ) && isset( $a['id'] ) && $a['id'] === $this->data['id'] ) {
				@unlink( $file ); // phpcs:ignore
			}
		}
	}

	/**
	 * Remove the job's working files (keeps job.json).
	 */
	protected function remove_work_files() {
		$dir = $this->dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $f ) {
			if ( '.' === $f || '..' === $f || 'job.json' === $f ) {
				continue;
			}
			Spinix_Env::rrmdir( $dir . '/' . $f );
		}
	}

	/**
	 * Status for the browser.
	 *
	 * @return array
	 */
	public function status() {
		$this->recalc();
		$stages = array();
		foreach ( $this->data['stages'] as $k => $s ) {
			$stages[] = array(
				'key'      => $k,
				'label'    => $s['label'],
				'progress' => $s['progress'],
				'status'   => $s['status'],
			);
		}
		return array(
			'id'          => $this->data['id'],
			'type'        => $this->data['type'],
			'status'      => $this->data['status'],
			'stage'       => $this->data['stage'],
			'stages'      => $stages,
			'percent'     => $this->data['percent'],
			'message'     => $this->data['message'],
			'error'       => $this->data['error'],
			'warnings'    => $this->data['warnings'],
			'result'      => $this->data['result'],
			'cancellable' => $this->cancellable(),
			'elapsed'     => round( microtime( true ) - $this->data['started'] ),
		);
	}

	/**
	 * Delete finished job folders older than a day.
	 */
	public static function gc() {
		$dir = Spinix_Storage::jobs_dir();
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$active = self::active();
		foreach ( (array) glob( $dir . '/*', GLOB_ONLYDIR ) as $d ) {
			$id = basename( $d );
			if ( $active && $active->data['id'] === $id ) {
				continue;
			}
			$f = $d . '/job.json';
			if ( ! is_file( $f ) || filemtime( $f ) < time() - DAY_IN_SECONDS ) {
				$job = self::load( $id );
				if ( $job && in_array( $job->data['status'], array( 'running', 'paused' ), true ) ) {
					if ( 'restore' === $job->data['type'] || 'rollback' === $job->data['type'] ) {
						continue; // Never auto-delete an unfinished restore.
					}
					$job->discard();
				}
				Spinix_Env::rrmdir( $d );
			}
		}
		// Exports older than 2 days.
		foreach ( (array) glob( Spinix_Storage::exports_dir() . '/*' ) as $f ) {
			$b = basename( $f );
			if ( in_array( $b, array( 'index.php', 'index.html', '.htaccess', 'web.config' ), true ) ) {
				continue;
			}
			if ( is_file( $f ) && filemtime( $f ) < time() - 2 * DAY_IN_SECONDS ) {
				@unlink( $f ); // phpcs:ignore
			}
		}
	}
}
