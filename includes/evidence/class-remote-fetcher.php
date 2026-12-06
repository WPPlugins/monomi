<?php
/**
 * Remote fetcher: the single entry point for evidence requests.
 *
 * Only fixed wordpress.org hosts over https, built from validated values and checked on
 * every redirect. Everything fetched is checked against the version's checksums.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches checksums, single files and plugin packages from wordpress.org.
 */
class Remote_Fetcher {

	/**
	 * Allowed hosts (https only).
	 */
	const HOSTS = array( 'api.wordpress.org', 'downloads.wordpress.org', 'plugins.svn.wordpress.org', 'wordpress.org' );

	/**
	 * Redirect hops followed at most.
	 */
	const MAX_REDIRECTS = 2;

	/**
	 * Timeouts (seconds).
	 */
	const TIMEOUT_API     = 10;
	const TIMEOUT_FILE    = 15;
	const TIMEOUT_PACKAGE = 120;

	/**
	 * Default largest package (zip) downloaded, in bytes. Filterable with `monomi_max_package_bytes`.
	 */
	const MAX_PACKAGE_BYTES = 67108864;

	/**
	 * Prefix of temporary files (in get_temp_dir()).
	 */
	const TEMP_PREFIX = 'monomi-';

	/**
	 * Age after which leftover temporary files are deleted by the daily cleanup.
	 */
	const TEMP_MAX_AGE = HOUR_IN_SECONDS;

	/**
	 * Largest single file fetched (bytes). Templates are small.
	 */
	const MAX_FILE_BYTES = 1048576;

	/**
	 * Largest checksums JSON accepted (bytes).
	 */
	const MAX_CHECKSUMS_BYTES = 8388608;

	/**
	 * Checksums cache lifetime (a released version never changes).
	 */
	const CHECKSUMS_TTL = 7 * DAY_IN_SECONDS;

	/**
	 * Transient prefix for checksums.
	 */
	const CHECKSUMS_PREFIX = 'monomi_sums_';

	/**
	 * Whether a slug can be used in a URL.
	 *
	 * @param mixed $slug Slug.
	 * @return bool
	 */
	public static function valid_slug( $slug ) {
		return is_string( $slug ) && (bool) preg_match( '/^[a-z0-9-]+$/', $slug );
	}

	/**
	 * Whether a version can be used in a URL.
	 *
	 * @param mixed $version Version.
	 * @return bool
	 */
	public static function valid_version( $version ) {
		return is_string( $version ) && (bool) preg_match( '/^[0-9A-Za-z.\-]+$/', $version ) && false === strpos( $version, '..' );
	}

