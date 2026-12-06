<?php
/**
 * Code differ: what the new version of a plugin removes or changes compared with the
 * installed code.
 *
 * - Old code: the installed files on disk (what actually runs). The old version's
 *   checksums only tell whether files were edited locally.
 * - New code: the release zip from downloads.wordpress.org, read without extracting.
 *   Every file read is checked against the new version's checksums.
 * - Only PHP files and block.json files that differ (by sha256) are read. A candidate
 *   that is still defined in an unchanged file is not reported (moved code, hooks fired
 *   in several places).
 *
 * The work runs in phases with a cursor so a job can stop at its deadline and resume.
 * Between slices the working state is kept in a JSON temporary file next to the zip.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

use MT8\Monomi\Evidence\Php_Symbol_Extractor as X;
use MT8\Monomi\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Diffs plugin code.
 */
class Code_Differ {

	/**
	 * Change kinds.
	 */
	const FUNCTION_REMOVED        = 'function_removed';
	const CLASS_REMOVED           = 'class_removed';
	const METHOD_REMOVED          = 'method_removed';
	const CONSTANT_REMOVED        = 'constant_removed';
	const SIGNATURE_TIGHTENED     = 'signature_tightened';
	const HOOK_REMOVED            = 'hook_removed';
	const DEPRECATED_ADDED        = 'deprecated_added';
	const BLOCK_REMOVED           = 'block_removed';
	const BLOCK_ATTRIBUTE_REMOVED = 'block_attribute_removed';
	const SHORTCODE_REMOVED       = 'shortcode_removed';
	const HANDLE_REMOVED          = 'handle_removed';
	const REST_ROUTE_REMOVED      = 'rest_route_removed';

	/**
	 * Change kind for each removed symbol kind.
	 */
	const REMOVED_KINDS = array(
		X::FUNC       => self::FUNCTION_REMOVED,
		X::CLASS_LIKE => self::CLASS_REMOVED,
		X::METHOD     => self::METHOD_REMOVED,
		X::CONSTANT   => self::CONSTANT_REMOVED,
		X::HOOK       => self::HOOK_REMOVED,
		X::BLOCK      => self::BLOCK_REMOVED,
		X::BLOCK_ATTR => self::BLOCK_ATTRIBUTE_REMOVED,
		X::SHORTCODE  => self::SHORTCODE_REMOVED,
		X::HANDLE     => self::HANDLE_REMOVED,
		X::REST_ROUTE => self::REST_ROUTE_REMOVED,
	);

	/**
	 * Kinds counted as removed public API (code_api_churn).
	 */
	const PUBLIC_KINDS = array( self::FUNCTION_REMOVED, self::CLASS_REMOVED, self::METHOD_REMOVED, self::CONSTANT_REMOVED, self::HOOK_REMOVED );

	/**
	 * Directories never read (third-party libraries, tests).
	 */
	const SKIP_DIRS = array( 'vendor', 'node_modules', 'tests' );

	/**
	 * Largest file read from disk (bytes).
	 */
	const MAX_FILE = 1048576;

	/**
	 * Most files listed in a plugin.
	 */
	const MAX_FILES = 20000;

	/**
	 * Most changes kept in a diff.
	 */
	const MAX_ITEMS = 5000;

	/**
	 * Option with cached diffs (`slug|from|to|local_hash` => diff), not autoloaded.
	 */
	const CACHE_OPTION = 'monomi_code_diff';

	/**
	 * Most cached diffs, and largest total size of the cache option (bytes).
	 */
	const CACHE_SIZE  = 20;
	const CACHE_BYTES = 4194304;

	/**
	 * Fetcher.
	 *
	 * @var Remote_Fetcher
	 */
	private $fetcher;

	/**
	 * Package reader.
	 *
	 * @var Package_Reader
	 */
	private $reader;

	/**
	 * Constructor.
	 *
	 * @param Remote_Fetcher      $fetcher Fetcher.
	 * @param Package_Reader|null $reader  Reader.
	 */
	public function __construct( Remote_Fetcher $fetcher, $reader = null ) {
		$this->fetcher = $fetcher;
		$this->reader  = $reader instanceof Package_Reader ? $reader : new Package_Reader();
	}

