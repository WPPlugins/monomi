<?php
/**
 * Template checker: theme overrides of a plugin's templates, compared with the
 * installed templates and with the templates of the new version.
 *
 * Like WooCommerce's status screen (WC_Admin_Status::scan_template_files() /
 * get_file_version()), it compares the `@version` tag of the theme's copy with the
 * plugin's original. It also compares with the original of the *new* version to tell
 * which overrides this update makes outdated.
 *
 * Files are only read (never included). Nothing is written to disk.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Checks template overrides.
 */
class Template_Checker {

	const OUTDATED_AFTER_UPDATE = 'outdated_after_update';
	const ALREADY_OUTDATED      = 'already_outdated';
	const SOURCE_CHANGED        = 'source_changed';
	const SOURCE_REMOVED        = 'source_removed';
	const OK                    = 'ok';
	const UNVERSIONED           = 'unversioned';

	/**
	 * States of the new version's original.
	 */
	const NEW_UNCHANGED   = 'unchanged';
	const NEW_CHANGED     = 'changed';
	const NEW_REMOVED     = 'removed';
	const NEW_UNAVAILABLE = 'unavailable';

	/**
	 * Bytes read to find the `@version` tag (same as WooCommerce).
	 */
	const HEADER_BYTES = 8192;

	/**
	 * Cache lifetime of a new version's template `@version` (a released version never changes).
	 */
	const VERSION_TTL = 30 * DAY_IN_SECONDS;

	/**
	 * Transient prefix for template versions.
	 */
	const VERSION_PREFIX = 'monomi_tplv_';

	/**
	 * Most source files looked at per definition.
	 */
	const MAX_SOURCE_FILES = 3000;

	/**
	 * Most overrides kept.
	 */
	const MAX_ITEMS = 200;

	/**
	 * Template file extensions.
	 */
	const EXTENSIONS = array( 'php', 'html', 'htm', 'twig', 'tpl', 'mustache' );

	/**
	 * Fetcher.
	 *
	 * @var Remote_Fetcher
	 */
	private $fetcher;

	/**
	 * Constructor.
	 *
	 * @param Remote_Fetcher $fetcher Fetcher.
	 */
	public function __construct( Remote_Fetcher $fetcher ) {
		$this->fetcher = $fetcher;
	}

	/**
	 * Active theme directories: child (stylesheet) first, then parent (template).
	 *
	 * @return array<string, string> Role ("child" / "parent") => absolute directory.
	 */
	public static function theme_dirs() {
		$child  = get_stylesheet_directory();
		$parent = get_template_directory();
		$dirs   = array( 'child' => $child );
		if ( $parent !== $child ) {
			$dirs['parent'] = $parent;
		}
		return $dirs;
	}

	/**
	 * Finds the theme overrides of a plugin's templates. Local only (no network).
	 *
	 * @param string                $slug       Plugin slug.
	 * @param string                $plugin_dir Absolute plugin directory.
	 * @param array<string, string> $theme_dirs Role => directory (default: active theme).
	 * @return array[] Items, each with status `ok` / `already_outdated` / `unversioned`.
	 */
	public function scan( $slug, $plugin_dir, $theme_dirs = null ) {
		$theme_dirs = null === $theme_dirs ? self::theme_dirs() : $theme_dirs;
		$plugin_dir = untrailingslashit( (string) $plugin_dir );
		$items      = array();
		if ( '' === $plugin_dir || ! is_dir( $plugin_dir ) ) {
			return $items;
		}
		$themes = array();
		foreach ( $theme_dirs as $role => $dir ) {
			$real = realpath( (string) $dir );
			if ( $real && is_dir( $real ) ) {
				$themes[ $role ] = $real;
			}
		}
		if ( ! $themes ) {
			return $items;
		}

		foreach ( Template_Sources::for_plugin( $slug, $plugin_dir ) as $def ) {
			$source_dir = $plugin_dir . '/' . $def['source'];
			if ( ! is_dir( $source_dir ) ) {
				continue;
			}
			foreach ( $this->list_files( $source_dir ) as $relative ) {
				$found = $this->find_override( $themes, $def['theme'] . $relative );
				if ( ! $found ) {
					continue;
				}
				$source_file    = $source_dir . $relative;
				$current        = $def['versioned'] ? self::file_version( self::read_header( $source_file ) ) : '';
				$item           = array(
					'path'             => $def['theme'] . $relative,
					'theme'            => $found['role'],
					'source'           => $def['source'] . $relative,
					'versioned'        => $def['versioned'] && '' !== $current,
					'generic'          => ! empty( $def['generic'] ),
					'critical'         => self::is_critical( $relative, $def['critical'] ),
					'override_version' => $def['versioned'] ? self::file_version( self::read_header( $found['file'] ) ) : '',
					'current_version'  => $current,
					'current_sha256'   => (string) hash_file( 'sha256', $source_file ),
					'override_sha256'  => (string) hash_file( 'sha256', $found['file'] ),
					'new_state'        => null,
					'new_version'      => '',
				);
				$item['status'] = self::classify( $item );
				$items[]        = $item;
				if ( count( $items ) >= self::MAX_ITEMS ) {
					break 2;
				}
			}
		}
		return $items;
	}