	/**
	 * Whether a relative file path (from checksums) is safe to put in a URL.
	 *
	 * @param mixed $path Path.
	 * @return bool
	 */
	public static function valid_path( $path ) {
		if ( ! is_string( $path ) || '' === $path || '/' === $path[0] ) {
			return false;
		}
		if ( ! preg_match( '#^[A-Za-z0-9_\-./]+$#', $path ) ) {
			return false;
		}
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether a URL points to an allowed host over https.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function allowed_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}
		if ( 'https' !== strtolower( $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}
		if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
			return false;
		}
		return in_array( strtolower( $parts['host'] ), self::HOSTS, true );
	}

	/**
	 * GET with host checks on every hop.
	 *
	 * @param string $url       URL.
	 * @param int    $timeout   Timeout in seconds.
	 * @param int    $max_bytes Largest body accepted.
	 * @return string|\WP_Error Body.
	 */
	public function get( $url, $timeout, $max_bytes ) {
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( ! self::allowed_url( $url ) ) {
				return new \WP_Error( 'monomi_disallowed_host', __( 'The request was blocked because the host is not allowed.', 'monomi' ) );
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => $timeout,
					'redirection'         => 0,
					'limit_response_size' => $max_bytes + 1,
				)
			);
			if ( is_wp_error( $response ) ) {
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					break;
				}
				if ( 0 === strpos( $location, '/' ) && 0 !== strpos( $location, '//' ) ) {
					$parts    = wp_parse_url( $url );
					$location = 'https://' . $parts['host'] . $location;
				}
				$url = $location;
				continue;
			}
			if ( 200 !== $code ) {
				return new \WP_Error(
					'monomi_http_status',
					/* translators: %d: HTTP status code. */
					sprintf( __( 'The server returned HTTP %d.', 'monomi' ), $code ),
					array( 'status' => $code )
				);
			}
			$body = (string) wp_remote_retrieve_body( $response );
			if ( strlen( $body ) > $max_bytes ) {
				return new \WP_Error( 'monomi_too_large', __( 'The response was too large.', 'monomi' ) );
			}
			return $body;
		}
		return new \WP_Error( 'monomi_too_many_redirects', __( 'Too many redirects.', 'monomi' ) );
	}

	/**
	 * Per-file sha256 list of a released plugin version (cached per version).
	 *
	 * @param string $slug    Slug.
	 * @param string $version Version.
	 * @return array{source: string, files: array<string, string|string[]>}|\WP_Error
	 *         files maps a relative path to its sha256 (or the list of accepted sha256 values).
	 */
	public function checksums( $slug, $version ) {
		if ( ! self::valid_slug( $slug ) || ! self::valid_version( $version ) ) {
			return new \WP_Error( 'monomi_invalid_input', __( 'Invalid plugin slug or version.', 'monomi' ) );
		}
		$key    = self::CHECKSUMS_PREFIX . md5( $slug . '|' . $version );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['files'], $cached['source'] ) ) {
			return $cached;
		}

		$body = $this->get( 'https://downloads.wordpress.org/plugin-checksums/' . $slug . '/' . rawurlencode( $version ) . '.json', self::TIMEOUT_API, self::MAX_CHECKSUMS_BYTES );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$parsed = self::parse_checksums( $body, $slug, $version );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		set_transient( $key, $parsed, self::CHECKSUMS_TTL );
		return $parsed;
	}

	/**
	 * Parses a plugin-checksums JSON document, keeping only paths and sha256.
	 *
	 * @param string $json    JSON.
	 * @param string $slug    Slug.
	 * @param string $version Version.
	 * @return array{source: string, files: array<string, string|string[]>}|\WP_Error
	 */
	public static function parse_checksums( $json, $slug, $version ) {
		$data = json_decode( (string) $json, true );
		if ( ! is_array( $data ) || empty( $data['files'] ) || ! is_array( $data['files'] ) ) {
			return new \WP_Error( 'monomi_invalid_checksums', __( 'The checksums could not be read.', 'monomi' ) );
		}
		$files = array();
		foreach ( $data['files'] as $path => $sums ) {
			if ( ! is_array( $sums ) || ! isset( $sums['sha256'] ) || ! self::valid_path( (string) $path ) ) {
				continue;
			}
			$hashes = array_values( array_filter( (array) $sums['sha256'], array( self::class, 'is_sha256' ) ) );
			if ( ! $hashes ) {
				continue;
			}
			$files[ (string) $path ] = 1 === count( $hashes ) ? $hashes[0] : $hashes;
		}
		if ( ! $files ) {
			return new \WP_Error( 'monomi_invalid_checksums', __( 'The checksums could not be read.', 'monomi' ) );
		}

		// The SVN location is built here; "source" from the response is used only when it is
		// the same plugin's tag or trunk (plugins whose Stable tag is trunk have no tag).
		$source  = 'https://plugins.svn.wordpress.org/' . $slug . '/tags/' . $version . '/';
		$offered = isset( $data['source'] ) ? (array) $data['source'] : array();
		if ( $offered && ! in_array( $source, $offered, true ) ) {
			$trunk = 'https://plugins.svn.wordpress.org/' . $slug . '/trunk/';
			if ( in_array( $trunk, $offered, true ) ) {
				$source = $trunk;
			}
		}
		return array(
			'source' => $source,
			'files'  => $files,
		);
	}

	/**
	 * Fetches one file of a released version from plugins.svn.wordpress.org and checks its sha256.
	 *
	 * @param array  $checksums Result of checksums().
	 * @param string $path      Relative path in the plugin.
	 * @return string|\WP_Error Contents.
	 */
	public function file( array $checksums, $path ) {
		if ( ! self::valid_path( $path ) || ! isset( $checksums['files'][ $path ], $checksums['source'] ) ) {
			return new \WP_Error( 'monomi_invalid_input', __( 'Invalid file path.', 'monomi' ) );
		}
		$url  = $checksums['source'] . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) );
		$body = $this->get( $url, self::TIMEOUT_FILE, self::MAX_FILE_BYTES );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		if ( ! self::hash_matches( hash( 'sha256', $body ), $checksums['files'][ $path ] ) ) {
			return new \WP_Error( 'monomi_checksum_mismatch', __( 'The downloaded file did not match its checksum.', 'monomi' ) );
		}
		return $body;
	}

	/**
	 * Downloads the zip of a released version from downloads.wordpress.org to a temporary file.
	 *
	 * Same as download_url() (streamed to a wp_tempnam() file), but redirects are followed by
	 * hand so every hop's host is checked. The caller deletes the file (delete_temp()).
	 *
	 * @param string $slug      Slug.
	 * @param string $version   Version.
	 * @param int    $max_bytes Largest package accepted.
	 * @return string|\WP_Error Path of the temporary file. Error `monomi_package_too_large` when over $max_bytes.
	 */
	public function package( $slug, $version, $max_bytes ) {
		if ( ! self::valid_slug( $slug ) || ! self::valid_version( $version ) ) {
			return new \WP_Error( 'monomi_invalid_input', __( 'Invalid plugin slug or version.', 'monomi' ) );
		}
		$file = self::temp_file( 'pkg' );
		if ( ! $file ) {
			return new \WP_Error( 'monomi_temp_file', __( 'A temporary file could not be created.', 'monomi' ) );
		}
		$url = 'https://downloads.wordpress.org/plugin/' . $slug . '.' . rawurlencode( $version ) . '.zip';
		for ( $hop = 0; $hop <= self::MAX_REDIRECTS; $hop++ ) {
			if ( ! self::allowed_url( $url ) ) {
				self::delete_temp( $file );
				return new \WP_Error( 'monomi_disallowed_host', __( 'The request was blocked because the host is not allowed.', 'monomi' ) );
			}
			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'             => self::TIMEOUT_PACKAGE,
					'redirection'         => 0,
					'stream'              => true,
					'filename'            => $file,
					'limit_response_size' => (int) $max_bytes + 1,
				)
			);
			if ( is_wp_error( $response ) ) {
				self::delete_temp( $file );
				return $response;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					break;
				}
				if ( 0 === strpos( $location, '/' ) && 0 !== strpos( $location, '//' ) ) {
					$parts    = wp_parse_url( $url );
					$location = 'https://' . $parts['host'] . $location;
				}
				$url = $location;
				continue;
			}
			if ( 200 !== $code ) {
				self::delete_temp( $file );
				return new \WP_Error(
					'monomi_http_status',
					/* translators: %d: HTTP status code. */
					sprintf( __( 'The server returned HTTP %d.', 'monomi' ), $code ),
					array( 'status' => $code )
				);
			}
			clearstatcache( true, $file );
			$size = is_file( $file ) ? (int) filesize( $file ) : 0;
			if ( $size > $max_bytes ) {
				self::delete_temp( $file );
				return new \WP_Error( 'monomi_package_too_large', __( 'The plugin package is larger than the limit.', 'monomi' ), array( 'max_bytes' => (int) $max_bytes ) );
			}
			if ( $size <= 0 ) {
				self::delete_temp( $file );
				return new \WP_Error( 'monomi_package_unreadable', __( 'The plugin package could not be read.', 'monomi' ) );
			}
			return $file;
		}
		self::delete_temp( $file );
		return new \WP_Error( 'monomi_too_many_redirects', __( 'Too many redirects.', 'monomi' ) );
	}

	/**
	 * Largest package downloaded (settings in MB, then the `monomi_max_package_bytes` filter).
	 *
	 * @param int $megabytes Setting in MB (0 = default).
	 * @return int Bytes.
	 */
	public static function max_package_bytes( $megabytes = 0 ) {
		$bytes = $megabytes > 0 ? (int) $megabytes * 1048576 : self::MAX_PACKAGE_BYTES;
		/**
		 * Filters the largest plugin package (zip) downloaded for the code diff, in bytes.
		 *
		 * @param int $bytes Bytes (default 64MB or the setting).
		 */
		return max( 1, (int) apply_filters( 'monomi_max_package_bytes', $bytes ) );
	}

	/**
	 * Creates an empty temporary file named monomi-{kind}-*.tmp in get_temp_dir()
	 * (never in a directory served on the web).
	 *
	 * @param string $kind Short label.
	 * @return string|false Path.
	 */
	public static function temp_file( $kind ) {
		if ( ! function_exists( 'wp_tempnam' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$file = wp_tempnam( self::TEMP_PREFIX . preg_replace( '/[^a-z]/', '', (string) $kind ) );
		if ( ! is_string( $file ) || '' === $file || 0 !== strpos( basename( $file ), self::TEMP_PREFIX ) ) {
			return false;
		}
		// Readable and writable only by the owner.
		chmod( $file, 0600 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- our own temporary file.
		return $file;
	}

	/**
	 * Deletes one of our temporary files (only monomi-*.tmp files in the temp directory).
	 *
	 * @param string|null $file Path.
	 * @return void
	 */
	public static function delete_temp( $file ) {
		if ( ! is_string( $file ) || '' === $file || ! self::is_temp_file( $file ) ) {
			return;
		}
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}

	/**
	 * Deletes leftover temporary files older than $max_age seconds.
	 *
	 * @param int $max_age Seconds (0 = all).
	 * @return int Files deleted.
	 */
	public static function sweep_temp( $max_age = self::TEMP_MAX_AGE ) {
		$files = glob( trailingslashit( get_temp_dir() ) . self::TEMP_PREFIX . '*.tmp' );
		$count = 0;
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			if ( is_file( $file ) && ( $max_age <= 0 || time() - (int) filemtime( $file ) >= $max_age ) ) {
				wp_delete_file( $file );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether a path is one of our temporary files.
	 *
	 * @param string $file Path.
	 * @return bool
	 */
	public static function is_temp_file( $file ) {
		$dir = realpath( get_temp_dir() );
		$own = realpath( dirname( $file ) );
		return $dir && $own === $dir && (bool) preg_match( '/^' . preg_quote( self::TEMP_PREFIX, '/' ) . '[A-Za-z0-9_\-]*\.tmp$/', basename( $file ) );
	}

	/**
	 * Whether a sha256 is one of the accepted values.
	 *
	 * @param string          $hash     Hash.
	 * @param string|string[] $expected Accepted hash or hashes.
	 * @return bool
	 */
	public static function hash_matches( $hash, $expected ) {
		foreach ( (array) $expected as $candidate ) {
			if ( is_string( $candidate ) && hash_equals( strtolower( $candidate ), strtolower( (string) $hash ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a value looks like a sha256 hex digest.
	 *
	 * @param mixed $value Value.
	 * @return bool
	 */
	public static function is_sha256( $value ) {
		return is_string( $value ) && (bool) preg_match( '/^[a-f0-9]{64}$/i', $value );
	}
}