	/**
	 * Fetch step: checksums, the local file list, the diff cache, and the zip when needed.
	 *
	 * @param string $slug       Slug.
	 * @param string $from       Installed version.
	 * @param string $to         New version.
	 * @param string $plugin_dir Absolute plugin directory.
	 * @param int    $max_bytes  Largest package.
	 * @return array Work state. On failure: `failed` => [ status, reason ]. When the diff is
	 *               known already (cache, or nothing changed): `diff`.
	 */
	public function prepare( $slug, $from, $to, $plugin_dir, $max_bytes ) {
		$work = array(
			'slug'    => (string) $slug,
			'from'    => (string) $from,
			'to'      => (string) $to,
			'dir'     => untrailingslashit( (string) $plugin_dir ),
			'started' => microtime( true ),
		);
		if ( ! X::available() ) {
			return self::failed( $work, 'unavailable', __( 'The PHP tokenizer extension is not available.', 'monomi' ) );
		}
		if ( ! Package_Reader::available() ) {
			return self::failed( $work, 'unavailable', __( 'No zip library is available (ZipArchive or PclZip).', 'monomi' ) );
		}
		if ( '' === $work['dir'] || ! is_dir( $work['dir'] ) ) {
			return self::failed( $work, 'skipped', __( 'The plugin is a single file; there is no package to compare.', 'monomi' ) );
		}

		$new = $this->fetcher->checksums( $slug, $to );
		if ( is_wp_error( $new ) ) {
			$status = $new->get_error_data();
			if ( is_array( $status ) && isset( $status['status'] ) && 404 === (int) $status['status'] ) {
				return self::failed( $work, 'skipped', __( 'WordPress.org has no checksums for the new version.', 'monomi' ) );
			}
			return self::failed( $work, 'error', $new->get_error_message() );
		}
		$old = $this->fetcher->checksums( $slug, $from );

		$disk  = self::disk_files( $work['dir'] );
		$files = array(
			'changed'   => array(),
			'added'     => array(),
			'removed'   => array(),
			'unchanged' => array(),
		);
		$sums  = array();
		foreach ( $new['files'] as $path => $hash ) {
			if ( ! self::interesting( $path ) ) {
				continue;
			}
			if ( ! isset( $disk[ $path ] ) ) {
				$files['added'][] = $path;
				$sums[ $path ]    = $hash;
			} elseif ( Remote_Fetcher::hash_matches( $disk[ $path ], $hash ) ) {
				$files['unchanged'][] = $path;
			} else {
				$files['changed'][] = $path;
				$sums[ $path ]      = $hash;
			}
		}
		foreach ( $disk as $path => $hash ) {
			if ( ! isset( $new['files'][ $path ] ) ) {
				$files['removed'][] = $path;
			}
		}

		// Files edited locally (compared with the installed version's checksums).
		$modified = array();
		if ( ! is_wp_error( $old ) ) {
			foreach ( $disk as $path => $hash ) {
				if ( ! isset( $old['files'][ $path ] ) || ! Remote_Fetcher::hash_matches( $hash, $old['files'][ $path ] ) ) {
					$modified[ $path ] = $hash;
				}
			}
			ksort( $modified );
			$local_hash = $modified ? md5( (string) wp_json_encode( $modified ) ) : 'clean';
		} else {
			ksort( $disk );
			$local_hash = 'n' . md5( (string) wp_json_encode( $disk ) );
		}

		$work['files']          = $files;
		$work['sums']           = $sums;
		$work['old_checksums']  = ! is_wp_error( $old );
		$work['local_modified'] = count( $modified );
		$work['local_hash']     = $local_hash;
		$work['cache_key']      = implode( '|', array( $slug, $from, $to, $local_hash ) );

		$cached = self::cached( $work['cache_key'] );
		if ( $cached ) {
			$cached['cached'] = true;
			$work['diff']     = $cached;
			return $work;
		}
		if ( ! $files['changed'] && ! $files['added'] && ! $files['removed'] ) {
			$work['diff'] = $this->finish( $work, array(), array() );
			return $work;
		}

		$zip = $this->fetcher->package( $slug, $to, $max_bytes );
		if ( is_wp_error( $zip ) ) {
			if ( 'monomi_package_too_large' === $zip->get_error_code() ) {
				return self::failed(
					$work,
					'skipped',
					/* translators: %s: size limit, e.g. "64 MB". */
					sprintf( __( 'The plugin package is larger than the limit (%s).', 'monomi' ), size_format( $max_bytes ) )
				);
			}
			return self::failed( $work, 'error', $zip->get_error_message() );
		}
		$work['zip']        = $zip;
		$work['phase']      = 'new';
		$work['pos']        = 0;
		$work['new']        = array();
		$work['prefixes']   = array();
		$work['candidates'] = array();
		$work['changes']    = array();
		$work['read']       = 0;
		return $work;
	}

