<?php
/**
 * Store: analysis results (option `monomi_scores`, not autoloaded) and settings (`monomi_settings`).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Persists results and settings.
 */
class Store {

	const OPTION_SCORES   = 'monomi_scores';
	const OPTION_SETTINGS = 'monomi_settings';
	const OPTION_USAGE    = 'monomi_usage';
	const OPTION_SCORING  = 'monomi_scoring';

	/**
	 * Default number of history entries kept per plugin (filterable with `monomi_history_size`).
	 */
	const HISTORY_SIZE = 5;

	/**
	 * Default settings.
	 */
	const DEFAULT_SETTINGS = array(
		'auto_analyze'        => false,
		'auto_per_run'        => 3,
		'auto_per_day'        => 10,
		'send_active_plugins' => true,
		'check_templates'     => true,
		'ai_send_templates'   => true,
		'check_code'          => true,
		'ai_send_code'        => true,
		'max_package_mb'      => 64,
		'check_forum'         => true,
		'ai_send_forum'       => true,
	);

	/**
	 * Builds the cache key.
	 *
	 * @param string $slug     Slug.
	 * @param string $from     Installed version.
	 * @param string $to       New version.
	 * @param string $env_hash Environment hash.
	 * @return string
	 */
	public static function cache_key( $slug, $from, $to, $env_hash ) {
		return implode( '|', array( $slug, $from, $to, $env_hash ) );
	}

