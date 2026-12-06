<?php
/**
 * Analyzer: orchestrates Collector → RuleScorer (+ evidence jobs, AiAnalyzer) → ScoreComposer → Store.
 *
 * Shared by the REST controller, WP-CLI, Abilities and WP-Cron.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

use MT8\Monomi\Evidence\Code_Differ;
use MT8\Monomi\Evidence\Core_Hooks;
use MT8\Monomi\Evidence\Forum_Monitor;
use MT8\Monomi\Evidence\Job_Runner;
use MT8\Monomi\Evidence\Remote_Fetcher;
use MT8\Monomi\Evidence\Template_Checker;
use MT8\Monomi\Evidence\Usage_Scanner;

defined( 'ABSPATH' ) || exit;

/**
 * Runs analyses.
 */
class Analyzer {

	/**
	 * Collector.
	 *
	 * @var Collector
	 */
	private $collector;

	/**
	 * Rule scorer.
	 *
	 * @var Rule_Scorer
	 */
	private $rules;

	/**
	 * AI analyzer.
	 *
	 * @var Ai_Analyzer
	 */
	private $ai;

	/**
	 * Composer.
	 *
	 * @var Score_Composer
	 */
	private $composer;

	/**
	 * Store.
	 *
	 * @var Store
	 */
	private $store;

	/**
	 * Template checker.
	 *
	 * @var Template_Checker
	 */
	private $templates;

	/**
	 * Job runner.
	 *
	 * @var Job_Runner
	 */
	private $jobs;

	/**
	 * Code differ.
	 *
	 * @var Code_Differ
	 */
	private $differ;

	/**
	 * Forum monitor.
	 *
	 * @var Forum_Monitor
	 */
	private $forum;

	/**
	 * Job steps of the code diff (evidence kind `code`).
	 */
	const CODE_STEPS = array( 'code.fetch', 'code.diff', 'code.usage' );

	/**
	 * Most diff items and usages kept in a stored result.
	 */
	const CODE_ITEMS_KEPT = 100;

	/**
	 * Most forum topic titles sent to AI.
	 */
	const FORUM_TITLES_FOR_AI = 15;

	/**
	 * Constructor.
	 *
	 * @param Collector          $collector Collector.
	 * @param Rule_Scorer        $rules     Rule scorer.
	 * @param Ai_Analyzer        $ai        AI analyzer.
	 * @param Score_Composer     $composer  Composer.
	 * @param Store              $store     Store.
	 * @param Template_Checker   $templates Template checker.
	 * @param Job_Runner         $jobs      Job runner.
	 * @param Code_Differ|null   $differ    Code differ.
	 * @param Forum_Monitor|null $forum     Forum monitor.
	 */
	public function __construct( Collector $collector, Rule_Scorer $rules, Ai_Analyzer $ai, Score_Composer $composer, Store $store, Template_Checker $templates, Job_Runner $jobs, $differ = null, $forum = null ) {
		$this->collector = $collector;
		$this->rules     = $rules;
		$this->ai        = $ai;
		$this->composer  = $composer;
		$this->store     = $store;
		$this->templates = $templates;
		$this->jobs      = $jobs;
		$this->differ    = $differ instanceof Code_Differ ? $differ : new Code_Differ( new Remote_Fetcher() );
		$this->forum     = $forum instanceof Forum_Monitor ? $forum : new Forum_Monitor( new Remote_Fetcher() );
	}

	/**
	 * Store.
	 *
	 * @return Store
	 */
	public function store() {
		return $this->store;
	}

	/**
	 * Whether AI analysis is available on this site.
	 *
	 * @return bool
	 */
	public function ai_available() {
		return $this->ai->is_available();
	}

	/**
	 * Pending updates with their stored result (if still valid for the same versions).
	 * Makes no external requests.
	 *
	 * @return array[] Sorted by score (desc); unanalyzed items last.
	 */
	public function list_scores() {
		$pending = $this->collector->pending_updates();
		$this->store->prune( array_keys( $pending ) );
		$env  = $this->collector->environment( true );
		$rows = array();
		foreach ( $pending as $slug => $item ) {
			$result = $this->store->get( $slug );
			$stale  = false;
			if ( $result && ( $result['from_version'] !== $item['current_version'] || $result['to_version'] !== $item['new_version'] ) ) {
				$result = null;
			} elseif ( $result && $result['env_hash'] !== $env['hash'] ) {
				$stale = true;
			}
			$rows[] = array(
				'slug'            => $slug,
				'file'            => $item['file'],
				'name'            => $item['name'],
				'current_version' => $item['current_version'],
				'new_version'     => $item['new_version'],
				'result'          => $result,
				'stale'           => $stale,
				'job'             => null,
			);
			if ( $result && self::is_partial( $result ) ) {
				$job = $this->jobs->running_for( $slug );
				if ( $job ) {
					$status = $this->job_status( $job );
					unset( $status['result'] );
					$rows[ count( $rows ) - 1 ]['job'] = $status;
				}
			}
		}
		usort(
			$rows,
			static function ( $a, $b ) {
				$sa  = $a['result'] ? ( 'blocker' === $a['result']['level'] ? 101 : $a['result']['score'] ) : -1;
				$sb  = $b['result'] ? ( 'blocker' === $b['result']['level'] ? 101 : $b['result']['score'] ) : -1;
				$cmp = $sb <=> $sa;
				return 0 !== $cmp ? $cmp : strcmp( $a['slug'], $b['slug'] );
			}
		);
		return $rows;
	}

