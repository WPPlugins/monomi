<?php
/**
 * Forum monitor: reports in the plugin's WordPress.org support forum after the new version
 * was released.
 *
 * Source: the forum's RSS feed, fetched through Remote_Fetcher. The feed holds only the
 * newest topics, so every fetch is merged into the option `monomi_forum` with the start of
 * the period seen without gaps. Counts are only compared over that period.
 *
 * Titles and excerpts are untrusted text and are escaped on display.
 *
 * @package MT8\Monomi
 */

namespace MT8\Monomi\Evidence;

use MT8\Monomi\Store;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches, classifies and counts forum topics.
 */
class Forum_Monitor {

	/**
	 * Option with the topics seen per slug.
	 */
	const OPTION = 'monomi_forum';

	/**
	 * Transient prefix of the parsed feed.
	 */
	const FEED_PREFIX = 'monomi_feed_';

	/**
	 * Feed cache lifetime: at most one request per plugin every 6 hours.
	 */
	const FEED_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * After a failed request, wait this long before trying again.
	 */
	const FAIL_TTL = 30 * MINUTE_IN_SECONDS;

	/**
	 * Largest feed accepted (bytes).
	 */
	const MAX_FEED_BYTES = 1048576;

	/**
	 * Topics in a full feed. Fewer means the feed holds every topic.
	 */
	const FEED_SIZE = 30;

	/**
	 * Topics kept per slug, and for how long.
	 */
	const KEEP_TOPICS = 200;
	const KEEP_DAYS   = 60;

	/**
	 * Most slugs kept in the option.
	 */
	const KEEP_SLUGS = 50;

	/**
	 * Before this time after the release, reports may not have arrived yet.
	 */
	const EARLY = 2 * DAY_IN_SECONDS;

	/**
	 * Shortest periods before and after the release over which topics per day are compared.
	 */
	const MIN_DAYS_BEFORE = 3;
	const MIN_DAYS_AFTER  = 2;

	/**
	 * Longest period before the release used for the comparison.
	 */
	const MAX_DAYS_BEFORE = 30;

	/**
	 * Topics listed in a result (bug-like topics after the release).
	 */
	const LIST_SIZE = 30;

	/**
	 * Lengths kept from third-party text.
	 */
	const TITLE_LENGTH   = 200;
	const EXCERPT_LENGTH = 600;

	/**
	 * Forum topic URLs that may be linked.
	 */
	const TOPIC_URL = 'https://wordpress.org/support/topic/';

	/**
	 * Words that make a topic look like a bug report after an update (regular expressions,
	 * case-insensitive). Filterable with `monomi_forum_keywords`.
	 */
	const DEFAULT_KEYWORDS = array(
		'fatal_error'     => '\bfatal error\b|\bphp fatal\b|\buncaught (?:error|exception|typeerror|argumentcounterror)\b',
		'critical_error'  => '\bcritical error\b|\bthere has been a critical error\b',
		'white_screen'    => '\bwhite screen\b|\bwsod\b|\bblank (?:page|screen)\b',
		'broken'          => '\bbr(?:oke|oken|eaks|eaking)\b',
		'after_update'    => '\b(?:after|since|with) (?:the )?(?:latest |last |recent |new )?(?:update|upgrade|updating|upgrading)\b|\bafter (?:updating|upgrading)\b|\bupdated? to (?:version |v)?\d',
		'conflict'        => '\bconflicts?\b|\bincompatib(?:le|ility)\b',
		'stopped_working' => '\b(?:stopped|stops|not|no longer) working\b|\bdoesn\'?t work (?:anymore|any more)\b',
		'server_error'    => '\b(?:http |error )500\b|\b500 (?:internal|server|error)\b|\binternal server error\b',
		'rollback'        => '\broll(?:ed)? ?back\b|\bdowngrad(?:e|ed|ing)\b|\brevert(?:ed|ing)? (?:to|back)\b',
		'crash'           => '\bcrash(?:es|ed|ing)?\b|\bsite (?:is )?down\b',
		'regression'      => '\bregression\b',
	);

