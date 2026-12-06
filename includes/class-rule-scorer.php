<?php
/**
 * Rule-based scorer (no AI).
 *
 * Turns deterministic signals collected by the Collector into a base score.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Computes the rule score.
 */
class Rule_Scorer {

	/**
	 * Default weights. Filterable with `monomi_rule_weights`.
	 *
	 * @var array<string, int>
	 */
	const DEFAULT_WEIGHTS = array(
		'base'                       => 5,
		'version_major'              => 35,
		// A major version of a plugin that moves to one as a routine release.
		'version_major_routine'      => 15,
		'version_minor'              => 12,
		'version_patch'              => 3,
		'version_unknown'            => 10,
		'skipped_per_version'        => 4,
		'skipped_max'                => 15,
		'tested_older'               => 10,
		'release_very_recent'        => 10,
		'release_recent'             => 5,
		'dependents_per_item'        => 5,
		'dependents_max'             => 15,
		'requires_plugins'           => 3,
		'risky_category'             => 10,
		'very_recent_days'           => 3,
		'recent_days'                => 7,
		// Template overrides.
		'template_outdated_per_file' => 6,
		'template_outdated_max'      => 20,
		'template_critical'          => 5,
		'template_already_per_file'  => 2,
		'template_already_max'       => 6,
		'template_changed_per_file'  => 2,
		'template_changed_max'       => 6,
		// Code diff and usages.
		'code_removed_used_per'      => 25,
		'code_removed_used_max'      => 50,
		'code_guarded_per'           => 4,
		'code_guarded_max'           => 8,
		'code_signature_per'         => 10,
		'code_signature_max'         => 20,
		'code_hook_per'              => 8,
		'code_hook_max'              => 24,
		'code_block_per'             => 10,
		'code_block_max'             => 20,
		'code_handle_per'            => 4,
		'code_handle_max'            => 8,
		'code_deprecated_per'        => 2,
		'code_deprecated_max'        => 6,
		'code_api_churn'             => 5,
		'code_api_churn_threshold'   => 20,
		'code_no_usage'              => -5,
		// Support forum.
		'forum_regression_per'       => 3,
		'forum_regression_max'       => 15,
		'forum_regression_min'       => 2,
		'forum_spike'                => 5,
		'forum_spike_percent'        => 250,
		'forum_spike_min_topics'     => 5,
		'forum_mention_per'          => 5,
		'forum_mention_max'          => 10,
		// Share of a forum's topics that look like bug reports in a usual period (percent).
		'forum_baseline_share'       => 30,
	);

	/**
	 * Version of the way scores are put together. Stored results with an older one are
	 * re-scored from their stored signals and evidence (Analyzer::rescore_stored()).
	 * 2: Monomi 0.9.1, the env hash counts PHP as major.minor (stored hashes are moved over).
	 */
	const SCORING_VERSION = 2;

	/**
	 * Signals about the site rather than the size of the change (kind `site`).
	 *
	 * @var string[]
	 */
	const SITE_SIGNALS = array( 'dependents', 'requires_plugins', 'risky_category' );

	/**
	 * Days covered by `support_threads` of the Plugin API (threads opened in the last two months).
	 */
	const THREADS_DAYS = 61;

	/**
	 * Code usage signals: summary key => [ signal id, weight prefix ].
	 */
	const CODE_SIGNALS = array(
		'removed_used'         => array( 'code_removed_used', 'code_removed_used' ),
		'removed_used_guarded' => array( 'code_removed_used_guarded', 'code_guarded' ),
		'signature_used'       => array( 'code_signature_used', 'code_signature' ),
		'hook_removed_used'    => array( 'code_hook_removed_used', 'code_hook' ),
		'block_removed_used'   => array( 'code_block_removed_used', 'code_block' ),
		'handle_removed_used'  => array( 'code_handle_removed_used', 'code_handle' ),
		'deprecated_used'      => array( 'code_deprecated_used', 'code_deprecated' ),
	);

	/**
	 * Most points each kind of evidence can add. Filterable with `monomi_evidence_caps`.
	 *
	 * @var array<string, int>
	 */
	const DEFAULT_EVIDENCE_CAPS = array(
		'templates' => 30,
		'code'      => 60,
		'forum'     => 25,
	);

	/**
	 * Hours after a release during which the forum is not expected to have reports yet.
	 */
	const EARLY_HOURS = 48;

	/**
	 * Plugin categories that tend to break display or core flows when updated.
	 *
	 * @var string[]
	 */
	const RISKY_CATEGORIES = array( 'page_builder', 'ecommerce', 'cache', 'membership' );

