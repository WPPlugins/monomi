<?php
/**
 * PHP symbol extractor: what a plugin file defines and fires, read with PHP's own
 * tokenizer (token_get_all). No third-party parser; the code is never included or run.
 *
 * Extracted: functions (namespaced, required parameter count),
 * classes / interfaces / traits / enums, public and protected methods, define()
 * constants, hooks fired with a literal name (dynamic names keep their fixed prefix),
 * deprecated functions and hooks, shortcodes, blocks, script / style handles and
 * REST routes. Private methods and symbols marked `@internal` are left out.
 *
 * Symbols are returned as a flat map `kind:key => record` so the old and new versions
 * can be compared with array lookups.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts symbols from PHP source and block.json.
 */
class Php_Symbol_Extractor {

	/**
	 * Symbol kinds.
	 */
	const FUNC        = 'function';
	const CLASS_LIKE  = 'class';
	const METHOD      = 'method';
	const CONSTANT    = 'constant';
	const HOOK        = 'hook';
	const HOOK_PREFIX = 'hook_prefix';
	const SHORTCODE   = 'shortcode';
	const HANDLE      = 'handle';
	const REST_ROUTE  = 'rest_route';
	const BLOCK       = 'block';
	const BLOCK_ATTR  = 'block_attr';

	/**
	 * Calls that fire a hook (first argument is the hook name).
	 */
	const HOOK_FIRERS = array( 'do_action', 'do_action_ref_array', 'apply_filters', 'apply_filters_ref_array' );

	/**
	 * Calls that fire a deprecated hook.
	 */
	const DEPRECATED_HOOK_FIRERS = array( 'do_action_deprecated', 'apply_filters_deprecated' );

	/**
	 * Calls that register a script or style handle.
	 */
	const HANDLE_REGISTRARS = array( 'wp_register_script', 'wp_register_style', 'wp_register_script_module' );

	/**
	 * Calls that register a handle when given a source (second argument).
	 */
	const HANDLE_ENQUEUERS = array( 'wp_enqueue_script', 'wp_enqueue_style', 'wp_enqueue_script_module' );

	/**
	 * Longest name kept (characters).
	 */
	const MAX_NAME = 200;

