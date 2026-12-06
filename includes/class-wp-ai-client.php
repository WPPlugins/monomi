<?php
/**
 * Ai_Client implementation backed by the WordPress 7.0+ AI Client (Settings > Connectors).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps wp_ai_client_prompt().
 */
class Wp_Ai_Client implements Ai_Client {

	/**
	 * Whether AI is supported and a provider for text generation is configured.
	 *
	 * Uses wp_supports_ai() and is_supported_for_text_generation(), neither of which calls an API.
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! function_exists( 'wp_supports_ai' ) || ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}
		if ( ! wp_supports_ai() ) {
			return false;
		}
		try {
			return (bool) wp_ai_client_prompt( 'ping' )
				->as_json_response( array( 'type' => 'object' ) )
				->is_supported_for_text_generation();
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * Generates a JSON response with a schema-constrained output.
	 *
	 * @param string $prompt             User prompt.
	 * @param string $system_instruction System instruction.
	 * @param array  $schema             JSON schema.
	 * @return string|\WP_Error
	 */
	public function generate_json( $prompt, $system_instruction, array $schema ) {
		// Sampling and length options are left to the provider: many models reject them.
		if ( ! $this->is_available() ) {
			return new \WP_Error( 'monomi_ai_unavailable', __( 'No AI provider is configured in Settings > Connectors.', 'monomi' ) );
		}
		try {
			$result = wp_ai_client_prompt( $prompt )
				->using_system_instruction( $system_instruction )
				->as_json_response( $schema )
				->generate_text();
		} catch ( \Throwable $e ) {
			// The exception's text is not kept.
			$status = (int) $e->getCode();
			return new \WP_Error( 'monomi_ai_exception', __( 'The AI provider returned an error.', 'monomi' ), $status >= 100 && $status <= 599 ? array( 'status' => $status ) : null );
		}
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return (string) $result;
	}
}
