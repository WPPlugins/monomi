<?php
/**
 * Template override definitions (which plugin directory a theme can override, and where).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Known template override layouts plus the generic rule.
 */
class Template_Sources {

	/**
	 * Known layouts. Filterable with `monomi_template_sources`.
	 *
	 * Each entry: `source` (directory in the plugin), `theme` (directory in the theme),
	 * `versioned` (templates carry an `@version` tag), `critical` (path prefixes, relative
	 * to `source`, whose overrides affect core flows).
	 */
	const KNOWN = array(
		'woocommerce'         => array(
			array(
				'source'    => 'templates/',
				'theme'     => 'woocommerce/',
				'versioned' => true,
				'critical'  => array( 'checkout/', 'cart/', 'myaccount/', 'emails/' ),
			),
		),
		'the-events-calendar' => array(
			array(
				'source'    => 'src/views/v2/',
				'theme'     => 'tribe/events/v2/',
				'versioned' => true,
				'critical'  => array(),
			),
		),
		'learnpress'          => array(
			array(
				'source'    => 'templates/',
				'theme'     => 'learnpress/',
				'versioned' => true,
				'critical'  => array(),
			),
		),
	);

	/**
	 * Plugin directories checked by the generic rule (theme side: `{slug}/`).
	 */
	const GENERIC_DIRS = array( 'templates/', 'views/' );

	/**
	 * Override definitions for a plugin.
	 *
	 * @param string $slug       Plugin slug.
	 * @param string $plugin_dir Absolute plugin directory (for WooCommerce extensions' scan paths).
	 * @return array[] Definitions; `generic` is true for the generic rule.
	 */
	public static function for_plugin( $slug, $plugin_dir = '' ) {
		/**
		 * Filters the known template override definitions, keyed by plugin slug.
		 *
		 * @param array $sources Definitions (see Template_Sources::KNOWN).
		 */
		$known = apply_filters( 'monomi_template_sources', self::KNOWN );
		$known = is_array( $known ) ? $known : array();

		$out = array();
		if ( isset( $known[ $slug ] ) && is_array( $known[ $slug ] ) ) {
			foreach ( $known[ $slug ] as $def ) {
				$def = self::normalize( $def );
				if ( $def ) {
					$out[] = $def;
				}
			}
		}

		// WooCommerce extensions register their own template directories for the status screen;
		// themes override them under the WooCommerce template path.
		if ( 'woocommerce' !== $slug && '' !== $plugin_dir && has_filter( 'woocommerce_template_overrides_scan_paths' ) ) {
			$paths = apply_filters( 'woocommerce_template_overrides_scan_paths', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read only.
			$root  = trailingslashit( wp_normalize_path( $plugin_dir ) );
			foreach ( (array) $paths as $path ) {
				$path = trailingslashit( wp_normalize_path( (string) $path ) );
				if ( 0 !== strpos( $path, $root ) || $path === $root ) {
					continue;
				}
				$def = self::normalize(
					array(
						'source'    => substr( $path, strlen( $root ) ),
						'theme'     => self::woocommerce_template_path(),
						'versioned' => true,
					)
				);
				if ( $def ) {
					$out[] = $def;
				}
			}
		}

		if ( ! $out ) {
			foreach ( self::GENERIC_DIRS as $dir ) {
				$out[] = array(
					'source'    => $dir,
					'theme'     => $slug . '/',
					'versioned' => false,
					'critical'  => array(),
					'generic'   => true,
				);
			}
		} elseif ( 'woocommerce' === $slug ) {
			foreach ( $out as $i => $def ) {
				if ( 'woocommerce/' === $def['theme'] ) {
					$out[ $i ]['theme'] = self::woocommerce_template_path();
				}
			}
		}
		return $out;
	}

	/**
	 * WooCommerce's theme directory for overrides (`woocommerce_template_path`).
	 *
	 * @return string
	 */
	public static function woocommerce_template_path() {
		$path = (string) apply_filters( 'woocommerce_template_path', 'woocommerce/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, read only.
		$def  = self::normalize(
			array(
				'source' => 'x/',
				'theme'  => $path,
			)
		);
		return $def ? $def['theme'] : 'woocommerce/';
	}

	/**
	 * Validates one definition.
	 *
	 * @param mixed $def Definition.
	 * @return array|null
	 */
	private static function normalize( $def ) {
		if ( ! is_array( $def ) || empty( $def['source'] ) || empty( $def['theme'] ) ) {
			return null;
		}
		$source = self::clean_dir( $def['source'] );
		$theme  = self::clean_dir( $def['theme'] );
		if ( null === $source || null === $theme ) {
			return null;
		}
		return array(
			'source'    => $source,
			'theme'     => $theme,
			'versioned' => ! empty( $def['versioned'] ),
			'critical'  => isset( $def['critical'] ) ? array_values( array_filter( array_map( 'strval', (array) $def['critical'] ) ) ) : array(),
			'generic'   => false,
		);
	}

	/**
	 * Normalizes a relative directory ("a/b/"); rejects absolute paths and "..".
	 *
	 * @param mixed $dir Directory.
	 * @return string|null
	 */
	private static function clean_dir( $dir ) {
		$dir = trim( str_replace( '\\', '/', (string) $dir ), '/' );
		if ( '' === $dir ) {
			return null;
		}
		foreach ( explode( '/', $dir ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return null;
			}
		}
		return $dir . '/';
	}
}