	/**
	 * Scores a plugin update.
	 *
	 * @param array $ctx {
	 *     Update context built by the Collector.
	 *
	 *     @type string      $current_version     Installed version.
	 *     @type string      $new_version         New version.
	 *     @type string|null $requires            Minimum WP version of the new release.
	 *     @type string|null $requires_php        Minimum PHP version of the new release.
	 *     @type string|null $tested              "Tested up to" of the new release.
	 *     @type string      $wp_version          Current WP version.
	 *     @type string      $php_version         Current PHP version.
	 *     @type int|null    $last_updated        Release timestamp.
	 *     @type int         $now                 Current timestamp.
	 *     @type bool        $changelog_available Whether the changelog for the range was found.
	 *     @type int         $versions_in_range   Number of versions between installed and new.
	 *     @type bool        $security            Whether the changelog mentions a security fix.
	 *     @type string[]    $requires_plugins    Plugins this plugin depends on.
	 *     @type string[]    $dependents          Installed plugins that depend on this plugin.
	 *     @type string|null $category            Detected category.
	 * }
	 * @param array $evidence Evidence keyed by kind (`templates`: see Analyzer), optional.
	 * @return array{score: int, blocker: bool, signals: array, confidence: string, urgency: string}
	 */
	public function score( array $ctx, array $evidence = array() ) {
		$w       = $this->weights();
		$signals = array();
		$blocker = false;

		$add = static function ( $id, $points, array $args = array(), $source = 'update' ) use ( &$signals ) {
			$signals[] = array(
				'id'      => $id,
				'points'  => (int) $points,
				'args'    => $args,
				'message' => self::message( $id, $args ),
				'source'  => $source,
			);
		};

		$current = isset( $ctx['current_version'] ) ? (string) $ctx['current_version'] : '';
		$new     = isset( $ctx['new_version'] ) ? (string) $ctx['new_version'] : '';

		// Requirements (blocker).
		if ( ! empty( $ctx['requires'] ) && ! empty( $ctx['wp_version'] ) && version_compare( $this->normalize_wp( $ctx['wp_version'] ), $ctx['requires'], '<' ) ) {
			$blocker = true;
			$add( 'requires_wp', 0, array( (string) $ctx['requires'], (string) $ctx['wp_version'] ) );
		}
		if ( ! empty( $ctx['requires_php'] ) && ! empty( $ctx['php_version'] ) && version_compare( $ctx['php_version'], $ctx['requires_php'], '<' ) ) {
			$blocker = true;
			$add( 'requires_php', 0, array( (string) $ctx['requires_php'], (string) $ctx['php_version'] ) );
		}

		$add( 'base', $w['base'] );

		// Version difference.
		$diff       = self::version_diff( $current, $new );
		$versioning = isset( $ctx['versioning'] ) ? (string) $ctx['versioning'] : '';
		if ( 'major' === $diff && in_array( $versioning, array( 'decimal', 'calendar' ), true ) ) {
			$add( 'version_major_routine', $w['version_major_routine'], array( $current, $new, $versioning ) );
		} else {
			$add( 'version_' . $diff, $w[ 'version_' . $diff ], array( $current, $new ) );
		}

		// Skipped versions.
		$in_range = isset( $ctx['versions_in_range'] ) ? (int) $ctx['versions_in_range'] : 0;
		if ( $in_range >= 2 ) {
			$add( 'versions_skipped', min( $w['skipped_max'], ( $in_range - 1 ) * $w['skipped_per_version'] ), array( $in_range ) );
		}

		// Tested up to.
		if ( ! empty( $ctx['tested'] ) && ! empty( $ctx['wp_version'] ) && version_compare( self::major_minor( $ctx['tested'] ), self::major_minor( $ctx['wp_version'] ), '<' ) ) {
			$add( 'tested_older', $w['tested_older'], array( (string) $ctx['tested'], (string) $ctx['wp_version'] ) );
		}

		// Release age.
		if ( ! empty( $ctx['last_updated'] ) && ! empty( $ctx['now'] ) ) {
			$days = ( (int) $ctx['now'] - (int) $ctx['last_updated'] ) / DAY_IN_SECONDS;
			if ( $days >= 0 && $days < $w['very_recent_days'] ) {
				$add( 'release_very_recent', $w['release_very_recent'], array( $w['very_recent_days'] ) );
			} elseif ( $days >= 0 && $days < $w['recent_days'] ) {
				$add( 'release_recent', $w['release_recent'], array( $w['recent_days'] ) );
			}
		}

		// Dependencies.
		$dependents = isset( $ctx['dependents'] ) ? array_values( (array) $ctx['dependents'] ) : array();
		if ( $dependents ) {
			$add( 'dependents', min( $w['dependents_max'], count( $dependents ) * $w['dependents_per_item'] ), array( implode( ', ', $dependents ) ) );
		}
		$requires_plugins = isset( $ctx['requires_plugins'] ) ? array_values( (array) $ctx['requires_plugins'] ) : array();
		if ( $requires_plugins ) {
			$add( 'requires_plugins', $w['requires_plugins'], array( implode( ', ', $requires_plugins ) ) );
		}

		// Category.
		if ( ! empty( $ctx['category'] ) && in_array( $ctx['category'], self::RISKY_CATEGORIES, true ) ) {
			$add( 'risky_category', $w['risky_category'], array( (string) $ctx['category'] ) );
		}

		// Information availability → confidence.
		$changelog_available = ! empty( $ctx['changelog_available'] );
		if ( ! $changelog_available ) {
			$add( 'no_changelog', 0 );
		}

		return $this->finish( $signals, $evidence, $changelog_available, $blocker, ! empty( $ctx['security'] ) );
	}

