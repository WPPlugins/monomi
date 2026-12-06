<?php
/**
 * Job runner: runs evidence collection in slices that fit the request's time and
 * memory, saving a cursor so the next slice (admin JS, WP-Cron or WP-CLI) continues.
 *
 * Jobs live in the option `monomi_jobs` (not autoloaded). A transient lock keeps two
 * requests from running the same job at once.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

use MT8\Monomi\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and runs jobs. What each step does is up to the caller's handler.
 */
class Job_Runner {

	const OPTION      = 'monomi_jobs';
	const LOCK_PREFIX = 'monomi_job_lock_';
	const LOCK_TTL    = 60;
	const CRON_HOOK   = 'monomi_run_job';

	const RUNNING  = 'running';
	const COMPLETE = 'complete';

	/**
	 * Default time per slice in seconds (never more than half of max_execution_time).
	 */
	const DEFAULT_BUDGET = 20;

	/**
	 * Share of the free memory (memory_limit minus the use at the slice's start) after which a slice stops.
	 */
	const MEMORY_SHARE = 0.6;

	/**
	 * Age after which a running job is finished without the rest of its evidence.
	 */
	const MAX_AGE = DAY_IN_SECONDS;

	/**
	 * Age after which a finished job is forgotten.
	 */
	const KEEP_FINISHED = HOUR_IN_SECONDS;

	/**
	 * All jobs keyed by id.
	 *
	 * @return array<string, array>
	 */
	public function all() {
		wp_cache_delete( self::OPTION, 'options' ); // Other requests change it while a slice runs.
		$jobs = get_option( self::OPTION, array() );
		return is_array( $jobs ) ? $jobs : array();
	}

	/**
	 * One job.
	 *
	 * @param string $id Job id.
	 * @return array|null
	 */
	public function get( $id ) {
		$jobs = $this->all();
		return isset( $jobs[ $id ] ) && is_array( $jobs[ $id ] ) ? $jobs[ $id ] : null;
	}

	/**
	 * Creates a job. An earlier job for the same slug is replaced.
	 *
	 * @param string   $slug  Plugin slug.
	 * @param string[] $steps Step names, run in order.
	 * @param array    $data  Data for the handler.
	 * @return array Job.
	 */
	public function create( $slug, array $steps, array $data = array() ) {
		$now = time();
		$job = array(
			'id'      => strtolower( wp_generate_password( 16, false, false ) ),
			'slug'    => (string) $slug,
			'steps'   => array_values( $steps ),
			'step'    => 0,
			'cursor'  => null,
			'status'  => self::RUNNING,
			'created' => $now,
			'updated' => $now,
			'slices'  => 0,
			'data'    => $data,
		);
		Store::change_option(
			self::OPTION,
			static function ( array $jobs ) use ( $job ) {
				foreach ( $jobs as $id => $other ) {
					if ( isset( $other['slug'] ) && $other['slug'] === $job['slug'] ) {
						unset( $jobs[ $id ] );
					}
				}
				$jobs[ $job['id'] ] = $job;
				return $jobs;
			}
		);
		return $job;
	}