	/**
	 * Diff step: runs the phases until done or the deadline.
	 *
	 * @param array $work     Work state from prepare() (updated).
	 * @param float $deadline microtime(true) deadline (0 = none).
	 * @return bool Whether finished. On failure `failed` is set; otherwise `diff` holds the result.
	 */
	public function run( array &$work, $deadline ) {
		if ( isset( $work['diff'] ) || isset( $work['failed'] ) ) {
			return true;
		}
		if ( 'new' === $work['phase'] ) {
			if ( ! $this->phase_new( $work, $deadline ) ) {
				return isset( $work['failed'] );
			}
			$this->reader->close();
			Remote_Fetcher::delete_temp( $work['zip'] );
			$work['zip']   = null;
			$work['phase'] = 'old';
			$work['pos']   = 0;
		}
		if ( 'old' === $work['phase'] ) {
			if ( ! $this->phase_old( $work, $deadline ) ) {
				return false;
			}
			$work['phase'] = 'unchanged';
			$work['pos']   = 0;
		}
		if ( 'unchanged' === $work['phase'] ) {
			if ( ! $this->phase_unchanged( $work, $deadline ) ) {
				return false;
			}
		}
		$work['diff'] = $this->finish( $work, $work['candidates'], $work['changes'] );
		self::remember( $work['cache_key'], $work['diff'] );
		return true;
	}

	/**
	 * Deletes the work's temporary files.
	 *
	 * @param array $work Work state.
	 * @return void
	 */
	public function discard( array $work ) {
		$this->reader->close();
		if ( ! empty( $work['zip'] ) ) {
			Remote_Fetcher::delete_temp( $work['zip'] );
		}
	}

	/**
	 * Phase 1: symbols of the changed and added files in the new version (from the zip).
	 *
	 * @param array $work     Work state.
	 * @param float $deadline Deadline.
	 * @return bool Whether the phase finished.
	 */
	private function phase_new( array &$work, $deadline ) {
		$start  = (int) $work['pos'];
		$opened = $this->reader->open( $work['zip'] );
		if ( is_wp_error( $opened ) ) {
			self::failed( $work, 'error', $opened->get_error_message() );
			return false;
		}
		$paths = array_merge( $work['files']['changed'], $work['files']['added'] );
		$total = count( $paths );
		for ( ; $work['pos'] < $total; $work['pos']++ ) {
			if ( $work['pos'] > $start && self::past( $deadline ) ) {
				return false; // At least one file per call, so a slow slice still makes progress.
			}
			$path = $paths[ $work['pos'] ];
			$code = $this->reader->read( $work['slug'] . '/' . $path );
			if ( is_wp_error( $code ) ) {
				if ( 'monomi_package_file_too_large' === $code->get_error_code() ) {
					continue;
				}
				self::failed(
					$work,
					'error',
					/* translators: %s: file path in the plugin. */
					sprintf( __( 'The package does not match the checksums (%s is missing).', 'monomi' ), $path )
				);
				return false;
			}
			if ( ! Remote_Fetcher::hash_matches( hash( 'sha256', $code ), $work['sums'][ $path ] ) ) {
				self::failed(
					$work,
					'error',
					/* translators: %s: file path in the plugin. */
					sprintf( __( 'Verification failed: %s does not match its checksum.', 'monomi' ), $path )
				);
				return false;
			}
			++$work['read'];
			foreach ( self::symbols( $path, $code ) as $key => $symbol ) {
				if ( X::HOOK_PREFIX === $symbol['k'] ) {
					$work['prefixes'][ $symbol['n'] ] = 1;
					continue;
				}
				$packed = isset( $symbol['r'] ) ? ( (int) $symbol['r'] << 1 ) | (int) ! empty( $symbol['d'] ) : (int) ! empty( $symbol['d'] );
				if ( ! isset( $work['new'][ $key ] ) ) {
					$work['new'][ $key ] = $packed;
				} elseif ( X::HOOK === $symbol['k'] && empty( $symbol['d'] ) ) {
					$work['new'][ $key ] = 0; // Fired normally somewhere: not deprecated.
				}
			}
		}
		return true;
	}

