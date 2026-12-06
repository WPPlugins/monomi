<?php
/**
 * Collector: pending plugin updates, environment summary and changelog.
 *
 * External requests: only plugins_api() (api.wordpress.org, core standard).
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Collects inputs for the scorers.
 */
class Collector {

	/**
	 * Cache lifetime for plugins_api() results.
	 */
	const INFO_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Known slugs per category. Filterable with `monomi_plugin_categories`.
	 */
	const KNOWN_CATEGORIES = array(
		'page_builder' => array( 'elementor', 'elementor-pro', 'beaver-builder-lite-version', 'bb-plugin', 'js_composer', 'divi-builder', 'siteorigin-panels', 'brizy', 'oxygen', 'breakdance', 'bricks', 'kadence-blocks', 'spectra', 'ultimate-addons-for-gutenberg', 'generateblocks', 'otter-blocks', 'stackable-ultimate-gutenberg-blocks', 'snow-monkey-blocks' ),
		'ecommerce'    => array( 'woocommerce', 'easy-digital-downloads', 'wp-e-commerce', 'woocommerce-payments', 'woocommerce-gateway-stripe', 'woo-gutenberg-products-block', 'welcart', 'usc-e-shop' ),
		'cache'        => array( 'wp-rocket', 'w3-total-cache', 'wp-super-cache', 'litespeed-cache', 'wp-fastest-cache', 'autoptimize', 'sg-cachepress', 'breeze', 'cache-enabler', 'wp-optimize', 'perfmatters', 'flying-press', 'nitropack' ),
		'membership'   => array( 'memberpress', 'paid-memberships-pro', 'ultimate-member', 'restrict-content', 'members', 'wp-members', 's2member', 'simple-membership', 'learnpress', 'sfwd-lms', 'lifterlms', 'buddypress', 'bbpress' ),
	);

	/**
	 * Tag keywords per category (matched against plugins_api tags).
	 */
	const TAG_KEYWORDS = array(
		'page_builder' => array( 'page builder', 'page-builder', 'pagebuilder', 'builder' ),
		'ecommerce'    => array( 'ecommerce', 'e-commerce', 'shop', 'store', 'cart', 'checkout', 'payment' ),
		'cache'        => array( 'cache', 'caching', 'minify' ),
		'membership'   => array( 'membership', 'members', 'subscription', 'paywall', 'lms' ),
	);

	/**
	 * Tags of developer tools (debugging, profiling, cron viewers). Such plugins often also tag
	 * what they inspect ("performance", "woocommerce"), so their tags do not set a category.
	 */
	const DEVELOPER_TAGS = array( 'debug', 'debugging', 'debug-bar', 'development', 'developer', 'developer-tools', 'profiler', 'profiling' );

	/**
	 * Major versions at or above this are years (calendar versioning, such as 2026.1).
	 */
	const CALENDAR_MAJOR = 2000;

	/**
	 * Changelog parser.
	 *
	 * @var Changelog_Parser
	 */
	private $parser;

	/**
	 * Constructor.
	 *
	 * @param Changelog_Parser $parser Parser.
	 */
	public function __construct( Changelog_Parser $parser ) {
		$this->parser = $parser;
	}

	/**
	 * Pending plugin updates keyed by slug.
	 *
	 * @return array<string, array{file: string, slug: string, name: string, current_version: string, new_version: string, update: object}>
	 */
	public function pending_updates() {
		$transient = get_site_transient( 'update_plugins' );
		if ( ! is_object( $transient ) || empty( $transient->response ) || ! is_array( $transient->response ) ) {
			return array();
		}
		$plugins = $this->installed_plugins();
		$out     = array();
		foreach ( $transient->response as $file => $update ) {
			$update = (object) $update;
			if ( ! isset( $plugins[ $file ] ) || empty( $update->new_version ) ) {
				continue;
			}
			$slug         = self::slug_for( $file, $update );
			$out[ $slug ] = array(
				'file'            => $file,
				'slug'            => $slug,
				'name'            => $plugins[ $file ]['Name'],
				'current_version' => (string) $plugins[ $file ]['Version'],
				'new_version'     => (string) $update->new_version,
				'update'          => $update,
			);
		}
		return $out;
	}