	/**
	 * Analyzes one pending update.
	 *
	 * Without evidence the analysis runs at once. With evidence, the rule score is stored first
	 * as a partial result, then a job collects the evidence, calls AI once and stores the
	 * complete result. The first slice of the job runs in this request unless `run` is false.
	 *
	 * @param string $slug Slug.
	 * @param array  $args {
	 *     Options.
	 *
	 *     @type bool     $use_ai Whether to call AI (default true).
	 *     @type bool     $force  Re-run even when a cached result exists (default false).
	 *     @type bool     $deep   Collect evidence (default true).
	 *     @type string[] $skip   Evidence kinds not to collect (templates, code, forum).
	 *     @type bool     $auto   Started by the automatic analysis (WP-Cron).
	 *     @type bool     $run    Run the job's first slice now (default true).
	 * }
	 * @return array|\WP_Error Stored result. While evidence is still being collected, `status`
	 *                         is `partial` and `job` holds the job's state.
	 */
	public function analyze( $slug, array $args = array() ) {
		$args    = array_merge(
			array(
				'use_ai' => true,
				'force'  => false,
				'deep'   => true,
				'skip'   => array(),
				'auto'   => false,
				'run'    => true,
			),
			$args
		);
		$pending = $this->collector->pending_updates();
		if ( ! isset( $pending[ $slug ] ) ) {
			return new \WP_Error( 'monomi_no_update', __( 'No pending update for this plugin.', 'monomi' ), array( 'status' => 404 ) );
		}
		$item     = $pending[ $slug ];
		$settings = $this->store->settings();
		$env      = $this->collector->environment( ! empty( $settings['send_active_plugins'] ) );
		$key      = Store::cache_key( $slug, $item['current_version'], $item['new_version'], $env['hash'] );
		$kinds    = $this->evidence_kinds( $args, $settings );

		$ai_available = $args['use_ai'] && $this->ai->is_available();

		if ( ! $args['force'] ) {
			$cached = $this->store->get_cached( $slug, $key );
			if ( $cached && self::is_partial( $cached ) ) {
				$job = $this->jobs->running_for( $slug );
				if ( $job ) {
					return $this->with_job( $args['run'] ? $this->run_job( $job['id'] ) : $job );
				}
			} elseif ( $cached && $this->covers( $cached, $kinds ) && $this->overrides_unchanged( $cached, $item ) && $this->consumers_unchanged( $cached, $item ) && ( Score_Composer::AI_OK === $cached['ai_status'] || ! $ai_available ) ) {
				// Reuse unless AI can now add something the cached result does not have. The forum
				// ages, so it is read again every 6 hours and the rules re-scored (no AI call).
				$cached           = $this->refresh_forum( $slug, $cached );
				$cached['cached'] = true;
				return $cached;
			}
		}

		$ctx  = $this->collector->context( $item, $env );
		$rule = $this->rules->score( $ctx );

		if ( ! $kinds ) {
			if ( ! $args['use_ai'] ) {
				$ai        = null;
				$ai_status = Score_Composer::AI_SKIPPED;
			} elseif ( ! $ai_available ) {
				$ai        = null;
				$ai_status = Score_Composer::AI_NOT_CONFIGURED;
			} else {
				$ai        = $this->ai->analyze( $ctx, $env, determine_locale() );
				$ai_status = is_wp_error( $ai ) ? Score_Composer::AI_ERROR : Score_Composer::AI_OK;
			}
			$result = $this->build_result( $slug, $item, $env, $key, $ctx, $this->composer->compose( $rule, $ai, $ai_status ), array(), 'complete' );
			$this->store->put( $slug, $result );
			$result['cached'] = false;
			return $result;
		}

		// Store the rule score now, collect evidence in a job.
		$evidence = array();
		foreach ( $kinds as $kind ) {
			$evidence[ $kind ] = array( 'status' => 'pending' );
		}
		$partial = $this->build_result( $slug, $item, $env, $key, $ctx, $this->composer->compose( $rule, null, Score_Composer::AI_PENDING ), $evidence, 'partial' );

		$steps = array();
		foreach ( $kinds as $kind ) {
			$steps = array_merge( $steps, 'code' === $kind ? self::CODE_STEPS : array( $kind ) );
		}
		$previous = $this->jobs->running_for( $slug );
		if ( $previous ) {
			$this->discard_job_files( $previous );
		}
		$job               = $this->jobs->create(
			$slug,
			array_merge( $steps, array( 'ai', 'compose' ) ),
			array(
				'item'       => array_diff_key( $item, array( 'update' => true ) ),
				'plugin_dir' => self::plugin_dir( $item['file'] ),
				'env'        => $env,
				'key'        => $key,
				'ctx'        => $ctx,
				'use_ai'     => (bool) $args['use_ai'],
				'auto'       => (bool) $args['auto'],
				'evidence'   => $evidence,
				'ai'         => null,
			)
		);
		$partial['job_id'] = $job['id'];
		$this->store->put( $slug, $partial );

		return $this->with_job( $args['run'] ? $this->run_job( $job['id'] ) : $job );
	}

	/**
	 * Runs one slice of a job; schedules the next slice with WP-Cron if it is not finished.
	 *
	 * @param string     $id     Job id.
	 * @param float|null $budget Seconds (0 = to the end, null = default).
	 * @return array|\WP_Error Job.
	 */
	public function run_job( $id, $budget = null ) {
		$job = $this->jobs->run( $id, array( $this, 'run_step' ), $budget );
		if ( is_array( $job ) && Job_Runner::RUNNING === $job['status'] && empty( $job['locked'] ) ) {
			// Admin screens drive the job with REST; WP-Cron continues it if nobody does.
			$this->jobs->schedule( $id, ! empty( $job['data']['auto'] ) ? 0 : MINUTE_IN_SECONDS );
		}
		return $job;
	}