	/**
	 * Changes an option that several requests change at once (results, jobs, caches).
	 *
	 * The read, change and write run under a MySQL named lock, and the option is read from
	 * the database, not the request's cache.
	 *
	 * @param string   $option Option name (stored with autoload off).
	 * @param callable $change Receives the current array and returns the new one, or null to leave it.
	 * @return array The stored value after the change.
	 */
	public static function change_option( $option, callable $change ) {
		global $wpdb;
		$lock   = substr( $wpdb->prefix . $option, 0, 64 );
		$locked = (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock, 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
		try {
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$value = get_option( $option, array() );
			$value = is_array( $value ) ? $value : array();
			$new   = call_user_func( $change, $value );
			if ( is_array( $new ) && $new !== $value ) {
				update_option( $option, $new, false );
				return $new;
			}
			return $value;
		} finally {
			if ( '1' === $locked ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a lock, not data.
			}
		}
	}

	/**
	 * All stored results keyed by slug.
	 *
	 * @return array<string, array{latest: array, history: array}>
	 */
	public function all() {
		$scores = get_option( self::OPTION_SCORES, array() );
		return is_array( $scores ) ? $scores : array();
	}

	/**
	 * Latest result for a slug.
	 *
	 * @param string $slug Slug.
	 * @return array|null
	 */
	public function get( $slug ) {
		$all = $this->all();
		return isset( $all[ $slug ]['latest'] ) ? $all[ $slug ]['latest'] : null;
	}

	/**
	 * Latest result only if it was computed for the same key.
	 *
	 * @param string $slug Slug.
	 * @param string $key  Cache key.
	 * @return array|null
	 */
	public function get_cached( $slug, $key ) {
		$latest = $this->get( $slug );
		return ( $latest && isset( $latest['cache_key'] ) && $latest['cache_key'] === $key ) ? $latest : null;
	}

	/**
	 * Saves a result as the latest one and pushes the previous one into history.
	 *
	 * @param string $slug   Slug.
	 * @param array  $result Result.
	 * @return void
	 */
	public function put( $slug, array $result ) {
		$size = max( 0, (int) apply_filters( 'monomi_history_size', self::HISTORY_SIZE ) );
		self::change_option(
			self::OPTION_SCORES,
			static function ( array $all ) use ( $slug, $result, $size ) {
				$entry = isset( $all[ $slug ] ) ? $all[ $slug ] : array(
					'latest'  => null,
					'history' => array(),
				);
				// A partial result (evidence still being collected) is replaced, not kept in history.
				if ( ! empty( $entry['latest'] ) && ( ! isset( $entry['latest']['status'] ) || 'partial' !== $entry['latest']['status'] ) ) {
					array_unshift( $entry['history'], self::summarize( $entry['latest'] ) );
				}
				$entry['history'] = array_slice( $entry['history'], 0, $size );
				$entry['latest']  = $result;
				$all[ $slug ]     = $entry;
				return $all;
			}
		);
	}

	/**
	 * Replaces the latest result without adding history (the same analysis, refreshed).
	 *
	 * @param string $slug   Slug.
	 * @param array  $result Result.
	 * @return void
	 */
	public function replace( $slug, array $result ) {
		if ( ! isset( $this->all()[ $slug ] ) ) {
			$this->put( $slug, $result );
			return;
		}
		self::change_option(
			self::OPTION_SCORES,
			static function ( array $all ) use ( $slug, $result ) {
				if ( ! isset( $all[ $slug ] ) ) {
					$all[ $slug ] = array(
						'latest'  => null,
						'history' => array(),
					);
				}
				$all[ $slug ]['latest'] = $result;
				return $all;
			}
		);
	}

	/**
	 * Removes results for plugins that no longer have a pending update.
	 *
	 * @param string[] $keep_slugs Slugs to keep.
	 * @return void
	 */
	public function prune( array $keep_slugs ) {
		self::change_option(
			self::OPTION_SCORES,
			static function ( array $all ) use ( $keep_slugs ) {
				return array_intersect_key( $all, array_flip( $keep_slugs ) );
			}
		);
	}

	/**
	 * Settings merged with defaults.
	 *
	 * @return array
	 */
	public function settings() {
		$settings = get_option( self::OPTION_SETTINGS, array() );
		return array_merge( self::DEFAULT_SETTINGS, is_array( $settings ) ? $settings : array() );
	}

	/**
	 * Sanitizes settings input.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize_settings( $input ) {
		$input = is_array( $input ) ? $input : array();
		// The settings form marks itself: there an unchecked box (missing key) means off.
		// Elsewhere (code, older stored values) a missing key keeps its default.
		$form = ! empty( $input['_form'] );
		$flag = static function ( $key ) use ( $input, $form ) {
			if ( array_key_exists( $key, $input ) ) {
				return ! empty( $input[ $key ] );
			}
			return $form ? false : (bool) self::DEFAULT_SETTINGS[ $key ];
		};
		return array(
			'auto_analyze'        => $flag( 'auto_analyze' ),
			'auto_per_run'        => max( 1, min( 20, absint( isset( $input['auto_per_run'] ) ? $input['auto_per_run'] : self::DEFAULT_SETTINGS['auto_per_run'] ) ) ),
			'auto_per_day'        => max( 1, min( 200, absint( isset( $input['auto_per_day'] ) ? $input['auto_per_day'] : self::DEFAULT_SETTINGS['auto_per_day'] ) ) ),
			'send_active_plugins' => $flag( 'send_active_plugins' ),
			'check_templates'     => $flag( 'check_templates' ),
			'ai_send_templates'   => $flag( 'ai_send_templates' ),
			'check_code'          => $flag( 'check_code' ),
			'ai_send_code'        => $flag( 'ai_send_code' ),
			'max_package_mb'      => max( 1, min( 512, absint( isset( $input['max_package_mb'] ) ? $input['max_package_mb'] : self::DEFAULT_SETTINGS['max_package_mb'] ) ) ),
			'check_forum'         => $flag( 'check_forum' ),
			'ai_send_forum'       => $flag( 'ai_send_forum' ),
		);
	}

	/**
	 * Number of automatic AI analyses run today (site time).
	 *
	 * @return int
	 */
	public function usage_today() {
		$usage = get_option( self::OPTION_USAGE, array() );
		return ( is_array( $usage ) && isset( $usage['date'], $usage['count'] ) && wp_date( 'Y-m-d' ) === $usage['date'] ) ? (int) $usage['count'] : 0;
	}

	/**
	 * Increments today's automatic analysis count.
	 *
	 * @return void
	 */
	public function increment_usage() {
		$today = wp_date( 'Y-m-d' );
		self::change_option(
			self::OPTION_USAGE,
			static function ( array $usage ) use ( $today ) {
				$count = isset( $usage['date'], $usage['count'] ) && $today === $usage['date'] ? (int) $usage['count'] : 0;
				return array(
					'date'  => $today,
					'count' => $count + 1,
				);
			}
		);
	}

	/**
	 * Deletes all plugin data.
	 *
	 * @return void
	 */
	public static function delete_all() {
		delete_option( self::OPTION_SCORES );
		delete_option( self::OPTION_SETTINGS );
		delete_option( self::OPTION_USAGE );
		delete_option( self::OPTION_SCORING );
		delete_option( Evidence\Job_Runner::OPTION );
		delete_option( Evidence\Code_Differ::CACHE_OPTION );
		delete_option( Evidence\Forum_Monitor::OPTION );
		self::delete_caches();
		Evidence\Remote_Fetcher::sweep_temp( 0 );
	}

	/**
	 * Deletes cached remote data (plugin info, checksums, template versions, forum feeds) and job locks.
	 *
	 * @return int Rows deleted.
	 */
	public static function delete_caches() {
		global $wpdb;
		$prefixes = array( 'monomi_info_', Evidence\Remote_Fetcher::CHECKSUMS_PREFIX, Evidence\Template_Checker::VERSION_PREFIX, Evidence\Forum_Monitor::FEED_PREFIX, Evidence\Job_Runner::LOCK_PREFIX );
		$deleted  = 0;
		foreach ( $prefixes as $prefix ) {
			foreach ( array( '_transient_', '_transient_timeout_' ) as $kind ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients by prefix; no API for that.
				$deleted += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $kind . $prefix ) . '%' ) );
			}
		}
		if ( wp_using_ext_object_cache() && wp_cache_supports( 'flush_group' ) ) {
			wp_cache_flush_group( 'transient' );
		}
		return $deleted;
	}

	/**
	 * Short form of a result for history.
	 *
	 * @param array $result Result.
	 * @return array
	 */
	private static function summarize( array $result ) {
		return array_intersect_key(
			$result,
			array_flip( array( 'score', 'level', 'confidence', 'ai_status', 'from_version', 'to_version', 'analyzed_at' ) )
		);
	}
}