	/**
	 * Builds the full context for one pending update.
	 *
	 * @param array $pending Item from pending_updates().
	 * @param array $env     Result of environment().
	 * @return array
	 */
	public function context( array $pending, array $env ) {
		$update  = $pending['update'];
		$info    = $this->plugin_info( $pending['slug'] );
		$plugins = $this->installed_plugins();
		$file    = $pending['file'];

		$changelog = '';
		if ( $info && isset( $info->sections['changelog'] ) ) {
			$changelog = (string) $info->sections['changelog'];
		}
		$range = $this->parser->extract(
			$changelog,
			$pending['current_version'],
			$pending['new_version'],
			(int) apply_filters( 'monomi_changelog_max_length', Changelog_Parser::DEFAULT_MAX_LENGTH )
		);

		$upgrade_notice = '';
		if ( ! empty( $update->upgrade_notice ) ) {
			$upgrade_notice = wp_strip_all_tags( (string) $update->upgrade_notice );
		}

		$requires         = $this->first_non_empty( isset( $update->requires ) ? $update->requires : null, $info ? $info->requires ?? null : null );
		$requires_php     = $this->first_non_empty( isset( $update->requires_php ) ? $update->requires_php : null, $info ? $info->requires_php ?? null : null );
		$tested           = $this->first_non_empty( isset( $update->tested ) ? $update->tested : null, $info ? $info->tested ?? null : null );
		$requires_plugins = $this->requires_plugins( isset( $plugins[ $file ] ) ? $plugins[ $file ] : array() );

		$last_updated = null;
		if ( $info && ! empty( $info->last_updated ) ) {
			$ts           = strtotime( (string) $info->last_updated );
			$last_updated = $ts ? $ts : null;
		}

		$released = ( $info && ! empty( $info->versions ) ) ? self::count_releases_between( (array) $info->versions, $pending['current_version'], $pending['new_version'] ) : 0;

		$tags = ( $info && ! empty( $info->tags ) && is_array( $info->tags ) ) ? array_keys( $info->tags ) : array();

		return array(
			'slug'                => $pending['slug'],
			'file'                => $file,
			'name'                => $pending['name'],
			'current_version'     => $pending['current_version'],
			'new_version'         => $pending['new_version'],
			'requires'            => $requires,
			'requires_php'        => $requires_php,
			'tested'              => $tested,
			'wp_version'          => $env['wp_version'],
			'php_version'         => $env['php_version'],
			'last_updated'        => $last_updated,
			'now'                 => time(),
			'changelog_available' => $range['available'],
			'changelog_text'      => $range['text'],
			'changelog_truncated' => $range['truncated'],
			'versions_in_range'   => max( $range['versions_in_range'], $released ),
			'security'            => $range['security'] || $this->parser->mentions_security( $upgrade_notice ),
			'upgrade_notice'      => $upgrade_notice,
			'requires_plugins'    => $requires_plugins,
			'dependents'          => $this->dependents( $pending['slug'], $file ),
			'category'            => self::detect_category( $pending['slug'], $tags, $requires_plugins ),
			'versioning'          => $info && ! empty( $info->versions ) ? self::versioning( (array) $info->versions ) : null,
			'info_available'      => (bool) $info,
			// For the forum: latest version on wp.org (released at last_updated) and support thread counts.
			'latest_version'      => $info && isset( $info->version ) ? (string) $info->version : null,
			'support_threads'     => $info && isset( $info->threads ) ? (int) $info->threads : null,
			'support_resolved'    => $info && isset( $info->resolved ) ? (int) $info->resolved : null,
		);
	}

