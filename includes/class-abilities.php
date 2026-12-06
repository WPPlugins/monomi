<?php
/**
 * Abilities API: monomi/get-scores, monomi/analyze, monomi/get-job, monomi/get-template-overrides
 * (callable from AI agents / MCP).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Registers abilities.
 */
class Abilities {

	const CATEGORY = 'monomi';

	/**
	 * Registers the ability category.
	 *
	 * @return void
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Update risk', 'monomi' ),
				'description' => __( 'Risk scores for pending plugin updates.', 'monomi' ),
			)
		);
	}

	/**
	 * Registers abilities.
	 *
	 * @return void
	 */
	public static function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'monomi/get-scores',
			array(
				'label'               => __( 'Get update risk scores', 'monomi' ),
				'description'         => __( 'Lists plugins with pending updates and their latest risk score (0-100), level, confidence and recommended action. Does not call AI.', 'monomi' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'ai_available' => array( 'type' => 'boolean' ),
						'items'        => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'get_scores' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_use' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'monomi/analyze',
			array(
				'label'               => __( 'Analyze update risk', 'monomi' ),
				'description'         => __( 'Analyzes the risk of applying the pending update of a plugin, including theme template overrides it makes outdated, code it removes or changes that the theme, other plugins or mu-plugins use (with file and line), and bug reports in the plugin\'s WordPress.org support forum since the release. Uses the AI provider configured in Settings > Connectors when available (may incur provider cost); cached per version and environment. If evidence collection does not finish in time, returns a job id to continue with monomi/get-job.', 'monomi' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'slug'  => array(
							'type'        => 'string',
							'description' => 'Plugin slug with a pending update.',
						),
						'force' => array(
							'type'    => 'boolean',
							'default' => false,
						),
						'ai'    => array(
							'type'    => 'boolean',
							'default' => true,
						),
						'deep'  => array(
							'type'        => 'boolean',
							'default'     => true,
							'description' => 'Collect evidence (template overrides, the code diff with the new version downloaded from WordPress.org, and bug reports in its WordPress.org support forum since the release). When it does not finish in time, the result is {job_id, status: "running"}; continue with monomi/get-job.',
						),
						'skip'  => array(
							'type'        => 'array',
							'items'       => array(
								'type' => 'string',
								'enum' => array( 'templates', 'code', 'forum' ),
							),
							'description' => 'Evidence kinds not to collect.',
						),
					),
					'required'             => array( 'slug' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'analyze' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_use' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		self::register_evidence_abilities();
	}

	/**
	 * Registers the evidence abilities (jobs, template overrides).
	 *
	 * @return void
	 */
	private static function register_evidence_abilities() {
		wp_register_ability(
			'monomi/get-job',
			array(
				'label'               => __( 'Continue an update risk analysis', 'monomi' ),
				'description'         => __( 'Runs the next part of an analysis job started by monomi/analyze and returns its state. When the status is "complete", the result is included.', 'monomi' ),
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'job_id' => array(
							'type'        => 'string',
							'description' => 'Job id returned by monomi/analyze.',
						),
					),
					'required'             => array( 'job_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( self::class, 'get_job' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_use' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);

		wp_register_ability(
			'monomi/get-template-overrides',
			array(
				'label'               => __( 'Get template overrides', 'monomi' ),
				'description'         => __( 'Lists the active theme\'s overrides of plugin templates (WooCommerce, The Events Calendar, LearnPress and generic ones) and whether they are already outdated. Local only; makes no external requests.', 'monomi' ),
				'category'            => self::CATEGORY,
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'theme'   => array( 'type' => 'string' ),
						'plugins' => array( 'type' => 'array' ),
					),
				),
				'execute_callback'    => array( self::class, 'get_template_overrides' ),
				'permission_callback' => array( Plugin::class, 'current_user_can_use' ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => true,
					),
				),
			)
		);
	}

	/**
	 * Execute: get-scores.
	 *
	 * @return array
	 */
	public static function get_scores() {
		$analyzer = Plugin::analyzer();
		return array(
			'ai_available' => $analyzer->ai_available(),
			'items'        => $analyzer->list_scores(),
		);
	}

	/**
	 * Execute: analyze.
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public static function analyze( $input ) {
		$input  = is_array( $input ) ? $input : array();
		$result = Plugin::analyzer()->analyze(
			Rest_Controller::sanitize_slug( isset( $input['slug'] ) ? $input['slug'] : '' ),
			array(
				'force'  => ! empty( $input['force'] ),
				'use_ai' => ! isset( $input['ai'] ) || (bool) $input['ai'],
				'deep'   => ! isset( $input['deep'] ) || (bool) $input['deep'],
				'skip'   => isset( $input['skip'] ) && is_array( $input['skip'] ) ? array_map( 'strval', $input['skip'] ) : array(),
			)
		);
		if ( is_array( $result ) && ! empty( $result['job'] ) ) {
			return array(
				'job_id' => $result['job']['id'],
				'status' => 'running',
				'result' => $result,
			);
		}
		return $result;
	}

	/**
	 * Execute: get-job (runs the next slice).
	 *
	 * @param array $input Input.
	 * @return array|\WP_Error
	 */
	public static function get_job( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$id       = isset( $input['job_id'] ) ? preg_replace( '/[^a-z0-9]/', '', (string) $input['job_id'] ) : '';
		$analyzer = Plugin::analyzer();
		$job      = $analyzer->run_job( $id );
		return is_wp_error( $job ) ? $job : $analyzer->job_status( $job );
	}

	/**
	 * Execute: get-template-overrides.
	 *
	 * @return array
	 */
	public static function get_template_overrides() {
		return array(
			'theme'   => get_stylesheet(),
			'plugins' => Plugin::analyzer()->template_overrides(),
		);
	}
}