	/**
	 * Adds the evidence signals to the update signals and puts the score together.
	 *
	 * Also used to re-score a stored result.
	 *
	 * @param array[] $signals             Update and site signals (`source` update).
	 * @param array   $evidence            Evidence keyed by kind.
	 * @param bool    $changelog_available Whether the changelog for the range was found.
	 * @param bool    $blocker             Whether a requirement is not met.
	 * @param bool    $security            Whether the update includes a security fix.
	 * @return array{score: int, blocker: bool, signals: array, groups: array, confidence: string, urgency: string}
	 */
	public function finish( array $signals, array $evidence, $changelog_available, $blocker, $security ) {
		$w   = $this->weights();
		$add = static function ( $id, $points, array $args = array(), $source = 'update' ) use ( &$signals ) {
			$signals[] = array(
				'id'      => $id,
				'points'  => (int) $points,
				'args'    => $args,
				'message' => self::message( $id, $args ),
				'source'  => $source,
			);
		};

		// Evidence.
		if ( isset( $evidence['templates'] ) && is_array( $evidence['templates'] ) ) {
			$this->add_template_signals( $evidence['templates'], $w, $add );
		}
		$floor = null;
		if ( isset( $evidence['code'] ) && is_array( $evidence['code'] ) ) {
			$floor = $this->add_code_signals( $evidence['code'], $w, $add );
		}
		$cap = null;
		if ( isset( $evidence['forum'] ) && is_array( $evidence['forum'] ) ) {
			$cap = $this->add_forum_signals( $evidence['forum'], $w, $add );
		}
		$signals  = $this->apply_caps( $signals );
		$combined = self::combine( $signals );

		/**
		 * Filters the rule score after the kinds of evidence are combined.
		 *
		 * @param int     $score   Rule score (0–100).
		 * @param array   $groups  Points of each kind (`change`, `site`, `templates`, `code`, `forum`, `negative`).
		 * @param array[] $signals Signals.
		 */
		$score = (int) apply_filters( 'monomi_rule_score', $combined['score'], $combined['groups'], $signals );

		$confidence = $changelog_available ? 'medium' : 'low';
		if ( null !== $floor && self::confidence_rank( $floor ) > self::confidence_rank( $confidence ) ) {
			$confidence = $floor;
		}

		if ( null !== $cap && self::confidence_rank( $confidence ) > self::confidence_rank( $cap ) ) {
			$confidence = $cap;
		}

		return array(
			'score'            => max( 0, min( 100, $score ) ),
			'blocker'          => (bool) $blocker,
			'signals'          => $signals,
			'groups'           => $combined['groups'],
			'confidence'       => $confidence,
			'confidence_floor' => $floor,
			'confidence_cap'   => $cap,
			'urgency'          => $security ? 'security' : 'normal',
		);
	}

	/**
	 * Kind a signal counts toward: `change` (size and timing of the update), `site` (how this
	 * site depends on the plugin), or the evidence kind (`templates`, `code`, `forum`).
	 *
	 * @param array $signal Signal.
	 * @return string
	 */
	public static function group( array $signal ) {
		$source = isset( $signal['source'] ) ? (string) $signal['source'] : 'update';
		if ( 'update' !== $source ) {
			return $source;
		}
		return in_array( isset( $signal['id'] ) ? $signal['id'] : '', self::SITE_SIGNALS, true ) ? 'site' : 'change';
	}