	/**
	 * Phase 2: symbols of the changed and removed files on disk, compared with the new ones.
	 *
	 * @param array $work     Work state.
	 * @param float $deadline Deadline.
	 * @return bool Whether the phase finished.
	 */
	private function phase_old( array &$work, $deadline ) {
		$start = (int) $work['pos'];
		$paths = array_merge( $work['files']['changed'], $work['files']['removed'] );
		$total = count( $paths );
		for ( ; $work['pos'] < $total; $work['pos']++ ) {
			if ( $work['pos'] > $start && self::past( $deadline ) ) {
				return false; // At least one file per call, so a slow slice still makes progress.
			}
			$path = $paths[ $work['pos'] ];
			$code = self::read_disk( $work['dir'], $path );
			if ( null === $code ) {
				continue;
			}
			++$work['read'];
			foreach ( self::symbols( $path, $code ) as $key => $symbol ) {
				if ( X::HOOK_PREFIX === $symbol['k'] || isset( $work['candidates'][ $key ] ) ) {
					continue;
				}
				if ( ! isset( $work['new'][ $key ] ) ) {
					if ( X::HOOK === $symbol['k'] && ( ! empty( $symbol['d'] ) || self::has_prefix( $symbol['n'], $work['prefixes'] ) ) ) {
						continue; // Already deprecated, or still fired with a dynamic name.
					}
					$symbol['f']                = $path;
					$work['candidates'][ $key ] = $symbol;
					continue;
				}
				$packed = (int) $work['new'][ $key ];
				if ( isset( $symbol['r'] ) && ( $packed >> 1 ) > (int) $symbol['r'] ) {
					$work['changes'][ $key ] = array(
						'c'   => self::SIGNATURE_TIGHTENED,
						'k'   => $symbol['k'],
						'n'   => $symbol['n'],
						'f'   => $path,
						'l'   => $symbol['l'],
						'old' => (int) $symbol['r'],
						'new' => $packed >> 1,
					);
				}
				if ( ( $packed & 1 ) && empty( $symbol['d'] ) && in_array( $symbol['k'], array( X::FUNC, X::METHOD, X::HOOK ), true ) ) {
					$work['changes'][ 'dep|' . $key ] = array(
						'c' => self::DEPRECATED_ADDED,
						'k' => $symbol['k'],
						'n' => $symbol['n'],
						'f' => $path,
						'l' => $symbol['l'],
					);
				}
			}
		}
		return true;
	}

