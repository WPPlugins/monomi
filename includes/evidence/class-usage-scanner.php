<?php
/**
 * Usage scanner: where the active theme, the other active plugins and mu-plugins use
 * what an update removes or changes.
 *
 * No index of all code is built: each file is first checked for the candidates' names
 * (a word set, cheap), and only files that mention one are tokenized. Files are read as
 * text and never included.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

use MT8\Monomi\Evidence\Code_Differ as D;
use MT8\Monomi\Evidence\Php_Symbol_Extractor as X;

defined( 'ABSPATH' ) || exit;

/**
 * Finds usages.
 */
class Usage_Scanner {

	/**
	 * How a usage was found.
	 */
	const USE_CALL         = 'call';
	const USE_NEW          = 'new';
	const USE_STATIC       = 'static';
	const USE_EXTENDS      = 'extends';
	const USE_IMPLEMENTS   = 'implements';
	const USE_INSTANCEOF   = 'instanceof';
	const USE_CONSTANT     = 'constant';
	const USE_HOOK         = 'hook';
	const USE_HANDLE       = 'handle';
	const USE_BLOCK        = 'block';
	const USE_SHORTCODE    = 'shortcode';
	const USE_ROUTE        = 'route';
	const USE_METHOD_MAYBE = 'method_maybe';
	const USE_CALLBACK     = 'callback';
	const USE_FIRES        = 'fires'; // The component fires the hook itself: not a removed hook.

	/**
	 * Calls that attach to or inspect a hook (first argument).
	 */
	const HOOK_USERS = array( 'add_action', 'add_filter', 'remove_action', 'remove_filter', 'remove_all_actions', 'remove_all_filters', 'has_action', 'has_filter', 'did_action', 'did_filter', 'doing_action', 'doing_filter' );

	/**
	 * Calls whose string arguments may name a script or style handle.
	 */
	const HANDLE_USERS = array( 'wp_enqueue_script', 'wp_enqueue_style', 'wp_register_script', 'wp_register_style', 'wp_dequeue_script', 'wp_dequeue_style', 'wp_deregister_script', 'wp_deregister_style', 'wp_script_is', 'wp_style_is', 'wp_add_inline_script', 'wp_add_inline_style', 'wp_localize_script', 'wp_script_add_data', 'wp_style_add_data', 'wp_set_script_translations' );

	/**
	 * Guard calls: first argument (or second for method_exists) names a function, class or constant.
	 */
	const GUARDS = array( 'function_exists', 'class_exists', 'interface_exists', 'trait_exists', 'enum_exists', 'defined', 'is_callable', 'method_exists' );

	/**
	 * Method names too common to report as possible uses through `$obj->name()`.
	 */
	const COMMON_METHODS = array( 'get', 'set', 'add', 'run', 'init', 'load', 'save', 'render', 'output', 'display', 'update', 'delete', 'remove', 'register', 'setup', 'instance', 'get_instance', 'get_id', 'get_name', 'get_type', 'get_data', 'get_value', 'set_value', 'is_valid', 'process', 'execute', 'handle', 'boot', 'start', 'enqueue', 'enqueue_scripts', 'to_array', 'toarray', 'get_title', 'get_label', 'get_settings', 'get_option', 'get_options', 'create', 'read', 'exists' );

	/**
	 * Most files listed per component, largest file read.
	 */
	const MAX_FILES = 20000;
	const MAX_FILE  = 1048576;

	/**
	 * Most usages kept.
	 */
	const MAX_USAGES = 300;

	/**
	 * Most published posts counted per removed block or shortcode, and most names counted.
	 */
	const POSTS_LIMIT = 100;
	const POSTS_NAMES = 20;