	/**
	 * Puts the score together.
	 *
	 * Points are added up within each kind, then the kinds are combined as independent chances
	 * of trouble: score = 100 × (1 − Π(1 − kind / 100)). Negative points (evidence of safety)
	 * are taken off after combining.
	 *
	 * @param array[] $signals Signals (after the caps).
	 * @return array{score: int, groups: array<string, int>}
	 */
	public static function combine( array $signals ) {
		$groups = array(
			'change'    => 0,
			'site'      => 0,
			'templates' => 0,
			'code'      => 0,
			'forum'     => 0,
			'negative'  => 0,
		);
		foreach ( $signals as $signal ) {
			$points = isset( $signal['points'] ) ? (int) $signal['points'] : 0;
			if ( $points < 0 ) {
				$groups['negative'] += $points;
			} elseif ( $points > 0 ) {
				$group            = self::group( $signal );
				$groups[ $group ] = ( isset( $groups[ $group ] ) ? $groups[ $group ] : 0 ) + $points;
			}
		}
		$safe = 1.0;
		foreach ( $groups as $group => $points ) {
			if ( 'negative' !== $group ) {
				$safe *= 1 - max( 0, min( 100, $points ) ) / 100;
			}
		}
		$score = (int) round( 100 * ( 1 - $safe ) ) + $groups['negative'];
		return array(
			'score'  => max( 0, min( 100, $score ) ),
			'groups' => $groups,
		);
	}

	/**
	 * Adds the code diff signals.
	 *
	 * @param array    $code Code evidence (`status`, `signals`, `removed_public`).
	 * @param array    $w    Weights.
	 * @param callable $add  Signal adder.
	 * @return string|null Lowest confidence the evidence supports (medium when complete, high with usages).
	 */
	private function add_code_signals( array $code, array $w, callable $add ) {
		if ( ! isset( $code['status'], $code['signals'] ) || 'complete' !== $code['status'] ) {
			return null;
		}
		$used = 0;
		foreach ( self::CODE_SIGNALS as $key => $def ) {
			$count = isset( $code['signals'][ $key ] ) ? (int) $code['signals'][ $key ] : 0;
			if ( $count <= 0 ) {
				continue;
			}
			$used += $count;
			$add( $def[0], min( $w[ $def[1] . '_max' ], $count * $w[ $def[1] . '_per' ] ), array( $count ), 'code' );
		}
		$removed = isset( $code['removed_public'] ) ? (int) $code['removed_public'] : 0;
		if ( $removed >= $w['code_api_churn_threshold'] ) {
			$add( 'code_api_churn', $w['code_api_churn'], array( $removed ), 'code' );
		}
		$possible = isset( $code['signals']['possible'] ) ? (int) $code['signals']['possible'] : 0;
		if ( $possible > 0 ) {
			$add( 'code_possible_usage', 0, array( $possible ), 'code' );
		}
		if ( 0 === $used ) {
			// A finished analysis that found no usage is some evidence of safety.
			$add( 'code_no_usage', $w['code_no_usage'], array(), 'code' );
		}
		return $used > 0 ? 'high' : 'medium';
	}

	/**
	 * Adds the support forum signals.
	 *
	 * Points come only from reports seen after the release. When the forum cannot tell, no
	 * points are added and the confidence is capped at medium instead.
	 *
	 * @param array    $forum Forum evidence.
	 * @param array    $w     Weights.
	 * @param callable $add   Signal adder.
	 * @return string|null Highest confidence the evidence allows (null: no limit).
	 */
	private function add_forum_signals( array $forum, array $w, callable $add ) {
		$status = isset( $forum['status'] ) ? $forum['status'] : '';
		if ( in_array( $status, array( 'error', 'unavailable' ), true ) ) {
			$add( 'forum_unavailable', 0, array(), 'forum' );
			return 'medium';
		}
		if ( 'complete' !== $status ) {
			return null; // pending, skipped (not on wordpress.org).
		}
		$cap      = null;
		$bugs     = isset( $forum['bugs_after'] ) ? (int) $forum['bugs_after'] : 0;
		$mentions = isset( $forum['mentions_after'] ) ? (int) $forum['mentions_after'] : 0;
		$min      = max( 1, $w['forum_regression_min'] );
		$expected = self::expected_bug_reports( $forum, $w['forum_baseline_share'] );
		// Counted from the first report beyond the usual number plus one standard deviation.
		$threshold = max( $min, (int) ceil( $expected + sqrt( $expected ) ) );
		$shown     = (string) round( $expected, 1 );
		if ( $bugs >= $threshold ) {
			$add( 'forum_regressions', min( $w['forum_regression_max'], ( $bugs - $threshold + 1 ) * $w['forum_regression_per'] ), array( $bugs, $shown ), 'forum' );
		} elseif ( $bugs >= $min || ( $bugs > 0 && $expected >= 1 ) ) {
			// As many as the forum usually has: not a sign of trouble with this release.
			$add( 'forum_regressions_usual', 0, array( $bugs, $shown ), 'forum' );
		} elseif ( $bugs > 0 ) {
			// Too few to tell a regression from the usual reports.
			$add( 'forum_regressions_few', 0, array( $bugs, $mentions ), 'forum' );
			$cap = 'medium';
		}
		if ( $bugs >= $min && $mentions > 0 ) {
			// Reports naming this site's plugins or theme count whatever the forum's volume.
			$add( 'forum_mentions_installed', min( $w['forum_mention_max'], $mentions * $w['forum_mention_per'] ), array( $mentions ), 'forum' );
		}
		$after = isset( $forum['topics_after'] ) ? (int) $forum['topics_after'] : 0;
		if ( ! empty( $forum['comparable'] ) && isset( $forum['ratio'] ) && null !== $forum['ratio'] && $after >= $w['forum_spike_min_topics'] && $forum['ratio'] * 100 >= $w['forum_spike_percent'] ) {
			$add( 'forum_spike', $w['forum_spike'], array( (string) $forum['ratio'], $after ), 'forum' );
		}
		if ( ! empty( $forum['early'] ) ) {
			$add( 'forum_too_early', 0, array( (int) round( self::EARLY_HOURS ) ), 'forum' );
			$cap = 'medium';
		}
		return $cap;
	}