	/**
	 * Fills in the new version's state for items[cursor...] until the deadline.
	 *
	 * @param string  $slug        Plugin slug.
	 * @param string  $new_version New version.
	 * @param array[] $items       Items from scan() (updated in place).
	 * @param int     $cursor      First item to resolve.
	 * @param float   $deadline    microtime(true) after which no new request is started (0 = none).
	 * @return array{done: bool, cursor: int, error: \WP_Error|null} `error` is set when the
	 *         new version cannot be compared at all (no checksums).
	 */
	public function resolve_new( $slug, $new_version, array &$items, $cursor, $deadline ) {
		$cursor = max( 0, (int) $cursor );
		if ( $cursor >= count( $items ) ) {
			return array(
				'done'   => true,
				'cursor' => $cursor,
				'error'  => null,
			);
		}
		$sums = $this->fetcher->checksums( $slug, $new_version );
		if ( is_wp_error( $sums ) ) {
			return array(
				'done'   => true,
				'cursor' => count( $items ),
				'error'  => $sums,
			);
		}
		$total   = count( $items );
		$fetched = 0;
		for ( ; $cursor < $total; $cursor++ ) {
			$item = &$items[ $cursor ];
			$path = $item['source'];
			if ( ! isset( $sums['files'][ $path ] ) ) {
				$item['new_state'] = self::NEW_REMOVED;
			} elseif ( Remote_Fetcher::hash_matches( $item['current_sha256'], $sums['files'][ $path ] ) ) {
				$item['new_state']   = self::NEW_UNCHANGED;
				$item['new_version'] = $item['current_version'];
			} elseif ( ! $item['versioned'] ) {
				$item['new_state'] = self::NEW_CHANGED;
			} else {
				$key     = self::VERSION_PREFIX . md5( $slug . '|' . $new_version . '|' . $path );
				$version = get_transient( $key );
				if ( ! is_string( $version ) ) {
					// Pause between files once the time is up, but always make progress.
					if ( $fetched > 0 && $deadline > 0 && microtime( true ) >= $deadline ) {
						unset( $item );
						return array(
							'done'   => false,
							'cursor' => $cursor,
							'error'  => null,
						);
					}
					$body = $this->fetcher->file( $sums, $path );
					++$fetched;
					if ( is_wp_error( $body ) ) {
						$item['new_state'] = self::NEW_UNAVAILABLE;
						$item['new_error'] = $body->get_error_message();
						$item['status']    = self::classify( $item );
						continue;
					}
					$version = self::file_version( substr( $body, 0, self::HEADER_BYTES ) );
					set_transient( $key, $version, self::VERSION_TTL );
				}
				$item['new_state']   = self::NEW_CHANGED;
				$item['new_version'] = $version;
			}
			$item['status'] = self::classify( $item );
		}
		unset( $item );
		return array(
			'done'   => true,
			'cursor' => $cursor,
			'error'  => null,
		);
	}

	/**
	 * Classifies one override.
	 *
	 * Without the new version's state (`new_state` null) only the local comparison is made.
	 *
	 * @param array $item Item.
	 * @return string
	 */
	public static function classify( array $item ) {
		$state = isset( $item['new_state'] ) ? $item['new_state'] : null;
		if ( self::NEW_REMOVED === $state ) {
			return self::SOURCE_REMOVED;
		}
		if ( ! empty( $item['versioned'] ) ) {
			$override = (string) $item['override_version'];
			$current  = (string) $item['current_version'];
			// Same rule as WooCommerce: an override without a version counts as outdated.
			if ( '' === $override || version_compare( $override, $current, '<' ) ) {
				return self::ALREADY_OUTDATED;
			}
			if ( self::NEW_CHANGED === $state ) {
				$new = (string) $item['new_version'];
				if ( '' === $new ) {
					return self::SOURCE_CHANGED;
				}
				if ( version_compare( $override, $new, '<' ) ) {
					return self::OUTDATED_AFTER_UPDATE;
				}
			}
			return self::OK;
		}
		if ( self::NEW_CHANGED === $state ) {
			return self::SOURCE_CHANGED;
		}
		return null === $state ? self::UNVERSIONED : self::OK;
	}

