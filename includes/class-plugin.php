<?php
/**
 * Plugin bootstrap and hook registration.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Wires everything together.
 */
class Plugin {

	const CRON_HOOK    = 'monomi_auto_analyze';
	const CLEANUP_HOOK = 'monomi_cleanup';

	/**
	 * Shared analyzer.
	 *
	 * @var Analyzer|null
	 */
	private static $analyzer = null;

	/**
	 * Returns the shared analyzer.
	 *
	 * @return Analyzer
	 */
	public static function analyzer() {
		if ( null === self::$analyzer ) {
			/**
			 * Filters the AI client (tests and custom integrations can replace it).
			 *
			 * @param Ai_Client $client Default client backed by wp_ai_client_prompt().
			 */
			$client = apply_filters( 'monomi_ai_client', new Wp_Ai_Client() );
			if ( ! $client instanceof Ai_Client ) {
				$client = new Wp_Ai_Client();
			}
			self::$analyzer = new Analyzer(
				new Collector( new Changelog_Parser() ),
				new Rule_Scorer(),
				new Ai_Analyzer( $client ),
				new Score_Composer(),
				new Store(),
				new Evidence\Template_Checker( new Evidence\Remote_Fetcher() ),
				new Evidence\Job_Runner(),
				new Evidence\Code_Differ( new Evidence\Remote_Fetcher() ),
				new Evidence\Forum_Monitor( new Evidence\Remote_Fetcher() )
			);
		}
		return self::$analyzer;
	}

	/**
	 * Resets the shared analyzer (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$analyzer = null;
	}

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function boot() {
		// Single site, or network admins only on multisite.
		add_action( 'rest_api_init', array( Rest_Controller::class, 'register' ) );
		add_action( 'wp_abilities_api_categories_init', array( Abilities::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( Abilities::class, 'register' ) );
		add_action( self::CRON_HOOK, array( self::class, 'run_cron' ) );
		add_action( Evidence\Job_Runner::CRON_HOOK, array( self::class, 'run_job_cron' ) );
		add_action( self::CLEANUP_HOOK, array( self::class, 'run_cleanup' ) );
		add_action( 'init', array( self::class, 'schedule_cleanup' ) );
		add_action( 'init', array( self::class, 'maybe_rescore' ) );
		add_action( 'update_option_' . Store::OPTION_SETTINGS, array( self::class, 'sync_cron' ) );
		add_action( 'add_option_' . Store::OPTION_SETTINGS, array( self::class, 'sync_cron' ) );

		if ( is_admin() ) {
			Admin\Admin_Page::register();
			Admin\Plugin_Row::register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'monomi', Cli::class );
		}
	}

	/**
	 * After an update of Monomi that changes how scores are put together, re-scores the stored
	 * results once (no requests, no AI call).
	 *
	 * @return void
	 */
	public static function maybe_rescore() {
		if ( (int) get_option( Store::OPTION_SCORING, 0 ) >= Rule_Scorer::SCORING_VERSION ) {
			return;
		}
		update_option( Store::OPTION_SCORING, Rule_Scorer::SCORING_VERSION, true );
		self::analyzer()->rescore_stored();
	}

	/**
	 * Capability check used everywhere.
	 *
	 * @return bool
	 */
	public static function current_user_can_use() {
		if ( is_multisite() && ! current_user_can( 'manage_network_plugins' ) ) {
			return false;
		}
		return current_user_can( 'update_plugins' );
	}

	/**
	 * Cron callback.
	 *
	 * @return void
	 */
	public static function run_cron() {
		self::analyzer()->run_auto();
	}

	/**
	 * Cron callback: next slice of an evidence job.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function run_job_cron( $id ) {
		self::analyzer()->run_job( (string) $id );
	}

	/**
	 * Daily cron callback: finishes jobs stuck for a day, forgets old ones, and deletes
	 * temporary files (zip, working state) left for more than an hour.
	 *
	 * @return void
	 */
	public static function run_cleanup() {
		self::analyzer()->expire_jobs();
		Evidence\Remote_Fetcher::sweep_temp();
	}

	/**
	 * Schedules the daily cleanup.
	 *
	 * @return void
	 */
	public static function schedule_cleanup() {
		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CLEANUP_HOOK );
		}
	}

	/**
	 * Schedules or clears the cron event to match the settings.
	 *
	 * @return void
	 */
	public static function sync_cron() {
		$settings  = ( new Store() )->settings();
		$scheduled = wp_next_scheduled( self::CRON_HOOK );
		if ( ! empty( $settings['auto_analyze'] ) && ! $scheduled ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK );
		} elseif ( empty( $settings['auto_analyze'] ) && $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Activation.
	 *
	 * @return void
	 */
	public static function activate() {
		self::sync_cron();
		self::schedule_cleanup();
	}

	/**
	 * Deactivation.
	 *
	 * @return void
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_unschedule_hook( Evidence\Job_Runner::CRON_HOOK );
	}
}
