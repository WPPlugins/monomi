<?php
/**
 * Changelog parser.
 *
 * Turns a changelog (wp.org HTML section, readme.txt "= 1.2.3 =" or Markdown "## 1.2.3")
 * into version entries and extracts the range between the installed and the new version.
 *
 * This class has no WordPress dependencies so it can be unit tested in isolation.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi;

defined( 'ABSPATH' ) || exit;

/**
 * Parses changelogs.
 */
class Changelog_Parser {

	/**
	 * Default maximum length (characters) of the extracted changelog text sent to AI.
	 */
	const DEFAULT_MAX_LENGTH = 8000;

	/**
	 * Keywords that indicate a security fix (case-insensitive, matched as substrings).
	 *
	 * @var string[]
	 */
	const SECURITY_KEYWORDS = array(
		'security',
		'vulnerab',
		'xss',
		'cross-site scripting',
		'csrf',
		'cross-site request forgery',
		'sql injection',
		'sqli',
		'cve-',
		'privilege escalation',
		'remote code execution',
		'authentication bypass',
		'セキュリティ',
		'脆弱性',
	);

	/**
	 * Parses a changelog into entries, newest first as they appear.
	 *
	 * @param string $changelog Changelog text or HTML.
	 * @return array<int, array{version: string, text: string}>
	 */
	public function parse( $changelog ) {
		$lines   = $this->to_lines( (string) $changelog );
		$entries = array();
		$current = null;

		foreach ( $lines as $line ) {
			$version = $this->header_version( $line );
			if ( null !== $version ) {
				if ( null !== $current ) {
					$entries[] = $current;
				}
				$current = array(
					'version' => $version,
					'text'    => '',
				);
				continue;
			}
			if ( null === $current ) {
				continue;
			}
			$trimmed = trim( $line );
			if ( '' !== $trimmed ) {
				$current['text'] .= ( '' === $current['text'] ? '' : "\n" ) . $trimmed;
			}
		}
		if ( null !== $current ) {
			$entries[] = $current;
		}

		return $entries;
	}

	/**
	 * Returns the entries in the range (from, to].
	 *
	 * @param array<int, array{version: string, text: string}> $entries Parsed entries.
	 * @param string                                           $from    Installed version (exclusive).
	 * @param string                                           $to      New version (inclusive).
	 * @return array<int, array{version: string, text: string}>
	 */
	public function between( array $entries, $from, $to ) {
		$out  = array();
		$seen = array();
		foreach ( $entries as $entry ) {
			$version = $entry['version'];
			if ( isset( $seen[ $version ] ) ) {
				continue;
			}
			if ( version_compare( $version, (string) $from, '>' ) && version_compare( $version, (string) $to, '<=' ) ) {
				$out[]            = $entry;
				$seen[ $version ] = true;
			}
		}
		return $out;
	}

	/**
	 * Parses a changelog and returns a summary of the update range.
	 *
	 * @param string $changelog  Changelog text or HTML.
	 * @param string $from       Installed version.
	 * @param string $to         New version.
	 * @param int    $max_length Maximum length of the returned text.
	 * @return array{available: bool, entries: array, versions_in_range: int, text: string, truncated: bool, security: bool}
	 */
	public function extract( $changelog, $from, $to, $max_length = self::DEFAULT_MAX_LENGTH ) {
		$entries = $this->between( $this->parse( $changelog ), $from, $to );
		$text    = '';
		foreach ( $entries as $entry ) {
			$text .= '= ' . $entry['version'] . " =\n" . $entry['text'] . "\n\n";
		}
		$text      = trim( $text );
		$truncated = false;
		if ( $max_length > 0 && $this->strlen( $text ) > $max_length ) {
			$text      = $this->substr( $text, $max_length ) . "\n[...]";
			$truncated = true;
		}

		return array(
			'available'         => array() !== $entries,
			'entries'           => $entries,
			'versions_in_range' => count( $entries ),
			'text'              => $text,
			'truncated'         => $truncated,
			'security'          => $this->mentions_security( $text ),
		);
	}

	/**
	 * Whether the text mentions a security fix.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	public function mentions_security( $text ) {
		$haystack = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
		foreach ( self::SECURITY_KEYWORDS as $keyword ) {
			if ( false !== strpos( $haystack, $keyword ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Converts a changelog (HTML or text) into plain lines. Headings are marked with "## ".
	 *
	 * @param string $changelog Changelog.
	 * @return string[]
	 */
	private function to_lines( $changelog ) {
		$text = str_replace( array( "\r\n", "\r" ), "\n", $changelog );

		if ( false !== strpos( $text, '<' ) ) {
			$text = preg_replace( '#<h[1-6][^>]*>(.*?)</h[1-6]>#is', "\n## $1\n", $text );
			$text = preg_replace( '#<p[^>]*>\s*<(strong|b)>(.*?)</\1>\s*</p>#is', "\n## $2\n", $text );
			$text = preg_replace( '#<li[^>]*>#i', "\n- ", $text );
			$text = preg_replace( '#<br\s*/?>|</p>|</li>#i', "\n", $text );
			$text = preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $text );
			$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return explode( "\n", $text );
	}

	/**
	 * Returns the version if the line is a version heading, otherwise null.
	 *
	 * Accepts "= 1.2.3 =", "## 1.2.3", "### v1.2.3 - 2024-01-01", "**1.2.3**", "Version 1.2.3 (2024-01-01)".
	 * A bare line counts only when it starts with a version and is short (e.g. "1.2.3 - 2024-01-01").
	 *
	 * @param string $line Line.
	 * @return string|null
	 */
	public function header_version( $line ) {
		$line = trim( $line );
		if ( '' === $line ) {
			return null;
		}

		$marked = false;
		if ( preg_match( '/^(=+|#+|\*\*)\s*(.*?)\s*(=+|\*\*)?$/u', $line, $m ) ) {
			$marked = true;
			$line   = trim( $m[2], " \t*:[]" );
		}

		$version = '(?:version\s+|ver\.?\s*)?\[?v?(\d+(?:\.\d+){1,3}(?:[-+.]?[0-9a-z]+)*)\]?';
		if ( $marked ) {
			$pattern = '/^' . $version . '(?=$|[\s\-–—(:,\]])/iu';
		} else {
			// Bare lines: only "1.2.3", "1.2.3 - 2024-01-01", "1.2.3 (2024-01-01)" or "1.2.3:".
			if ( strlen( $line ) > 40 ) {
				return null;
			}
			$pattern = '/^' . $version . '\s*(?:$|[-–—(:]\s*[^a-z]*$)/iu';
		}
		if ( ! preg_match( $pattern, $line, $m ) ) {
			return null;
		}
		return $m[1];
	}

	/**
	 * Multibyte-safe strlen.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private function strlen( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Multibyte-safe substr from 0.
	 *
	 * @param string $text   Text.
	 * @param int    $length Length.
	 * @return string
	 */
	private function substr( $text, $length ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $length, 'UTF-8' ) : substr( $text, 0, $length );
	}
}
