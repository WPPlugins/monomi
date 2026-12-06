<?php
/**
 * WP-CLI commands: `wp monomi list`, `wp monomi analyze`, `wp monomi diff`, `wp monomi forum`, `wp monomi templates`, `wp monomi cleanup`.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Scores the risk of pending plugin updates.
 */
class Cli {

	/**
	 * Lists pending plugin updates with their latest score.
	 *
	 * Makes no AI calls. Use `analyze` to compute scores.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi list
	 *     wp monomi list --format=json
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function list_( $args, $assoc_args ) {
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		self::ensure_update_check();
		$rows = Plugin::analyzer()->list_scores();
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
			return;
		}
		$items = array();
		foreach ( $rows as $row ) {
			$r       = $row['result'];
			$items[] = array(
				'slug'           => $row['slug'],
				'from'           => $row['current_version'],
				'to'             => $row['new_version'],
				'score'          => $r ? $r['score'] : '',
				'level'          => $r ? $r['level'] : 'not analyzed',
				'confidence'     => $r ? $r['confidence'] : '',
				'urgency'        => $r ? $r['urgency'] : '',
				'ai'             => $r ? $r['ai_status'] : '',
				'recommendation' => $r ? $r['recommendation'] : '',
				'stale'          => $row['stale'] ? 'yes' : '',
			);
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'slug', 'from', 'to', 'score', 'level', 'confidence', 'urgency', 'ai', 'recommendation', 'stale' ) );
	}

	/**
	 * Analyzes pending plugin updates.
	 *
	 * ## OPTIONS
	 *
	 * [<slug>]
	 * : Plugin slug.
	 *
	 * [--all]
	 * : Analyze all pending updates.
	 *
	 * [--force]
	 * : Ignore cached results.
	 *
	 * [--no-ai]
	 * : Rule-based score only (no AI call).
	 *
	 * [--deep]
	 * : Collect evidence (theme template overrides, the code diff with the new version and where
	 * the theme and other plugins use what it removes, and bug reports in the plugin's
	 * WordPress.org support forum since the release). This is the default.
	 *
	 * [--no-deep]
	 * : Do not collect evidence.
	 *
	 * [--skip=<kinds>]
	 * : Comma-separated evidence kinds not to collect (templates, code, forum).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi analyze woocommerce
	 *     wp monomi analyze --all --no-ai
	 *     wp monomi analyze --all --format=json
	 *     wp monomi analyze woocommerce --skip=templates
	 *     wp monomi analyze woocommerce --skip=code
	 *     wp monomi analyze woocommerce --skip=forum
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function analyze( $args, $assoc_args ) {
		$analyzer = Plugin::analyzer();
		$all      = \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$use_ai   = \WP_CLI\Utils\get_flag_value( $assoc_args, 'ai', true );
		$force    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'force', false );
		$deep     = \WP_CLI\Utils\get_flag_value( $assoc_args, 'deep', true );
		$skip     = isset( $assoc_args['skip'] ) ? array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['skip'] ) ) ) : array();
		$format   = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		self::ensure_update_check();

		if ( $all ) {
			$slugs = wp_list_pluck( $analyzer->list_scores(), 'slug' );
		} elseif ( ! empty( $args[0] ) ) {
			$slugs = array( $args[0] );
		} else {
			\WP_CLI::error( 'Specify a plugin slug or --all.' );
			return;
		}

		if ( $use_ai && ! $analyzer->ai_available() ) {
			\WP_CLI::warning( 'No AI provider is configured (Settings > Connectors). Showing rule-based scores only.' );
		}

		$results = array();
		$errors  = 0;
		foreach ( $slugs as $slug ) {
			$result = $analyzer->analyze(
				$slug,
				array(
					'use_ai' => (bool) $use_ai,
					'force'  => (bool) $force,
					'deep'   => (bool) $deep,
					'skip'   => $skip,
					'run'    => false,
				)
			);
			if ( is_array( $result ) && ! empty( $result['job'] ) ) {
				// WP-CLI has no time limit: run the job to the end here.
				$job = $analyzer->finish_job( $result['job']['id'] );
				if ( is_wp_error( $job ) ) {
					$result = $job;
				} else {
					$result           = $analyzer->store()->get( $slug );
					$result['cached'] = false;
				}
			}
			if ( is_wp_error( $result ) ) {
				\WP_CLI::warning( $slug . ': ' . $result->get_error_message() );
				++$errors;
				continue;
			}
			if ( 'error' === $result['ai_status'] ) {
				\WP_CLI::warning( $slug . ': AI analysis failed (' . $result['ai_error'] . '). Rule-based score shown.' );
			}
			$results[] = $result;
		}

		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
		} else {
			$items = array();
			foreach ( $results as $r ) {
				$items[] = array(
					'slug'           => $r['slug'],
					'from'           => $r['from_version'],
					'to'             => $r['to_version'],
					'score'          => $r['score'],
					'rule'           => $r['rule_score'],
					'ai_adj'         => $r['ai_adjustment'],
					'level'          => $r['level'],
					'confidence'     => $r['confidence'],
					'urgency'        => $r['urgency'],
					'ai'             => $r['ai_status'],
					'recommendation' => $r['recommendation'],
					'templates'      => self::templates_summary( $r ),
					'code'           => self::code_summary( $r ),
					'forum'          => self::forum_summary( $r ),
					'cached'         => ! empty( $r['cached'] ) ? 'yes' : '',
				);
			}
			\WP_CLI\Utils\format_items( 'table', $items, array( 'slug', 'from', 'to', 'score', 'rule', 'ai_adj', 'level', 'confidence', 'urgency', 'ai', 'recommendation', 'templates', 'code', 'forum', 'cached' ) );
			foreach ( $results as $r ) {
				foreach ( $r['rule_signals'] as $signal ) {
					if ( isset( $signal['source'] ) && 'update' !== $signal['source'] ) {
						\WP_CLI::line( sprintf( '%s: [%s] %+d %s', $r['slug'], $signal['source'], (int) $signal['points'], Rule_Scorer::message( $signal['id'], (array) $signal['args'] ) ) );
					}
				}
				if ( ! empty( $r['evidence']['code']['usages'] ) ) {
					foreach ( $r['evidence']['code']['usages'] as $usage ) {
						\WP_CLI::line( sprintf( '%s: [code] %s %s used in %s %s:%d%s', $r['slug'], $usage['kind'], $usage['name'], $usage['component_type'], $usage['component'] . '/' . $usage['path'], $usage['line'], $usage['guarded'] ? ' (guarded)' : ( 'possible' === $usage['signal'] ? ' (not verified)' : '' ) ) );
					}
				}
				foreach ( array( 'code', 'forum' ) as $kind ) {
					if ( isset( $r['evidence'][ $kind ]['status'] ) && in_array( $r['evidence'][ $kind ]['status'], array( 'error', 'skipped', 'unavailable' ), true ) ) {
						\WP_CLI::line( sprintf( '%s: [%s] %s: %s', $r['slug'], $kind, $r['evidence'][ $kind ]['status'], $r['evidence'][ $kind ]['reason'] ) );
					}
				}
			}
		}

		if ( $errors && ! $results ) {
			\WP_CLI::halt( 1 );
		}
	}

	/**
	 * Shows the code diff of a pending update: what the new version removes or changes, and
	 * where the active theme, other plugins and mu-plugins use it.
	 *
	 * Reads the latest analysis result (no requests). Run `wp monomi analyze <slug>` first.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin slug.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi diff woocommerce
	 *     wp monomi diff woocommerce --format=json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function diff( $args, $assoc_args ) {
		$slug   = isset( $args[0] ) ? (string) $args[0] : '';
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$result = Plugin::analyzer()->store()->get( $slug );
		if ( ! $result || empty( $result['evidence']['code']['status'] ) ) {
			\WP_CLI::error( sprintf( 'No code diff for %1$s. Run: wp monomi analyze %1$s', $slug ) );
			return;
		}
		$code = $result['evidence']['code'];
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $code, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'complete' !== $code['status'] ) {
			\WP_CLI::warning( sprintf( 'Code diff %s: %s', $code['status'], isset( $code['reason'] ) ? $code['reason'] : '' ) );
			return;
		}
		\WP_CLI::line( sprintf( '%s %s -> %s: %d changed, %d added, %d removed PHP/block.json files (%d read%s). %d locally modified. %.2fs, +%s for the analysis (process peak %s).', $slug, $code['from'], $code['to'], $code['files']['changed'], $code['files']['added'], $code['files']['removed'], $code['files']['read'], $code['diff_cached'] ? ', diff from cache' : '', $code['local_modified'], $code['seconds'], size_format( isset( $code['step_memory'] ) ? $code['step_memory'] : 0 ), size_format( $code['peak_memory'] ) ) );
		$counts = array();
		foreach ( array_filter( $code['counts'] ) as $kind => $count ) {
			$counts[] = array(
				'kind'  => $kind,
				'count' => $count,
			);
		}
		if ( $counts ) {
			\WP_CLI\Utils\format_items( 'table', $counts, array( 'kind', 'count' ) );
		}
		\WP_CLI::line( sprintf( 'Scanned %d files in %d components (%d mention a changed name).', $code['scanned']['files'], $code['scanned']['components'], $code['scanned']['matched'] ) );
		if ( ! $code['usages'] && ! $code['posts'] ) {
			\WP_CLI::success( 'No usage found.' );
			return;
		}
		$rows = array();
		foreach ( $code['usages'] as $usage ) {
			$rows[] = array(
				'name'      => $usage['name'],
				'kind'      => $usage['kind'],
				'how'       => $usage['usage'],
				'component' => $usage['component_type'] . ':' . $usage['component'],
				'file'      => $usage['path'] . ':' . $usage['line'],
				'guarded'   => $usage['guarded'] ? 'yes' : '',
				'verified'  => 'possible' === $usage['signal'] ? 'no' : 'yes',
			);
		}
		foreach ( $code['posts'] as $post ) {
			$rows[] = array(
				'name'      => $post['name'],
				'kind'      => $post['kind'],
				'how'       => 'posts',
				'component' => 'content',
				'file'      => sprintf( '%d published post(s)', $post['count'] ),
				'guarded'   => '',
				'verified'  => 'yes',
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'kind', 'how', 'component', 'file', 'guarded', 'verified' ) );
	}

	/**
	 * Shows the reports in a plugin's WordPress.org support forum since its new version was released.
	 *
	 * Uses the latest analysis result. When its forum evidence is older than 6 hours, the forum
	 * feed is read again (at most once per 6 hours per plugin) and the rule score is updated;
	 * AI is not called. Run `wp monomi analyze <slug>` first.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Plugin slug.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi forum woocommerce
	 *     wp monomi forum woocommerce --format=json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function forum( $args, $assoc_args ) {
		$slug     = isset( $args[0] ) ? (string) $args[0] : '';
		$format   = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$analyzer = Plugin::analyzer();
		$result   = $analyzer->refresh_forum( $slug );
		if ( ! $result || empty( $result['evidence']['forum']['status'] ) ) {
			\WP_CLI::error( sprintf( 'No forum evidence for %1$s. Run: wp monomi analyze %1$s', $slug ) );
			return;
		}
		$forum = $result['evidence']['forum'];
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $forum, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		if ( 'complete' !== $forum['status'] ) {
			\WP_CLI::warning( sprintf( 'Forum %s: %s', $forum['status'], isset( $forum['reason'] ) ? $forum['reason'] : '' ) );
			return;
		}
		\WP_CLI::line(
			sprintf(
				'%s %s: released %s (%s). Seen since %s; feed read %s. Topics: %d before (%.1f days), %d after (%.1f days), %d bug-like after%s. Support threads (2 months): %s.',
				$slug,
				$result['to_version'],
				gmdate( 'Y-m-d H:i', (int) $forum['released_at'] ),
				'api' === $forum['release_source'] ? 'WordPress.org' : 'first seen by Monomi',
				gmdate( 'Y-m-d H:i', (int) $forum['covered_since'] ),
				gmdate( 'Y-m-d H:i', (int) $forum['fetched_at'] ),
				$forum['topics_before'],
				$forum['days_before'],
				$forum['topics_after'],
				$forum['days_after'],
				$forum['bugs_after'],
				null !== $forum['ratio'] ? sprintf( ', %sx topics per day', $forum['ratio'] ) : '',
				null !== $forum['threads'] ? sprintf( '%d (%d resolved)', $forum['threads'], (int) $forum['resolved'] ) : 'unknown'
			)
		);
		foreach ( $result['rule_signals'] as $signal ) {
			if ( isset( $signal['source'] ) && 'forum' === $signal['source'] ) {
				\WP_CLI::line( sprintf( '[forum] %+d %s', (int) $signal['points'], Rule_Scorer::message( $signal['id'], (array) $signal['args'] ) ) );
			}
		}
		if ( ! $forum['items'] ) {
			\WP_CLI::success( 'No bug-like topics since the release.' );
			return;
		}
		$rows = array();
		foreach ( $forum['items'] as $item ) {
			$rows[] = array(
				'date'     => gmdate( 'Y-m-d', (int) $item['date'] ),
				'title'    => $item['title'],
				'why'      => implode( ',', array_merge( $item['keywords'], $item['version'] ? array( 'version' ) : array() ) ),
				'mentions' => implode( ',', $item['mentions'] ),
				'url'      => $item['url'],
			);
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'date', 'title', 'why', 'mentions', 'url' ) );
	}

	/**
	 * Lists the active theme's overrides of plugin templates.
	 *
	 * Compares the theme's copies with the installed templates only (no external requests).
	 * Use `analyze` to compare with the templates of a pending update.
	 *
	 * ## OPTIONS
	 *
	 * [--all]
	 * : Also list overrides that are up to date.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi templates
	 *     wp monomi templates --all --format=json
	 *
	 * @param array $args       Positional args.
	 * @param array $assoc_args Assoc args.
	 * @return void
	 */
	public function templates( $args, $assoc_args ) {
		unset( $args );
		$format = isset( $assoc_args['format'] ) ? $assoc_args['format'] : 'table';
		$all    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$rows   = Plugin::analyzer()->template_overrides();
		if ( 'json' === $format ) {
			\WP_CLI::line( (string) wp_json_encode( $rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
			return;
		}
		$items = array();
		foreach ( $rows as $row ) {
			foreach ( $row['items'] as $item ) {
				if ( ! $all && Evidence\Template_Checker::OK === $item['status'] ) {
					continue;
				}
				$items[] = array(
					'plugin'    => $row['slug'],
					'file'      => $item['path'],
					'theme'     => $item['theme'],
					'override'  => $item['override_version'],
					'installed' => $item['current_version'],
					'status'    => $item['status'],
				);
			}
		}
		if ( ! $items ) {
			\WP_CLI::success( $rows ? 'No outdated template overrides.' : 'The active theme overrides no known plugin templates.' );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $items, array( 'plugin', 'file', 'theme', 'override', 'installed', 'status' ) );
	}

	/**
	 * Deletes evidence jobs, cached remote data (plugin info, checksums, template versions,
	 * forum feeds), cached code diffs, forum topics seen so far and temporary files (zip,
	 * working state).
	 *
	 * Analysis results and settings are kept.
	 *
	 * ## EXAMPLES
	 *
	 *     wp monomi cleanup
	 *
	 * @return void
	 */
	public function cleanup() {
		$analyzer = Plugin::analyzer();
		$jobs     = $analyzer->jobs();
		foreach ( $jobs->all() as $id => $job ) {
			if ( is_array( $job ) ) {
				$analyzer->discard_job_files( $job );
			}
			$jobs->delete( $id );
		}
		$rows = Store::delete_caches();
		delete_option( Evidence\Code_Differ::CACHE_OPTION );
		delete_option( Evidence\Forum_Monitor::OPTION );
		$files = Evidence\Remote_Fetcher::sweep_temp( 0 );
		\WP_CLI::success( sprintf( 'Deleted jobs, %d cache rows and %d temporary files.', $rows, $files ) );
	}

	/**
	 * Short summary of the template evidence.
	 *
	 * @param array $r Result.
	 * @return string
	 */
	private static function templates_summary( array $r ) {
		if ( empty( $r['evidence']['templates']['status'] ) ) {
			return '';
		}
		$t = $r['evidence']['templates'];
		if ( 'complete' !== $t['status'] ) {
			return $t['status'];
		}
		$c = $t['counts'];
		if ( ! $c['total'] ) {
			return 'none';
		}
		return sprintf( '%d checked, %d after update, %d outdated, %d changed, %d removed', $c['total'], $c['outdated_after_update'], $c['already_outdated'], $c['source_changed'], $c['source_removed'] );
	}

	/**
	 * Short summary of the code evidence.
	 *
	 * @param array $r Result.
	 * @return string
	 */
	private static function code_summary( array $r ) {
		if ( empty( $r['evidence']['code']['status'] ) ) {
			return '';
		}
		$c = $r['evidence']['code'];
		if ( 'complete' !== $c['status'] ) {
			return $c['status'];
		}
		$used = 0;
		foreach ( $c['signals'] as $key => $count ) {
			if ( 'possible' !== $key ) {
				$used += (int) $count;
			}
		}
		return sprintf( '%d changes, %d used', $c['item_total'], $used );
	}

	/**
	 * Short summary of the forum evidence.
	 *
	 * @param array $r Result.
	 * @return string
	 */
	private static function forum_summary( array $r ) {
		if ( empty( $r['evidence']['forum']['status'] ) ) {
			return '';
		}
		$f = $r['evidence']['forum'];
		if ( 'complete' !== $f['status'] ) {
			return $f['status'];
		}
		return sprintf( '%d after, %d bug-like', $f['topics_after'], $f['bugs_after'] );
	}

	/**
	 * Runs core's plugin update check when its result is not stored yet (fresh CLI-only sites).
	 *
	 * @return void
	 */
	private static function ensure_update_check() {
		if ( ! is_object( get_site_transient( 'update_plugins' ) ) ) {
			wp_update_plugins();
		}
	}
}
