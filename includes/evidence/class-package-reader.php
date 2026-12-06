<?php
/**
 * Package reader: reads files from a plugin zip without extracting it.
 *
 * Entries are read into memory one at a time and looked up by the paths in the version's
 * checksums. The package is checked against size limits before reading.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a zip package.
 */
class Package_Reader {

	/**
	 * Most entries accepted.
	 */
	const MAX_ENTRIES = 20000;

	/**
	 * Largest total uncompressed size accepted (bytes).
	 */
	const MAX_TOTAL = 209715200;

	/**
	 * Largest file read (bytes); larger files are skipped.
	 */
	const MAX_FILE = 1048576;

	/**
	 * Largest ratio of uncompressed to compressed size.
	 */
	const MAX_RATIO = 100;

	/**
	 * Largest central directory (bytes). WooCommerce, about 6,400 files, has under 1 MB.
	 */
	const MAX_DIRECTORY = 8388608;

	/**
	 * End of central directory record: signature and fixed size.
	 */
	const EOCD_SIGNATURE = "PK\x05\x06";
	const EOCD_SIZE      = 22;

	/**
	 * ZipArchive instance, PclZip instance, or null.
	 *
	 * @var \ZipArchive|\PclZip|null
	 */
	private $zip = null;

	/**
	 * Entry name => [ index, size ].
	 *
	 * @var array<string, array{0: int, 1: int}>
	 */
	private $entries = array();

	/**
	 * Whether a zip library is available.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'ZipArchive' ) || is_readable( ABSPATH . 'wp-admin/includes/class-pclzip.php' );
	}

	/**
	 * Limits, filterable with `monomi_package_limits` (tests).
	 *
	 * @return array{entries: int, total: int, file: int, ratio: int, directory: int}
	 */
	public static function limits() {
		$defaults = array(
			'entries'   => self::MAX_ENTRIES,
			'total'     => self::MAX_TOTAL,
			'file'      => self::MAX_FILE,
			'ratio'     => self::MAX_RATIO,
			'directory' => self::MAX_DIRECTORY,
		);
		/**
		 * Filters the limits for reading plugin packages.
		 *
		 * @param array $limits entries, total (bytes), file (bytes), ratio, directory (bytes of the central directory).
		 */
		$limits = apply_filters( 'monomi_package_limits', $defaults );
		return array_map( 'intval', array_merge( $defaults, is_array( $limits ) ? $limits : array() ) );
	}

	/**
	 * Opens and checks a package.
	 *
	 * @param string $file    Zip file.
	 * @param bool   $use_zip Use ZipArchive when available (false forces PclZip; tests).
	 * @return true|\WP_Error
	 */
	public function open( $file, $use_zip = true ) {
		$this->close();
		$limits = self::limits();
		clearstatcache( true, $file );
		$bytes = is_readable( $file ) ? (int) filesize( $file ) : 0;
		if ( $bytes <= 0 ) {
			return new \WP_Error( 'monomi_package_unreadable', __( 'The plugin package could not be read.', 'monomi' ) );
		}
		// Check the entry count and the size of the central directory before a zip library reads it:
		// PclZip::listContent() builds the whole list first, so a huge directory could exhaust memory.
		$directory = self::directory( $file, $bytes );
		if ( is_wp_error( $directory ) ) {
			return $directory;
		}
		if ( $directory['entries'] > $limits['entries'] ) {
			return new \WP_Error( 'monomi_package_too_many_entries', __( 'The plugin package has too many files.', 'monomi' ) );
		}
		if ( $directory['size'] > $limits['directory'] ) {
			return new \WP_Error( 'monomi_package_too_many_entries', __( 'The plugin package has too many files.', 'monomi' ) );
		}
		$expected = $directory['entries'];
		$list     = $use_zip && class_exists( 'ZipArchive' ) ? $this->list_zip_archive( $file ) : $this->list_pclzip( $file );
		if ( is_wp_error( $list ) ) {
			return $list;
		}
		if ( count( $list ) !== $expected ) {
			$this->close();
			return new \WP_Error( 'monomi_package_corrupt', __( 'The plugin package is not a valid zip file.', 'monomi' ) );
		}
		if ( count( $list ) > $limits['entries'] ) {
			$this->close();
			return new \WP_Error( 'monomi_package_too_many_entries', __( 'The plugin package has too many files.', 'monomi' ) );
		}
		$total = 0;
		foreach ( $list as $entry ) {
			$total += max( 0, (int) $entry['size'] );
		}
		if ( $total > $limits['total'] ) {
			$this->close();
			return new \WP_Error( 'monomi_package_too_large', __( 'The plugin package is too large when uncompressed.', 'monomi' ) );
		}
		if ( $total > $limits['ratio'] * $bytes ) {
			$this->close();
			return new \WP_Error( 'monomi_package_ratio', __( 'The plugin package is compressed too strongly to be read safely.', 'monomi' ) );
		}
		$this->entries = array();
		foreach ( $list as $entry ) {
			$name = (string) $entry['name'];
			// Entry names are never used as paths on disk.
			if ( '/' === substr( $name, -1 ) || ! self::safe_name( $name ) ) {
				continue;
			}
			$this->entries[ $name ] = array( (int) $entry['index'], (int) $entry['size'] );
		}
		return true;
	}