	/**
	 * Components that may use the plugin: dependents first, then the theme, mu-plugins and other plugins.
	 *
	 * @param string $slug        Slug of the plugin being updated.
	 * @param string $plugin_file Its plugin file (excluded).
	 * @return array[] Each: type (theme|plugin|mu-plugin), slug, dir, file (single-file plugins), name.
	 */
	public static function components( $slug, $plugin_file ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$active  = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		$own   = plugin_basename( \MT8\Monomi\PLUGIN_FILE );
		$first = array();
		$rest  = array();
		foreach ( array_unique( $active ) as $file ) {
			if ( $file === $plugin_file || $file === $own || ! isset( $plugins[ $file ] ) ) {
				continue;
			}
			$dir       = dirname( $file );
			$component = array(
				'type' => 'plugin',
				'slug' => '.' === $dir ? basename( $file, '.php' ) : $dir,
				'dir'  => '.' === $dir ? '' : WP_PLUGIN_DIR . '/' . $dir,
				'file' => '.' === $dir ? WP_PLUGIN_DIR . '/' . $file : '',
				'name' => (string) $plugins[ $file ]['Name'],
			);
			$requires  = isset( $plugins[ $file ]['RequiresPlugins'] ) ? array_map( 'trim', explode( ',', (string) $plugins[ $file ]['RequiresPlugins'] ) ) : array();
			if ( in_array( $slug, $requires, true ) ) {
				$first[] = $component;
			} else {
				$rest[] = $component;
			}
		}
		$themes = array();
		foreach ( Template_Checker::theme_dirs() as $dir ) {
			$themes[] = array(
				'type' => 'theme',
				'slug' => basename( $dir ),
				'dir'  => $dir,
				'file' => '',
				'name' => basename( $dir ),
			);
		}
		$mu = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$mu[] = array(
				'type' => 'mu-plugin',
				'slug' => 'mu-plugins',
				'dir'  => WPMU_PLUGIN_DIR,
				'file' => '',
				'name' => 'mu-plugins',
			);
		}
		return array_merge( $first, $themes, $mu, $rest );
	}

	/**
	 * Files of a component that are scanned: PHP, and for themes also block templates (.html).
	 *
	 * @param array $component Component.
	 * @return array<string, string> Relative path => absolute path.
	 */
	public static function component_files( array $component ) {
		if ( '' !== $component['file'] ) {
			return is_file( $component['file'] ) ? array( basename( $component['file'] ) => $component['file'] ) : array();
		}
		$theme = 'theme' === $component['type'];
		return D::list_files(
			$component['dir'],
			static function ( $relative ) use ( $theme ) {
				$ext = strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) );
				return 'php' === $ext || ( $theme && 'html' === $ext );
			},
			self::MAX_FILES
		);
	}

	/**
	 * Fingerprint of the components' code (paths, count and newest modification time), so a
	 * cached result is not reused after the theme or a plugin is edited without a version change.
	 *
	 * @param array[] $components Components.
	 * @return string
	 */
	public static function fingerprint( array $components ) {
		$parts = array();
		foreach ( $components as $component ) {
			$newest = 0;
			$files  = self::component_files( $component );
			foreach ( $files as $file ) {
				$newest = max( $newest, (int) filemtime( $file ) );
			}
			$parts[] = $component['type'] . ':' . $component['slug'] . ':' . count( $files ) . ':' . $newest;
		}
		return md5( implode( '|', $parts ) );
	}

	/**
	 * Builds the lookup tables for the changes of a diff.
	 *
	 * @param array[] $items Diff items.
	 * @return array
	 */
	public static function targets( array $items ) {
		$t = array(
			'functions'    => array(),
			'classes'      => array(),
			'methods'      => array(),
			'method_names' => array(),
			'constants'    => array(),
			'hooks'        => array(),
			'handles'      => array(),
			'shortcodes'   => array(),
			'blocks'       => array(),
			'block_attrs'  => array(),
			'routes'       => array(),
			'words'        => array(),
			'strings'      => array(),
		);
		foreach ( $items as $index => $item ) {
			$key  = (string) $item['key'];
			$sub  = (string) substr( $key, strpos( $key, ':' ) + 1 );
			$kind = $item['kind'];
			switch ( $item['symbol'] ) {
				case X::FUNC:
					$t['functions'][ $sub ][]          = $index;
					$t['words'][ self::short( $sub ) ] = true;
					break;
				case X::CLASS_LIKE:
					$t['classes'][ $sub ][]            = $index;
					$t['words'][ self::short( $sub ) ] = true;
					break;
				case X::METHOD:
					list( $class, $method )              = explode( '::', $sub, 2 );
					$t['methods'][ $class ][ $method ][] = $index;
					if ( D::DEPRECATED_ADDED !== $kind && strlen( $method ) >= 10 && ! in_array( $method, self::COMMON_METHODS, true ) && 0 !== strpos( $method, '__' ) ) {
						$t['method_names'][ $method ][] = $index;
					}
					$t['words'][ $method ] = true;
					break;
				case X::CONSTANT:
					$t['constants'][ $sub ][]         = $index;
					$t['words'][ strtolower( $sub ) ] = true;
					break;
				case X::HOOK:
					$t['hooks'][ $sub ][] = $index;
					$t['strings'][]       = $sub;
					break;
				case X::HANDLE:
					$t['handles'][ $sub ][] = $index;
					$t['strings'][]         = $sub;
					break;
				case X::SHORTCODE:
					$t['shortcodes'][ strtolower( $sub ) ][] = $index;
					$t['strings'][]                          = '[' . $sub;
					break;
				case X::BLOCK:
					$t['blocks'][ $sub ][] = $index;
					$t['strings'][]        = 'wp:' . self::markup_name( $sub );
					break;
				case X::BLOCK_ATTR:
					list( $block, $attribute )                  = explode( '.', $sub, 2 );
					$t['block_attrs'][ $block ][ $attribute ][] = $index;
					$t['strings'][]                             = 'wp:' . self::markup_name( $block );
					break;
				case X::REST_ROUTE:
					$static = self::route_static( $sub );
					if ( strlen( $static ) >= 8 ) {
						$t['routes'][ $static ][] = $index;
						$t['strings'][]           = $static;
					}
					break;
			}
		}
		$t['strings'] = array_values( array_unique( $t['strings'] ) );
		return $t;
	}

	/**
	 * Usages in one file.
	 *
	 * @param string  $code    File contents.
	 * @param string  $ext     Extension (php or html).
	 * @param array[] $items   Diff items.
	 * @param array   $targets Result of targets( $items ).
	 * @return array[] Each: index (diff item), usage (USE_*), line, guarded.
	 */
	public static function scan_code( $code, $ext, array $items, array $targets ) {
		if ( ! self::mentions( $code, $targets ) ) {
			return array();
		}
		self::$items = $items;
		if ( 'php' !== $ext ) {
			return self::without_guards( self::scan_markup( $code, 1, $targets ) );
		}
		$tokens  = X::tokens( $code );
		$count   = count( $tokens );
		$found   = array();
		$guards  = array();
		$ns      = '';
		$uses    = array();
		$depth   = 0;
		$classes = array();

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_string( $token ) ) {
				if ( '{' === $token ) {
					++$depth;
				} elseif ( '}' === $token ) {
					if ( $classes && end( $classes ) === $depth ) {
						array_pop( $classes );
					}
					--$depth;
				}
				continue;
			}
			list( $id, $text, $line ) = $token;

			if ( T_CURLY_OPEN === $id || T_DOLLAR_OPEN_CURLY_BRACES === $id ) {
				++$depth;
				continue;
			}
			if ( T_NAMESPACE === $id ) {
				$next = X::next( $tokens, $i );
				if ( null !== $next && ( '{' === $tokens[ $next ] || X::is_name( $tokens[ $next ] ) ) ) {
					$ns   = '{' === $tokens[ $next ] ? '' : X::read_name( $tokens, $next )[0];
					$uses = array();
				}
				continue;
			}
			if ( T_CLASS === $id || T_INTERFACE === $id || T_TRAIT === $id ) {
				$prev = X::prev( $tokens, $i );
				if ( null === $prev || ! is_array( $tokens[ $prev ] ) || T_DOUBLE_COLON !== $tokens[ $prev ][0] ) {
					$classes[] = $depth + 1;
				}
				continue;
			}
			if ( T_USE === $id && ! $classes ) {
				$prev = X::prev( $tokens, $i );
				if ( null === $prev || ')' !== $tokens[ $prev ] ) {
					$i = self::read_use( $tokens, $i, $uses );
				}
				continue;
			}
			if ( T_EXTENDS === $id || T_IMPLEMENTS === $id || T_INSTANCEOF === $id || T_NEW === $id ) {
				$usage = T_EXTENDS === $id ? self::USE_EXTENDS : ( T_IMPLEMENTS === $id ? self::USE_IMPLEMENTS : ( T_INSTANCEOF === $id ? self::USE_INSTANCEOF : self::USE_NEW ) );
				$j     = X::next( $tokens, $i );
				while ( null !== $j && X::is_name( $tokens[ $j ] ) ) {
					list( $name, $end ) = X::read_name( $tokens, $j );
					$fqn                = self::resolve( $name, $ns, $uses );
					if ( isset( $targets['classes'][ $fqn ] ) ) {
						self::hit( $found, $targets['classes'][ $fqn ], $usage, $line );
					}
					if ( T_IMPLEMENTS !== $id || ! isset( $tokens[ $end ] ) || ',' !== $tokens[ $end ] ) {
						break;
					}
					$j = X::next( $tokens, $end );
				}
				continue;
			}
			if ( in_array( $id, array( T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML ), true ) ) {
				$text = T_CONSTANT_ENCAPSED_STRING === $id ? X::unquote( $text ) : $text;
				foreach ( self::scan_markup( $text, $line, $targets ) as $hit ) {
					$found[] = $hit;
				}
				continue;
			}
			if ( ( T_OBJECT_OPERATOR === $id || ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) && T_NULLSAFE_OBJECT_OPERATOR === $id ) ) && $targets['method_names'] ) {
				$next = X::next( $tokens, $i );
				if ( null !== $next && is_array( $tokens[ $next ] ) && T_STRING === $tokens[ $next ][0] ) {
					$method = strtolower( $tokens[ $next ][1] );
					$open   = X::next( $tokens, $next );
					if ( isset( $targets['method_names'][ $method ] ) && null !== $open && '(' === $tokens[ $open ] ) {
						self::hit( $found, $targets['method_names'][ $method ], self::USE_METHOD_MAYBE, $tokens[ $next ][2] );
					}
				}
				continue;
			}
			if ( ! X::is_name( $token ) ) {
				continue;
			}
			list( $name, $end ) = X::read_name( $tokens, $i );
			$next               = isset( $tokens[ $end ] ) ? $end : null;
			$after              = null === $next ? null : $tokens[ $next ];

			// Static access: X::method(), X::CONST, X::class.
			if ( is_array( $after ) && T_DOUBLE_COLON === $after[0] ) {
				$fqn    = self::resolve( $name, $ns, $uses );
				$member = X::next( $tokens, $next );
				$is_ref = null !== $member && is_array( $tokens[ $member ] ) && T_CLASS === $tokens[ $member ][0];
				if ( isset( $targets['classes'][ $fqn ] ) && ! $is_ref ) {
					// Foo::class is only a name; Foo::bar() and Foo::BAR load the class.
					self::hit( $found, $targets['classes'][ $fqn ], self::USE_STATIC, $line );
				}
				if ( null !== $member && is_array( $tokens[ $member ] ) && isset( $targets['methods'][ $fqn ] ) ) {
					$method = strtolower( $tokens[ $member ][1] );
					$open   = X::next( $tokens, $member );
					if ( isset( $targets['methods'][ $fqn ][ $method ] ) && null !== $open && '(' === $tokens[ $open ] ) {
						self::hit( $found, self::call_items( $targets['methods'][ $fqn ][ $method ], $tokens, $open ), self::USE_STATIC, $line );
					}
				}
				$i = $end - 1;
				continue;
			}
			if ( ! X::is_plain_call( $tokens, $i ) ) {
				$i = $end - 1;
				continue;
			}
			if ( '(' === $after ) {
				$lower = strtolower( ltrim( $name, '\\' ) );
				$args  = null;
				if ( in_array( $lower, self::GUARDS, true ) ) {
					self::read_guard( $lower, $tokens, $next, $ns, $uses, $guards );
				} elseif ( in_array( $lower, X::HOOK_FIRERS, true ) || in_array( $lower, X::DEPRECATED_HOOK_FIRERS, true ) ) {
					// Another component fires the hook too: it is theirs (or shared), not removed.
					$args  = X::split_args( $tokens, $next );
					$first = isset( $args[0] ) ? X::literal( $args[0] ) : null;
					if ( null !== $first && isset( $targets['hooks'][ $first ] ) ) {
						self::hit( $found, $targets['hooks'][ $first ], self::USE_FIRES, $line );
					}
				} elseif ( in_array( $lower, self::HOOK_USERS, true ) ) {
					$args  = X::split_args( $tokens, $next );
					$first = isset( $args[0] ) ? X::literal( $args[0] ) : null;
					if ( null !== $first && isset( $targets['hooks'][ $first ] ) ) {
						self::hit( $found, $targets['hooks'][ $first ], self::USE_HOOK, $line );
					}
					// A removed function given as the callback by name: fatal error when the hook fires.
					$callback = isset( $args[1] ) ? X::literal( $args[1] ) : null;
					if ( null !== $callback && isset( $targets['functions'][ strtolower( ltrim( $callback, '\\' ) ) ] ) ) {
						self::hit( $found, self::removed_only( $targets['functions'][ strtolower( ltrim( $callback, '\\' ) ) ] ), self::USE_CALLBACK, $line );
					}
				} elseif ( in_array( $lower, self::HANDLE_USERS, true ) && $targets['handles'] ) {
					foreach ( self::string_literals( $tokens, $next ) as $literal ) {
						if ( isset( $targets['handles'][ $literal ] ) ) {
							self::hit( $found, $targets['handles'][ $literal ], self::USE_HANDLE, $line );
						}
					}
				}
				foreach ( self::function_names( $name, $ns ) as $fqn ) {
					if ( isset( $targets['functions'][ $fqn ] ) ) {
						self::hit( $found, self::call_items( $targets['functions'][ $fqn ], $tokens, $next ), self::USE_CALL, $line );
						break;
					}
				}
			} elseif ( ! in_array( $after, array( '=', ':' ), true ) && isset( $targets['constants'][ ltrim( $name, '\\' ) ] ) ) {
				$prev = X::prev( $tokens, $i );
				if ( null === $prev || ! is_array( $tokens[ $prev ] ) || ! in_array( $tokens[ $prev ][0], array( T_CONST, T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_GOTO ), true ) ) {
					self::hit( $found, $targets['constants'][ ltrim( $name, '\\' ) ], self::USE_CONSTANT, $line );
				}
			}
			$i = $end - 1;
		}

		foreach ( $found as $n => $hit ) {
			$found[ $n ]['guarded'] = isset( $hit['guard'] ) && isset( $guards[ $hit['guard'] ] );
			unset( $found[ $n ]['guard'] );
		}
		return $found;
	}

	/**
	 * Marks markup hits as not guarded.
	 *
	 * @param array[] $found Hits.
	 * @return array[]
	 */
	private static function without_guards( array $found ) {
		foreach ( $found as $n => $hit ) {
			$found[ $n ]['guarded'] = false;
			unset( $found[ $n ]['guard'] );
		}
		return $found;
	}

	/**
	 * Usages in markup (block templates, HTML in PHP strings): blocks, block attributes,
	 * shortcodes, REST routes.
	 *
	 * @param string $text    Text.
	 * @param int    $line    Line of the text's start.
	 * @param array  $targets Targets.
	 * @return array[]
	 */
	public static function scan_markup( $text, $line, array $targets ) {
		$found = array();
		foreach ( $targets['blocks'] as $block => $indexes ) {
			$pos = self::find_block( $text, $block );
			if ( false !== $pos ) {
				self::hit( $found, $indexes, self::USE_BLOCK, $line + substr_count( $text, "\n", 0, $pos ) );
			}
		}
		foreach ( $targets['block_attrs'] as $block => $attributes ) {
			$pattern = '/<!--\s+wp:' . preg_quote( self::markup_name( $block ), '/' ) . '\s+(\{.*?\})\s*\/?-->/s';
			if ( ! preg_match_all( $pattern, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
				continue;
			}
			foreach ( $matches[1] as $match ) {
				foreach ( $attributes as $attribute => $indexes ) {
					if ( false !== strpos( $match[0], '"' . $attribute . '"' ) ) {
						self::hit( $found, $indexes, self::USE_BLOCK, $line + substr_count( $text, "\n", 0, $match[1] ) );
					}
				}
			}
		}
		foreach ( $targets['shortcodes'] as $shortcode => $indexes ) {
			if ( preg_match( '/\[' . preg_quote( $shortcode, '/' ) . '[\s\]\/]/i', $text, $m, PREG_OFFSET_CAPTURE ) ) {
				self::hit( $found, $indexes, self::USE_SHORTCODE, $line + substr_count( $text, "\n", 0, $m[0][1] ) );
			}
		}
		foreach ( $targets['routes'] as $route => $indexes ) {
			$pos = strpos( $text, $route );
			if ( false !== $pos ) {
				self::hit( $found, $indexes, self::USE_ROUTE, $line + substr_count( $text, "\n", 0, $pos ) );
			}
		}
		return $found;
	}

	/**
	 * Published posts that use removed blocks or shortcodes (counts only).
	 *
	 * @param array[] $items Diff items.
	 * @return array[] Each: index, kind, name, count (up to POSTS_LIMIT).
	 */
	public static function count_in_posts( array $items ) {
		global $wpdb;
		$out     = array();
		$checked = 0;
		foreach ( $items as $index => $item ) {
			if ( ! in_array( $item['kind'], array( D::BLOCK_REMOVED, D::SHORTCODE_REMOVED ), true ) ) {
				continue;
			}
			if ( ++$checked > self::POSTS_NAMES ) {
				break;
			}
			$name = (string) $item['name'];
			if ( D::BLOCK_REMOVED === $item['kind'] ) {
				$likes = array( '%' . $wpdb->esc_like( '<!-- wp:' . self::markup_name( $name ) . ' ' ) . '%' );
			} else {
				$likes = array(
					'%' . $wpdb->esc_like( '[' . $name . ']' ) . '%',
					'%' . $wpdb->esc_like( '[' . $name . ' ' ) . '%',
					'%' . $wpdb->esc_like( '[' . $name . '/' ) . '%',
				);
			}
			$where = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- counts published posts with a LIMIT; placeholders are built above.
			$count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM ( SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND ( {$where} ) LIMIT %d ) AS monomi_posts", array_merge( $likes, array( self::POSTS_LIMIT ) ) ) );
			if ( $count > 0 ) {
				$out[] = array(
					'index' => $index,
					'kind'  => $item['kind'],
					'name'  => $name,
					'count' => $count,
				);
			}
		}
		return $out;
	}

	/**
	 * Summary of the usages for the rule score.
	 *
	 * @param array[] $items  Diff items.
	 * @param array[] $usages Usages (with `index`, `usage`, `guarded`).
	 * @param array[] $posts  Post counts.
	 * @return array<string, int> Distinct names per signal.
	 */
	public static function summarize( array $items, array $usages, array $posts ) {
		$sets = array(
			'removed_used'         => array(),
			'removed_used_guarded' => array(),
			'signature_used'       => array(),
			'hook_removed_used'    => array(),
			'block_removed_used'   => array(),
			'handle_removed_used'  => array(),
			'deprecated_used'      => array(),
			'possible'             => array(),
		);
		foreach ( $usages as $usage ) {
			$signal = self::signal_for( $items[ $usage['index'] ]['kind'], $usage );
			if ( null !== $signal ) {
				$sets[ $signal ][ $usage['index'] ] = true;
			}
		}
		foreach ( $posts as $post ) {
			$sets['block_removed_used'][ $post['index'] ] = true;
		}
		// A name used directly somewhere is not counted again as guarded.
		$sets['removed_used_guarded'] = array_diff_key( $sets['removed_used_guarded'], $sets['removed_used'] );
		return array_map( 'count', $sets );
	}

	/**
	 * Signal a usage counts for (null when it adds nothing).
	 *
	 * @param string $kind  Diff kind.
	 * @param array  $usage Usage.
	 * @return string|null
	 */
	public static function signal_for( $kind, array $usage ) {
		if ( self::USE_FIRES === $usage['usage'] ) {
			return null;
		}
		if ( self::USE_METHOD_MAYBE === $usage['usage'] || self::USE_ROUTE === $usage['usage'] ) {
			return 'possible';
		}
		switch ( $kind ) {
			case D::FUNCTION_REMOVED:
			case D::CLASS_REMOVED:
			case D::METHOD_REMOVED:
			case D::CONSTANT_REMOVED:
				return empty( $usage['guarded'] ) ? 'removed_used' : 'removed_used_guarded';
			case D::SIGNATURE_TIGHTENED:
				return 'signature_used';
			case D::HOOK_REMOVED:
				return 'hook_removed_used';
			case D::BLOCK_REMOVED:
			case D::BLOCK_ATTRIBUTE_REMOVED:
			case D::SHORTCODE_REMOVED:
				return 'block_removed_used';
			case D::HANDLE_REMOVED:
				return 'handle_removed_used';
			case D::DEPRECATED_ADDED:
				return 'deprecated_used';
		}
		return 'possible';
	}

	/**
	 * Cheap check: does the file mention any target name at all?
	 *
	 * @param string $code    Code.
	 * @param array  $targets Targets.
	 * @return bool
	 */
	private static function mentions( $code, array $targets ) {
		foreach ( $targets['strings'] as $needle ) {
			if ( false !== stripos( $code, $needle ) ) {
				return true;
			}
		}
		if ( ! $targets['words'] ) {
			return false;
		}
		if ( ! preg_match_all( '/[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*/', $code, $m ) ) {
			return false;
		}
		foreach ( $m[0] as $word ) {
			if ( isset( $targets['words'][ strtolower( $word ) ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Records hits for diff items, with the name a guard (function_exists() etc.) would check.
	 *
	 * @param array  $found   Found (updated).
	 * @param int[]  $indexes Diff item indexes.
	 * @param string $usage   USE_*.
	 * @param int    $line    Line.
	 * @return void
	 */
	private static function hit( array &$found, array $indexes, $usage, $line ) {
		foreach ( $indexes as $index ) {
			$hit = array(
				'index' => (int) $index,
				'usage' => $usage,
				'line'  => (int) $line,
			);
			if ( isset( self::$items[ $index ] ) ) {
				$hit['guard'] = self::guard_key( self::$items[ $index ] );
			}
			$found[] = $hit;
		}
	}

	/**
	 * Diff items a call at $open hits. A tightened signature only counts when the call
	 * passes fewer arguments than now required.
	 *
	 * @param int[] $indexes Diff item indexes.
	 * @param array $tokens  Tokens.
	 * @param int   $open    Index of "(".
	 * @return int[]
	 */
	private static function call_items( array $indexes, array $tokens, $open ) {
		$out = array();
		foreach ( $indexes as $index ) {
			if ( ! isset( self::$items[ $index ] ) ) {
				continue;
			}
			$item = self::$items[ $index ];
			if ( D::SIGNATURE_TIGHTENED === $item['kind'] ) {
				$args = X::split_args( $tokens, $open );
				foreach ( $args as $arg ) {
					foreach ( $arg as $t ) {
						if ( is_array( $t ) && T_ELLIPSIS === $t[0] ) {
							continue 3; // Spread arguments: unknown count.
						}
					}
				}
				if ( count( $args ) >= (int) $item['required_new'] ) {
					continue;
				}
			}
			$out[] = $index;
		}
		return $out;
	}

	/**
	 * Only the indexes of removed items (a callback named by a string does not tell the argument count).
	 *
	 * @param int[] $indexes Diff item indexes.
	 * @return int[]
	 */
	private static function removed_only( array $indexes ) {
		$out = array();
		foreach ( $indexes as $index ) {
			if ( isset( self::$items[ $index ] ) && D::FUNCTION_REMOVED === self::$items[ $index ]['kind'] ) {
				$out[] = $index;
			}
		}
		return $out;
	}

	/**
	 * Items of the diff being scanned (set by scan_component()).
	 *
	 * @var array[]
	 */
	private static $items = array();

	/**
	 * Scans files of a component from $pos until the deadline.
	 *
	 * @param array    $component Component.
	 * @param string[] $files     Relative paths (from component_files()).
	 * @param int      $pos       First file.
	 * @param array    $items     Diff items.
	 * @param array    $targets   Targets.
	 * @param float    $deadline  Deadline (0 = none).
	 * @return array{pos: int, usages: array[], scanned: int, matched: int}
	 */
	public static function scan_component( array $component, array $files, $pos, array $items, array $targets, $deadline ) {
		$root    = '' !== $component['file'] ? dirname( $component['file'] ) : $component['dir'];
		$usages  = array();
		$scanned = 0;
		$matched = 0;
		$total   = count( $files );
		for ( ; $pos < $total; $pos++ ) {
			if ( $scanned > 0 && ( ( $deadline > 0 && microtime( true ) >= $deadline ) || Job_Runner::memory_exceeded() ) ) {
				break;
			}
			$relative = $files[ $pos ];
			$file     = $root . '/' . $relative;
			++$scanned;
			if ( ! is_file( $file ) || filesize( $file ) > self::MAX_FILE ) {
				continue;
			}
			$code = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local theme or plugin file as text for analysis.
			if ( ! is_string( $code ) ) {
				continue;
			}
			$hits = self::scan_code( $code, strtolower( pathinfo( $relative, PATHINFO_EXTENSION ) ), $items, $targets );
			if ( $hits ) {
				++$matched;
			}
			foreach ( $hits as $hit ) {
				$hit['component_type'] = $component['type'];
				$hit['component']      = $component['slug'];
				$hit['path']           = $relative;
				$usages[]              = $hit;
			}
		}
		return array(
			'pos'     => $pos,
			'usages'  => $usages,
			'scanned' => $scanned,
			'matched' => $matched,
		);
	}

	/**
	 * Name a guard check would use for an item (lower-case; method guards use the method name).
	 *
	 * @param array $item Diff item.
	 * @return string
	 */
	private static function guard_key( array $item ) {
		$sub = strtolower( (string) substr( $item['key'], strpos( $item['key'], ':' ) + 1 ) );
		if ( X::METHOD === $item['symbol'] ) {
			return 'method:' . substr( $sub, strpos( $sub, '::' ) + 2 );
		}
		if ( X::CONSTANT === $item['symbol'] ) {
			return 'const:' . strtolower( (string) $item['name'] );
		}
		return 'name:' . $sub;
	}

	/**
	 * Reads a guard call and records the name it checks.
	 *
	 * @param string $guard    Guard function.
	 * @param array  $tokens   Tokens.
	 * @param int    $open     Index of "(".
	 * @param string $ns       Namespace.
	 * @param array  $uses     Imports.
	 * @param array  $guards   Guards (updated).
	 * @return void
	 */
	private static function read_guard( $guard, array $tokens, $open, $ns, array $uses, array &$guards ) {
		$args = X::split_args( $tokens, $open );
		if ( 'method_exists' === $guard ) {
			$method = isset( $args[1] ) ? X::literal( $args[1] ) : null;
			if ( null !== $method ) {
				$guards[ 'method:' . strtolower( $method ) ] = true;
			}
			return;
		}
		if ( ! isset( $args[0] ) ) {
			return;
		}
		if ( 'defined' === $guard ) {
			$name = X::literal( $args[0] );
			if ( null !== $name ) {
				$guards[ 'const:' . strtolower( ltrim( $name, '\\' ) ) ] = true;
			}
			return;
		}
		if ( 'is_callable' === $guard ) {
			// A function name, or a class and method pair.
			foreach ( self::string_literals( $tokens, $open ) as $literal ) {
				$guards[ 'name:' . strtolower( ltrim( $literal, '\\' ) ) ] = true;
				$guards[ 'method:' . strtolower( $literal ) ]              = true;
			}
			return;
		}
		$name = X::literal( $args[0] );
		if ( null !== $name ) {
			$guards[ 'name:' . strtolower( ltrim( $name, '\\' ) ) ] = true;
			return;
		}
		// class_exists( Foo::class ). PHP 7 splits a qualified name into several tokens.
		$arg                 = array_values( $args[0] );
		list( $class, $end ) = X::read_name( $arg, 0 );
		if ( '' !== $class && count( $arg ) === $end + 2 && is_array( $arg[ $end ] ) && T_DOUBLE_COLON === $arg[ $end ][0] && is_array( $arg[ $end + 1 ] ) && T_CLASS === $arg[ $end + 1 ][0] ) {
			$guards[ 'name:' . self::resolve( $class, $ns, $uses ) ] = true;
		}
	}

	/**
	 * String literals among a call's arguments (nested arrays included).
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return string[]
	 */
	private static function string_literals( array $tokens, $open ) {
		$close = X::matching( $tokens, $open );
		$out   = array();
		for ( $i = $open + 1; $i < $close; $i++ ) {
			if ( is_array( $tokens[ $i ] ) && T_CONSTANT_ENCAPSED_STRING === $tokens[ $i ][0] ) {
				$out[] = X::unquote( $tokens[ $i ][1] );
			}
		}
		return $out;
	}

	/**
	 * Reads a top-level `use` statement into the import map.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index of `use`.
	 * @param array $uses   Imports: alias (lower-case) => lower-case fqn (updated).
	 * @return int Index of the statement's end.
	 */
	private static function read_use( array $tokens, $i, array &$uses ) {
		$count  = count( $tokens );
		$prefix = '';
		$name   = '';
		$alias  = '';
		$kind   = 'class';
		$as     = false;
		for ( $j = $i + 1; $j < $count; $j++ ) {
			$t = $tokens[ $j ];
			if ( is_array( $t ) && T_FUNCTION === $t[0] ) {
				$kind = 'function';
				continue;
			}
			if ( is_array( $t ) && T_CONST === $t[0] ) {
				$kind = 'const';
				continue;
			}
			if ( is_array( $t ) && T_AS === $t[0] ) {
				$as = true;
				continue;
			}
			if ( X::is_name( $t ) ) {
				list( $part, $end ) = X::read_name( $tokens, $j );
				if ( $as ) {
					$alias = $part;
				} else {
					$name = $part;
				}
				$j = $end - 1;
				continue;
			}
			if ( '{' === $t ) {
				$prefix = rtrim( $name, '\\' ) . '\\';
				$name   = '';
				continue;
			}
			if ( ',' === $t || ';' === $t || '}' === $t ) {
				if ( '' !== $name && 'class' === $kind ) {
					$full                         = strtolower( ltrim( $prefix . ltrim( $name, '\\' ), '\\' ) );
					$short                        = '' !== $alias ? $alias : self::short( $name );
					$uses[ strtolower( $short ) ] = $full;
				}
				$name  = '';
				$alias = '';
				$as    = false;
				if ( ';' === $t ) {
					return $j;
				}
			}
		}
		return $count - 1;
	}

	/**
	 * Resolves a class name in a file's namespace and imports (lower-case fqn).
	 *
	 * @param string $name Name as written.
	 * @param string $ns   Namespace.
	 * @param array  $uses Imports.
	 * @return string
	 */
	private static function resolve( $name, $ns, array $uses ) {
		if ( '\\' === substr( $name, 0, 1 ) ) {
			return strtolower( ltrim( $name, '\\' ) );
		}
		$lower = strtolower( $name );
		if ( 0 === strpos( $lower, 'namespace\\' ) ) {
			return strtolower( ltrim( $ns . '\\' . substr( $name, 10 ), '\\' ) );
		}
		$parts = explode( '\\', $lower, 2 );
		if ( isset( $uses[ $parts[0] ] ) ) {
			return isset( $parts[1] ) ? $uses[ $parts[0] ] . '\\' . $parts[1] : $uses[ $parts[0] ];
		}
		if ( in_array( $lower, array( 'self', 'static', 'parent' ), true ) ) {
			return '';
		}
		return strtolower( '' === $ns ? $name : $ns . '\\' . $name );
	}

	/**
	 * Candidate fqns for a function call (namespaced first, then the global fallback).
	 *
	 * @param string $name Name as written.
	 * @param string $ns   Namespace.
	 * @return string[]
	 */
	private static function function_names( $name, $ns ) {
		if ( '\\' === substr( $name, 0, 1 ) ) {
			return array( strtolower( ltrim( $name, '\\' ) ) );
		}
		if ( false !== strpos( $name, '\\' ) || '' === $ns ) {
			return array( strtolower( '' === $ns || false === strpos( $name, '\\' ) ? $name : $ns . '\\' . $name ) );
		}
		return array( strtolower( $ns . '\\' . $name ), strtolower( $name ) );
	}

	/**
	 * Position of a block's opening comment in markup, or false.
	 *
	 * @param string $text  Markup.
	 * @param string $block Block name.
	 * @return int|false
	 */
	private static function find_block( $text, $block ) {
		$needle = '<!-- wp:' . self::markup_name( $block );
		$offset = 0;
		while ( false !== ( $pos = strpos( $text, $needle, $offset ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			$next = substr( $text, $pos + strlen( $needle ), 1 );
			if ( '' === $next || ctype_space( $next ) || '/' === $next ) {
				return $pos;
			}
			$offset = $pos + 1;
		}
		return false;
	}

	/**
	 * Block name as written in markup (core blocks without "core/").
	 *
	 * @param string $block Block name.
	 * @return string
	 */
	public static function markup_name( $block ) {
		return 0 === strpos( $block, 'core/' ) ? substr( $block, 5 ) : $block;
	}

	/**
	 * Static start of a REST route (up to the first pattern).
	 *
	 * @param string $route Route.
	 * @return string
	 */
	private static function route_static( $route ) {
		$cut = strcspn( $route, '(?[' );
		return rtrim( substr( $route, 0, $cut ), '/' );
	}

	/**
	 * Last segment of a namespaced name.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function short( $name ) {
		$pos = strrpos( $name, '\\' );
		return strtolower( false === $pos ? $name : substr( $name, $pos + 1 ) );
	}
}