	/**
	 * Environment summary used for AI and the cache key. Never includes URLs, users, content or options.
	 *
	 * @param bool $include_plugins Whether to include the active plugin list.
	 * @return array
	 */
	public function environment( $include_plugins = true ) {
		$theme   = wp_get_theme();
		$plugins = $this->installed_plugins();
		$active  = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( isset( $plugins[ $file ] ) ) {
				$active[] = array(
					'slug'    => self::slug_for( $file, null ),
					'version' => (string) $plugins[ $file ]['Version'],
				);
			}
		}
		usort(
			$active,
			static function ( $a, $b ) {
				return strcmp( $a['slug'], $b['slug'] );
			}
		);

		$env = array(
			'wp_version'     => (string) get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'theme'          => $theme->exists() ? $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' ) : '',
			'active_plugins' => $active,
		);
		// The hash always covers the plugin list, even when it is not sent to AI.
		$env['hash'] = self::env_hash( $env, PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION );
		if ( ! $include_plugins ) {
			$env['active_plugins'] = array();
		}
		return $env;
	}

	/**
	 * Fingerprint of the environment a result was analyzed in. PHP counts only as major.minor,
	 * so the web server and WP-CLI with different patch releases (8.3.30, 8.3.37) agree.
	 *
	 * @param array       $env Environment with the full active plugin list (wp_version, php_version, theme, active_plugins).
	 * @param string|null $php PHP version to use instead of $env['php_version'] (only major.minor is kept).
	 * @return string
	 */
	public static function env_hash( array $env, $php = null ) {
		return self::hash_of( $env, self::php_branch( null === $php ? (string) $env['php_version'] : (string) $php ) );
	}

	/**
	 * Hashes Monomi 0.9.0 could have stored for this environment: the same as env_hash(), but
	 * with the full PHP version. The patch release may differ from the running one (results
	 * made from the web, upgraded from WP-CLI), so every patch of the same major.minor counts.
	 *
	 * @param array $env Environment with the full active plugin list.
	 * @return string[]
	 */
	public static function legacy_env_hashes( array $env ) {
		$branch   = self::php_branch( (string) $env['php_version'] );
		$hashes   = array( self::hash_of( $env, (string) $env['php_version'] ) );
		$hashes[] = self::hash_of( $env, $branch );
		for ( $patch = 0; $patch < 100; $patch++ ) {
			$hashes[] = self::hash_of( $env, $branch . '.' . $patch );
		}
		return array_values( array_unique( $hashes ) );
	}

	/**
	 * Major.minor of a PHP version ("8.3.30" → "8.3").
	 *
	 * @param string $version PHP version.
	 * @return string
	 */
	public static function php_branch( $version ) {
		return preg_match( '/^(\d+)\.(\d+)/', $version, $m ) ? $m[1] . '.' . $m[2] : $version;
	}

	/**
	 * Hash of the environment fields with the given PHP version.
	 *
	 * @param array  $env Environment.
	 * @param string $php PHP version.
	 * @return string
	 */
	private static function hash_of( array $env, $php ) {
		$fields = array(
			'wp_version'     => isset( $env['wp_version'] ) ? $env['wp_version'] : '',
			'php_version'    => $php,
			'theme'          => isset( $env['theme'] ) ? $env['theme'] : '',
			'active_plugins' => isset( $env['active_plugins'] ) ? $env['active_plugins'] : array(),
		);
		return md5( (string) wp_json_encode( $fields ) );
	}

	/**
	 * Fetches (and caches) plugin information from api.wordpress.org.
	 *
	 * @param string $slug Slug.
	 * @return object|null
	 */
	public function plugin_info( $slug ) {
		$key    = 'monomi_info_' . md5( $slug );
		$cached = get_transient( $key );
		// Entries without the fields the forum needs are fetched again.
		if ( is_array( $cached ) && array_key_exists( 'info', $cached ) && ( ! is_array( $cached['info'] ) || array_key_exists( 'version', $cached['info'] ) ) ) {
			return $cached['info'] ? (object) $cached['info'] : null;
		}

		if ( ! function_exists( 'plugins_api' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		}
		$info = plugins_api(
			'plugin_information',
			array(
				'slug'   => $slug,
				'fields' => array(
					'sections'                 => true,
					'last_updated'             => true,
					'tags'                     => true,
					'requires'                 => true,
					'requires_php'             => true,
					'tested'                   => true,
					'versions'                 => true,
					'support_threads'          => true,
					'support_threads_resolved' => true,
					'reviews'                  => false,
					'banners'                  => false,
					'icons'                    => false,
					'screenshots'              => false,
					'description'              => false,
					'short_description'        => false,
					'contributors'             => false,
					'ratings'                  => false,
					'downloadlink'             => false,
					'donate_link'              => false,
				),
			)
		);
		if ( is_wp_error( $info ) || ! is_object( $info ) ) {
			// Not on wp.org (e.g. premium plugin) or the API failed: cache the miss briefly.
			set_transient( $key, array( 'info' => null ), HOUR_IN_SECONDS );
			return null;
		}
		$keep = array(
			'slug'         => isset( $info->slug ) ? $info->slug : $slug,
			'requires'     => isset( $info->requires ) ? $info->requires : null,
			'requires_php' => isset( $info->requires_php ) ? $info->requires_php : null,
			'tested'       => isset( $info->tested ) ? $info->tested : null,
			'last_updated' => isset( $info->last_updated ) ? $info->last_updated : null,
			'version'      => isset( $info->version ) ? (string) $info->version : null,
			'threads'      => isset( $info->support_threads ) ? (int) $info->support_threads : null,
			'resolved'     => isset( $info->support_threads_resolved ) ? (int) $info->support_threads_resolved : null,
			'tags'         => isset( $info->tags ) ? (array) $info->tags : array(),
			'versions'     => isset( $info->versions ) && is_array( $info->versions ) ? array_map( 'strval', array_keys( $info->versions ) ) : array(),
			'sections'     => array(
				'changelog' => isset( $info->sections['changelog'] ) ? $info->sections['changelog'] : '',
			),
		);
		set_transient( $key, array( 'info' => $keep ), self::INFO_TTL );
		return (object) $keep;
	}

	/**
	 * Detects the plugin category from its slug, the plugins it requires and its wp.org tags.
	 * Tags of developer tools do not set a category.
	 *
	 * @param string   $slug             Slug.
	 * @param string[] $tags             Tags.
	 * @param string[] $requires_plugins Slugs from the Requires Plugins header.
	 * @return string|null
	 */
	public static function detect_category( $slug, array $tags = array(), array $requires_plugins = array() ) {
		$known = apply_filters( 'monomi_plugin_categories', self::KNOWN_CATEGORIES );
		foreach ( (array) $known as $category => $slugs ) {
			if ( in_array( $slug, (array) $slugs, true ) ) {
				return $category;
			}
		}
		// Add-ons of an e-commerce plugin (payment gateways, shipping) declare it in Requires Plugins.
		// A "woocommerce" tag alone only says the plugin works with it.
		if ( isset( $known['ecommerce'] ) && array_intersect( array_map( 'strval', $requires_plugins ), (array) $known['ecommerce'] ) ) {
			return 'ecommerce';
		}
		$tags = array_map( 'strtolower', array_map( 'strval', $tags ) );
		if ( array_intersect( $tags, self::DEVELOPER_TAGS ) ) {
			return null;
		}
		foreach ( self::TAG_KEYWORDS as $category => $keywords ) {
			foreach ( $tags as $tag ) {
				if ( in_array( str_replace( '-', ' ', $tag ), $keywords, true ) || in_array( $tag, $keywords, true ) ) {
					return $category;
				}
			}
		}
		return null;
	}

	/**
	 * How the plugin numbers its releases, from its released versions.
	 *
	 * - `decimal`: each of the last three finished major versions ran x.0 … x.9 and then moved
	 *   to the next major. A new major
	 *   version is a routine release, not a sign of breaking changes.
	 * - `calendar`: the major version is a year (2026.1).
	 * - null: anything else (the major version is taken as a bigger change).
	 *
	 * @param string[] $versions Released versions (plugins_api "versions").
	 * @return string|null
	 */
	public static function versioning( array $versions ) {
		$max_minor = array();
		foreach ( $versions as $version ) {
			if ( ! preg_match( '/^(\d+)(?:\.(\d+))?(?:\.\d+)*$/', (string) $version, $m ) ) {
				continue;
			}
			$major               = (int) $m[1];
			$minor               = isset( $m[2] ) ? (int) $m[2] : 0;
			$max_minor[ $major ] = isset( $max_minor[ $major ] ) ? max( $max_minor[ $major ], $minor ) : $minor;
		}
		if ( ! $max_minor ) {
			return null;
		}
		ksort( $max_minor );
		$majors = array_keys( $max_minor );
		if ( end( $majors ) >= self::CALENDAR_MAJOR ) {
			return 'calendar';
		}
		$finished = array_slice( $majors, 0, -1 ); // The latest major may still be running.
		if ( count( $finished ) < 3 ) {
			return null;
		}
		foreach ( array_slice( $finished, -3 ) as $major ) {
			if ( 9 !== $max_minor[ $major ] ) {
				return null;
			}
		}
		return 'decimal';
	}

	/**
	 * Counts released versions in (from, to], ignoring "trunk" and pre-releases.
	 *
	 * @param string[] $versions Released versions (from plugins_api "versions").
	 * @param string   $from     Installed version.
	 * @param string   $to       New version.
	 * @return int
	 */
	public static function count_releases_between( array $versions, $from, $to ) {
		$count = 0;
		foreach ( $versions as $version ) {
			$version = (string) $version;
			if ( ! preg_match( '/^\d+(\.\d+)*$/', $version ) ) {
				continue;
			}
			if ( version_compare( $version, (string) $from, '>' ) && version_compare( $version, (string) $to, '<=' ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Slug of an installed plugin.
	 *
	 * @param string      $file   Plugin file (e.g. "akismet/akismet.php").
	 * @param object|null $update Update object from the transient.
	 * @return string
	 */
	public static function slug_for( $file, $update ) {
		if ( is_object( $update ) && ! empty( $update->slug ) ) {
			return (string) $update->slug;
		}
		$dir = dirname( $file );
		return '.' === $dir ? basename( $file, '.php' ) : $dir;
	}

	/**
	 * Installed plugins (cached get_plugins()).
	 *
	 * @return array
	 */
	private function installed_plugins() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return get_plugins();
	}

	/**
	 * Slugs from the "Requires Plugins" header.
	 *
	 * @param array $plugin_data get_plugins() entry.
	 * @return string[]
	 */
	private function requires_plugins( array $plugin_data ) {
		if ( empty( $plugin_data['RequiresPlugins'] ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) $plugin_data['RequiresPlugins'] ) ) ) );
	}

	/**
	 * Active plugins that depend on the given plugin: via "Requires Plugins", or
	 * known add-on naming ("{slug}-*", e.g. woocommerce-gateway-stripe for woocommerce).
	 *
	 * @param string $slug Slug.
	 * @param string $file Plugin file of the target (excluded).
	 * @return string[]
	 */
	private function dependents( $slug, $file ) {
		$plugins = $this->installed_plugins();
		$out     = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $active_file ) {
			if ( $active_file === $file || ! isset( $plugins[ $active_file ] ) ) {
				continue;
			}
			$other = self::slug_for( $active_file, null );
			if ( in_array( $slug, $this->requires_plugins( $plugins[ $active_file ] ), true ) || 0 === strpos( $other, $slug . '-' ) ) {
				$out[] = $other;
			}
		}
		sort( $out );
		return array_values( array_unique( $out ) );
	}

	/**
	 * First non-empty value.
	 *
	 * @param mixed ...$values Values.
	 * @return string|null
	 */
	private function first_non_empty( ...$values ) {
		foreach ( $values as $value ) {
			if ( is_scalar( $value ) && '' !== (string) $value && false !== $value ) {
				return (string) $value;
			}
		}
		return null;
	}
}