	/**
	 * Whether the tokenizer is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'token_get_all' );
	}

	/**
	 * Symbols defined or fired by one file.
	 *
	 * @param string $code PHP source.
	 * @return array<string, array> `kind:key` => record (`k` kind, `n` name, `l` line, and for
	 *                              functions / methods `r` required parameters, `d` deprecated).
	 */
	public static function extract( $code ) {
		$tokens = self::tokens( (string) $code );
		$out    = array();
		self::extract_block_manifest( (string) $code, $out );
		$count = count( $tokens );

		$namespace     = '';
		$depth         = 0;
		$classes       = array(); // Stack of [ 'name' => fqn|null, 'depth' => body depth ].
		$functions     = array(); // Stack of [ 'key' => symbol key|null, 'depth' => body depth ].
		$pending_class = false;   // Name (string), null for anonymous / internal, false for none.
		$pending_func  = false;   // Symbol key (string), null for closures / skipped, false for none.
		$modifiers     = array();
		$doc           = '';

		for ( $i = 0; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_string( $token ) ) {
				if ( '{' === $token ) {
					++$depth;
					if ( false !== $pending_class ) {
						$classes[]     = array(
							'name'  => $pending_class,
							'depth' => $depth,
						);
						$pending_class = false;
					} elseif ( false !== $pending_func ) {
						$functions[]  = array(
							'key'   => $pending_func,
							'depth' => $depth,
						);
						$pending_func = false;
					}
					$modifiers = array();
					$doc       = '';
				} elseif ( '}' === $token ) {
					if ( $classes && end( $classes )['depth'] === $depth ) {
						array_pop( $classes );
					}
					if ( $functions && end( $functions )['depth'] === $depth ) {
						array_pop( $functions );
					}
					--$depth;
					$modifiers = array();
					$doc       = '';
				} elseif ( ';' === $token ) {
					$pending_func = false; // Abstract or interface method: no body.
					$modifiers    = array();
					$doc          = '';
				}
				continue;
			}

			list( $id, $text, $line ) = $token;
			switch ( $id ) {
				case T_CURLY_OPEN:
				case T_DOLLAR_OPEN_CURLY_BRACES:
					++$depth;
					break;

				case T_DOC_COMMENT:
					$doc = $text;
					break;

				case T_PUBLIC:
				case T_PROTECTED:
				case T_PRIVATE:
				case T_STATIC:
				case T_ABSTRACT:
				case T_FINAL:
					$modifiers[] = $id;
					break;

				case T_NAMESPACE:
					$next = self::next( $tokens, $i );
					if ( null !== $next && ( '{' === $tokens[ $next ] || self::is_name( $tokens[ $next ] ) ) ) {
						$namespace = '{' === $tokens[ $next ] ? '' : self::read_name( $tokens, $next )[0];
					}
					break;

				case T_CLASS:
				case T_INTERFACE:
				case T_TRAIT:
					$prev = self::prev( $tokens, $i );
					if ( null !== $prev && is_array( $tokens[ $prev ] ) && T_DOUBLE_COLON === $tokens[ $prev ][0] ) {
						break; // Foo::class.
					}
					$next = self::next( $tokens, $i );
					if ( null === $next || ! is_array( $tokens[ $next ] ) || T_STRING !== $tokens[ $next ][0] ) {
						$pending_class = null; // Anonymous class.
						break;
					}
					$name = self::qualify( $namespace, $tokens[ $next ][1] );
					if ( self::is_internal( $doc ) ) {
						$pending_class = null;
					} else {
						$pending_class = $name;
						self::add( $out, self::CLASS_LIKE, strtolower( $name ), $name, $line );
					}
					$doc = '';
					$i   = $next;
					break;

				case T_FUNCTION:
					$next = self::next( $tokens, $i );
					if ( null !== $next && '&' === ( is_array( $tokens[ $next ] ) ? $tokens[ $next ][1] : $tokens[ $next ] ) ) {
						// "function &name()": PHP 8 tokenizes "&" as T_AMPERSAND_*.
						$next = self::next( $tokens, $next );
					}
					if ( null === $next || '(' === $tokens[ $next ] || ! self::is_word( $tokens[ $next ] ) ) {
						$pending_func = null; // Closure.
						break;
					}
					$name      = is_array( $tokens[ $next ] ) ? $tokens[ $next ][1] : $tokens[ $next ];
					$open      = self::next( $tokens, $next );
					$req       = null !== $open && '(' === $tokens[ $open ] ? self::required_params( $tokens, $open ) : 0;
					$class     = $classes ? end( $classes ) : null;
					$is_method = $class && $class['depth'] === $depth;
					$key       = null;
					if ( $is_method ) {
						$skip = null === $class['name'] || in_array( T_PRIVATE, $modifiers, true ) || self::is_internal( $doc );
						if ( ! $skip ) {
							$display = $class['name'] . '::' . $name;
							$key     = strtolower( $class['name'] ) . '::' . strtolower( $name );
							self::add( $out, self::METHOD, $key, $display, $line, $req, in_array( T_STATIC, $modifiers, true ) );
						}
					} elseif ( ! self::is_internal( $doc ) ) {
						$fqn = self::qualify( $namespace, $name );
						$key = strtolower( $fqn );
						self::add( $out, self::FUNC, $key, $fqn, $line, $req );
					}
					$pending_func = null === $key ? null : ( $is_method ? self::METHOD : self::FUNC ) . ':' . $key;
					$modifiers    = array();
					$doc          = '';
					$i            = $next;
					break;

				default:
					if ( ! self::is_name( $token ) ) {
						break;
					}
					list( $name, $end ) = self::read_name( $tokens, $i );
					$open               = self::next( $tokens, $end - 1 );
					if ( null === $open || '(' !== $tokens[ $open ] || ! self::is_plain_call( $tokens, $i ) ) {
						$i = $end - 1;
						break;
					}
					self::call( $out, strtolower( ltrim( $name, '\\' ) ), $tokens, $open, $line, $functions );
					$i = $end - 1;
			}
		}
		return $out;
	}

	/**
	 * Blocks of a block metadata collection (a generated PHP file returning block.json
	 * contents as arrays, read by wp_register_block_metadata_collection()).
	 *
	 * @param string $code Source.
	 * @param array  $out  Symbols (updated).
	 * @return void
	 */
	private static function extract_block_manifest( $code, array &$out ) {
		if ( false === strpos( $code, 'schemas.wp.org' ) || false === strpos( $code, 'apiVersion' ) ) {
			return;
		}
		if ( preg_match_all( "/'name'\\s*=>\\s*'([a-z0-9-]+\\/[a-z0-9-]+)'/", $code, $matches, PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches[1] as $match ) {
				self::add( $out, self::BLOCK, $match[0], $match[0], 1 + substr_count( $code, "\n", 0, $match[1] ) );
			}
		}
	}

	/**
	 * Symbols of a block.json file (block name and attribute keys).
	 *
	 * @param string $json block.json contents.
	 * @return array<string, array>
	 */
	public static function extract_block_json( $json ) {
		$data = json_decode( (string) $json, true );
		$out  = array();
		if ( ! is_array( $data ) || empty( $data['name'] ) || ! is_string( $data['name'] ) ) {
			return $out;
		}
		$name = self::clean( $data['name'] );
		if ( '' === $name ) {
			return $out;
		}
		self::add( $out, self::BLOCK, $name, $name, 1 );
		if ( isset( $data['attributes'] ) && is_array( $data['attributes'] ) ) {
			foreach ( array_keys( $data['attributes'] ) as $attribute ) {
				$attribute = self::clean( (string) $attribute );
				if ( '' !== $attribute ) {
					self::add( $out, self::BLOCK_ATTR, $name . '.' . $attribute, $name . ' ' . $attribute, 1 );
				}
			}
		}
		return $out;
	}

	/**
	 * Handles a plain function call (not a method) found in the source.
	 *
	 * @param array  $out       Symbols (updated).
	 * @param string $called    Lower-case called name.
	 * @param array  $tokens    Tokens.
	 * @param int    $open      Index of "(".
	 * @param int    $line      Line.
	 * @param array  $functions Stack of enclosing function bodies (top is updated).
	 * @return void
	 */
	private static function call( array &$out, $called, array $tokens, $open, $line, array $functions ) {
		if ( preg_match( '/(^|_)deprecated_(function|constructor)$/', $called ) ) {
			$top = $functions ? end( $functions ) : null;
			if ( $top && null !== $top['key'] && isset( $out[ $top['key'] ] ) ) {
				$out[ $top['key'] ]['d'] = 1;
			}
			return;
		}
		$known = array_merge( self::HOOK_FIRERS, self::DEPRECATED_HOOK_FIRERS, self::HANDLE_REGISTRARS, self::HANDLE_ENQUEUERS, array( 'add_shortcode', 'register_rest_route', 'register_block_type', 'define' ) );
		if ( ! in_array( $called, $known, true ) ) {
			return;
		}
		$args  = self::split_args( $tokens, $open );
		$first = isset( $args[0] ) ? self::literal( $args[0] ) : null;

		if ( in_array( $called, self::HOOK_FIRERS, true ) || in_array( $called, self::DEPRECATED_HOOK_FIRERS, true ) ) {
			$deprecated = in_array( $called, self::DEPRECATED_HOOK_FIRERS, true );
			if ( null !== $first ) {
				$name = self::clean( $first );
				if ( '' !== $name ) {
					if ( $deprecated ) {
						if ( ! isset( $out[ self::HOOK . ':' . $name ] ) ) {
							self::add( $out, self::HOOK, $name, $name, $line, 0, false, true );
						}
					} else {
						self::add( $out, self::HOOK, $name, $name, $line );
						$out[ self::HOOK . ':' . $name ]['d'] = 0;
					}
				}
			} elseif ( isset( $args[0] ) ) {
				$prefix = self::clean( self::literal_prefix( $args[0] ) );
				if ( strlen( $prefix ) >= 3 ) {
					self::add( $out, self::HOOK_PREFIX, $prefix, $prefix, $line );
				}
			}
			return;
		}
		if ( null === $first ) {
			return;
		}
		$first = self::clean( $first );
		if ( '' === $first ) {
			return;
		}
		switch ( $called ) {
			case 'add_shortcode':
				self::add( $out, self::SHORTCODE, $first, $first, $line );
				break;
			case 'define':
				self::add( $out, self::CONSTANT, $first, $first, $line );
				break;
			case 'register_block_type':
				// A block name ("ns/name"); paths to block.json are read from the file itself.
				if ( preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', $first ) ) {
					self::add( $out, self::BLOCK, $first, $first, $line );
				}
				break;
			case 'register_rest_route':
				$route = isset( $args[1] ) ? self::literal( $args[1] ) : null;
				if ( null !== $route ) {
					$full = self::clean( trim( $first, '/' ) . '/' . ltrim( $route, '/' ) );
					self::add( $out, self::REST_ROUTE, $full, $full, $line );
				}
				break;
			default:
				if ( in_array( $called, self::HANDLE_REGISTRARS, true ) || count( $args ) >= 2 ) {
					self::add( $out, self::HANDLE, $first, $first, $line );
				}
		}
	}

	/**
	 * Adds a symbol (the first definition wins).
	 *
	 * @param array  $out        Symbols.
	 * @param string $kind       Kind.
	 * @param string $key        Key within the kind.
	 * @param string $name       Display name.
	 * @param int    $line       Line.
	 * @param int    $required   Required parameters (functions and methods).
	 * @param bool   $is_static  Static method.
	 * @param bool   $deprecated Deprecated.
	 * @return void
	 */
	private static function add( array &$out, $kind, $key, $name, $line, $required = 0, $is_static = false, $deprecated = false ) {
		$full = $kind . ':' . $key;
		if ( isset( $out[ $full ] ) ) {
			return;
		}
		$record = array(
			'k' => $kind,
			'n' => self::clean( $name ),
			'l' => (int) $line,
		);
		if ( self::FUNC === $kind || self::METHOD === $kind ) {
			$record['r'] = (int) $required;
			$record['d'] = 0;
			if ( $is_static ) {
				$record['s'] = 1;
			}
		}
		if ( $deprecated ) {
			$record['d'] = 1;
		}
		$out[ $full ] = $record;
	}

	/**
	 * Tokens without whitespace and comments (doc comments are kept).
	 *
	 * @param string $code Source.
	 * @return array
	 */
	public static function tokens( $code ) {
		$out = array();
		foreach ( token_get_all( $code ) as $token ) {
			if ( is_array( $token ) && ( T_WHITESPACE === $token[0] || T_COMMENT === $token[0] ) ) {
				continue;
			}
			$out[] = $token;
		}
		return $out;
	}

	/**
	 * Index of the next token, or null.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return int|null
	 */
	public static function next( array $tokens, $i ) {
		$n = $i + 1;
		while ( isset( $tokens[ $n ] ) && is_array( $tokens[ $n ] ) && T_DOC_COMMENT === $tokens[ $n ][0] ) {
			++$n;
		}
		return isset( $tokens[ $n ] ) ? $n : null;
	}

	/**
	 * Index of the previous token, or null.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index.
	 * @return int|null
	 */
	public static function prev( array $tokens, $i ) {
		$n = $i - 1;
		while ( $n >= 0 && is_array( $tokens[ $n ] ) && T_DOC_COMMENT === $tokens[ $n ][0] ) {
			--$n;
		}
		return $n >= 0 ? $n : null;
	}

	/**
	 * Whether a token starts a (possibly qualified) name.
	 *
	 * @param mixed $token Token.
	 * @return bool
	 */
	public static function is_name( $token ) {
		if ( ! is_array( $token ) ) {
			return false;
		}
		if ( T_STRING === $token[0] || T_NS_SEPARATOR === $token[0] ) {
			return true;
		}
		foreach ( array( 'T_NAME_QUALIFIED', 'T_NAME_FULLY_QUALIFIED', 'T_NAME_RELATIVE' ) as $constant ) {
			if ( defined( $constant ) && constant( $constant ) === $token[0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a token is an identifier-like word (method names may be reserved words).
	 *
	 * @param mixed $token Token.
	 * @return bool
	 */
	private static function is_word( $token ) {
		$text = is_array( $token ) ? $token[1] : (string) $token;
		return (bool) preg_match( '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $text );
	}

	/**
	 * Reads a (possibly qualified) name.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index of the first part.
	 * @return array{0: string, 1: int} Name and the index after it.
	 */
	public static function read_name( array $tokens, $i ) {
		$name  = '';
		$count = count( $tokens );
		while ( $i < $count && self::is_name( $tokens[ $i ] ) ) {
			$name .= $tokens[ $i ][1];
			++$i;
		}
		return array( $name, $i );
	}

	/**
	 * Whether the name at $i is a plain call: not a method, static call, declaration or `new`.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $i      Index of the name.
	 * @return bool
	 */
	public static function is_plain_call( array $tokens, $i ) {
		$prev = self::prev( $tokens, $i );
		if ( null === $prev || ! is_array( $tokens[ $prev ] ) ) {
			return true;
		}
		$id    = $tokens[ $prev ][0];
		$block = array( T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST );
		if ( defined( 'T_NULLSAFE_OBJECT_OPERATOR' ) ) {
			$block[] = T_NULLSAFE_OBJECT_OPERATOR;
		}
		return ! in_array( $id, $block, true );
	}

	/**
	 * Fully qualified name.
	 *
	 * @param string $ns   Namespace.
	 * @param string $name Name.
	 * @return string
	 */
	private static function qualify( $ns, $name ) {
		return '' === $ns ? $name : $ns . '\\' . $name;
	}

	/**
	 * Index of the ")" matching the "(" at $open.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return int
	 */
	public static function matching( array $tokens, $open ) {
		$level = 0;
		$count = count( $tokens );
		for ( $i = $open; $i < $count; $i++ ) {
			$t = $tokens[ $i ];
			if ( '(' === $t || '[' === $t || '{' === $t || ( is_array( $t ) && ( T_CURLY_OPEN === $t[0] || T_DOLLAR_OPEN_CURLY_BRACES === $t[0] ) ) ) {
				++$level;
			} elseif ( ')' === $t || ']' === $t || '}' === $t ) {
				--$level;
				if ( 0 === $level ) {
					return $i;
				}
			}
		}
		return $count - 1;
	}

	/**
	 * Arguments of the call (or parameters of the declaration) opened at $open.
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return array[] Token lists, one per argument (empty trailing ones dropped).
	 */
	public static function split_args( array $tokens, $open ) {
		$close   = self::matching( $tokens, $open );
		$args    = array();
		$current = array();
		$level   = 0;
		for ( $i = $open + 1; $i < $close; $i++ ) {
			$t = $tokens[ $i ];
			if ( '(' === $t || '[' === $t || '{' === $t || ( is_array( $t ) && ( T_CURLY_OPEN === $t[0] || T_DOLLAR_OPEN_CURLY_BRACES === $t[0] ) ) ) {
				++$level;
			} elseif ( ')' === $t || ']' === $t || '}' === $t ) {
				--$level;
			} elseif ( ',' === $t && 0 === $level ) {
				$args[]  = $current;
				$current = array();
				continue;
			}
			$current[] = $t;
		}
		if ( $current ) {
			$args[] = $current;
		}
		return $args;
	}

	/**
	 * Number of required parameters (up to the last one without a default, as Reflection counts).
	 *
	 * @param array $tokens Tokens.
	 * @param int   $open   Index of "(".
	 * @return int
	 */
	private static function required_params( array $tokens, $open ) {
		$required = 0;
		foreach ( self::split_args( $tokens, $open ) as $index => $param ) {
			$optional = false;
			$level    = 0;
			foreach ( $param as $t ) {
				if ( '(' === $t || '[' === $t ) {
					++$level;
				} elseif ( ')' === $t || ']' === $t ) {
					--$level;
				} elseif ( 0 === $level && ( '=' === $t || ( is_array( $t ) && T_ELLIPSIS === $t[0] ) ) ) {
					$optional = true;
					break;
				}
			}
			if ( ! $optional ) {
				$required = $index + 1;
			}
		}
		return $required;
	}

	/**
	 * Value of an argument that is a single string literal, or null.
	 *
	 * @param array $arg Argument tokens.
	 * @return string|null
	 */
	public static function literal( array $arg ) {
		if ( 1 !== count( $arg ) || ! is_array( $arg[0] ) || T_CONSTANT_ENCAPSED_STRING !== $arg[0][0] ) {
			return null;
		}
		return self::unquote( $arg[0][1] );
	}

	/**
	 * Fixed start of a dynamic string argument ('prefix_' . $x or "prefix_{$x}").
	 *
	 * @param array $arg Argument tokens.
	 * @return string
	 */
	private static function literal_prefix( array $arg ) {
		if ( ! $arg ) {
			return '';
		}
		if ( is_array( $arg[0] ) && T_CONSTANT_ENCAPSED_STRING === $arg[0][0] && isset( $arg[1] ) && '.' === $arg[1] ) {
			return self::unquote( $arg[0][1] );
		}
		if ( '"' === $arg[0] && isset( $arg[1] ) && is_array( $arg[1] ) && T_ENCAPSED_AND_WHITESPACE === $arg[1][0] ) {
			return stripcslashes( $arg[1][1] );
		}
		return '';
	}

	/**
	 * Value of a quoted PHP string literal.
	 *
	 * @param string $text Literal with quotes.
	 * @return string
	 */
	public static function unquote( $text ) {
		$quote = substr( $text, 0, 1 );
		$body  = substr( $text, 1, -1 );
		if ( "'" === $quote ) {
			return str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $body );
		}
		return stripcslashes( $body );
	}

	/**
	 * Whether a doc comment marks the symbol as internal.
	 *
	 * @param string $doc Doc comment.
	 * @return bool
	 */
	private static function is_internal( $doc ) {
		return '' !== $doc && (bool) preg_match( '/@internal\b/', $doc );
	}

	/**
	 * Keeps names printable and short (they come from third-party code).
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function clean( $name ) {
		$name = preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $name );
		return substr( trim( (string) $name ), 0, self::MAX_NAME );
	}
}