	/**
	 * Bug-like topics a forum usually gets in the period seen after the release.
	 *
	 * Topics per day come from `support_threads`, or from the topics per day before the release
	 * when that is higher and was seen long enough. `forum_baseline_share` of them count.
	 *
	 * @param array $forum Forum evidence.
	 * @param int   $share Usual share of bug-like topics, in percent.
	 * @return float
	 */
	public static function expected_bug_reports( array $forum, $share ) {
		$days = isset( $forum['days_after'] ) ? (float) $forum['days_after'] : 0.0;
		if ( $days <= 0 || $share <= 0 ) {
			return 0.0;
		}
		$per_day = isset( $forum['threads'] ) && null !== $forum['threads'] ? (int) $forum['threads'] / self::THREADS_DAYS : 0.0;
		if ( ! empty( $forum['comparable'] ) && isset( $forum['per_day_before'] ) && null !== $forum['per_day_before'] ) {
			$per_day = max( $per_day, (float) $forum['per_day_before'] );
		}
		return $per_day * $days * $share / 100;
	}

	/**
	 * Order of confidence values.
	 *
	 * @param string $confidence low|medium|high.
	 * @return int
	 */
	public static function confidence_rank( $confidence ) {
		$ranks = array(
			'low'    => 0,
			'medium' => 1,
			'high'   => 2,
		);
		return isset( $ranks[ $confidence ] ) ? $ranks[ $confidence ] : 0;
	}

	/**
	 * Adds the template override signals.
	 *
	 * @param array    $templates Template evidence (`status`, `counts`).
	 * @param array    $w         Weights.
	 * @param callable $add       Signal adder.
	 * @return void
	 */
	private function add_template_signals( array $templates, array $w, callable $add ) {
		if ( ! isset( $templates['status'], $templates['counts'] ) || 'complete' !== $templates['status'] ) {
			return;
		}
		$c        = $templates['counts'];
		$outdated = isset( $c['outdated_after_update'] ) ? (int) $c['outdated_after_update'] : 0;
		$already  = isset( $c['already_outdated'] ) ? (int) $c['already_outdated'] : 0;
		$changed  = isset( $c['source_changed'] ) ? (int) $c['source_changed'] : 0;
		$removed  = isset( $c['source_removed'] ) ? (int) $c['source_removed'] : 0;
		$critical = isset( $c['critical'] ) ? (int) $c['critical'] : 0;

		if ( $outdated > 0 ) {
			$add( 'template_outdated_after_update', min( $w['template_outdated_max'], $outdated * $w['template_outdated_per_file'] ), array( $outdated ), 'templates' );
		}
		if ( $critical > 0 ) {
			$add( 'template_critical_path', $w['template_critical'], array( $critical ), 'templates' );
		}
		if ( $already > 0 ) {
			$add( 'template_already_outdated', min( $w['template_already_max'], $already * $w['template_already_per_file'] ), array( $already ), 'templates' );
		}
		if ( $changed > 0 ) {
			$add( 'template_source_changed', min( $w['template_changed_max'], $changed * $w['template_changed_per_file'] ), array( $changed ), 'templates' );
		}
		if ( $removed > 0 ) {
			$add( 'template_source_removed', 0, array( $removed ), 'templates' );
		}
	}

