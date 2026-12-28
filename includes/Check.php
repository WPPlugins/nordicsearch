<?php
/**
 * Search check (F1): the store's own search and NordicSearch side by side, without touching the frontend.
 *
 * The competitor is asked from the admin's browser (its public endpoint on this same site), never from the server.
 * NordicSearch is asked through its own REST route with preview=1 (admin only, nonce), which is never counted in the
 * statistics. Nothing leaves the site. Searches that look like personal data are skipped before they are replayed.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Check {

	const MAX_QUERIES = 50;
	const MAX_CATS    = 12;

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'nordicsearch/v1',
			'/check/queries',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'restQueries' ),
				'permission_callback' => function () {
					return current_user_can( Admin::CAP );
				},
			)
		);
	}

	// ------------------------------------------------------------------ personal data filter

	/**
	 * Does a search look like personal data? E-mail, phone number (8+ digits), order number (5+ digits together with
	 * order words) or two capitalised words that look like a name. Such searches are skipped.
	 *
	 * @param string $q Search as typed.
	 * @return bool
	 */
	public static function pii( $q ) {
		$q = (string) $q;
		if ( preg_match( '/[^\s@]+@[^\s@]+\.[^\s@]+/u', $q ) ) {
			return true;
		}
		// Phone number: 8 or more digits, also when written in groups (12 34 56 78, +45 12 34 56 78, 0049 170 1234567).
		$joined = (string) preg_replace( '/(?<=\d)[\s.\-\/]+(?=\d)/', '', $q );
		if ( preg_match( '/\d{8,}/', $joined ) ) {
			return true;
		}
		if ( preg_match( '/\d{5,}/', $q ) && preg_match( '/\b(ordre|ordrenr|ordrenummer|order|bestellung|bestellnr|bestellnummer)\b/iu', $q ) ) {
			return true;
		}
		// Street name and house number (nørregade 5, hauptstraße 12, storgata 3, Vestergade 12B).
		if ( preg_match( '/\p{L}+(?:gade|vej|vænge|allé|alle|plads|stræde|gata|gaten|veien|straße|strasse|weg|allee|platz|gasse|str\.)\s+\d{1,4}\s?[a-z]?(?![\p{L}\d])/iu', $q ) ) {
			return true;
		}
		// Two words with capital initial that look like a name (Anders Jensen).
		if ( preg_match( '/(?<![\p{L}])\p{Lu}\p{Ll}{1,}\s+\p{Lu}\p{Ll}{1,}(?![\p{L}])/u', $q ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Filter a list of searches: trims, removes duplicates and personal data, caps the list.
	 *
	 * @param string[] $queries Searches.
	 * @param int      $max     Cap.
	 * @return array array( list => string[], skipped => int )
	 */
	public static function filter( array $queries, $max = self::MAX_QUERIES ) {
		$out     = array();
		$seen    = array();
		$skipped = 0;
		foreach ( $queries as $q ) {
			$q = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $q ) ) );
			if ( '' === $q ) {
				continue;
			}
			$q = mb_substr( $q, 0, Search::MAX_QUERY_CHARS );
			if ( self::pii( $q ) ) {
				++$skipped;
				continue;
			}
			$k = mb_strtolower( $q );
			if ( isset( $seen[ $k ] ) ) {
				continue;
			}
			$seen[ $k ] = true;
			if ( count( $out ) < $max ) {
				$out[] = $q;
			}
		}
		return array(
			'list'    => $out,
			'skipped' => $skipped,
		);
	}

	// ------------------------------------------------------------------ source (b): FiboSearch's own saved searches

	/**
	 * FiboSearch's analytics table, if it exists: read only, never written. Returns table name and the column names.
	 *
	 * @return array|null table, phrase, hits
	 */
	public static function fiboTable() {
		global $wpdb;
		if ( ! Competitors::fiboActive() ) {
			return null;
		}
		$t = $wpdb->prefix . 'dgwt_wcas_stats';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) !== $t ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return null;
		}
		$cols = $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $t ), 0 ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! in_array( 'phrase', $cols, true ) || ! in_array( 'hits', $cols, true ) ) {
			return null;
		}
		return array(
			'table'  => $t,
			'phrase' => 'phrase',
			'hits'   => 'hits',
		);
	}

	/** Has the store switched on FiboSearch's search statistics? */
	public static function fiboStatsOn() {
		$o = get_option( 'dgwt_wcas_settings', array() );
		return is_array( $o ) && isset( $o['analytics_enabled'] ) && 'on' === $o['analytics_enabled'];
	}

	/**
	 * FiboSearch's own saved searches without results: the most frequent first, at most 50, without IP.
	 *
	 * @return string[]
	 */
	public static function fiboZero( $limit = self::MAX_QUERIES ) {
		global $wpdb;
		$t = self::fiboTable();
		if ( ! $t ) {
			return array();
		}
		// Only the phrase column is read; no IP, no user, no time of day.
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT phrase AS p, COUNT(*) AS c FROM %i WHERE hits = 0 GROUP BY phrase ORDER BY c DESC, p ASC LIMIT %d', $t['table'], (int) ( $limit * 3 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return is_array( $rows ) ? array_map( 'strval', $rows ) : array();
	}

	// ------------------------------------------------------------------ source (c): generated from category names

	/**
	 * Searches built from the category names: the name, a plural/definite form and the name with one typical typo.
	 *
	 * @return string[]
	 */
	public static function generated() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'number'     => self::MAX_CATS,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		if ( is_wp_error( $terms ) || ! $terms ) {
			return array();
		}
		$lang = Settings::engineLanguage();
		$out  = array();
		foreach ( $terms as $t ) {
			if ( 'uncategorized' === $t->slug ) {
				continue;
			}
			$name = mb_strtolower( wp_strip_all_tags( html_entity_decode( $t->name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 'UTF-8' );
			$out[] = $name;
			$out[] = self::inflect( $name, $lang );
			$out[] = self::typo( $name );
		}
		return $out;
	}

	/** A plural/definite form: simple suffix rules per language (test data, not a dictionary). */
	public static function inflect( $name, $lang ) {
		$words = preg_split( '/\s+/u', trim( $name ) );
		$last  = array_pop( $words );
		if ( 'de' === $lang ) {
			$last .= ( preg_match( '/(e|el|er|en)$/u', $last ) ? 'n' : 'e' );
		} elseif ( 'nl' === $lang ) {
			$last .= 's';
		} elseif ( 'fr' === $lang ) {
			$last .= preg_match( '/[sxz]$/u', $last ) ? '' : 's';
		} elseif ( 'es' === $lang ) {
			$last .= preg_match( '/[aeiou\x{e1}\x{e9}\x{ed}\x{f3}\x{fa}]$/u', $last ) ? 's' : 'es';
		} elseif ( 'it' === $lang ) {
			$last = preg_match( '/[aeo]$/u', $last ) ? preg_replace( '/a$/u', 'e', preg_replace( '/[eo]$/u', 'i', $last ) ) : $last;
		} else {
			$last .= ( preg_match( '/e$/u', $last ) ? 'r' : 'er' );
		}
		$words[] = $last;
		return implode( ' ', $words );
	}

	/** One typical typo: a doubled letter loses one, otherwise two letters inside the first word swap places. */
	public static function typo( $name ) {
		$words = preg_split( '/\s+/u', trim( $name ) );
		$w     = $words[0];
		$chars = preg_split( '//u', $w, -1, PREG_SPLIT_NO_EMPTY );
		$n     = count( $chars );
		if ( $n < 3 ) {
			return $name;
		}
		for ( $i = 1; $i < $n; $i++ ) {
			if ( $chars[ $i ] === $chars[ $i - 1 ] ) {
				array_splice( $chars, $i, 1 );
				$words[0] = implode( '', $chars );
				return implode( ' ', $words );
			}
		}
		$i          = $n >= 5 ? 2 : 1;
		$tmp        = $chars[ $i ];
		$chars[ $i ] = $chars[ $i + 1 ] ?? $chars[ $i ];
		if ( isset( $chars[ $i + 1 ] ) ) {
			$chars[ $i + 1 ] = $tmp;
		}
		$words[0] = implode( '', $chars );
		return implode( ' ', $words );
	}

	// ------------------------------------------------------------------ REST: the list of searches to replay

	/**
	 * Builds the list from the sources the admin chose and removes personal data.
	 *
	 * @param \WP_REST_Request $req Request (sources[], typed).
	 * @return \WP_REST_Response
	 */
	public static function restQueries( \WP_REST_Request $req ) {
		$sources = array_map( 'sanitize_key', (array) $req->get_param( 'sources' ) );
		$typed   = (string) $req->get_param( 'typed' );
		$items   = array();
		$skipped = 0;
		$fibo_n  = 0;
		if ( in_array( 'typed', $sources, true ) ) {
			$f       = self::filter( preg_split( '/\r\n|\r|\n/', $typed ), self::MAX_QUERIES );
			$skipped += $f['skipped'];
			foreach ( $f['list'] as $q ) {
				$items[] = array( 'q' => $q, 'source' => 'typed' );
			}
		}
		if ( in_array( 'fibo', $sources, true ) ) {
			$f       = self::filter( self::fiboZero(), self::MAX_QUERIES );
			$skipped += $f['skipped'];
			foreach ( $f['list'] as $q ) {
				$items[] = array( 'q' => $q, 'source' => 'fibo' );
				++$fibo_n;
			}
		}
		if ( in_array( 'cats', $sources, true ) ) {
			$f       = self::filter( self::generated(), self::MAX_QUERIES );
			$skipped += $f['skipped'];
			foreach ( $f['list'] as $q ) {
				$items[] = array( 'q' => $q, 'source' => 'cats' );
			}
		}
		// Same search from several sources: keep the first. At most 50 in all.
		$seen = array();
		$out  = array();
		foreach ( $items as $it ) {
			$k = mb_strtolower( $it['q'] );
			if ( isset( $seen[ $k ] ) || count( $out ) >= self::MAX_QUERIES ) {
				continue;
			}
			$seen[ $k ] = true;
			$out[]      = $it;
		}
		$res = new \WP_REST_Response(
			array(
				'queries'  => $out,
				'skipped'  => $skipped,
				'fiboStatsOn' => self::fiboStatsOn(),
			)
		);
		$res->header( 'Cache-Control', 'no-store' );
		return $res;
	}

	// ------------------------------------------------------------------ admin UI

	/** Data for assets/js/admin.js. */
	public static function scriptData() {
		$e = Competitors::engine();
		return array(
			'check' => array(
				'engine'   => $e,
				'endpoint' => Competitors::endpoint( $e['key'] ),
				'ns'       => esc_url_raw( rest_url( 'nordicsearch/v1/search' ) ),
				'queries'  => esc_url_raw( rest_url( 'nordicsearch/v1/check/queries' ) ),
				'fiboStatsOn' => self::fiboStatsOn(),
				'i18n'     => array(
					'running'    => __( 'Running the search check…', 'nordicsearch' ),
					/* translators: 1: searches without results, 2: searches checked, 3: name of the search engine, 4: searches NordicSearch found results for */
					'summary'    => __( '%1$d of %2$d searches gave no results with %3$s. NordicSearch found results for %4$d of them.', 'nordicsearch' ),
					/* translators: %d: number of skipped searches */
					'skipped'    => __( 'Skipped (looked like personal data): %d', 'nordicsearch' ),
					'noResults'  => __( 'No results', 'nordicsearch' ),
					/* translators: %d: number of results */
					'results'    => __( '%d results', 'nordicsearch' ),
					'relevant'   => __( 'Relevant', 'nordicsearch' ),
					'notRelevant' => __( 'Not relevant', 'nordicsearch' ),
					'marked'     => __( 'Marked (saved in this browser only)', 'nordicsearch' ),
					'failed'     => __( 'The search could not be run', 'nordicsearch' ),
					'testdata'   => __( 'test data', 'nordicsearch' ),
					'fibo'       => __( 'FiboSearch saved search', 'nordicsearch' ),
					'typed'      => __( 'typed', 'nordicsearch' ),
					'nothing'    => __( 'Choose at least one source and type or generate some searches.', 'nordicsearch' ),
					'search'     => __( 'Search', 'nordicsearch' ),
				),
			),
		);
	}

	/** The "Search check" section on the admin page. */
	public static function render() {
		$e    = Competitors::engine();
		$fibo = self::fiboTable();
		echo '<h2 id="nordicsearch-check">' . esc_html__( 'Search check', 'nordicsearch' ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: %s: name of the active search engine */
				__( 'Your store search today: %s. The check runs the same searches in your current search and in NordicSearch, side by side. Your visitors see no change.', 'nordicsearch' ),
				trim( $e['name'] . ( $e['version'] ? ' ' . $e['version'] : '' ) . ( $e['pro'] ? ' (Pro)' : '' ) )
			)
		) . '</p>';
		if ( 'woo' !== $e['key'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: name of the active search engine */
					__( '%s may record the test searches in its own statistics. NordicSearch does not record them.', 'nordicsearch' ),
					$e['name']
				)
			) . '</p></div>';
		}
		echo '<div class="nsa-s10" id="nordicsearch-check-ui">';
		echo '<fieldset class="nsa-s11"><legend class="screen-reader-text">' . esc_html__( 'Sources of searches', 'nordicsearch' ) . '</legend>';
		echo '<p><label><input type="checkbox" class="ns-check-src" value="typed" checked> <strong>' . esc_html__( 'Typed searches', 'nordicsearch' ) . '</strong></label><br>';
		echo '<textarea id="nordicsearch-check-typed" rows="4" class="large-text" placeholder="' . esc_attr__( 'One search per line', 'nordicsearch' ) . '"></textarea></p>';
		if ( $fibo ) {
			echo '<p><label><input type="checkbox" class="ns-check-src" value="fibo"> <strong>' . esc_html__( 'FiboSearch saved searches without results', 'nordicsearch' ) . '</strong></label><br><span class="description">' . esc_html__( 'Read only from FiboSearch\'s own table: at most 50, the most frequent first, without IP addresses. Searches that look like personal data are skipped.', 'nordicsearch' ) . '</span></p>';
			echo '<p class="nsa-s12"><label><input type="checkbox" id="nordicsearch-check-both"> ' . esc_html__( 'Compare with FiboSearch as well', 'nordicsearch' ) . '</label><br><span class="description">' . esc_html__( 'These searches are only replayed in NordicSearch, unless you choose this.', 'nordicsearch' ) . '</span></p>';
		}
		echo '<p><label><input type="checkbox" class="ns-check-src" value="cats"> <strong>' . esc_html__( 'Searches generated from your category names', 'nordicsearch' ) . '</strong> <em>(' . esc_html__( 'test data', 'nordicsearch' ) . ')</em></label><br><span class="description">' . esc_html__( 'The category name, a plural or definite form, and the name with a typical typo.', 'nordicsearch' ) . '</span></p>';
		echo '</fieldset>';
		echo '<p><button type="button" class="button button-primary" id="nordicsearch-check-run">' . esc_html__( 'Run search check', 'nordicsearch' ) . '</button></p>';
		echo '<div id="nordicsearch-check-out" aria-live="polite"></div></div>';
	}
}