	/**
	 * Single words that name plugins or themes but are common in forum posts: not taken as
	 * mentions of a component.
	 */
	const COMMON_WORDS = array( 'admin', 'analytics', 'backup', 'blocks', 'booking', 'cache', 'calendar', 'captcha', 'checkout', 'comments', 'contact', 'cookie', 'editor', 'email', 'events', 'forms', 'gallery', 'google', 'import', 'login', 'members', 'menus', 'newsletter', 'payments', 'popup', 'redirection', 'search', 'security', 'shipping', 'sitemap', 'slider', 'social', 'subscriptions', 'tables', 'theme', 'tickets', 'translate', 'widgets' );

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
	 * Feed URL of a plugin's forum (English forum; the per-plugin feeds of local forums are empty).
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	public static function feed_url( $slug ) {
		return 'https://wordpress.org/support/plugin/' . $slug . '/feed/';
	}

	/**
	 * Collects the forum evidence for a pending update.
	 *
	 * @param array    $args {
	 *     Options.
	 *
	 *     @type string   $slug         Slug.
	 *     @type string   $new_version  New version.
	 *     @type int|null $released_at  Release time from the Plugin API (null when unknown).
	 *     @type array[]  $components   Other active plugins and themes: [ slug, names[] ].
	 *     @type int|null $threads      support_threads from the Plugin API (last two months).
	 *     @type int|null $resolved     support_threads_resolved from the Plugin API.
	 *     @type bool     $refresh      Fetch even when the cached feed is fresh (still at most every FAIL_TTL).
	 * }
	 * @param int|null $now Current time (tests).
	 * @return array Evidence (`status` complete, error or unavailable).
	 */
	public function collect( array $args, $now = null ) {
		$now  = null === $now ? time() : (int) $now;
		$slug = isset( $args['slug'] ) ? (string) $args['slug'] : '';
		if ( ! Remote_Fetcher::valid_slug( $slug ) ) {
			return self::failure( 'error', __( 'Invalid plugin slug or version.', 'monomi' ), $now );
		}
		if ( ! function_exists( 'simplexml_load_string' ) ) {
			return self::failure( 'unavailable', __( 'The PHP SimpleXML extension is not available.', 'monomi' ), $now );
		}

		$state = self::state( $slug );
		$feed  = $this->feed( $slug, ! empty( $args['refresh'] ), $now );
		if ( is_wp_error( $feed ) ) {
			$failed = self::failure( 'error', $feed->get_error_message(), $now );
			// The API's two-month thread count is still shown (no points).
			$failed['threads']  = isset( $args['threads'] ) ? $args['threads'] : null;
			$failed['resolved'] = isset( $args['resolved'] ) ? $args['resolved'] : null;
			return $failed;
		}
		if ( empty( $state['merged_at'] ) || (int) $state['merged_at'] < (int) $feed['fetched_at'] ) {
			$state = self::merge( $state, $feed['items'], (int) $feed['fetched_at'], isset( $args['components'] ) ? (array) $args['components'] : array() );
		}

		// Release time: the Plugin API's "last updated" when the new version is the latest one,
		// otherwise when Monomi first saw the update (later than the real release, so fewer
		// reports count as "after": it never inflates them).
		$version = isset( $args['new_version'] ) ? (string) $args['new_version'] : '';
		if ( ! isset( $state['seen'][ $version ] ) ) {
			$state['seen'][ $version ] = $now;
			$state['seen']             = array_slice( $state['seen'], -10, null, true );
		}
		$released = isset( $args['released_at'] ) && $args['released_at'] ? (int) $args['released_at'] : 0;
		$source   = 'api';
		if ( $released <= 0 || $released > $now ) {
			$released = (int) $state['seen'][ $version ];
			$source   = 'detected';
		}
		self::save_state( $slug, $state );

		$evidence = self::evaluate( $state, $version, $released, $now );
		if ( 'detected' === $source ) {
			$evidence['early'] = false; // The real release date is unknown (and earlier).
		}

		return array_merge(
			array(
				'status'         => 'complete',
				'checked_at'     => $now,
				'fetched_at'     => (int) $feed['fetched_at'],
				'feed_cached'    => ! empty( $feed['cached'] ),
				'feed_topics'    => count( $feed['items'] ),
				'release_source' => $source,
				'threads'        => isset( $args['threads'] ) ? $args['threads'] : null,
				'resolved'       => isset( $args['resolved'] ) ? $args['resolved'] : null,
			),
			$evidence
		);
	}