	/**
	 * Saves a job.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public function save( array $job ) {
		$job['updated'] = time();
		Store::change_option(
			self::OPTION,
			static function ( array $jobs ) use ( $job ) {
				if ( ! isset( $jobs[ $job['id'] ] ) ) {
					return null; // Replaced or removed meanwhile.
				}
				$jobs[ $job['id'] ] = $job;
				return $jobs;
			}
		);
	}

	/**
	 * Deletes a job.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public function delete( $id ) {
		Store::change_option(
			self::OPTION,
			static function ( array $jobs ) use ( $id ) {
				unset( $jobs[ $id ] );
				return $jobs;
			}
		);
		wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
	}

	/**
	 * Running job of a slug, if any.
	 *
	 * @param string $slug Slug.
	 * @return array|null
	 */
	public function running_for( $slug ) {
		foreach ( $this->all() as $job ) {
			if ( isset( $job['slug'], $job['status'] ) && $job['slug'] === $slug && self::RUNNING === $job['status'] ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Runs one slice of a job.
	 *
	 * The handler is called as `$handler( array &$job, string $step, float $deadline ): bool`
	 * and returns true when the step is finished. It may keep its position in `$job['cursor']`
	 * (reset to null when a step finishes). A slice always calls the handler at least once.
	 *
	 * @param string   $id      Job id.
	 * @param callable $handler Step handler.
	 * @param float    $budget  Seconds for this slice; 0 runs to the end. Null uses budget().
	 * @return array|\WP_Error Job after the slice (status `running` or `complete`).
	 */
	public function run( $id, callable $handler, $budget = null ) {
		$job = $this->get( $id );
		if ( ! $job ) {
			return new \WP_Error( 'monomi_job_not_found', __( 'The job was not found. It may have finished or expired.', 'monomi' ), array( 'status' => 404 ) );
		}
		if ( self::RUNNING !== $job['status'] ) {
			return $job;
		}
		if ( ! $this->lock( $id ) ) {
			$job['locked'] = true;
			return $job;
		}

		self::start_slice();
		$budget   = null === $budget ? self::budget() : (float) $budget;
		$deadline = $budget > 0 ? microtime( true ) + $budget : 0.0;
		$calls    = 0;
		++$job['slices'];

		$total = count( $job['steps'] );
		try {
			while ( $job['step'] < $total ) {
				if ( $calls > 0 && ( ( $deadline > 0 && microtime( true ) >= $deadline ) || self::memory_exceeded() ) ) {
					break;
				}
				++$calls;
				$step = $job['steps'][ $job['step'] ];
				$done = (bool) call_user_func_array( $handler, array( &$job, $step, $deadline ) );
				if ( ! $done ) {
					$this->save( $job );
					break;
				}
				++$job['step'];
				$job['cursor'] = null;
				$this->save( $job );
			}
			if ( $job['step'] >= $total ) {
				$job['status'] = self::COMPLETE;
				$this->save( $job );
				wp_clear_scheduled_hook( self::CRON_HOOK, array( $id ) );
			}
		} finally {
			$this->unlock( $id );
		}
		return $job;
	}

	/**
	 * Schedules the next slice with WP-Cron (once per job).
	 *
	 * @param string $id    Job id.
	 * @param int    $delay Seconds from now.
	 * @return void
	 */
	public function schedule( $id, $delay = 0 ) {
		if ( ! wp_next_scheduled( self::CRON_HOOK, array( $id ) ) ) {
			wp_schedule_single_event( time() + max( 0, (int) $delay ), self::CRON_HOOK, array( $id ) );
		}
	}

	/**
	 * Running jobs older than MAX_AGE, and forgets finished jobs older than KEEP_FINISHED.
	 *
	 * @param int|null $now Current time.
	 * @return array[] Expired running jobs (still stored; the caller finishes them).
	 */
	public function expired( $now = null ) {
		$now     = null === $now ? time() : (int) $now;
		$expired = array();
		Store::change_option(
			self::OPTION,
			static function ( array $jobs ) use ( $now, &$expired ) {
				foreach ( $jobs as $id => $job ) {
					if ( ! is_array( $job ) || ! isset( $job['status'], $job['created'] ) ) {
						unset( $jobs[ $id ] );
						continue;
					}
					if ( self::RUNNING === $job['status'] && $now - (int) $job['created'] >= self::MAX_AGE ) {
						$expired[] = $job;
					} elseif ( self::RUNNING !== $job['status'] && $now - (int) $job['updated'] >= self::KEEP_FINISHED ) {
						unset( $jobs[ $id ] );
					}
				}
				return $jobs;
			}
		);
		return $expired;
	}

	/**
	 * Seconds per slice: 20, never more than half of max_execution_time. Filterable with `monomi_job_time_budget`.
	 *
	 * @return float
	 */
	public static function budget() {
		$budget = (float) self::DEFAULT_BUDGET;
		$max    = (int) ini_get( 'max_execution_time' );
		if ( $max > 0 ) {
			$budget = min( $budget, $max / 2 );
		}
		/**
		 * Filters the seconds one job slice may use.
		 *
		 * @param float $budget Seconds.
		 */
		return max( 0.001, (float) apply_filters( 'monomi_job_time_budget', $budget ) );
	}

	/**
	 * Memory in use when the current slice started (bytes).
	 *
	 * @var int
	 */
	private static $baseline = 0;

	/**
	 * Notes the memory in use at the start of a slice.
	 *
	 * @return void
	 */
	public static function start_slice() {
		self::$baseline = memory_get_usage( true );
		self::$started  = microtime( true );
	}

	/**
	 * When the current slice started (microtime).
	 *
	 * @var float
	 */
	private static $started = 0.0;

	/**
	 * Seconds since the current slice started.
	 *
	 * @return float
	 */
	public static function slice_elapsed() {
		return self::$started > 0 ? microtime( true ) - self::$started : 0.0;
	}

	/**
	 * Whether the slice used MEMORY_SHARE of the memory that was free when it started.
	 *
	 * @return bool
	 */
	public static function memory_exceeded() {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return false;
		}
		$base = min( self::$baseline, $limit );
		return memory_get_usage( true ) >= $base + ( $limit - $base ) * self::MEMORY_SHARE;
	}

	/**
	 * Takes the job's lock.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	private function lock( $id ) {
		$key = self::LOCK_PREFIX . $id;
		if ( get_transient( $key ) ) {
			return false;
		}
		return set_transient( $key, 1, self::LOCK_TTL );
	}

	/**
	 * Releases the job's lock.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	private function unlock( $id ) {
		delete_transient( self::LOCK_PREFIX . $id );
	}
}
