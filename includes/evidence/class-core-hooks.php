<?php
/**
 * Core hooks: which hook names WordPress core fires itself.
 *
 * A core hook that a plugin stops firing is still fired by core, so it is not counted as removed.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Finds hook names fired by WordPress core.
 */
class Core_Hooks {

	/**
	 * Cache lifetime of a lookup (per WordPress version and set of names).
	 */
	const TTL = WEEK_IN_SECONDS;

	/**
	 * Calls that fire a hook (first argument is the name).
	 */
	const FIRERS = 'do_action|do_action_ref_array|do_action_deprecated|apply_filters|apply_filters_ref_array|apply_filters_deprecated';

	/**
	 * Returns the names of $names that WordPress core fires with a literal name.
	 *
	 * Reads core's PHP files as text, only when there are names to look for.
	 * Results are cached per WordPress version.
	 *
	 * @param string[]    $names Hook names.
	 * @param string|null $root  WordPress root (default ABSPATH; tests).
	 * @return string[]
	 */
	public static function fired( array $names, $root = null ) {
		$names = array_values( array_unique( array_filter( array_map( 'strval', $names ), 'strlen' ) ) );
		if ( ! $names ) {
			return array();
		}
		$root = trailingslashit( null === $root ? ABSPATH : $root );
		sort( $names );
		$key    = 'monomi_corehooks_' . md5( get_bloginfo( 'version' ) . '|' . $root . '|' . implode( "\n", $names ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$left  = array_fill_keys( $names, true );
		$found = array();
		foreach ( self::files( $root ) as $file ) {
			$code = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local core file.
			if ( false === $code ) {
				continue;
			}
			foreach ( array_keys( $left ) as $name ) {
				if ( false !== strpos( $code, $name ) && self::fires( $code, $name ) ) {
					$found[] = $name;
					unset( $left[ $name ] );
				}
			}
			if ( ! $left ) {
				break;
			}
		}
		sort( $found );
		set_transient( $key, $found, self::TTL );
		return $found;
	}

	/**
	 * Whether code fires a hook with this literal name.
	 *
	 * @param string $code PHP code.
	 * @param string $name Hook name.
	 * @return bool
	 */
	public static function fires( $code, $name ) {
		return (bool) preg_match( '/\b(?:' . self::FIRERS . ')\s*\(\s*([\'"])' . preg_quote( $name, '/' ) . '\1/', $code );
	}

	/**
	 * PHP files of core: the root, wp-includes and wp-admin.
	 *
	 * @param string $root WordPress root with a trailing slash.
	 * @return string[]
	 */
	private static function files( $root ) {
		$files = (array) glob( $root . '*.php' );
		foreach ( array( 'wp-includes', 'wp-admin' ) as $dir ) {
			if ( ! is_dir( $root . $dir ) ) {
				continue;
			}
			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) ) {
					$files[] = $file->getPathname();
				}
			}
		}
		return array_filter( $files, 'is_string' );
	}
}