	/**
	 * The parsed feed, cached for FEED_TTL (failures for FAIL_TTL).
	 *
	 * @param string   $slug    Slug.
	 * @param bool     $refresh Ignore a fresh cache older than FAIL_TTL.
	 * @param int|null $now     Current time.
	 * @return array{fetched_at: int, items: array[], cached: bool}|\WP_Error
	 */
	public function feed( $slug, $refresh = false, $now = null ) {
		$now    = null === $now ? time() : (int) $now;
		$key    = self::FEED_PREFIX . md5( $slug );
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached['fetched_at'] ) ) {
			$age = $now - (int) $cached['fetched_at'];
			if ( isset( $cached['error'] ) && $age < self::FAIL_TTL ) {
				return new \WP_Error( 'monomi_forum_unavailable', (string) $cached['error'] );
			}
			if ( isset( $cached['items'] ) && $age < self::FEED_TTL && ( ! $refresh || $age < self::FAIL_TTL ) ) {
				$cached['cached'] = true;
				return $cached;
			}
		}

		$body  = $this->fetcher->get( self::feed_url( $slug ), Remote_Fetcher::TIMEOUT_API, self::MAX_FEED_BYTES );
		$items = is_wp_error( $body ) ? $body : self::parse_feed( $body );
		if ( is_wp_error( $items ) ) {
			set_transient(
				$key,
				array(
					'fetched_at' => $now,
					'error'      => $items->get_error_message(),
				),
				self::FAIL_TTL
			);
			return $items;
		}
		$feed = array(
			'fetched_at' => $now,
			'items'      => $items,
		);
		set_transient( $key, $feed, self::FEED_TTL );
		$feed['cached'] = false;
		return $feed;
	}

	/**
	 * Parses an RSS 2.0 feed of forum topics. A DTD is refused.
	 *
	 * @param string $xml XML.
	 * @return array[]|\WP_Error Topics: guid, title, link, date, excerpt, replies.
	 */
	public static function parse_feed( $xml ) {
		$xml = (string) $xml;
		if ( '' === trim( $xml ) || ! function_exists( 'simplexml_load_string' ) ) {
			return new \WP_Error( 'monomi_forum_invalid', __( 'The forum feed could not be read.', 'monomi' ) );
		}
		if ( false !== stripos( $xml, '<!DOCTYPE' ) || false !== stripos( $xml, '<!ENTITY' ) ) {
			return new \WP_Error( 'monomi_forum_invalid', __( 'The forum feed could not be read.', 'monomi' ) );
		}
		$previous = libxml_use_internal_errors( true );
		$doc      = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $doc || ! isset( $doc->channel ) ) {
			return new \WP_Error( 'monomi_forum_invalid', __( 'The forum feed could not be read.', 'monomi' ) );
		}

		$items = array();
		foreach ( $doc->channel->item as $node ) {
			$date = strtotime( (string) $node->pubDate ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- RSS element name.
			$guid = trim( (string) $node->guid );
			$link = trim( (string) $node->link );
			if ( ! $date || ( '' === $guid && '' === $link ) ) {
				continue;
			}
			$html    = (string) $node->description;
			$replies = null;
			if ( preg_match( '/Replies:\s*(\d+)/i', wp_strip_all_tags( $html ), $m ) ) {
				$replies = (int) $m[1];
			}
			$excerpt = self::clean( preg_replace( '/^\s*Replies:\s*\d+\s*/i', '', self::text( $html ) ), self::EXCERPT_LENGTH );
			$items[] = array(
				'guid'    => '' !== $guid ? $guid : $link,
				'title'   => self::clean( preg_replace( '/^\s*\[[^\]]{1,100}\]\s*/', '', self::text( (string) $node->title ) ), self::TITLE_LENGTH ),
				'link'    => self::topic_url( $link ),
				'date'    => (int) $date,
				'excerpt' => $excerpt,
				'replies' => $replies,
			);
			if ( count( $items ) >= 100 ) {
				break;
			}
		}
		return $items;
	}

	/**
	 * Classifies a topic: bug-like words, version numbers and mentions of this site's components.
	 *
	 * @param array   $item       Topic (title, excerpt).
	 * @param array[] $components Components: [ slug, names[] ].
	 * @return array{bug: bool, keywords: string[], versions: string[], mentions: string[]}
	 */
	public static function classify( array $item, array $components = array() ) {
		$text     = ( isset( $item['title'] ) ? $item['title'] : '' ) . "\n" . ( isset( $item['excerpt'] ) ? $item['excerpt'] : '' );
		$keywords = array();
		foreach ( self::keywords() as $id => $pattern ) {
			if ( @preg_match( '/' . str_replace( '/', '\/', $pattern ) . '/iu', $text ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- filtered patterns may be invalid.
				$keywords[] = (string) $id;
			}
		}
		return array(
			'bug'      => (bool) $keywords,
			'keywords' => $keywords,
			'versions' => self::versions_in( $text ),
			'mentions' => self::mentions( $text, $components ),
		);
	}

	/**
	 * Bug keywords (filtered).
	 *
	 * @return array<string, string>
	 */
	public static function keywords() {
		/**
		 * Filters the regular expressions (case-insensitive, without delimiters) that make a
		 * forum topic look like a bug report after an update.
		 *
		 * @param array<string, string> $keywords Patterns keyed by id.
		 */
		$keywords = apply_filters( 'monomi_forum_keywords', self::DEFAULT_KEYWORDS );
		return is_array( $keywords ) ? array_filter( $keywords, 'is_string' ) : self::DEFAULT_KEYWORDS;
	}

	/**
	 * Version numbers in a text: x.y.z (and longer) anywhere, x.y only after "version" or "v".
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function versions_in( $text ) {
		$out = array();
		if ( preg_match_all( '/(?<![\d.])(\d{1,4}\.\d{1,4}\.\d{1,4}(?:\.\d{1,4})?)(?![\d.]*\d)/', $text, $m ) ) {
			$out = $m[1];
		}
		if ( preg_match_all( '/\b(?:version|ver\.?|v)\s?(\d{1,4}\.\d{1,4})(?![\d.]*\d)/i', $text, $m ) ) {
			$out = array_merge( $out, $m[1] );
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 5 );
	}

	/**
	 * Components of this site named in a text (whole words; short or generic names ignored).
	 *
	 * @param string  $text       Text.
	 * @param array[] $components Components: [ slug, names[] ].
	 * @return string[] Slugs.
	 */
	public static function mentions( $text, array $components ) {
		$text = strtolower( $text );
		$out  = array();
		foreach ( $components as $component ) {
			if ( ! isset( $component['slug'] ) ) {
				continue;
			}
			$terms   = array();
			$slug    = strtolower( (string) $component['slug'] );
			$terms[] = $slug;
			$terms[] = str_replace( '-', ' ', $slug );
			foreach ( isset( $component['names'] ) ? (array) $component['names'] : array() as $name ) {
				$terms[] = strtolower( trim( (string) $name ) );
			}
			$terms = array_filter( $terms, array( self::class, 'distinctive' ) );
			foreach ( array_unique( $terms ) as $term ) {
				if ( preg_match( '/(?<![a-z0-9])' . preg_quote( $term, '/' ) . '(?![a-z0-9])/u', $text ) ) {
					$out[] = (string) $component['slug'];
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Whether a plugin or theme name is distinctive enough to count as a mention: at least five
	 * characters, and not a single common word.
	 *
	 * @param string $term Lowercase name or slug.
	 * @return bool
	 */
	public static function distinctive( $term ) {
		$term = trim( (string) $term );
		if ( strlen( $term ) < 5 ) {
			return false;
		}
		return (bool) preg_match( '/[\s\-]/', $term ) || ! in_array( $term, self::COMMON_WORDS, true );
	}

	/**
	 * Merges fetched topics into the state and updates the period seen without gaps.
	 *
	 * The feed covers [oldest topic in it, fetch time] (or everything when it is not full).
	 * When it reaches back to the previous fetch, the periods join; otherwise topics may have
	 * been missed in between, and the period restarts at the oldest topic of this feed.
	 *
	 * @param array   $state      State (see state()).
	 * @param array[] $items      Parsed topics.
	 * @param int     $fetched_at Fetch time.
	 * @param array[] $components Components for mentions.
	 * @return array State.
	 */
	public static function merge( array $state, array $items, $fetched_at, array $components = array() ) {
		$state   = array_merge( self::empty_state(), $state );
		$floor   = $fetched_at - self::KEEP_DAYS * DAY_IN_SECONDS;
		$oldest  = $fetched_at;
		$topics  = $state['topics'];
		$counted = 0;
		foreach ( $items as $item ) {
			$date = (int) $item['date'];
			if ( $date > $fetched_at + HOUR_IN_SECONDS ) {
				continue; // Clock skew or a bad date.
			}
			++$counted;
			$oldest = min( $oldest, $date );
			$hash   = substr( md5( (string) $item['guid'] ), 0, 16 );
			$class  = self::classify( $item, $components );
			$topic  = array(
				'd' => $date,
				'b' => $class['bug'] ? 1 : 0,
			);
			if ( $class['versions'] ) {
				$topic['v'] = $class['versions'];
			}
			if ( $class['bug'] || $class['versions'] ) {
				// Topics that may count as reports (bug words, or a version number that may be the
				// new one) keep what is needed to list them later. Never the author or the body.
				$topic['t'] = (string) $item['title'];
				$topic['u'] = (string) $item['link'];
				$topic['k'] = $class['keywords'];
				if ( $class['mentions'] ) {
					$topic['m'] = $class['mentions'];
				}
			}
			$topics[ $hash ] = $topic;
		}

		$full  = $counted >= self::FEED_SIZE;
		$start = $full ? $oldest : $floor;
		if ( $full && $state['merged_at'] > 0 && $oldest <= $state['merged_at'] && null !== $state['covered_since'] ) {
			$start = min( $start, (int) $state['covered_since'] );
		}

		// Keep KEEP_DAYS and KEEP_TOPICS; the period seen starts no earlier than what is kept.
		$topics = array_filter(
			$topics,
			static function ( $topic ) use ( $floor ) {
				return (int) $topic['d'] >= $floor;
			}
		);
		uasort(
			$topics,
			static function ( $a, $b ) {
				return (int) $b['d'] <=> (int) $a['d'];
			}
		);
		if ( count( $topics ) > self::KEEP_TOPICS ) {
			$topics = array_slice( $topics, 0, self::KEEP_TOPICS, true );
			$last   = end( $topics );
			$start  = max( $start, (int) $last['d'] );
		}
		$state['topics']        = $topics;
		$state['covered_since'] = max( $start, $floor );
		$state['merged_at']     = (int) $fetched_at;
		return $state;
	}

	/**
	 * Counts reports around the release from the stored topics. Points are decided by the
	 * Rule_Scorer from these numbers.
	 *
	 * @param array  $state    State.
	 * @param string $version  New version.
	 * @param int    $released Release time.
	 * @param int    $now      Current time.
	 * @return array
	 */
	public static function evaluate( array $state, $version, $released, $now ) {
		$state   = array_merge( self::empty_state(), $state );
		$since   = null === $state['covered_since'] ? (int) $state['merged_at'] : (int) $state['covered_since'];
		$seen_to = (int) $state['merged_at'];
		$before  = 0;
		$after   = 0;
		$bugs    = array();
		$from    = max( $since, $released - self::MAX_DAYS_BEFORE * DAY_IN_SECONDS );
		foreach ( $state['topics'] as $topic ) {
			$date = (int) $topic['d'];
			if ( $date < $since ) {
				continue;
			}
			if ( $date < $released ) {
				if ( $date >= $from ) {
					++$before;
				}
				continue;
			}
			++$after;
			$mentions_version = isset( $topic['v'] ) && '' !== (string) $version && in_array( (string) $version, (array) $topic['v'], true );
			if ( ! empty( $topic['b'] ) || $mentions_version ) {
				$bugs[] = array(
					'title'    => isset( $topic['t'] ) ? (string) $topic['t'] : '',
					'url'      => isset( $topic['u'] ) ? (string) $topic['u'] : '',
					'date'     => $date,
					'keywords' => isset( $topic['k'] ) ? array_values( (array) $topic['k'] ) : array(),
					'version'  => $mentions_version,
					'mentions' => isset( $topic['m'] ) ? array_values( (array) $topic['m'] ) : array(),
				);
			}
		}
		usort(
			$bugs,
			static function ( $a, $b ) {
				return $b['date'] <=> $a['date'];
			}
		);
		$mentioned = 0;
		foreach ( $bugs as $bug ) {
			if ( $bug['mentions'] ) {
				++$mentioned;
			}
		}

		$days_before = max( 0, ( $released - $from ) / DAY_IN_SECONDS );
		$days_after  = max( 0, ( $seen_to - max( $released, $since ) ) / DAY_IN_SECONDS );
		$comparable  = $since <= $released && $days_before >= self::MIN_DAYS_BEFORE && $days_after >= self::MIN_DAYS_AFTER;

		return array(
			'released_at'    => (int) $released,
			'early'          => $now - $released < self::EARLY,
			'covered_since'  => $since,
			'after_covered'  => $since <= $released,
			'days_before'    => round( $days_before, 1 ),
			'days_after'     => round( $days_after, 1 ),
			'topics_before'  => $before,
			'topics_after'   => $after,
			'bugs_after'     => count( $bugs ),
			'mentions_after' => $mentioned,
			'per_day_before' => $days_before > 0 ? round( $before / $days_before, 2 ) : null,
			'per_day_after'  => $days_after > 0 ? round( $after / $days_after, 2 ) : null,
			'comparable'     => $comparable,
			// No topic before the release counts as one, so a quiet forum does not make a spike.
			'ratio'          => $comparable ? round( ( $after / $days_after ) / ( max( 1, $before ) / $days_before ), 2 ) : null,
			'stored_topics'  => count( $state['topics'] ),
			'items'          => array_slice( $bugs, 0, self::LIST_SIZE ),
		);
	}

	/**
	 * Stored state of a slug.
	 *
	 * @param string $slug Slug.
	 * @return array
	 */
	public static function state( $slug ) {
		$all = get_option( self::OPTION, array() );
		return is_array( $all ) && isset( $all[ $slug ] ) && is_array( $all[ $slug ] ) ? array_merge( self::empty_state(), $all[ $slug ] ) : self::empty_state();
	}

	/**
	 * Saves the state of a slug (most recently merged slugs are kept).
	 *
	 * @param string $slug  Slug.
	 * @param array  $state State.
	 * @return void
	 */
	public static function save_state( $slug, array $state ) {
		Store::change_option(
			self::OPTION,
			static function ( array $all ) use ( $slug, $state ) {
				unset( $all[ $slug ] );
				$all[ $slug ] = $state;
				if ( count( $all ) > self::KEEP_SLUGS ) {
					$all = array_slice( $all, -self::KEEP_SLUGS, null, true );
				}
				return $all;
			}
		);
	}

	/**
	 * Empty state.
	 *
	 * @return array
	 */
	private static function empty_state() {
		return array(
			'topics'        => array(),
			'covered_since' => null,
			'merged_at'     => 0,
			'seen'          => array(),
		);
	}

	/**
	 * Components of this site that a report may name: the other active plugins and the
	 * active theme (and its parent).
	 *
	 * @param string $target Slug of the plugin being updated (excluded).
	 * @return array[] [ slug, names[] ].
	 */
	public static function components( $target ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$plugins = get_plugins();
		$out     = array();
		foreach ( (array) get_option( 'active_plugins', array() ) as $file ) {
			if ( ! isset( $plugins[ $file ] ) ) {
				continue;
			}
			$dir  = dirname( $file );
			$slug = '.' === $dir ? basename( $file, '.php' ) : $dir;
			if ( $slug === $target ) {
				continue;
			}
			$out[] = array(
				'slug'  => $slug,
				'names' => array( (string) $plugins[ $file ]['Name'] ),
			);
		}
		$theme = wp_get_theme();
		if ( $theme->exists() ) {
			$out[]  = array(
				'slug'  => get_stylesheet(),
				'names' => array( (string) $theme->get( 'Name' ) ),
			);
			$parent = $theme->parent();
			if ( $parent ) {
				$out[] = array(
					'slug'  => get_template(),
					'names' => array( (string) $parent->get( 'Name' ) ),
				);
			}
		}
		return $out;
	}

	/**
	 * Failure record.
	 *
	 * @param string $status Status.
	 * @param string $reason Reason.
	 * @param int    $now    Time.
	 * @return array
	 */
	private static function failure( $status, $reason, $now ) {
		return array(
			'status'     => $status,
			'reason'     => (string) $reason,
			'checked_at' => (int) $now,
		);
	}

	/**
	 * Plain text from feed HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function text( $html ) {
		$text = wp_strip_all_tags( (string) $html );
		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Removes control characters, collapses spaces and limits the length.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function clean( $text, $max ) {
		$text = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $text );
		// Invisible characters too (the text reaches the AI).
		$text = (string) preg_replace( '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{2069}\x{FEFF}\x{E0000}-\x{E007F}]/u', '', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( function_exists( 'mb_strlen' ) && mb_strlen( $text, 'UTF-8' ) > $max ) {
			$text = mb_substr( $text, 0, $max, 'UTF-8' ) . '…';
		}
		return $text;
	}

	/**
	 * A topic URL that may be linked ('' otherwise).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function topic_url( $url ) {
		$url = trim( (string) $url );
		return 0 === strpos( $url, self::TOPIC_URL ) && (bool) preg_match( '#^https://wordpress\.org/support/topic/[A-Za-z0-9%_\-./]+$#', $url ) ? $url : '';
	}
}