	/**
	 * Entry names (files only).
	 *
	 * @return string[]
	 */
	public function names() {
		return array_keys( $this->entries );
	}

	/**
	 * Reads one file.
	 *
	 * @param string $name Entry name (e.g. "slug/includes/file.php").
	 * @return string|\WP_Error Contents. Error `monomi_package_missing` or `monomi_package_file_too_large`.
	 */
	public function read( $name ) {
		if ( ! isset( $this->entries[ $name ] ) ) {
			return new \WP_Error( 'monomi_package_missing', __( 'The file is not in the plugin package.', 'monomi' ) );
		}
		$max                  = self::limits()['file'];
		list( $index, $size ) = $this->entries[ $name ];
		if ( $size > $max ) {
			return new \WP_Error( 'monomi_package_file_too_large', __( 'The file is too large to read.', 'monomi' ) );
		}
		if ( $this->zip instanceof \ZipArchive ) {
			// Do not trust the size in the entry's header.
			$data = $this->zip->getFromIndex( $index, $max + 1 );
		} else {
			$data = $this->read_pclzip( $index );
		}
		if ( ! is_string( $data ) ) {
			return new \WP_Error( 'monomi_package_unreadable', __( 'The plugin package could not be read.', 'monomi' ) );
		}
		if ( strlen( $data ) > $max ) {
			return new \WP_Error( 'monomi_package_file_too_large', __( 'The file is too large to read.', 'monomi' ) );
		}
		return $data;
	}

	/**
	 * Closes the package.
	 *
	 * @return void
	 */
	public function close() {
		if ( $this->zip instanceof \ZipArchive ) {
			$this->zip->close();
		}
		$this->zip     = null;
		$this->entries = array();
	}