	/**
	 * Counts items per status.
	 *
	 * @param array[] $items Items.
	 * @return array<string, int>
	 */
	public static function counts( array $items ) {
		$counts = array(
			'total'                     => count( $items ),
			self::OUTDATED_AFTER_UPDATE => 0,
			self::ALREADY_OUTDATED      => 0,
			self::SOURCE_CHANGED        => 0,
			self::SOURCE_REMOVED        => 0,
			'critical'                  => 0,
		);
		foreach ( $items as $item ) {
			if ( isset( $counts[ $item['status'] ] ) ) {
				++$counts[ $item['status'] ];
			}
			if ( ! empty( $item['critical'] ) && in_array( $item['status'], array( self::OUTDATED_AFTER_UPDATE, self::ALREADY_OUTDATED ), true ) ) {
				++$counts['critical'];
			}
		}
		return $counts;
	}

	/**
	 * Fingerprint of the theme side and the installed originals (to tell whether a cached result still applies).
	 *
	 * @param array[] $items Items from scan().
	 * @return string
	 */
	public static function fingerprint( array $items ) {
		$parts = array();
		foreach ( $items as $item ) {
			$parts[] = implode( '|', array( $item['path'], $item['theme'], $item['override_sha256'], $item['current_sha256'] ) );
		}
		return md5( implode( "\n", $parts ) );
	}

	/**
	 * Reads the `@version` tag like WooCommerce's WC_Admin_Status::get_file_version().
	 *
	 * @param string $header First bytes of the file.
	 * @return string
	 */
	public static function file_version( $header ) {
		$header = str_replace( "\r", "\n", (string) $header );
		if ( preg_match( '/^[ \t\/*#@]*@version(.*)$/mi', $header, $m ) && '' !== trim( $m[1] ) ) {
			$version = trim( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $m[1] ) );
			// Keep only a version-like token (the tag is third-party text).
			if ( preg_match( '/^[0-9A-Za-z.\-+_]{1,40}/', $version, $v ) ) {
				return $v[0];
			}
		}
		return '';
	}

	/**
	 * Whether a path (relative to the source directory) is under a critical prefix.
	 *
	 * @param string   $relative Path.
	 * @param string[] $prefixes Prefixes.
	 * @return bool
	 */
	public static function is_critical( $relative, array $prefixes ) {
		foreach ( $prefixes as $prefix ) {
			if ( '' !== $prefix && 0 === strpos( $relative, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * First bytes of a local file.
	 *
	 * @param string $file File.
	 * @return string
	 */
	private static function read_header( $file ) {
		if ( ! is_file( $file ) || ! is_readable( $file ) ) {
			return '';
		}
		// Reads a local template's header as text (never included); same approach as WooCommerce.
		$data = file_get_contents( $file, false, null, 0, self::HEADER_BYTES ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local file, read only.
		return false === $data ? '' : $data;
	}

	/**
	 * Template files under a directory, relative to it.
	 *
	 * @param string $dir Directory (with trailing slash).
	 * @return string[]
	 */
	private function list_files( $dir ) {
		$out  = array();
		$root = realpath( $dir );
		if ( ! $root ) {
			return $out;
		}
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() || ! in_array( strtolower( $file->getExtension() ), self::EXTENSIONS, true ) ) {
				continue;
			}
			$relative = ltrim( str_replace( '\\', '/', substr( $file->getPathname(), strlen( $root ) ) ), '/' );
			if ( '' === $relative || '.' === $relative[0] ) {
				continue;
			}
			$out[] = $relative;
			if ( count( $out ) >= self::MAX_SOURCE_FILES ) {
				break;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Child theme first, then parent (as locate_template() does). The file must resolve
	 * inside the theme directory (no symlinks out of it).
	 *
	 * @param array<string, string> $themes   Role => real directory.
	 * @param string                $relative Path relative to the theme.
	 * @return array{role: string, file: string}|null
	 */
	private function find_override( array $themes, $relative ) {
		foreach ( $themes as $role => $dir ) {
			$file = $dir . '/' . $relative;
			if ( ! is_file( $file ) ) {
				continue;
			}
			$real = realpath( $file );
			if ( $real && 0 === strpos( $real, $dir . DIRECTORY_SEPARATOR ) ) {
				return array(
					'role' => $role,
					'file' => $real,
				);
			}
		}
		return null;
	}
}
