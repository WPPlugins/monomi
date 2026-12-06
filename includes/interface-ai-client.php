<?php
/**
 * AI client abstraction (lets tests replace the WordPress AI Client).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal AI client used by the analyzer.
 */
interface Ai_Client {

	/**
	 * Whether text generation is available (deterministic, makes no API call).
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Generates a JSON response.
	 *
	 * @param string $prompt             User prompt.
	 * @param string $system_instruction System instruction.
	 * @param array  $schema             JSON schema.
	 * @return string|\WP_Error JSON text or error.
	 */
	public function generate_json( $prompt, $system_instruction, array $schema );
}
