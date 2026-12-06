<?php
/**
 * Plugins screen: risk badge in each update notice row (in_plugin_update_message-{file}).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Admin;

use MT8\Monomi\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin row badges.
 */
class Plugin_Row {

	/**
	 * Stored rows keyed by plugin file (filled once per request).
	 *
	 * @var array|null
	 */
	private static $rows = null;

	/**
	 * Registers hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'load-plugins.php', array( self::class, 'hook_rows' ) );
	}

	/**
	 * Adds an update-message hook for each plugin with a pending update.
	 *
	 * @return void
	 */
	public static function hook_rows() {
		if ( ! Plugin::current_user_can_use() ) {
			return;
		}
		self::$rows = array();
		foreach ( Plugin::analyzer()->list_scores() as $row ) {
			self::$rows[ $row['file'] ] = $row;
			add_action( 'in_plugin_update_message-' . $row['file'], array( self::class, 'render' ), 20, 2 );
		}
	}

	/**
	 * Prints the badge.
	 *
	 * @param array  $plugin_data Plugin data.
	 * @param object $response    Update response.
	 * @return void
	 */
	public static function render( $plugin_data, $response ) {
		unset( $response );
		$file = isset( $plugin_data['plugin'] ) ? $plugin_data['plugin'] : '';
		if ( ! isset( self::$rows[ $file ] ) ) {
			return;
		}
		$row = self::$rows[ $file ];
		echo ' <span class="monomi-inline">' . Admin_Page::badge( $row['result'], $row['slug'] ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in badge().
	}
}
