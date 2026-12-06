<?php
/**
 * REST API: monomi/v1/scores (GET), monomi/v1/analyze (POST), monomi/v1/jobs/{id} (GET),
 * monomi/v1/jobs/{id}/run (POST), monomi/v1/templates (GET).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
class Rest_Controller {

	const NAMESPACE_V1 = 'monomi/v1';

	/**
	 * Registers routes.
	 *
	 * @return void
	 */
	public static function register() {
		register_rest_route(
			self::NAMESPACE_V1,
			'/scores',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_scores' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/analyze',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'analyze' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'slug'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => array( self::class, 'sanitize_slug' ),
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
						'description' => 'Collect evidence (template overrides, code diff and usages, reports in the WordPress.org support forum).',
					),
					'skip'  => array(
						'type'        => 'array',
						'items'       => array(
							'type' => 'string',
							'enum' => array( 'templates', 'code', 'forum' ),
						),
						'default'     => array(),
						'description' => 'Evidence kinds not to collect.',
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>[a-z0-9]+)',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_job' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/jobs/(?P<id>[a-z0-9]+)/run',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'run_job' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
		register_rest_route(
			self::NAMESPACE_V1,
			'/templates',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_templates' ),
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
	}

	/**
	 * Permission callback. Cookie-authenticated requests are nonce-checked by core (X-WP-Nonce).
	 *
	 * @return bool|\WP_Error
	 */
	public static function permission() {
		if ( Plugin::current_user_can_use() ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'monomi' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Sanitizes a plugin slug (allows dots and underscores used by some plugins).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize_slug( $value ) {
		return preg_replace( '/[^A-Za-z0-9_\-.]/', '', (string) $value );
	}

	/**
	 * GET /scores.
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_scores() {
		$analyzer = Plugin::analyzer();
		return rest_ensure_response(
			array(
				'ai_available' => $analyzer->ai_available(),
				'items'        => $analyzer->list_scores(),
			)
		);
	}

	/**
	 * POST /analyze.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function analyze( \WP_REST_Request $request ) {
		$result = Plugin::analyzer()->analyze(
			(string) $request['slug'],
			array(
				'force'  => (bool) $request['force'],
				'use_ai' => (bool) $request['ai'],
				'deep'   => (bool) $request['deep'],
				'skip'   => (array) $request['skip'],
			)
		);
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * GET /jobs/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_job( \WP_REST_Request $request ) {
		$analyzer = Plugin::analyzer();
		$job      = $analyzer->jobs()->get( (string) $request['id'] );
		if ( ! $job ) {
			return new \WP_Error( 'monomi_job_not_found', __( 'The job was not found. It may have finished or expired.', 'monomi' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( $analyzer->job_status( $job ) );
	}

	/**
	 * POST /jobs/{id}/run: runs one slice.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function run_job( \WP_REST_Request $request ) {
		$analyzer = Plugin::analyzer();
		$job      = $analyzer->run_job( (string) $request['id'] );
		return is_wp_error( $job ) ? $job : rest_ensure_response( $analyzer->job_status( $job ) );
	}

	/**
	 * GET /templates: template overrides of the active theme (local comparison only).
	 *
	 * @return \WP_REST_Response
	 */
	public static function get_templates() {
		return rest_ensure_response(
			array(
				'theme'   => get_stylesheet(),
				'plugins' => Plugin::analyzer()->template_overrides(),
			)
		);
	}
}
