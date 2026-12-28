<?php
/**
 * Optional local search statistics (off by default).
 *
 * Only submitted searches are counted (the product results page, which "See all" and Enter lead to); keystrokes in the
 * autocomplete are never logged. One row per day and normalised search term with the number of searches and the
 * number without results. No IP addresses, cookies or user ids. Searches that look like personal data are not stored.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Stats {

	/** Option: '' (not asked yet), 'on' or 'off'. */
	const OPTION   = 'nordicsearch_stats';
	const CLEANUP  = 'nordicsearch_stats_cleanup';
	const KEEP     = 90;
	const MAX_ROWS = 20000;
	const MAX_LEN  = 64;
	const TOP      = 20;
	const TOP_DAYS = 30;

	/** @var bool True while an admin preview (search check) runs: nothing is counted. */
	public static $suppress = false;

	/** @var array Queries already counted in this request (spl_object_id of the WP_Query). */
	private static $counted = array();

	public static function hooks() {
		add_action( self::CLEANUP, array( __CLASS__, 'cleanup' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy' ) );
	}

	public static function table() {
		return Schema::t( 'stats' );
	}

	public static function state() {
		return (string) get_option( self::OPTION, '' );
	}

	public static function enabled() {
		return 'on' === self::state();
	}

	/** Create the table (dbDelta) only when the store opts in; an existing table is migrated with explicit ALTER TABLE steps. */
	public static function install() {
		global $wpdb;
		$state = self::tableState();
		if ( true === $state ) {
			self::migrate();
			return;
		}
		if ( null === $state ) {
			return; // The lookup failed: never create or alter on an unknown state.
		}
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t  = self::table();
		$cc = $wpdb->get_charset_collate();
		// lang is the site language slug ('' = no language plugin, as in 1.2). The primary key includes it (day, lang, term).
		dbDelta( "CREATE TABLE {$t} (
  day date NOT NULL,
  lang varchar(20) NOT NULL DEFAULT '',
  term varchar(64) NOT NULL,
  n int(10) unsigned NOT NULL DEFAULT 0,
  zero int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (day,lang,term)
) ENGINE=InnoDB $cc;" );
	}

	/** @var string Last error of Stats::migrate (for the retry back-off and diagnostics). */
	public static $error = '';

	/**
	 * Bring an existing statistics table to schema 5: column lang, primary key (day, lang, term). Existing rows keep lang = ''
	 * (the language of the history is never guessed). Idempotent and resumable: each step looks at the actual table shape first,
	 * so a run that was interrupted between the steps simply continues. A table that provably does not exist is not created here
	 * (statistics are opt-in). A failed lookup is never read as "absent": the migration then reports failure.
	 * Downgrade note: 1.2 writes (day, term) rows, which land under lang = ''.
	 *
	 * @return bool True when the table provably does not exist or has its final shape.
	 */
	public static function migrate() {
		global $wpdb;
		self::$error = '';
		$state       = self::tableState();
		if ( null === $state ) {
			self::$error = 'stats table lookup failed: ' . $wpdb->last_error;
			return false;
		}
		if ( false === $state ) {
			return true;
		}
		$t    = self::table();
		$has  = self::hasColumn( 'lang' );
		if ( null === $has ) {
			self::$error = 'stats column lookup failed: ' . $wpdb->last_error;
			return false;
		}
		$prev = $wpdb->suppress_errors( true );
		try {
			if ( ! $has ) {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN lang varchar(20) NOT NULL DEFAULT '' AFTER day", $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$err = $wpdb->last_error;
				if ( true !== self::hasColumn( 'lang' ) ) {
					self::$error = 'stats ADD COLUMN lang failed: ' . $err;
					return false;
				}
			}
			$pk = self::primaryKey();
			if ( null === $pk ) {
				self::$error = 'stats primary key lookup failed: ' . $wpdb->last_error;
				return false;
			}
			if ( array( 'day', 'lang', 'term' ) !== $pk ) {
				if ( array() === $pk ) {
					// No primary key at all: only add one.
					$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD PRIMARY KEY (day,lang,term)', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				} else {
					// One statement: the table is never without a primary key.
					$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP PRIMARY KEY, ADD PRIMARY KEY (day,lang,term)', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				}
				$err = $wpdb->last_error;
				if ( array( 'day', 'lang', 'term' ) !== self::primaryKey() ) {
					self::$error = 'stats primary key change failed: ' . $err;
					return false;
				}
			}
		} finally {
			$wpdb->suppress_errors( $prev );
		}
		return true;
	}

	/** @return bool|null True when the column exists, false when it provably does not, null when the lookup failed. */
	private static function hasColumn( $name ) {
		global $wpdb;
		$t   = self::table();
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $t, $name ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return ! empty( $row );
	}

	/** @return string[]|null Columns of the primary key, in order (empty array: no primary key); null when the lookup failed. */
	private static function primaryKey() {
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( $wpdb->prepare( "SHOW INDEX FROM %i WHERE Key_name = 'PRIMARY'", $t ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return null;
		}
		$cols = array();
		foreach ( $rows as $r ) {
			$cols[ (int) $r['Seq_in_index'] ] = (string) $r['Column_name'];
		}
		ksort( $cols );
		return array_values( $cols );
	}

	public static function enable() {
		self::install();
		update_option( self::OPTION, 'on', false );
		self::schedule();
	}

	/** "Not now" and switching off: nothing more is stored; existing rows are kept until deleted or expired. */
	public static function disable() {
		update_option( self::OPTION, 'off', false );
	}

	public static function schedule() {
		if ( function_exists( 'as_has_scheduled_action' ) && ! as_has_scheduled_action( self::CLEANUP, array(), Scheduler::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP, array(), Scheduler::GROUP, true );
		}
	}

	public static function unschedule() {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::CLEANUP, array(), Scheduler::GROUP );
		}
	}

	/** @return bool|null True when the table exists, false when it provably does not, null when the lookup failed. */
	private static function tableState() {
		global $wpdb;
		$t   = self::table();
		$res = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		return $res === $t;
	}

	/** Reads and cleanup: an unknown state counts as "no table" (nothing is altered on it). */
	private static function tableExists() {
		return true === self::tableState();
	}

	/** Lower case, trimmed, single spaces. */
	public static function normalize( $q ) {
		$q = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $q ) ) );
		return mb_strtolower( $q, 'UTF-8' );
	}

	/** True for searches that must never be stored: e-mail, phone number (8+ digits), CPR number or over 64 chars. */
	public static function sensitive( $q ) {
		if ( '' === $q || mb_strlen( $q ) > self::MAX_LEN ) {
			return true;
		}
		$patterns = array(
			'/[^\s@]+@[^\s@]+\.[^\s@]+/u',                               // E-mail.
			'/\d{6}-?\d{4}/',                                           // CPR number.
			'/\d{8,}/',                                                 // 8+ digits in a row.
			'/(?<!\d)(?:\+\d{2}[\s.\-]?)?(?:\d{2}[\s.\-]?){3}\d{2}(?!\d)/', // Phone number written in pairs (12 34 56 78).
			'/(?<!\d)\d{4}[\s.\-]\d{4}(?!\d)/',                         // Phone number written as 1234 5678.
		);
		foreach ( $patterns as $p ) {
			if ( preg_match( $p, $q ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Count one submitted search.
	 *
	 * @param string      $q    Search as typed.
	 * @param int         $hits Number of results.
	 * @param string|null $lang Language slug of the search (1.3), null = the language of the request. Always '' without language slots.
	 * @return bool True when a row was written.
	 */
	public static function record( $q, $hits, $lang = null ) {
		if ( self::$suppress || ! self::enabled() ) {
			return false;
		}
		$term = self::normalize( $q );
		if ( self::sensitive( $term ) ) {
			return false;
		}
		global $wpdb;
		$t   = self::table();
		$day = gmdate( 'Y-m-d', time() );
		$zero = $hits > 0 ? 0 : 1;
		// lang is '' without language slots (G0): everything is then written exactly as in 1.2. With language slots it is the language
		// slug of the search, which is the site's own metadata (no new data about the visitor).
		$lang = self::langOf( $lang );
		if ( null === $lang ) {
			return false; // the language is not known: not counted (D7.13)
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$res = $wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, lang, term, n, zero) VALUES (%s, %s, %s, 1, %d) ON DUPLICATE KEY UPDATE n = n + 1, zero = zero + %d', $t, $day, $lang, $term, $zero, $zero ) );
		if ( false === $res ) {
			return false;
		}
		// A new row (1 affected row, 2 for an update): keep the fixed cap.
		if ( 1 === (int) $res ) {
			self::cap();
		}
		return true;
	}

	/**
	 * The language a search is counted under, or null when it must not be counted. The language is never guessed (D7.13):
	 *  - '' is the history and G0: counted without a language, as in 1.2 (also whatever is passed without language slots).
	 *  - With language slots: a slug that is a language of the registry is used as it is; null is taken from the actual search context
	 *    (the adapter's current language); a slug that is not in the registry, a context without a language and a hold that is not
	 *    settled (the adapter does not answer) are NOT counted. No fallback to the default language.
	 *
	 * @param string|null $hint Language slug, '' or null (the search context).
	 * @return string|null
	 */
	public static function langOf( $hint = null ) {
		$mode = Languages::mode();
		if ( 'g0' === $mode ) {
			return '';
		}
		if ( 'ml' !== $mode ) {
			return null; // hold: the language cannot be established now
		}
		if ( '' === $hint ) {
			return '';
		}
		try {
			$reg = Languages::liveRegistry();
			if ( ! $reg->isReady() ) {
				return null;
			}
			if ( null === $hint ) {
				$hint = Languages::adapter()->current();
			}
			return is_string( $hint ) && $reg->has( $hint ) ? $hint : null;
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/** Fixed cap: the oldest rows go first. */
	public static function cap() {
		global $wpdb;
		$t     = self::table();
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $t ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $count > self::MAX_ROWS ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i ORDER BY day ASC, n ASC LIMIT %d', $t, $count - self::MAX_ROWS ) );
		}
	}

	/** Daily cleanup (Action Scheduler): rows older than 90 days, then the cap. */
	public static function cleanup() {
		if ( ! self::tableExists() ) {
			return;
		}
		global $wpdb;
		$t = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE day < %s', $t, gmdate( 'Y-m-d', time() - self::KEEP * DAY_IN_SECONDS ) ) );
		self::cap();
	}

	/** "Delete statistics". */
	public static function clear() {
		if ( ! self::tableExists() ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function rows() {
		if ( ! self::tableExists() ) {
			return 0;
		}
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', self::table() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Submitted searches without results: top 20 of the last 30 days.
	 *
	 * @return array List of array( term, count ).
	 */
	public static function zeroTop() {
		if ( ! self::tableExists() ) {
			return array();
		}
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT term, SUM(zero) AS cnt FROM %i WHERE day >= %s GROUP BY term HAVING cnt > 0 ORDER BY cnt DESC, term ASC LIMIT %d',
				$t,
				gmdate( 'Y-m-d', time() - ( self::TOP_DAYS - 1 ) * DAY_IN_SECONDS ),
				self::TOP
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( (string) $r['term'], (int) $r['cnt'] );
		}
		return $out;
	}

	/**
	 * Submitted searches without results per language: top 20 (language, term) of the last 30 days. Rows from before language support
	 * have the language ''. For the language table of the admin page.
	 *
	 * @return array List of array( lang, term, count ).
	 */
	public static function zeroTopByLang() {
		if ( ! self::tableExists() ) {
			return array();
		}
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT lang, term, SUM(zero) AS cnt FROM %i WHERE day >= %s GROUP BY lang, term HAVING cnt > 0 ORDER BY cnt DESC, term ASC, lang ASC LIMIT %d',
				$t,
				gmdate( 'Y-m-d', time() - ( self::TOP_DAYS - 1 ) * DAY_IN_SECONDS ),
				self::TOP
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[] = array( (string) $r['lang'], (string) $r['term'], (int) $r['cnt'] );
		}
		return $out;
	}

	/**
	 * Searches and searches without results per language over the last 30 days.
	 *
	 * @return array lang => array( n, zero ); the language '' holds the history from before language support.
	 */
	public static function langTotals() {
		if ( ! self::tableExists() ) {
			return array();
		}
		global $wpdb;
		$t    = self::table();
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT lang, SUM(n) AS n, SUM(zero) AS zero FROM %i WHERE day >= %s GROUP BY lang ORDER BY lang ASC',
				$t,
				gmdate( 'Y-m-d', time() - ( self::TOP_DAYS - 1 ) * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['lang'] ] = array(
				'n'    => (int) $r['n'],
				'zero' => (int) $r['zero'],
			);
		}
		return $out;
	}

	/**
	 * Called from Search::preGetPosts for the main product search query: counts it once the result count is known.
	 *
	 * @param \WP_Query $q Main query.
	 */
	public static function watch( $q, $lang = '' ) {
		if ( ! self::enabled() || (int) $q->get( 'paged' ) > 1 || self::isPreviewRequest() ) {
			return;
		}
		// D7.13.1: G0 counts found_posts exactly as 1.2 (priority 10). With language slots the count is the final, language checked list,
		// so the filter runs at PHP_INT_MAX, after the language guard of Search::langQuery (same priority, added before this one).
		$ml = 'g0' !== Languages::mode();
		add_filter(
			'the_posts',
			function ( $posts, $wq ) use ( $q, $lang, $ml ) {
				$id = spl_object_id( $wq );
				if ( $wq === $q && ! isset( self::$counted[ $id ] ) ) {
					self::$counted[ $id ] = true;
					if ( $ml ) {
						// D7.13.2: in language mode the slug '' (nslang=0, a language that cannot be established) is NOT counted, and the language is
						// never derived again from the current language. The hits are the final list after the guard, not found_posts.
						if ( '' !== (string) $lang ) {
							self::record( (string) $q->get( 's' ), is_array( $posts ) ? count( $posts ) : 0, (string) $lang );
						}
					} else {
						self::record( (string) $q->get( 's' ), (int) $wq->found_posts, '' );
					}
				}
				return $posts;
			},
			$ml ? PHP_INT_MAX : 10,
			2
		);
	}

	/** An admin preview (preview=1 from a logged in shop manager) is never counted. */
	public static function isPreviewRequest() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only flag; only honoured for a logged in shop manager.
		return isset( $_GET['preview'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['preview'] ) ) && function_exists( 'current_user_can' ) && current_user_can( Admin::CAP );
	}

	/** Suggested text for the privacy policy. */
	public static function privacy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'If the store owner has switched on search statistics in NordicSearch, the product searches that visitors submit are counted on this website. Only the search term, the date and whether the search had results are stored, summed per day. No IP address, cookies or user ids are stored, and searches that look like an e-mail address, a phone number or a CPR number are not stored at all. The statistics are deleted after at most 90 days and are not sent to anyone.', 'nordicsearch' ) . '</p>';
		if ( 'g0' !== Languages::mode() ) {
			// Several languages (1.3): the language of a search is the website's own language setting, not data about the visitor.
			$text .= '<p>' . esc_html__( 'On a site with several languages, the language of the search (the language code of the website itself, such as da or de) is stored together with the search term.', 'nordicsearch' ) . '</p>';
		}
		wp_add_privacy_policy_content( __( 'NordicSearch', 'nordicsearch' ), wp_kses_post( $text ) );
	}
}