	/**
	 * Limits the points each kind of evidence adds (`monomi_evidence_caps`).
	 *
	 * @param array[] $signals Signals.
	 * @return array[]
	 */
	private function apply_caps( array $signals ) {
		$caps = apply_filters( 'monomi_evidence_caps', self::DEFAULT_EVIDENCE_CAPS );
		$caps = array_merge( self::DEFAULT_EVIDENCE_CAPS, is_array( $caps ) ? $caps : array() );
		$used = array();
		foreach ( $signals as $i => $signal ) {
			$source = $signal['source'];
			if ( 'update' === $source || ! isset( $caps[ $source ] ) || $signal['points'] <= 0 ) {
				continue;
			}
			$left                    = max( 0, (int) $caps[ $source ] - ( isset( $used[ $source ] ) ? $used[ $source ] : 0 ) );
			$signals[ $i ]['points'] = min( $signal['points'], $left );
			$used[ $source ]         = ( isset( $used[ $source ] ) ? $used[ $source ] : 0 ) + $signals[ $i ]['points'];
		}
		return $signals;
	}

	/**
	 * Human-readable message for a signal, in the current locale.
	 * Results store the id and args so the text follows the viewer's language.
	 *
	 * @param string $id   Signal id.
	 * @param array  $args Arguments.
	 * @return string
	 */
	public static function message( $id, array $args = array() ) {
		$a = array_values( $args );
		$a = array_pad( $a, 3, '' );
		switch ( $id ) {
			case 'requires_wp':
				/* translators: 1: required WordPress version, 2: current WordPress version. */
				return sprintf( __( 'Requires WordPress %1$s, but this site runs %2$s.', 'monomi' ), $a[0], $a[1] );
			case 'requires_php':
				/* translators: 1: required PHP version, 2: current PHP version. */
				return sprintf( __( 'Requires PHP %1$s, but this site runs %2$s.', 'monomi' ), $a[0], $a[1] );
			case 'base':
				return __( 'Base risk of any update.', 'monomi' );
			case 'version_major':
				/* translators: 1: installed version, 2: new version. */
				return sprintf( __( 'Major version change (%1$s → %2$s).', 'monomi' ), $a[0], $a[1] );
			case 'version_major_routine':
				if ( 'calendar' === $a[2] ) {
					/* translators: 1: installed version, 2: new version. */
					return sprintf( __( 'New major version (%1$s → %2$s); this plugin numbers its versions by year, so it is weighed less than a major change.', 'monomi' ), $a[0], $a[1] );
				}
				/* translators: 1: installed version, 2: new version. */
				return sprintf( __( 'New major version (%1$s → %2$s); this plugin moves to a new major version after x.9 as a routine release, so it is weighed less than a major change.', 'monomi' ), $a[0], $a[1] );
			case 'version_minor':
				/* translators: 1: installed version, 2: new version. */
				return sprintf( __( 'Minor version change (%1$s → %2$s).', 'monomi' ), $a[0], $a[1] );
			case 'version_patch':
				/* translators: 1: installed version, 2: new version. */
				return sprintf( __( 'Patch-level change (%1$s → %2$s).', 'monomi' ), $a[0], $a[1] );
			case 'version_unknown':
				/* translators: 1: installed version, 2: new version. */
				return sprintf( __( 'Version format could not be compared (%1$s → %2$s).', 'monomi' ), $a[0], $a[1] );
			case 'versions_skipped':
				/* translators: %d: number of releases. */
				return sprintf( __( 'Jumps across %d releases at once.', 'monomi' ), (int) $a[0] );
			case 'tested_older':
				/* translators: 1: tested up to version, 2: current WordPress version. */
				return sprintf( __( 'Tested only up to WordPress %1$s (this site: %2$s).', 'monomi' ), $a[0], $a[1] );
			case 'release_very_recent':
				/* translators: %d: number of days. */
				return sprintf( __( 'Released less than %d days ago; early bugs may not be reported yet.', 'monomi' ), (int) $a[0] );
			case 'release_recent':
				/* translators: %d: number of days. */
				return sprintf( __( 'Released less than %d days ago.', 'monomi' ), (int) $a[0] );
			case 'dependents':
				/* translators: %s: comma-separated plugin slugs. */
				return sprintf( __( 'Other active plugins depend on this plugin: %s.', 'monomi' ), $a[0] );
			case 'requires_plugins':
				/* translators: %s: comma-separated plugin slugs. */
				return sprintf( __( 'Add-on of another plugin (%s); compatibility depends on both versions.', 'monomi' ), $a[0] );
			case 'risky_category':
				/* translators: %s: plugin category label. */
				return sprintf( __( 'Plugin type that often affects display or core flows (%s).', 'monomi' ), self::category_label( $a[0] ) );
			case 'no_changelog':
				return __( 'No changelog found for this version range; the score is less certain.', 'monomi' );
			case 'template_outdated_after_update':
				/* translators: %d: number of template files. */
				return sprintf( _n( '%d template overridden by the theme becomes outdated with this update.', '%d templates overridden by the theme become outdated with this update.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'template_critical_path':
				return __( 'Outdated overrides include checkout, cart, account or email templates.', 'monomi' );
			case 'template_already_outdated':
				/* translators: %d: number of template files. */
				return sprintf( _n( '%d template overridden by the theme is already outdated; the update widens the gap.', '%d templates overridden by the theme are already outdated; the update widens the gap.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'template_source_changed':
				/* translators: %d: number of template files. */
				return sprintf( _n( '%d template overridden by the theme is rewritten in the new version (no version tag to compare).', '%d templates overridden by the theme are rewritten in the new version (no version tag to compare).', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_removed_used':
				/* translators: %d: number of functions, classes, methods or constants. */
				return sprintf( _n( '%d function, class, method or constant removed in the new version is used directly by the theme, another plugin or a mu-plugin (possible fatal error).', '%d functions, classes, methods or constants removed in the new version are used directly by the theme, other plugins or mu-plugins (possible fatal errors).', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_removed_used_guarded':
				/* translators: %d: number of functions, classes, methods or constants. */
				return sprintf( _n( '%d removed function, class or method is used behind an existence check; the feature using it may stop silently.', '%d removed functions, classes or methods are used behind existence checks; the features using them may stop silently.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_signature_used':
				/* translators: %d: number of functions or methods. */
				return sprintf( _n( '%d function or method now requires more arguments than the theme, another plugin or a mu-plugin passes.', '%d functions or methods now require more arguments than the theme, other plugins or mu-plugins pass.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_hook_removed_used':
				/* translators: %d: number of hooks. */
				return sprintf( _n( '%d hook no longer fired by the new version is used by the theme, another plugin or a mu-plugin; what it adds or changes may disappear.', '%d hooks no longer fired by the new version are used by the theme, other plugins or mu-plugins; what they add or change may disappear.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_block_removed_used':
				/* translators: %d: number of blocks or shortcodes. */
				return sprintf( _n( '%d block or shortcode removed in the new version is used in the theme or in published posts.', '%d blocks or shortcodes removed in the new version are used in the theme or in published posts.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_handle_removed_used':
				/* translators: %d: number of script or style handles. */
				return sprintf( _n( '%d script or style handle removed in the new version is used by the theme, another plugin or a mu-plugin.', '%d script or style handles removed in the new version are used by the theme, other plugins or mu-plugins.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_deprecated_used':
				/* translators: %d: number of functions, methods or hooks. */
				return sprintf( _n( '%d function, method or hook deprecated in the new version is used by the theme, another plugin or a mu-plugin (notices only).', '%d functions, methods or hooks deprecated in the new version are used by the theme, other plugins or mu-plugins (notices only).', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_api_churn':
				/* translators: %d: number of removed functions, classes, methods, constants and hooks. */
				return sprintf( __( 'The new version removes %d public functions, classes, methods, constants or hooks.', 'monomi' ), (int) $a[0] );
			case 'code_possible_usage':
				/* translators: %d: number of names. */
				return sprintf( _n( '%d removed name may be used through an object method call or a REST URL (not verified; no points).', '%d removed names may be used through object method calls or REST URLs (not verified; no points).', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'code_no_usage':
				return __( 'The code diff finished and found no use of removed or changed code in the theme, other plugins or mu-plugins.', 'monomi' );
			case 'forum_regressions':
				if ( '' === $a[1] ) {
					// Stored results without a usual number.
					/* translators: %d: number of forum topics. */
					return sprintf( _n( '%d topic in the WordPress.org support forum since the new version was released looks like a bug report after updating.', '%d topics in the WordPress.org support forum since the new version was released look like bug reports after updating.', (int) $a[0], 'monomi' ), (int) $a[0] );
				}
				/* translators: 1: number of forum topics, 2: usual number for the forum's volume, such as 2.5. */
				return sprintf( _n( '%1$d topic in the WordPress.org support forum since the new version was released looks like a bug report after updating, more than usual for this forum (about %2$s).', '%1$d topics in the WordPress.org support forum since the new version was released look like bug reports after updating, more than usual for this forum (about %2$s).', (int) $a[0], 'monomi' ), (int) $a[0], $a[1] );
			case 'forum_regressions_usual':
				/* translators: 1: number of forum topics, 2: usual number for the forum's volume, such as 2.5. */
				return sprintf( _n( '%1$d forum topic since the release looks like a bug report; about as many as usual for this forum (about %2$s; no points).', '%1$d forum topics since the release look like bug reports; about as many as usual for this forum (about %2$s; no points).', (int) $a[0], 'monomi' ), (int) $a[0], $a[1] );
			case 'forum_regressions_few':
				/* translators: %d: number of forum topics. */
				return sprintf( _n( '%d forum topic since the release looks like a bug report; too few to tell (no points, lower confidence).', '%d forum topics since the release look like bug reports; too few to tell (no points, lower confidence).', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'forum_spike':
				/* translators: 1: ratio such as 2.8, 2: number of topics. */
				return sprintf( __( 'New forum topics per day are %1$s times what they were before the release (%2$d topics since).', 'monomi' ), $a[0], (int) $a[1] );
			case 'forum_mentions_installed':
				/* translators: %d: number of forum topics. */
				return sprintf( _n( '%d bug-like forum topic since the release names another plugin or the theme active on this site.', '%d bug-like forum topics since the release name other plugins or the theme active on this site.', (int) $a[0], 'monomi' ), (int) $a[0] );
			case 'forum_too_early':
				/* translators: %d: number of hours. */
				return sprintf( __( 'Released less than %d hours ago; the forum may not have reports yet (lower confidence).', 'monomi' ), (int) $a[0] );
			case 'forum_unavailable':
				return __( 'The support forum could not be read; reports after the release are unknown (lower confidence).', 'monomi' );
			case 'template_source_removed':
				/* translators: %d: number of template files. */
				return sprintf( _n( '%d template overridden by the theme no longer exists in the new version; the theme\'s copy may stop being used.', '%d templates overridden by the theme no longer exist in the new version; the theme\'s copies may stop being used.', (int) $a[0], 'monomi' ), (int) $a[0] );
		}
		return (string) $id;
	}

	/**
	 * Returns the effective weights.
	 *
	 * @return array<string, int>
	 */
	public function weights() {
		$weights = apply_filters( 'monomi_rule_weights', self::DEFAULT_WEIGHTS );
		return array_map( 'intval', array_merge( self::DEFAULT_WEIGHTS, is_array( $weights ) ? $weights : array() ) );
	}

	/**
	 * Classifies the difference between two versions.
	 *
	 * @param string $from Installed version.
	 * @param string $to   New version.
	 * @return string major|minor|patch|unknown
	 */
	public static function version_diff( $from, $to ) {
		$a = self::numeric_parts( $from );
		$b = self::numeric_parts( $to );
		if ( null === $a || null === $b ) {
			return 'unknown';
		}
		if ( $a[0] !== $b[0] ) {
			return 'major';
		}
		if ( $a[1] !== $b[1] ) {
			return 'minor';
		}
		return 'patch';
	}

	/**
	 * Returns [major, minor, patch] or null.
	 *
	 * @param string $version Version.
	 * @return int[]|null
	 */
	private static function numeric_parts( $version ) {
		if ( ! preg_match( '/^v?(\d+)(?:\.(\d+))?(?:\.(\d+))?/i', trim( (string) $version ), $m ) ) {
			return null;
		}
		return array( (int) $m[1], isset( $m[2] ) ? (int) $m[2] : 0, isset( $m[3] ) ? (int) $m[3] : 0 );
	}

	/**
	 * Reduces a version to "major.minor".
	 *
	 * @param string $version Version.
	 * @return string
	 */
	public static function major_minor( $version ) {
		$parts = self::numeric_parts( $version );
		return null === $parts ? (string) $version : $parts[0] . '.' . $parts[1];
	}

	/**
	 * Strips pre-release suffixes like "7.0-RC1" so requirement checks compare the release number.
	 *
	 * @param string $version Version.
	 * @return string
	 */
	private function normalize_wp( $version ) {
		return preg_replace( '/-.*$/', '', (string) $version );
	}

	/**
	 * Human label for a category.
	 *
	 * @param string $category Category id.
	 * @return string
	 */
	public static function category_label( $category ) {
		$labels = array(
			'page_builder' => __( 'page builder', 'monomi' ),
			'ecommerce'    => __( 'e-commerce', 'monomi' ),
			'cache'        => __( 'cache / optimization', 'monomi' ),
			'membership'   => __( 'membership', 'monomi' ),
		);
		return isset( $labels[ $category ] ) ? $labels[ $category ] : (string) $category;
	}
}
