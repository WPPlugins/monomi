<?php
/**
 * Score composer: rule score + AI adjustment → final score, level, confidence, recommendation.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Composes the final result.
 */
class Score_Composer {

	/**
	 * Default level thresholds (lower bounds). Filterable with `monomi_level_thresholds`.
	 */
	const DEFAULT_THRESHOLDS = array(
		'medium' => 30,
		'high'   => 60,
	);

	/**
	 * Most the AI's correction moves the score, in percent of the distance to 100 or to 0.
	 */
	const AI_SHARE = 30;

	const AI_OK             = 'ok';
	const AI_NOT_CONFIGURED = 'not_configured';
	const AI_ERROR          = 'error';
	const AI_SKIPPED        = 'skipped';
	const AI_PENDING        = 'pending';

	const ACTION_UPDATE  = 'update';
	const ACTION_BACKUP  = 'backup_first';
	const ACTION_STAGING = 'staging';
	const ACTION_HOLD    = 'hold';

	/**
	 * Composes the final result.
	 *
	 * @param array                $rule      Result of Rule_Scorer::score().
	 * @param array|\WP_Error|null $ai        Validated AI result, error, or null when not run.
	 * @param string               $ai_status One of the AI_* constants.
	 * @return array
	 */
	public function compose( array $rule, $ai, $ai_status ) {
		$suggested = 0;
		$ai_data   = null;
		$ai_error  = null;

		$error = null;
		if ( is_array( $ai ) && self::AI_OK === $ai_status ) {
			$ai_data   = $ai;
			$suggested = isset( $ai['risk_adjustment'] ) ? (int) $ai['risk_adjustment'] : 0;
		} elseif ( $ai instanceof \WP_Error ) {
			$ai_status = self::AI_ERROR;
			$error     = self::describe_ai_error( $ai );
			$ai_error  = $error['message'];
		}

		$rule_score = (int) max( 0, min( 100, (int) $rule['score'] ) );
		// Evidence from this site (template overrides, code diff) is not outweighed by the AI's reading.
		$ai_held    = $suggested < 0 && self::has_site_evidence( $rule );
		$adjustment = $ai_held ? 0 : self::adjustment( $rule_score, $suggested );
		$score      = (int) max( 0, min( 100, $rule_score + $adjustment ) );
		$blocker    = ! empty( $rule['blocker'] );
		$level      = $blocker ? 'blocker' : $this->level( $score );

		$confidence = $this->confidence( $rule, $ai_data );
		$db         = $ai_data && ! empty( $ai_data['db_migration'] );
		$action     = $this->recommendation( $level, $confidence, $db );
		if ( self::has_signal( $rule, 'code_removed_used' ) && in_array( $action, array( self::ACTION_UPDATE, self::ACTION_BACKUP ), true ) ) {
			// Code the theme or another plugin calls is removed: possible fatal error.
			$action = self::ACTION_STAGING;
		}

		return array(
			'score'          => $score,
			'rule_score'     => $rule_score,
			'ai_adjustment'  => $adjustment,
			'ai_suggested'   => $suggested,
			'rule_groups'    => isset( $rule['groups'] ) ? $rule['groups'] : null,
			'scoring'        => Rule_Scorer::SCORING_VERSION,
			'level'          => $level,
			'confidence'     => $confidence,
			'urgency'        => isset( $rule['urgency'] ) ? $rule['urgency'] : 'normal',
			'blocker'        => $blocker,
			'recommendation' => $action,
			'rule_signals'   => isset( $rule['signals'] ) ? $rule['signals'] : array(),
			'ai'             => $ai_data,
			'ai_status'      => $ai_status,
			'ai_error'       => $ai_error,
			'ai_error_code'  => $error ? $error['code'] : null,
			'ai_error_http'  => $error ? $error['status'] : null,
			'ai_held'        => $ai_held,
		);
	}

	/**
	 * Rule signal sources that count as evidence from this site.
	 */
	const SITE_EVIDENCE_SOURCES = array( 'templates', 'code' );