	/**
	 * Whether an entry name is a plain relative path (no "..", no absolute path, no drive).
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function safe_name( $name ) {
		if ( '' === $name || '/' === $name[0] || '\\' === $name[0] || false !== strpos( $name, '\\' ) || false !== strpos( $name, "\0" ) || preg_match( '/^[A-Za-z]:/', $name ) ) {
			return false;
		}
		foreach ( explode( '/', rtrim( $name, '/' ) ) as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reads the end of central directory record without a zip library.
	 *
	 * The record is the last 22 bytes, or is followed by a comment of up to 65,535 bytes. With a
	 * comment, the window must hold exactly one signature: a second one could make PclZip (which
	 * takes the first) and this check see different directories, so such a package is refused.
	 * Split archives and ZIP64 (more than 65,535 entries or 4 GB) are refused too; plugin packages
	 * are neither.
	 *
	 * @param string $file  Zip file.
	 * @param int    $bytes Size of the file.
	 * @return array{entries: int, size: int}|\WP_Error
	 */
	public static function directory( $file, $bytes ) {
		$corrupt = new \WP_Error( 'monomi_package_corrupt', __( 'The plugin package is not a valid zip file.', 'monomi' ) );
		if ( $bytes < self::EOCD_SIZE ) {
			return $corrupt;
		}
		$start = max( 0, $bytes - self::EOCD_SIZE - 65535 );
		$tail  = file_get_contents( $file, false, null, $start ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- our own temporary file, at most 64 KB from its end.
		if ( ! is_string( $tail ) || strlen( $tail ) < self::EOCD_SIZE ) {
			return $corrupt;
		}
		// Without a comment the record is the last 22 bytes, where PclZip and libzip look first.
		$at = strlen( $tail ) - self::EOCD_SIZE;
		if ( self::EOCD_SIGNATURE !== substr( $tail, $at, 4 ) || "\0\0" !== substr( $tail, -2 ) ) {
			// With a comment, exactly one signature may appear in the window.
			$at = strpos( $tail, self::EOCD_SIGNATURE );
			if ( false === $at || false !== strpos( $tail, self::EOCD_SIGNATURE, $at + 1 ) ) {
				return $corrupt;
			}
		}
		$record = substr( $tail, $at, self::EOCD_SIZE );
		if ( strlen( $record ) < self::EOCD_SIZE ) {
			return $corrupt;
		}
		$eocd = unpack( 'vdisk/vcd_disk/vdisk_entries/ventries/Vsize/Voffset/vcomment', substr( $record, 4 ) );
		if ( ! is_array( $eocd ) || $start + $at + self::EOCD_SIZE + $eocd['comment'] !== $bytes ) {
			return $corrupt;
		}
		if ( 0 !== $eocd['disk'] || 0 !== $eocd['cd_disk'] || $eocd['disk_entries'] !== $eocd['entries'] || 0xFFFF === $eocd['entries'] || 0xFFFFFFFF === $eocd['size'] || 0xFFFFFFFF === $eocd['offset'] ) {
			return $corrupt;
		}
		if ( $eocd['offset'] + $eocd['size'] > $start + $at ) {
			return $corrupt;
		}
		return array(
			'entries' => (int) $eocd['entries'],
			'size'    => (int) $eocd['size'],
		);
	}

	/**
	 * Entries via ZipArchive.
	 *
	 * @param string $file File.
	 * @return array[]|\WP_Error
	 */
	private function list_zip_archive( $file ) {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $file, \ZipArchive::RDONLY ) ) {
			return new \WP_Error( 'monomi_package_corrupt', __( 'The plugin package is not a valid zip file.', 'monomi' ) );
		}
		$this->zip = $zip;
		$list      = array();
		$count     = $zip->count();
		if ( $count > self::limits()['entries'] ) {
			return array_fill( 0, $count, array( 'size' => 0 ) );
		}
		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) ) {
				return new \WP_Error( 'monomi_package_corrupt', __( 'The plugin package is not a valid zip file.', 'monomi' ) );
			}
			$list[] = array(
				'index' => $i,
				'name'  => (string) $stat['name'],
				'size'  => (int) $stat['size'],
			);
		}
		return $list;
	}

	/**
	 * Entries via PclZip (bundled with WordPress).
	 *
	 * @param string $file File.
	 * @return array[]|\WP_Error
	 */
	private function list_pclzip( $file ) {
		if ( ! class_exists( 'PclZip' ) ) {
			if ( ! is_readable( ABSPATH . 'wp-admin/includes/class-pclzip.php' ) ) {
				return new \WP_Error( 'monomi_package_no_zip', __( 'No zip library is available.', 'monomi' ) );
			}
			require_once ABSPATH . 'wp-admin/includes/class-pclzip.php';
		}
		$zip     = new \PclZip( $file );
		$content = $zip->listContent();
		if ( ! is_array( $content ) ) {
			return new \WP_Error( 'monomi_package_corrupt', __( 'The plugin package is not a valid zip file.', 'monomi' ) );
		}
		$this->zip = $zip;
		$list      = array();
		foreach ( $content as $entry ) {
			$list[] = array(
				'index' => (int) $entry['index'],
				'name'  => (string) $entry['filename'],
				'size'  => (int) $entry['size'],
			);
		}
		return $list;
	}

	/**
	 * Reads one entry via PclZip.
	 *
	 * @param int $index Index.
	 * @return string|null
	 */
	private function read_pclzip( $index ) {
		if ( ! $this->zip instanceof \PclZip ) {
			return null;
		}
		$result = $this->zip->extract( PCLZIP_OPT_BY_INDEX, array( $index ), PCLZIP_OPT_EXTRACT_AS_STRING );
		if ( ! is_array( $result ) || ! isset( $result[0]['content'] ) ) {
			return null;
		}
		return (string) $result[0]['content'];
	}
}