	/**
	 * Runs a job to the end (WP-CLI).
	 *
	 * @param string $id Job id.
	 * @return array|\WP_Error Job.
	 */
	public function finish_job( $id ) {
		$job = null;
		for ( $i = 0; $i < 1000; $i++ ) {
			$job = $this->jobs->run( $id, array( $this, 'run_step' ), 0 );
			if ( ! is_array( $job ) || Job_Runner::RUNNING !== $job['status'] ) {
				break;
			}
			if ( ! empty( $job['locked'] ) ) {
				sleep( 1 ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- waiting for another request's slice (CLI only).
			}
		}
		return $job;
	}

	/**
	 * Public view of a job (REST, Abilities): the stored result is included once complete.
	 *
	 * @param array $job Job.
	 * @return array
	 */
	public function job_status( array $job ) {
		$status = array(
			'id'      => $job['id'],
			'slug'    => $job['slug'],
			'status'  => $job['status'],
			'step'    => isset( $job['steps'][ $job['step'] ] ) ? $job['steps'][ $job['step'] ] : null,
			'steps'   => $job['steps'],
			'done'    => (int) $job['step'],
			'slices'  => (int) $job['slices'],
			'created' => (int) $job['created'],
			'updated' => (int) $job['updated'],
		);
		if ( Job_Runner::COMPLETE === $job['status'] ) {
			$status['result'] = $this->store->get( $job['slug'] );
		}
		return $status;
	}

	/**
	 * Job runner.
	 *
	 * @return Job_Runner
	 */
	public function jobs() {
		return $this->jobs;
	}

	/**
	 * Step handler for Job_Runner::run().
	 *
	 * @param array  $job      Job (updated in place).
	 * @param string $step     Step name.
	 * @param float  $deadline microtime(true) deadline (0 = none).
	 * @return bool Whether the step finished.
	 */
	public function run_step( array &$job, $step, $deadline ) {
		$data = &$job['data'];
		switch ( $step ) {
			case 'templates':
				try {
					return $this->step_templates( $job, $deadline );
				} catch ( \Throwable $e ) {
					$data['evidence']['templates'] = self::evidence_error( 'error', $e->getMessage() );
					return true;
				}
			case 'code.fetch':
			case 'code.diff':
			case 'code.usage':
				if ( 'code.fetch' === $step && self::defer( $deadline ) ) {
					return false;
				}
				$started = microtime( true );
				$before  = memory_get_usage();
				if ( function_exists( 'memory_reset_peak_usage' ) ) {
					memory_reset_peak_usage(); // PHP 8.2+: measure this step only.
				}
				try {
					$done = $this->step_code( $job, $step, $deadline );
				} catch ( \Throwable $e ) {
					$this->fail_code( $job, 'error', $e->getMessage() );
					$done = true;
				}
				if ( isset( $job['data']['code_stats'] ) ) {
					$stats             = &$job['data']['code_stats'];
					$stats['seconds'] += microtime( true ) - $started;
					$stats['memory']   = max( $stats['memory'], memory_get_peak_usage() - $before );
					$stats['peak']     = max( isset( $stats['peak'] ) ? $stats['peak'] : 0, memory_get_peak_usage( true ) );
					if ( $done && 'code.usage' === $step && isset( $job['data']['evidence']['code']['status'] ) && 'complete' === $job['data']['evidence']['code']['status'] ) {
						$job['data']['evidence']['code']['seconds']     = round( $stats['seconds'], 2 );
						$job['data']['evidence']['code']['step_memory'] = (int) $stats['memory'];
						$job['data']['evidence']['code']['peak_memory'] = (int) $stats['peak'];
					}
					unset( $stats );
				}
				return $done;
			case 'forum':
				if ( self::defer( $deadline ) ) {
					return false;
				}
				try {
					$data['evidence']['forum'] = $this->collect_forum( $data['item'], $data['ctx'] );
				} catch ( \Throwable $e ) {
					$data['evidence']['forum'] = self::evidence_error( 'error', $e->getMessage() );
				}
				return true;
			case 'ai':
				if ( self::defer( $deadline ) ) {
					return false;
				}
				$settings = $this->store->settings();
				if ( empty( $data['use_ai'] ) ) {
					$data['ai'] = array( 'status' => Score_Composer::AI_SKIPPED );
				} elseif ( ! $this->ai->is_available() ) {
					$data['ai'] = array( 'status' => Score_Composer::AI_NOT_CONFIGURED );
				} else {
					$result     = $this->ai->analyze( $data['ctx'], $data['env'], determine_locale(), self::evidence_for_ai( $data['evidence'], $settings ) );
					$data['ai'] = is_wp_error( $result )
						? self::ai_error_state( $result )
						: array(
							'status' => Score_Composer::AI_OK,
							'result' => $result,
						);
				}
				return true;
			case 'compose':
				$this->compose_job( $job );
				return true;
		}
		// Unknown step (e.g. a kind added by a later version): skip it.
		return true;
	}

	/**
	 * Whether a long network step (zip download, AI) should wait for the next slice: it
	 * cannot stop at the deadline, so it only starts at the beginning of a slice.
	 *
	 * @param float $deadline Deadline (0 = none).
	 * @return bool
	 */
	private static function defer( $deadline ) {
		return $deadline > 0 && Job_Runner::slice_elapsed() > 1.0;
	}

	/**
	 * Collects the forum evidence. Plugins not on wordpress.org have no forum there.
	 *
	 * @param array $item    Pending update.
	 * @param array $ctx     Update context.
	 * @param bool  $refresh Read the feed again when the cached copy is older than its retry time.
	 * @return array Evidence.
	 */
	private function collect_forum( array $item, array $ctx, $refresh = false ) {
		if ( empty( $ctx['info_available'] ) ) {
			return self::evidence_error( 'skipped', __( 'The plugin is not on WordPress.org, so it has no forum there.', 'monomi' ) );
		}
		$latest = isset( $ctx['latest_version'] ) ? (string) $ctx['latest_version'] : '';
		return $this->forum->collect(
			array(
				'slug'        => $item['slug'],
				'new_version' => $item['new_version'],
				// "Last updated" is the release of the latest version only.
				'released_at' => '' !== $latest && $latest === $item['new_version'] && ! empty( $ctx['last_updated'] ) ? (int) $ctx['last_updated'] : null,
				'components'  => Forum_Monitor::components( $item['slug'] ),
				'threads'     => isset( $ctx['support_threads'] ) ? $ctx['support_threads'] : null,
				'resolved'    => isset( $ctx['support_resolved'] ) ? $ctx['support_resolved'] : null,
				'refresh'     => $refresh,
			)
		);
	}

	/**
	 * Reads the forum again when the stored evidence is older than the feed cache (6 hours) and
	 * re-scores the rules with it. AI is not called: its stored adjustment is kept.
	 * The result is replaced without a history entry.
	 *
	 * @param string     $slug   Slug.
	 * @param array|null $result Stored result (null: read it).
	 * @param bool       $force  Read even when the stored evidence is fresh (the feed cache still applies).
	 * @return array|null Result (unchanged when nothing was done).
	 */
	public function refresh_forum( $slug, $result = null, $force = false ) {
		$result = null === $result ? $this->store->get( $slug ) : $result;
		if ( ! is_array( $result ) || self::is_partial( $result ) || ! isset( $result['evidence']['forum']['status'] ) || 'skipped' === $result['evidence']['forum']['status'] ) {
			return $result;
		}
		$settings = $this->store->settings();
		if ( empty( $settings['check_forum'] ) ) {
			return $result;
		}
		$checked = isset( $result['evidence']['forum']['checked_at'] ) ? (int) $result['evidence']['forum']['checked_at'] : 0;
		if ( ! $force && time() - $checked < Forum_Monitor::FEED_TTL ) {
			return $result;
		}
		$pending = $this->collector->pending_updates();
		if ( ! isset( $pending[ $slug ] ) ) {
			return $result;
		}
		$item = $pending[ $slug ];
		$env  = $this->collector->environment( ! empty( $settings['send_active_plugins'] ) );
		if ( $result['from_version'] !== $item['current_version'] || $result['to_version'] !== $item['new_version'] || $result['env_hash'] !== $env['hash'] ) {
			return $result; // Stale: needs a new analysis, not a refresh.
		}
		$ctx      = $this->collector->context( $item, $env );
		$evidence = $result['evidence'];

		$evidence['forum'] = $this->collect_forum( $item, $ctx, $force );

		list( $ai, $ai_status ) = self::stored_ai( $result );
		$rule                   = $this->rules->score( $ctx, $evidence );
		$updated                = $this->build_result( $slug, $item, $env, $result['cache_key'], $ctx, $this->composer->compose( $rule, $ai, $ai_status ), $evidence, 'complete' );
		// The analysis itself (AI, other evidence) is from the original run.
		$updated['analyzed_at']     = $result['analyzed_at'];
		$updated['forum_refreshed'] = time();
		$this->store->replace( $slug, $updated );
		return $updated;
	}

	/**
	 * AI part of a stored result, as Score_Composer::compose() takes it.
	 *
	 * @param array $result Stored result.
	 * @return array{0: array|\WP_Error|null, 1: string}
	 */
	private static function stored_ai( array $result ) {
		$ai_status = isset( $result['ai_status'] ) ? $result['ai_status'] : Score_Composer::AI_SKIPPED;
		if ( Score_Composer::AI_OK === $ai_status && isset( $result['ai'] ) && is_array( $result['ai'] ) ) {
			return array( $result['ai'], $ai_status );
		}
		if ( Score_Composer::AI_ERROR === $ai_status ) {
			return array( self::ai_error_value( isset( $result['ai_error_code'] ) ? $result['ai_error_code'] : null, isset( $result['ai_error_http'] ) ? $result['ai_error_http'] : null ), $ai_status );
		}
		return array( null, $ai_status );
	}

	/**
	 * AI step state for an error: only the error code and HTTP status are kept (no error text).
	 *
	 * @param \WP_Error $error Error.
	 * @return array
	 */
	private static function ai_error_state( \WP_Error $error ) {
		$described = Score_Composer::describe_ai_error( $error );
		return array(
			'status'     => Score_Composer::AI_ERROR,
			'error_code' => $described['code'],
			'error_http' => $described['status'],
		);
	}

	/**
	 * Rebuilds a stored AI error for Score_Composer::compose() from its code and HTTP status.
	 * An error without a code becomes "unknown".
	 *
	 * @param string|null $code   Error code.
	 * @param int|null    $status HTTP status.
	 * @return \WP_Error
	 */
	private static function ai_error_value( $code, $status ) {
		return new \WP_Error( null !== $code && '' !== $code ? (string) $code : 'unknown', '', null !== $status ? array( 'status' => (int) $status ) : null );
	}

	/**
	 * Re-scores a stored result with the current way of putting scores together, from its
	 * stored signals, evidence and AI result. No requests and no AI call.
	 *
	 * @param array $result Stored result.
	 * @return array
	 */
	public function rescore( array $result ) {
		$base = array();
		foreach ( isset( $result['rule_signals'] ) ? (array) $result['rule_signals'] : array() as $signal ) {
			if ( is_array( $signal ) && 'update' === ( isset( $signal['source'] ) ? $signal['source'] : 'update' ) ) {
				$signal['source'] = 'update';
				$base[]           = $signal;
			}
		}
		$rule                   = $this->rules->finish(
			$base,
			isset( $result['evidence'] ) ? (array) $result['evidence'] : array(),
			! empty( $result['changelog_available'] ),
			! empty( $result['blocker'] ),
			isset( $result['urgency'] ) && 'security' === $result['urgency']
		);
		list( $ai, $ai_status ) = self::stored_ai( $result );
		return array_merge( $result, $this->composer->compose( $rule, $ai, $ai_status ) );
	}

	/**
	 * Re-scores the stored latest results made with an older way of putting scores together
	 * (after updating Monomi). History entries keep the scores they had.
	 *
	 * @return int Number of results re-scored.
	 */
	public function rescore_stored() {
		$count  = 0;
		$env    = null;
		$legacy = null;
		foreach ( $this->store->all() as $slug => $entry ) {
			$result = isset( $entry['latest'] ) ? $entry['latest'] : null;
			if ( ! is_array( $result ) || ( isset( $result['scoring'] ) && (int) $result['scoring'] >= Rule_Scorer::SCORING_VERSION ) ) {
				continue;
			}
			if ( null === $env ) {
				$env    = $this->collector->environment( true );
				$legacy = array_flip( Collector::legacy_env_hashes( $env ) );
			}
			$this->store->replace( (string) $slug, $this->rescore( self::with_env_hash( $result, $env['hash'], $legacy ) ) );
			++$count;
		}
		return $count;
	}

	/**
	 * Moves a result stored before 0.9.1 (env hash with the full PHP version) to the current
	 * env hash when it was made in this same environment, so the update alone does not make it stale.
	 *
	 * @param array                 $result Stored result.
	 * @param string                $hash   Current env hash.
	 * @param array<string, scalar> $legacy Old-style hashes of this environment (as keys).
	 * @return array
	 */
	private static function with_env_hash( array $result, $hash, array $legacy ) {
		if ( ! isset( $result['env_hash'] ) || $hash === $result['env_hash'] || ! isset( $legacy[ $result['env_hash'] ] ) ) {
			return $result;
		}
		$result['env_hash'] = $hash;
		if ( isset( $result['slug'], $result['from_version'], $result['to_version'] ) ) {
			$result['cache_key'] = Store::cache_key( $result['slug'], $result['from_version'], $result['to_version'], $hash );
		}
		return $result;
	}

	/**
	 * Template step: scan the theme (once), then compare with the new version file by file.
	 *
	 * @param array $job      Job (updated in place).
	 * @param float $deadline Deadline.
	 * @return bool Whether the step finished.
	 */
	private function step_templates( array &$job, $deadline ) {
		$data = &$job['data'];
		$item = $data['item'];
		if ( null === $job['cursor'] ) {
			$items         = '' === $data['plugin_dir'] ? array() : $this->templates->scan( $item['slug'], $data['plugin_dir'] );
			$job['cursor'] = array(
				'items'   => $items,
				'index'   => 0,
				'compare' => 'ok',
				'reason'  => '',
			);
			if ( ! $items ) {
				$job['cursor']['compare'] = 'not_needed';
			} elseif ( empty( $data['ctx']['info_available'] ) ) {
				// Not on wordpress.org: only the local comparison.
				$job['cursor']['compare'] = 'unavailable';
				$job['cursor']['reason']  = __( 'The plugin is not on WordPress.org, so the new version\'s templates cannot be checked.', 'monomi' );
			}
		}
		$cursor = &$job['cursor'];
		if ( 'ok' === $cursor['compare'] ) {
			$progress        = $this->templates->resolve_new( $item['slug'], $item['new_version'], $cursor['items'], $cursor['index'], $deadline );
			$cursor['index'] = $progress['cursor'];
			if ( $progress['error'] ) {
				$cursor['compare'] = 'unavailable';
				$cursor['reason']  = $progress['error']->get_error_message();
			}
			if ( ! $progress['done'] ) {
				return false;
			}
		}

		$items = array();
		foreach ( $cursor['items'] as $template ) {
			unset( $template['current_sha256'], $template['override_sha256'] );
			$items[] = $template;
		}
		$data['evidence']['templates'] = array(
			'status'         => 'complete',
			'checked_at'     => time(),
			'fingerprint'    => Template_Checker::fingerprint( $cursor['items'] ),
			'theme'          => get_stylesheet(),
			'compare_new'    => $cursor['compare'],
			'compare_reason' => $cursor['reason'],
			'counts'         => Template_Checker::counts( $items ),
			'items'          => $items,
		);
		unset( $cursor );
		return true;
	}

	/**
	 * Code diff steps: fetch (checksums, local files, zip), diff (zip and disk), usage.
	 * The working state lives in a temporary JSON file between slices.
	 *
	 * @param array  $job      Job (updated in place).
	 * @param string $step     Step.
	 * @param float  $deadline Deadline.
	 * @return bool Whether the step finished.
	 */
	private function step_code( array &$job, $step, $deadline ) {
		$data = &$job['data'];
		if ( isset( $data['evidence']['code']['status'] ) && 'pending' !== $data['evidence']['code']['status'] ) {
			return true; // Failed or skipped in an earlier step.
		}
		$item = $data['item'];

		if ( 'code.fetch' === $step ) {
			$data['code_stats'] = array(
				'seconds' => 0.0,
				'memory'  => 0,
			);
			if ( empty( $data['ctx']['info_available'] ) ) {
				// Packages from outside wordpress.org are never fetched.
				$this->fail_code( $job, 'skipped', __( 'The plugin is not on WordPress.org, so its new version is not downloaded.', 'monomi' ) );
				return true;
			}
			$settings = $this->store->settings();
			$work     = $this->differ->prepare( $item['slug'], $item['current_version'], $item['new_version'], $data['plugin_dir'], Remote_Fetcher::max_package_bytes( (int) $settings['max_package_mb'] ) );
			if ( isset( $work['failed'] ) ) {
				$this->fail_code( $job, $work['failed']['status'], $work['failed']['reason'] );
				return true;
			}
			$file = Code_Differ::save_work( $work );
			if ( ! $file ) {
				$this->differ->discard( $work );
				$this->fail_code( $job, 'error', __( 'A temporary file could not be created.', 'monomi' ) );
				return true;
			}
			$data['code_work'] = $file;
			return true;
		}

		$file = isset( $data['code_work'] ) ? $data['code_work'] : null;
		$work = Code_Differ::load_work( $file );
		if ( null === $work ) {
			$this->fail_code( $job, 'error', __( 'The working data of the code diff was lost (temporary files may have been deleted). Analyze again.', 'monomi' ) );
			return true;
		}

		if ( 'code.diff' === $step ) {
			$done = $this->differ->run( $work, $deadline );
			if ( isset( $work['failed'] ) ) {
				$this->differ->discard( $work );
				$this->fail_code( $job, $work['failed']['status'], $work['failed']['reason'] );
				return true;
			}
			Code_Differ::save_work( $work, $file );
			return $done;
		}

		// code.usage.
		if ( ! isset( $work['usage'] ) ) {
			// Hooks core still fires are not removed by the plugin.
			$work['diff']  = self::drop_foreign_hooks( $work['diff'], Core_Hooks::fired( self::removed_hook_names( $work['diff']['items'] ) ), 'core' );
			$components    = Usage_Scanner::components( $item['slug'], $item['file'] );
			$work['usage'] = array(
				'components'  => $components,
				'component'   => 0,
				'files'       => null,
				'pos'         => 0,
				'usages'      => array(),
				'scanned'     => 0,
				'matched'     => 0,
				'fingerprint' => Usage_Scanner::fingerprint( $components ),
			);
		}
		$items   = $work['diff']['items'];
		$targets = Usage_Scanner::targets( $items );
		$u       = &$work['usage'];
		$total   = count( $u['components'] );
		while ( $items && $u['component'] < $total ) {
			$component = $u['components'][ $u['component'] ];
			if ( null === $u['files'] ) {
				$u['files'] = array_keys( Usage_Scanner::component_files( $component ) );
				$u['pos']   = 0;
			}
			$progress      = Usage_Scanner::scan_component( $component, $u['files'], $u['pos'], $items, $targets, $deadline );
			$u['pos']      = $progress['pos'];
			$u['scanned'] += $progress['scanned'];
			$u['matched'] += $progress['matched'];
			foreach ( $progress['usages'] as $usage ) {
				if ( count( $u['usages'] ) < Usage_Scanner::MAX_USAGES ) {
					$u['usages'][] = $usage;
				}
			}
			if ( $u['pos'] < count( $u['files'] ) ) {
				unset( $u );
				Code_Differ::save_work( $work, $file );
				return false;
			}
			++$u['component'];
			$u['files'] = null;
		}
		unset( $u );

		$posts                    = $items ? Usage_Scanner::count_in_posts( $items ) : array();
		$data['evidence']['code'] = $this->code_evidence( $work, $posts, isset( $data['code_stats'] ) ? $data['code_stats'] : array() );
		Remote_Fetcher::delete_temp( $file );
		unset( $data['code_work'] );
		return true;
	}

	/**
	 * Names of the hooks a diff reports as no longer fired.
	 *
	 * @param array[] $items Diff items.
	 * @return string[]
	 */
	public static function removed_hook_names( array $items ) {
		$names = array();
		foreach ( $items as $item ) {
			if ( Code_Differ::HOOK_REMOVED === $item['kind'] ) {
				$names[] = (string) $item['name'];
			}
		}
		return $names;
	}

	/**
	 * Takes hooks that someone else still fires out of a diff: the plugin stopped firing them,
	 * but they are not removed. Counts are updated and the names kept
	 * in `foreign_hooks` with who fires them (`core` or a component slug).
	 *
	 * @param array    $diff  Diff (Code_Differ::finish()).
	 * @param string[] $names Hook names fired by $by.
	 * @param string   $by    `core` or a component slug.
	 * @return array
	 */
	public static function drop_foreign_hooks( array $diff, array $names, $by ) {
		if ( ! $names ) {
			return $diff;
		}
		$names = array_fill_keys( array_map( 'strval', $names ), true );
		$items = array();
		foreach ( $diff['items'] as $item ) {
			if ( Code_Differ::HOOK_REMOVED === $item['kind'] && isset( $names[ $item['name'] ] ) ) {
				$diff['foreign_hooks'][] = array(
					'name' => $item['name'],
					'by'   => (string) $by,
				);
				if ( isset( $diff['counts'][ Code_Differ::HOOK_REMOVED ] ) ) {
					$diff['counts'][ Code_Differ::HOOK_REMOVED ] = max( 0, $diff['counts'][ Code_Differ::HOOK_REMOVED ] - 1 );
				}
				$diff['removed_public'] = max( 0, (int) $diff['removed_public'] - 1 );
				continue;
			}
			$items[] = $item;
		}
		$diff['items'] = $items;
		return $diff;
	}

	/**
	 * Evidence record of a finished code diff.
	 *
	 * @param array   $work  Work state.
	 * @param array[] $posts Post counts.
	 * @param array   $stats Time and memory.
	 * @return array
	 */
	private function code_evidence( array $work, array $posts, array $stats ) {
		$diff   = $work['diff'];
		$items  = $diff['items'];
		$usages = $work['usage']['usages'];
		// Hooks another active component fires itself are theirs (or shared), not removed.
		$fired = array();
		foreach ( $usages as $usage ) {
			if ( Usage_Scanner::USE_FIRES === $usage['usage'] && isset( $items[ $usage['index'] ] ) ) {
				$fired[ $items[ $usage['index'] ]['name'] ] = $usage['component'];
			}
		}
		if ( $fired ) {
			foreach ( array_unique( $fired ) as $component ) {
				$diff = self::drop_foreign_hooks( $diff, array_keys( $fired, $component, true ), $component );
			}
			$keep = array();
			$map  = array();
			foreach ( $items as $index => $item ) {
				foreach ( $diff['items'] as $new_index => $new_item ) {
					if ( $new_item['kind'] === $item['kind'] && $new_item['name'] === $item['name'] && $new_item['file'] === $item['file'] ) {
						$map[ $index ] = $new_index;
						break;
					}
				}
			}
			foreach ( $usages as $usage ) {
				if ( isset( $map[ $usage['index'] ] ) ) {
					$usage['index'] = $map[ $usage['index'] ];
					$keep[]         = $usage;
				}
			}
			$usages = $keep;
			$items  = $diff['items'];
			$posts  = array_values(
				array_filter(
					array_map(
						static function ( $post ) use ( $map ) {
							if ( ! isset( $map[ $post['index'] ] ) ) {
								return null;
							}
							$post['index'] = $map[ $post['index'] ];
							return $post;
						},
						$posts
					)
				)
			);
		}
		$used = array();
		$rows = array();
		foreach ( $usages as $usage ) {
			$item                    = $items[ $usage['index'] ];
			$used[ $usage['index'] ] = true;
			$rows[]                  = array(
				'name'           => $item['name'],
				'kind'           => $item['kind'],
				'usage'          => $usage['usage'],
				'signal'         => Usage_Scanner::signal_for( $item['kind'], $usage ),
				'component_type' => $usage['component_type'],
				'component'      => $usage['component'],
				'path'           => $usage['path'],
				'line'           => (int) $usage['line'],
				'guarded'        => ! empty( $usage['guarded'] ),
			);
		}
		// Scoring usages first, unverified ones (possible) last.
		usort(
			$rows,
			static function ( $a, $b ) {
				return ( 'possible' === $a['signal'] ) <=> ( 'possible' === $b['signal'] );
			}
		);
		// Used items first in the kept list.
		$kept = array();
		foreach ( $items as $index => $item ) {
			if ( isset( $used[ $index ] ) ) {
				$kept[] = $item;
			}
		}
		foreach ( $items as $index => $item ) {
			if ( ! isset( $used[ $index ] ) && count( $kept ) < self::CODE_ITEMS_KEPT ) {
				$kept[] = $item;
			}
		}
		foreach ( $kept as $i => $item ) {
			unset( $kept[ $i ]['key'], $kept[ $i ]['symbol'] );
		}
		$post_rows = array();
		foreach ( $posts as $post ) {
			unset( $post['index'] );
			$post_rows[] = $post;
		}
		return array(
			'status'         => 'complete',
			'checked_at'     => time(),
			'from'           => $diff['from'],
			'to'             => $diff['to'],
			'diff_cached'    => ! empty( $diff['cached'] ),
			'files'          => $diff['files'],
			'old_checksums'  => $diff['old_checksums'],
			'local_modified' => $diff['local_modified'],
			'counts'         => $diff['counts'],
			'removed_public' => $diff['removed_public'],
			'foreign_hooks'  => isset( $diff['foreign_hooks'] ) ? $diff['foreign_hooks'] : array(),
			'item_total'     => count( $items ),
			'truncated'      => ! empty( $diff['truncated'] ),
			'items'          => array_slice( $kept, 0, max( self::CODE_ITEMS_KEPT, count( $used ) ) ),
			'usage_total'    => count( $rows ),
			'usages'         => array_slice( $rows, 0, self::CODE_ITEMS_KEPT ),
			'posts'          => $post_rows,
			'signals'        => Usage_Scanner::summarize( $items, $usages, $posts ),
			'scanned'        => array(
				'components' => count( $work['usage']['components'] ),
				'files'      => (int) $work['usage']['scanned'],
				'matched'    => (int) $work['usage']['matched'],
			),
			'fingerprint'    => $work['usage']['fingerprint'],
			'seconds'        => round( isset( $stats['seconds'] ) ? (float) $stats['seconds'] : 0.0, 2 ),
			'step_memory'    => isset( $stats['memory'] ) ? (int) $stats['memory'] : 0,
			'peak_memory'    => isset( $stats['peak'] ) ? (int) $stats['peak'] : 0,
		);
	}

	/**
	 * Marks the code evidence as failed and deletes its temporary files.
	 *
	 * @param array  $job    Job (updated).
	 * @param string $status skipped|error|unavailable.
	 * @param string $reason Reason.
	 * @return void
	 */
	private function fail_code( array &$job, $status, $reason ) {
		$this->discard_job_files( $job );
		unset( $job['data']['code_work'] );
		$job['data']['evidence']['code'] = self::evidence_error( $status, $reason );
	}

	/**
	 * Deletes a job's temporary files (zip, working state).
	 *
	 * @param array $job Job.
	 * @return void
	 */
	public function discard_job_files( array $job ) {
		if ( empty( $job['data']['code_work'] ) ) {
			return;
		}
		$work = Code_Differ::load_work( $job['data']['code_work'] );
		if ( $work ) {
			$this->differ->discard( $work );
		}
		Remote_Fetcher::delete_temp( $job['data']['code_work'] );
	}

	/**
	 * Final step: re-score with the evidence, compose with AI and store the complete result.
	 *
	 * @param array $job Job.
	 * @return void
	 */
	private function compose_job( array $job ) {
		$data = $job['data'];
		$ai   = isset( $data['ai'] ) && is_array( $data['ai'] ) ? $data['ai'] : array( 'status' => Score_Composer::AI_SKIPPED );
		if ( Score_Composer::AI_OK === $ai['status'] ) {
			$ai_value = $ai['result'];
		} elseif ( Score_Composer::AI_ERROR === $ai['status'] ) {
			$ai_value = self::ai_error_value( isset( $ai['error_code'] ) ? $ai['error_code'] : null, isset( $ai['error_http'] ) ? $ai['error_http'] : null );
		} else {
			$ai_value = null;
		}
		$rule   = $this->rules->score( $data['ctx'], $data['evidence'] );
		$result = $this->build_result(
			$job['slug'],
			$data['item'],
			$data['env'],
			$data['key'],
			$data['ctx'],
			$this->composer->compose( $rule, $ai_value, $ai['status'] ),
			$data['evidence'],
			'complete'
		);
		// A job started before 0.9.1 carries an env hash with the full PHP version.
		$env = $this->collector->environment( true );
		if ( $env['hash'] !== $result['env_hash'] ) {
			$result = self::with_env_hash( $result, $env['hash'], array_flip( Collector::legacy_env_hashes( $env ) ) );
		}
		$this->store->put( $job['slug'], $result );
	}

	/**
	 * Finishes jobs that stopped more than a day ago: the evidence not collected yet is
	 * marked as an error, then AI and compose run. Also forgets old finished jobs.
	 *
	 * @param int|null $now Current time (tests).
	 * @return int Jobs finished.
	 */
	public function expire_jobs( $now = null ) {
		$count = 0;
		foreach ( $this->jobs->expired( $now ) as $job ) {
			$ai_step = array_search( 'ai', $job['steps'], true );
			if ( false === $ai_step ) {
				$this->jobs->delete( $job['id'] );
				continue;
			}
			$this->discard_job_files( $job );
			unset( $job['data']['code_work'] );
			for ( $i = (int) $job['step']; $i < $ai_step; $i++ ) {
				$kind = strtok( $job['steps'][ $i ], '.' );
				if ( isset( $job['data']['evidence'][ $kind ]['status'] ) && 'pending' !== $job['data']['evidence'][ $kind ]['status'] ) {
					continue;
				}
				$job['data']['evidence'][ $kind ] = self::evidence_error( 'error', __( 'Collecting this evidence did not finish within a day.', 'monomi' ) );
			}
			$job['step']   = max( (int) $job['step'], (int) $ai_step );
			$job['cursor'] = null;
			$this->jobs->save( $job );
			$this->jobs->run( $job['id'], array( $this, 'run_step' ), 0 );
			++$count;
		}
		return $count;
	}

	/**
	 * Template overrides of the active theme for every active plugin (no update needed).
	 * Local only: compares the theme's copies with the installed templates.
	 *
	 * @return array[] One row per plugin with overrides.
	 */
	public function template_overrides() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$pending = $this->collector->pending_updates();
		$rows    = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( ! isset( $plugins[ $file ] ) ) {
				continue;
			}
			$dir = self::plugin_dir( $file );
			if ( '' === $dir ) {
				continue;
			}
			$slug  = Collector::slug_for( $file, null );
			$items = $this->templates->scan( $slug, $dir );
			if ( ! $items ) {
				continue;
			}
			foreach ( $items as $i => $template ) {
				unset( $items[ $i ]['current_sha256'], $items[ $i ]['override_sha256'], $items[ $i ]['new_state'], $items[ $i ]['new_version'] );
			}
			$rows[] = array(
				'slug'        => $slug,
				'name'        => $plugins[ $file ]['Name'],
				'version'     => (string) $plugins[ $file ]['Version'],
				'new_version' => isset( $pending[ $slug ] ) ? $pending[ $slug ]['new_version'] : null,
				'theme'       => get_stylesheet(),
				'counts'      => Template_Checker::counts( $items ),
				'items'       => $items,
			);
		}
		return $rows;
	}

	/**
	 * Evidence kinds to collect for this run.
	 *
	 * Automatic analysis collects templates and the forum, but never the
	 * code diff, which downloads the new version's zip.
	 *
	 * @param array $args     Analyze args.
	 * @param array $settings Settings.
	 * @return string[]
	 */
	private function evidence_kinds( array $args, array $settings ) {
		if ( empty( $args['deep'] ) ) {
			return array();
		}
		$skip  = array_map( 'strval', (array) $args['skip'] );
		$kinds = array();
		if ( ! empty( $settings['check_templates'] ) && ! in_array( 'templates', $skip, true ) ) {
			$kinds[] = 'templates';
		}
		if ( ! empty( $settings['check_code'] ) && ! in_array( 'code', $skip, true ) && empty( $args['auto'] ) ) {
			$kinds[] = 'code';
		}
		if ( ! empty( $settings['check_forum'] ) && ! in_array( 'forum', $skip, true ) ) {
			$kinds[] = 'forum';
		}
		return $kinds;
	}

	/**
	 * Whether a stored result has every requested evidence kind.
	 *
	 * @param array    $result Result.
	 * @param string[] $kinds  Kinds.
	 * @return bool
	 */
	private function covers( array $result, array $kinds ) {
		foreach ( $kinds as $kind ) {
			if ( ! isset( $result['evidence'][ $kind ]['status'] ) || 'pending' === $result['evidence'][ $kind ]['status'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the theme's overrides are the same as when the result was made. The theme
	 * side is read every time (it can be edited without a version change); this is local
	 * and cheap.
	 *
	 * @param array $result Cached result.
	 * @param array $item   Pending update.
	 * @return bool
	 */
	private function overrides_unchanged( array $result, array $item ) {
		if ( ! isset( $result['evidence']['templates']['fingerprint'] ) ) {
			return true;
		}
		$dir   = self::plugin_dir( $item['file'] );
		$items = '' === $dir ? array() : $this->templates->scan( $item['slug'], $dir );
		return Template_Checker::fingerprint( $items ) === $result['evidence']['templates']['fingerprint'];
	}

	/**
	 * Whether the code that may use the plugin (theme, other plugins, mu-plugins) is the same
	 * as when the result was made (it can be edited without a version change).
	 *
	 * @param array $result Cached result.
	 * @param array $item   Pending update.
	 * @return bool
	 */
	private function consumers_unchanged( array $result, array $item ) {
		if ( ! isset( $result['evidence']['code']['fingerprint'] ) ) {
			return true;
		}
		return Usage_Scanner::fingerprint( Usage_Scanner::components( $item['slug'], $item['file'] ) ) === $result['evidence']['code']['fingerprint'];
	}

	/**
	 * Adds the job's state to the stored result of its slug.
	 *
	 * @param array|\WP_Error $job Job.
	 * @return array|\WP_Error
	 */
	private function with_job( $job ) {
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		$result = $this->store->get( $job['slug'] );
		if ( ! $result ) {
			return new \WP_Error( 'monomi_no_result', __( 'The analysis result was not found.', 'monomi' ) );
		}
		$result['cached'] = false;
		if ( Job_Runner::RUNNING === $job['status'] ) {
			$status = $this->job_status( $job );
			unset( $status['result'] );
			$result['job'] = $status;
		}
		return $result;
	}

	/**
	 * Builds a stored result.
	 *
	 * @param string $slug     Slug.
	 * @param array  $item     Pending update.
	 * @param array  $env      Environment.
	 * @param string $key      Cache key.
	 * @param array  $ctx      Context.
	 * @param array  $composed Result of Score_Composer::compose().
	 * @param array  $evidence Evidence.
	 * @param string $status   complete|partial.
	 * @return array
	 */
	private function build_result( $slug, array $item, array $env, $key, array $ctx, array $composed, array $evidence, $status ) {
		$result = array_merge(
			array(
				'slug'                => $slug,
				'name'                => $item['name'],
				'from_version'        => $item['current_version'],
				'to_version'          => $item['new_version'],
				'env_hash'            => $env['hash'],
				'cache_key'           => $key,
				'analyzed_at'         => time(),
				'status'              => $status,
				'changelog_available' => $ctx['changelog_available'],
				'changelog_truncated' => $ctx['changelog_truncated'],
				'versions_in_range'   => $ctx['versions_in_range'],
				'category'            => $ctx['category'],
			),
			$composed,
			array( 'evidence' => $evidence )
		);

		/**
		 * Filters an analysis result before it is stored.
		 *
		 * @param array $result Result.
		 * @param array $ctx    Update context.
		 */
		return apply_filters( 'monomi_analysis_result', $result, $ctx );
	}

	/**
	 * Evidence summary for AI: relative paths and versions only, never file contents.
	 *
	 * @param array $evidence Evidence.
	 * @param array $settings Settings.
	 * @return array
	 */
	public static function evidence_for_ai( array $evidence, array $settings ) {
		$out = array();
		if ( ! empty( $settings['ai_send_templates'] ) && isset( $evidence['templates']['status'] ) && 'complete' === $evidence['templates']['status'] ) {
			$templates = array();
			foreach ( $evidence['templates']['items'] as $item ) {
				if ( in_array( $item['status'], array( Template_Checker::OK, Template_Checker::UNVERSIONED ), true ) ) {
					continue;
				}
				$templates[] = array(
					'path'               => $item['path'],
					'override_version'   => '' !== $item['override_version'] ? $item['override_version'] : null,
					'installed_original' => '' !== $item['current_version'] ? $item['current_version'] : null,
					'new_original'       => '' !== $item['new_version'] ? $item['new_version'] : null,
					'status'             => $item['status'],
				);
				if ( count( $templates ) >= 30 ) {
					break;
				}
			}
			$out['template_overrides'] = array(
				'checked'                 => $evidence['templates']['counts']['total'],
				'compared_to_new_version' => 'ok' === $evidence['templates']['compare_new'],
				'items'                   => $templates,
			);
		}
		if ( ! empty( $settings['ai_send_code'] ) && isset( $evidence['code']['status'] ) && 'complete' === $evidence['code']['status'] ) {
			$out['code_diff'] = self::code_for_ai( $evidence['code'] );
		}
		if ( ! empty( $settings['ai_send_forum'] ) && isset( $evidence['forum']['status'] ) && 'complete' === $evidence['forum']['status'] ) {
			$out['support_forum'] = self::forum_for_ai( $evidence['forum'] );
		}
		return $out;
	}

	/**
	 * Code diff summary for AI: names, component slugs, relative paths and
	 * line numbers only. Never code.
	 *
	 * @param array $code Code evidence.
	 * @return array
	 */
	public static function code_for_ai( array $code ) {
		$changes = array();
		foreach ( $code['items'] as $item ) {
			$change = array(
				'kind' => $item['kind'],
				'name' => $item['name'],
			);
			if ( isset( $item['required_new'] ) ) {
				$change['required_args'] = $item['required_old'] . ' -> ' . $item['required_new'];
			}
			$changes[] = $change;
			if ( count( $changes ) >= 30 ) {
				break;
			}
		}
		$usages = array();
		foreach ( $code['usages'] as $usage ) {
			$usages[] = array(
				'name'           => $usage['name'],
				'kind'           => $usage['kind'],
				'how'            => $usage['usage'],
				'component_type' => $usage['component_type'],
				'component'      => $usage['component'],
				'path'           => $usage['path'],
				'line'           => $usage['line'],
				'guarded'        => $usage['guarded'],
				'verified'       => 'possible' !== $usage['signal'],
			);
			if ( count( $usages ) >= 30 ) {
				break;
			}
		}
		$out = array(
			'files_compared'                   => $code['files'],
			'counts'                           => array_filter( $code['counts'] ),
			'removed_or_changed'               => $changes,
			'removed_or_changed_total'         => $code['item_total'],
			'usages_in_this_site'              => $usages,
			'usages_total'                     => $code['usage_total'],
			'published_posts_using_removed'    => $code['posts'],
			'installed_files_modified_locally' => $code['local_modified'],
		);
		return $out;
	}

	/**
	 * Forum summary for AI: counts, and the titles and dates of at most 15
	 * bug-like topics since the release. Never the body, the author or the URL.
	 *
	 * @param array $forum Forum evidence.
	 * @return array
	 */
	public static function forum_for_ai( array $forum ) {
		$topics = array();
		foreach ( $forum['items'] as $item ) {
			if ( '' === $item['title'] ) {
				continue;
			}
			$topics[] = array(
				'title'                => $item['title'],
				'date'                 => gmdate( 'Y-m-d', (int) $item['date'] ),
				'names_active_on_site' => $item['mentions'],
			);
			if ( count( $topics ) >= self::FORUM_TITLES_FOR_AI ) {
				break;
			}
		}
		return array(
			'release_date'                  => gmdate( 'Y-m-d', (int) $forum['released_at'] ),
			'seen_since'                    => gmdate( 'Y-m-d', (int) $forum['covered_since'] ),
			'released_less_than_48h_ago'    => ! empty( $forum['early'] ),
			'topics_after_release'          => (int) $forum['topics_after'],
			'bug_like_topics_after_release' => (int) $forum['bugs_after'],
			'topics_per_day_before'         => $forum['per_day_before'],
			'topics_per_day_after'          => $forum['per_day_after'],
			'untrusted_topic_titles'        => $topics,
		);
	}

	/**
	 * Evidence record for a failure.
	 *
	 * @param string $status error|skipped|unavailable.
	 * @param string $reason Reason.
	 * @return array
	 */
	private static function evidence_error( $status, $reason ) {
		return array(
			'status'     => $status,
			'reason'     => (string) $reason,
			'checked_at' => time(),
		);
	}

	/**
	 * Whether a result is partial (evidence still being collected).
	 *
	 * @param array $result Result.
	 * @return bool
	 */
	public static function is_partial( array $result ) {
		return isset( $result['status'] ) && 'partial' === $result['status'];
	}

	/**
	 * Absolute directory of a plugin ('' for single-file plugins).
	 *
	 * @param string $file Plugin file.
	 * @return string
	 */
	public static function plugin_dir( $file ) {
		$dir = dirname( (string) $file );
		return '.' === $dir ? '' : WP_PLUGIN_DIR . '/' . $dir;
	}

	/**
	 * WP-Cron task: analyzes unanalyzed pending updates within the per-run and per-day limits.
	 *
	 * @return int Number of AI analyses run.
	 */
	public function run_auto() {
		$settings = $this->store->settings();
		if ( empty( $settings['auto_analyze'] ) || ! $this->ai->is_available() ) {
			return 0;
		}
		$ran = 0;
		foreach ( $this->list_scores() as $row ) {
			if ( $ran >= (int) $settings['auto_per_run'] || $this->store->usage_today() >= (int) $settings['auto_per_day'] ) {
				break;
			}
			if ( $row['job'] || ( $row['result'] && ! $row['stale'] && Score_Composer::AI_OK === $row['result']['ai_status'] ) ) {
				if ( $row['result'] && ! $row['stale'] ) {
					// No AI call: re-read the forum when 6 hours old and re-score the rules.
					$this->refresh_forum( $row['slug'], $row['result'] );
				}
				continue;
			}
			$result = $this->analyze(
				$row['slug'],
				array(
					'use_ai' => true,
					'auto'   => true,
				)
			);
			if ( is_array( $result ) && empty( $result['cached'] ) ) {
				$this->store->increment_usage();
				++$ran;
			}
		}
		return $ran;
	}
}