	/**
	 * Whether the rule result has points from this site's evidence (template overrides, code diff).
	 * The AI's correction does not lower such a result.
	 *
	 * @param array $rule Rule result.
	 * @return bool
	 */
	public static function has_site_evidence( array $rule ) {
		foreach ( isset( $rule['signals'] ) ? (array) $rule['signals'] : array() as $signal ) {
			if ( is_array( $signal ) && isset( $signal['source'], $signal['points'] ) && (int) $signal['points'] > 0 && in_array( $signal['source'], self::SITE_EVIDENCE_SOURCES, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * What is kept of an AI error: a fixed message, the error code and the HTTP status (if any).
	 * The error's own text is not kept.
	 *
	 * @param \WP_Error $error Error.
	 * @return array{message: string, code: string, status: int|null}
	 */
	public static function describe_ai_error( \WP_Error $error ) {
		$code   = self::error_code( $error->get_error_code() );
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : null;
		return self::ai_error_text( $code, $status );
	}

	/**
	 * Fixed message for an AI error code.
	 *
	 * @param string   $code   Error code.
	 * @param int|null $status HTTP status.
	 * @return array{message: string, code: string, status: int|null}
	 */
	public static function ai_error_text( $code, $status = null ) {
		$code   = self::error_code( $code );
		$status = null !== $status && (int) $status >= 100 && (int) $status <= 599 ? (int) $status : null;
		$known  = array(
			'monomi_ai_unavailable'    => __( 'No AI provider is configured in Settings > Connectors.', 'monomi' ),
			'monomi_ai_invalid_json'   => __( 'The AI response was not valid JSON.', 'monomi' ),
			'monomi_ai_invalid_schema' => __( 'The AI response did not match the expected format.', 'monomi' ),
		);
		$text   = isset( $known[ $code ] ) ? $known[ $code ] : __( 'The AI provider returned an error.', 'monomi' );
		$detail = null !== $status
			/* translators: 1: error code, 2: HTTP status code. */
			? sprintf( __( 'code %1$s, HTTP %2$d', 'monomi' ), $code, $status )
			/* translators: %s: error code. */
			: sprintf( __( 'code %s', 'monomi' ), $code );
		return array(
			'message' => $text . ' (' . $detail . ')',
			'code'    => $code,
			'status'  => $status,
		);
	}

	/**
	 * Error code limited to safe characters.
	 *
	 * @param mixed $code Code.
	 * @return string
	 */
	private static function error_code( $code ) {
		$code = substr( (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $code ) ), 0, 64 );
		return '' !== $code ? $code : 'unknown';
	}

	/**
	 * Points the AI's `risk_adjustment` moves the rule score.
	 *
	 * The AI's maximum moves the score AI_SHARE of the distance to 100, its minimum the same
	 * share of the distance to 0, and values in between proportionally.
	 *
	 * @param int $rule_score Rule score (0–100).
	 * @param int $suggested  AI's risk_adjustment.
	 * @return int
	 */
	public static function adjustment( $rule_score, $suggested ) {
		$rule_score = max( 0, min( 100, (int) $rule_score ) );
		$suggested  = (int) $suggested;
		if ( $suggested > 0 ) {
			$move = ( 100 - $rule_score ) * min( 1, $suggested / Ai_Analyzer::ADJUSTMENT_MAX );
		} else {
			$move = -$rule_score * min( 1, $suggested / Ai_Analyzer::ADJUSTMENT_MIN );
		}
		$points = (int) round( $move * self::AI_SHARE / 100 );
		/**
		 * Filters the points the AI's correction moves the rule score.
		 *
		 * @param int $points     Points (negative lowers the score).
		 * @param int $rule_score Rule score.
		 * @param int $suggested  AI's risk_adjustment (−20 to +30).
		 */
		return (int) apply_filters( 'monomi_ai_adjustment', $points, $rule_score, $suggested );
	}

	/**
	 * Maps a score to a level.
	 *
	 * @param int $score Score.
	 * @return string low|medium|high
	 */
	public function level( $score ) {
		$t = apply_filters( 'monomi_level_thresholds', self::DEFAULT_THRESHOLDS );
		$t = array_merge( self::DEFAULT_THRESHOLDS, is_array( $t ) ? $t : array() );
		if ( $score >= (int) $t['high'] ) {
			return 'high';
		}
		if ( $score >= (int) $t['medium'] ) {
			return 'medium';
		}
		return 'low';
	}

	/**
	 * Final confidence: the AI's confidence, but never higher than "low" without a changelog
	 * or than the forum's cap, and never lower than the code diff's floor.
	 *
	 * @param array      $rule Rule result.
	 * @param array|null $ai   AI result.
	 * @return string
	 */
	private function confidence( array $rule, $ai ) {
		$rule_conf = isset( $rule['confidence'] ) ? $rule['confidence'] : 'low';
		if ( 'low' === $rule_conf || ! $ai ) {
			$confidence = $rule_conf;
		} else {
			$confidence = isset( $ai['confidence'] ) ? $ai['confidence'] : $rule_conf;
		}
		// The forum caps it when it could not tell (unread, too early, a single report).
		$cap = isset( $rule['confidence_cap'] ) ? $rule['confidence_cap'] : null;
		if ( null !== $cap && Rule_Scorer::confidence_rank( $confidence ) > Rule_Scorer::confidence_rank( $cap ) ) {
			$confidence = $cap;
		}
		// A finished code diff sets a floor: medium, or high when usages were found.
		$floor = isset( $rule['confidence_floor'] ) ? $rule['confidence_floor'] : null;
		if ( null !== $floor && Rule_Scorer::confidence_rank( $floor ) > Rule_Scorer::confidence_rank( $confidence ) ) {
			$confidence = $floor;
		}
		return $confidence;
	}

	/**
	 * Whether the rule result has a signal.
	 *
	 * @param array  $rule Rule result.
	 * @param string $id   Signal id.
	 * @return bool
	 */
	private static function has_signal( array $rule, $id ) {
		foreach ( isset( $rule['signals'] ) ? $rule['signals'] : array() as $signal ) {
			if ( isset( $signal['id'] ) && $id === $signal['id'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Recommended action.
	 *
	 * @param string $level        Level.
	 * @param string $confidence   Confidence.
	 * @param bool   $db_migration Whether the update migrates the database.
	 * @return string One of the ACTION_* constants.
	 */
	public function recommendation( $level, $confidence, $db_migration ) {
		switch ( $level ) {
			case 'blocker':
				$action = self::ACTION_HOLD;
				break;
			case 'high':
				$action = self::ACTION_STAGING;
				break;
			case 'medium':
				$action = self::ACTION_BACKUP;
				break;
			default:
				$action = ( 'low' === $confidence || $db_migration ) ? self::ACTION_BACKUP : self::ACTION_UPDATE;
		}
		return (string) apply_filters( 'monomi_recommendation', $action, $level, $confidence, $db_migration );
	}

	/**
	 * Labels for UI.
	 *
	 * @return array<string, string>
	 */
	public static function action_labels() {
		return array(
			self::ACTION_UPDATE  => __( 'OK to update', 'monomi' ),
			self::ACTION_BACKUP  => __( 'Update after taking a backup', 'monomi' ),
			self::ACTION_STAGING => __( 'Test on staging first', 'monomi' ),
			self::ACTION_HOLD    => __( 'Hold', 'monomi' ),
		);
	}

	/**
	 * Level labels for UI.
	 *
	 * @return array<string, string>
	 */
	public static function level_labels() {
		return array(
			'low'     => __( 'Low', 'monomi' ),
			'medium'  => __( 'Medium', 'monomi' ),
			'high'    => __( 'High', 'monomi' ),
			'blocker' => __( 'Blocker', 'monomi' ),
		);
	}

	/**
	 * Confidence labels for UI.
	 *
	 * @return array<string, string>
	 */
	public static function confidence_labels() {
		return array(
			'low'    => __( 'Low', 'monomi' ),
			'medium' => __( 'Medium', 'monomi' ),
			'high'   => __( 'High', 'monomi' ),
		);
	}
}