	/**
	 * Phase 3: drops candidates still defined in unchanged files. Files are tokenized only
	 * when they contain one of the candidates' names.
	 *
	 * @param array $work     Work state.
	 * @param float $deadline Deadline.
	 * @return bool Whether the phase finished.
	 */
	private function phase_unchanged( array &$work, $deadline ) {
		$start = (int) $work['pos'];
		$paths = $work['files']['unchanged'];
		$total = count( $paths );
		for ( ; $work['pos'] < $total; $work['pos']++ ) {
			if ( ! $work['candidates'] ) {
				$work['pos'] = $total;
				break;
			}
			if ( $work['pos'] > $start && self::past( $deadline ) ) {
				return false; // At least one file per call, so a slow slice still makes progress.
			}
			$path = $paths[ $work['pos'] ];
			$code = self::read_disk( $work['dir'], $path );
			if ( null === $code || ! self::mentions_any( $code, $work['candidates'] ) ) {
				continue;
			}
			foreach ( self::symbols( $path, $code ) as $key => $symbol ) {
				if ( isset( $work['candidates'][ $key ] ) ) {
					unset( $work['candidates'][ $key ] );
				}
			}
		}
		return true;
	}

	/**
	 * Builds the diff result.
	 *
	 * @param array $work       Work state.
	 * @param array $candidates Removed symbols.
	 * @param array $changes    Signature and deprecation changes.
	 * @return array
	 */
	private function finish( array $work, array $candidates, array $changes ) {
		// A removed class's methods are not listed again.
		$removed_classes = array();
		foreach ( $candidates as $key => $symbol ) {
			if ( X::CLASS_LIKE === $symbol['k'] ) {
				$removed_classes[ substr( $key, strlen( X::CLASS_LIKE ) + 1 ) ] = true;
			}
		}
		$items = array();
		foreach ( $candidates as $key => $symbol ) {
			if ( ! isset( self::REMOVED_KINDS[ $symbol['k'] ] ) ) {
				continue;
			}
			if ( X::METHOD === $symbol['k'] ) {
				$class = strstr( substr( $key, strlen( X::METHOD ) + 1 ), '::', true );
				if ( isset( $removed_classes[ $class ] ) ) {
					continue;
				}
			}
			if ( X::BLOCK_ATTR === $symbol['k'] && isset( $candidates[ X::BLOCK . ':' . strstr( substr( $key, strlen( X::BLOCK_ATTR ) + 1 ), '.', true ) ] ) ) {
				continue; // The whole block is removed.
			}
			$items[] = array(
				'kind'   => self::REMOVED_KINDS[ $symbol['k'] ],
				'symbol' => $symbol['k'],
				'key'    => $key,
				'name'   => $symbol['n'],
				'file'   => $symbol['f'],
				'line'   => (int) $symbol['l'],
			);
		}
		foreach ( $changes as $key => $change ) {
			$item = array(
				'kind'   => $change['c'],
				'symbol' => $change['k'],
				'key'    => 0 === strpos( $key, 'dep|' ) ? substr( $key, 4 ) : $key,
				'name'   => $change['n'],
				'file'   => $change['f'],
				'line'   => (int) $change['l'],
			);
			if ( isset( $change['new'] ) ) {
				$item['required_old'] = (int) $change['old'];
				$item['required_new'] = (int) $change['new'];
			}
			$items[] = $item;
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return array( $a['kind'], $a['name'] ) <=> array( $b['kind'], $b['name'] );
			}
		);
		$counts = array_fill_keys( array_merge( array_values( self::REMOVED_KINDS ), array( self::SIGNATURE_TIGHTENED, self::DEPRECATED_ADDED ) ), 0 );
		foreach ( $items as $item ) {
			++$counts[ $item['kind'] ];
		}
		$removed_public = 0;
		foreach ( self::PUBLIC_KINDS as $kind ) {
			$removed_public += $counts[ $kind ];
		}
		$files = isset( $work['files'] ) ? $work['files'] : array();
		return array(
			'from'           => $work['from'],
			'to'             => $work['to'],
			'files'          => array(
				'changed'   => isset( $files['changed'] ) ? count( $files['changed'] ) : 0,
				'added'     => isset( $files['added'] ) ? count( $files['added'] ) : 0,
				'removed'   => isset( $files['removed'] ) ? count( $files['removed'] ) : 0,
				'unchanged' => isset( $files['unchanged'] ) ? count( $files['unchanged'] ) : 0,
				'read'      => isset( $work['read'] ) ? (int) $work['read'] : 0,
			),
			'old_checksums'  => ! empty( $work['old_checksums'] ),
			'local_modified' => isset( $work['local_modified'] ) ? (int) $work['local_modified'] : 0,
			'counts'         => $counts,
			'removed_public' => $removed_public,
			'truncated'      => count( $items ) > self::MAX_ITEMS,
			'items'          => array_slice( $items, 0, self::MAX_ITEMS ),
			'created'        => time(),
		);
	}

	/**
	 * Symbols of one file (PHP or block.json).
	 *
	 * @param string $path Relative path.
	 * @param string $code Contents.
	 * @return array
	 */
	private static function symbols( $path, $code ) {
		if ( 'block.json' === basename( $path ) ) {
			return X::extract_block_json( $code );
		}
		return X::extract( $code );
	}

	/**
	 * Whether a relative path is read: PHP files and block.json, outside vendor/, node_modules/ and tests/.
	 *
	 * @param string $path Relative path.
	 * @return bool
	 */
	public static function interesting( $path ) {
		$path = (string) $path;
		if ( '.php' !== strtolower( substr( $path, -4 ) ) && 'block.json' !== basename( $path ) ) {
			return false;
		}
		foreach ( explode( '/', strtolower( $path ) ) as $segment ) {
			if ( in_array( $segment, self::SKIP_DIRS, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The sha256 of every file of interest in the installed plugin (relative path => sha256).
	 *
	 * @param string $dir Plugin directory.
	 * @return array<string, string>
	 */
	public static function disk_files( $dir ) {
		$out = array();
		foreach ( self::list_files( $dir, array( self::class, 'interesting' ), self::MAX_FILES ) as $relative => $file ) {
			$out[ $relative ] = (string) hash_file( 'sha256', $file );
		}
		return $out;
	}

	/**
	 * Lists files under a directory without following symbolic links out of it.
	 *
	 * @param string   $dir    Directory.
	 * @param callable $accept Called with the relative path; true keeps the file.
	 * @param int      $max    Most files.
	 * @return array<string, string> Relative path => absolute path.
	 */
	public static function list_files( $dir, callable $accept, $max ) {
		$root = realpath( (string) $dir );
		$out  = array();
		if ( ! $root || ! is_dir( $root ) ) {
			return $out;
		}
		try {
			$iterator = new \RecursiveIteratorIterator(
				new \RecursiveCallbackFilterIterator(
					new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
					static function ( $current ) {
						// Do not descend into skipped directories or hidden ones (.git).
						return ! ( $current->isDir() && ( in_array( strtolower( $current->getFilename() ), self::SKIP_DIRS, true ) || '.' === $current->getFilename()[0] ) );
					}
				)
			);
			foreach ( $iterator as $file ) {
				if ( ! $file->isFile() || $file->getSize() > self::MAX_FILE ) {
					continue;
				}
				$path = $file->getPathname();
				if ( $file->isLink() ) {
					$real = realpath( $path );
					if ( ! $real || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) ) {
						continue;
					}
				}
				$relative = str_replace( DIRECTORY_SEPARATOR, '/', substr( $path, strlen( $root ) + 1 ) );
				if ( ! call_user_func( $accept, $relative ) ) {
					continue;
				}
				$out[ $relative ] = $path;
				if ( count( $out ) >= $max ) {
					break;
				}
			}
		} catch ( \UnexpectedValueException $e ) {
			return $out; // Unreadable directory.
		}
		return $out;
	}

	/**
	 * Reads a file of the installed plugin (text only; never included).
	 *
	 * @param string $dir  Plugin directory.
	 * @param string $path Relative path.
	 * @return string|null
	 */
	private static function read_disk( $dir, $path ) {
		$file = $dir . '/' . $path;
		$real = realpath( $file );
		$root = realpath( $dir );
		if ( ! $real || ! $root || 0 !== strpos( $real, $root . DIRECTORY_SEPARATOR ) || ! is_file( $real ) || filesize( $real ) > self::MAX_FILE ) {
			return null;
		}
		$code = file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads a local plugin file as text for analysis.
		return is_string( $code ) ? $code : null;
	}

	/**
	 * Whether code contains the short name of any candidate (cheap filter before tokenizing).
	 *
	 * @param string $code       Code.
	 * @param array  $candidates Candidates.
	 * @return bool
	 */
	private static function mentions_any( $code, array $candidates ) {
		$lower = strtolower( $code );
		foreach ( $candidates as $symbol ) {
			$name = strtolower( $symbol['n'] );
			$pos  = strrpos( $name, '\\' );
			$name = false === $pos ? $name : substr( $name, $pos + 1 );
			$pos  = strrpos( $name, '::' );
			$name = false === $pos ? $name : substr( $name, $pos + 2 );
			$name = X::BLOCK_ATTR === $symbol['k'] ? (string) substr( strrchr( $name, ' ' ), 1 ) : $name;
			if ( '' !== $name && false !== strpos( $lower, $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a hook name starts with one of the dynamic prefixes fired by the new version.
	 *
	 * @param string $name     Hook name.
	 * @param array  $prefixes Prefix => 1.
	 * @return bool
	 */
	private static function has_prefix( $name, array $prefixes ) {
		foreach ( array_keys( $prefixes ) as $prefix ) {
			if ( 0 === strpos( $name, (string) $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the deadline passed.
	 *
	 * @param float $deadline Deadline (0 = none).
	 * @return bool
	 */
	private static function past( $deadline ) {
		return ( $deadline > 0 && microtime( true ) >= $deadline ) || Job_Runner::memory_exceeded();
	}

	/**
	 * Marks the work as failed.
	 *
	 * @param array  $work   Work state (updated).
	 * @param string $status skipped|error|unavailable.
	 * @param string $reason Reason.
	 * @return array
	 */
	private static function failed( array &$work, $status, $reason ) {
		$work['failed'] = array(
			'status' => $status,
			'reason' => (string) $reason,
		);
		return $work;
	}

	/**
	 * Cached diff.
	 *
	 * @param string $key Cache key.
	 * @return array|null
	 */
	public static function cached( $key ) {
		$cache = get_option( self::CACHE_OPTION, array() );
		return is_array( $cache ) && isset( $cache[ $key ] ) && is_array( $cache[ $key ] ) ? $cache[ $key ] : null;
	}

	/**
	 * Stores a diff (newest last; the oldest are dropped past CACHE_SIZE or CACHE_BYTES).
	 *
	 * @param string $key  Cache key.
	 * @param array  $diff Diff.
	 * @return void
	 */
	public static function remember( $key, array $diff ) {
		unset( $diff['cached'] );
		Store::change_option(
			self::CACHE_OPTION,
			static function ( array $cache ) use ( $key, $diff ) {
				unset( $cache[ $key ] );
				$cache[ $key ] = $diff;
				for ( $size = count( $cache ); $size > 1; --$size ) {
					if ( $size <= self::CACHE_SIZE && strlen( maybe_serialize( $cache ) ) <= self::CACHE_BYTES ) {
						break;
					}
					array_shift( $cache );
				}
				return $cache;
			}
		);
	}

	/**
	 * Saves the work state between slices (JSON in a temporary file; never unserialized).
	 *
	 * @param array       $work Work state.
	 * @param string|null $file Existing file, or null to create one.
	 * @return string|false File.
	 */
	public static function save_work( array $work, $file = null ) {
		$file = $file && Remote_Fetcher::is_temp_file( $file ) ? $file : Remote_Fetcher::temp_file( 'work' );
		if ( ! $file ) {
			return false;
		}
		$json = wp_json_encode( $work );
		if ( ! is_string( $json ) || false === file_put_contents( $file, $json ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- temporary working state outside the web root.
			return false;
		}
		return $file;
	}

	/**
	 * Loads the work state saved by save_work().
	 *
	 * @param string $file File.
	 * @return array|null
	 */
	public static function load_work( $file ) {
		if ( ! is_string( $file ) || ! Remote_Fetcher::is_temp_file( $file ) || ! is_readable( $file ) ) {
			return null;
		}
		$work = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temporary file.
		return is_array( $work ) ? $work : null;
	}
}
