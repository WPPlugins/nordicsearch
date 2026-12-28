<?php
/**
 * Admin page: WooCommerce > NordicSearch (index status, rebuild, search test, settings).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Admin {

	const CAP  = 'manage_woocommerce';
	const SLUG = 'nordicsearch';

	public static function hooks() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_nordicsearch_rebuild', array( __CLASS__, 'rebuild' ) );
		add_action( 'admin_post_nordicsearch_restart', array( __CLASS__, 'restart' ) );
		add_action( 'admin_post_nordicsearch_dismiss', array( __CLASS__, 'dismiss' ) );
		add_action( 'admin_post_nordicsearch_stats', array( __CLASS__, 'stats' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'update_option_' . Settings::OPTION, array( __CLASS__, 'afterSave' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( NORDICSEARCH_FILE ), array( __CLASS__, 'links' ) );
		// options.php asks for manage_options by default; shop managers (manage_woocommerce) must be able to save too.
		add_filter( 'option_page_capability_nordicsearch', array( __CLASS__, 'optionCap' ) );
	}

	/** Admin script (copy support info, search check, migration self-test). Only on our page. */
	public static function assets( $hook ) {
		if ( 'woocommerce_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'nordicsearch-admin', plugins_url( 'assets/css/admin.css', NORDICSEARCH_FILE ), array(), NORDICSEARCH_VERSION );
		wp_enqueue_script( 'nordicsearch-admin', plugins_url( 'assets/js/admin.js', NORDICSEARCH_FILE ), array(), NORDICSEARCH_VERSION, true );
		$data = array(
			'restUrl'   => esc_url_raw( rest_url( 'nordicsearch/v1/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'homeUrl'   => esc_url_raw( home_url( '/' ) ),
			'i18n'      => array(),
		);
		foreach ( array( 'NordicSearch\Check', 'NordicSearch\Migration' ) as $cls ) {
			if ( class_exists( $cls ) ) {
				$data = array_merge( $data, $cls::scriptData() );
			}
		}
		wp_localize_script( 'nordicsearch-admin', 'nordicsearchAdmin', $data );
	}

	public static function optionCap() {
		return self::CAP;
	}

	public static function links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'nordicsearch' ) . '</a>' );
		return $links;
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'NordicSearch', 'nordicsearch' ), __( 'NordicSearch', 'nordicsearch' ), self::CAP, self::SLUG, array( __CLASS__, 'page' ) );
	}

	public static function register() {
		register_setting(
			'nordicsearch',
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'NordicSearch\\Settings', 'sanitize' ),
				'default'           => Settings::defaults(),
			)
		);
	}

	/** Settings saved: a changed language needs a new index. */
	public static function afterSave( $old, $new ) {
		$o = is_array( $old ) && isset( $old['language'] ) ? $old['language'] : 'auto';
		$n = is_array( $new ) && isset( $new['language'] ) ? $new['language'] : 'auto';
		if ( $o !== $n ) {
			Scheduler::schedule( 2 );
		}
	}

	/**
	 * The posted `lang` (rebuild and restart forms), D7.11.1: the RAW value (wp_unslash only), exactly as posted. It is never cleaned
	 * (no sanitize_text_field, so no trimming and no tag stripping: " da" and "<b>da</b>" stay what they are and match nothing) and is
	 * checked later against the registry or exactly '*'. A missing field is ''. Anything that is not a string (an array) is the marker
	 * '!', which is never a language and never '' or '*', so it is refused in both modes.
	 *
	 * @return string
	 */
	private static function postedLang() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the nonce is verified by the handlers; the value is validated exactly against the registry or '*' by requestRebuild and never used otherwise.
		$raw = isset( $_POST['lang'] ) ? wp_unslash( $_POST['lang'] ) : '';
		return is_string( $raw ) ? $raw : '!';
	}

	public static function rebuild() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nordicsearch_rebuild' );
		$lang = self::postedLang();
		list( $msg, $slug ) = self::requestRebuild( $lang, false );
		self::redirectMsg( $msg, $slug );
	}

	/** "Rebuild from the start": drops a stuck rebuild and starts again. With language slots: for one language (lang) or all (lang=*). */
	public static function restart() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nordicsearch_restart' );
		$lang = self::postedLang();
		list( $msg, $slug ) = self::requestRebuild( $lang, true );
		self::redirectMsg( $msg, $slug );
	}

	/** Back to the NordicSearch page with a message (and the language it is about, when there is one). */
	private static function redirectMsg( $msg, $slug ) {
		$args = array( 'page' => self::SLUG, 'ns_msg' => $msg );
		if ( '' !== (string) $slug ) {
			$args['ns_lang'] = (string) $slug;
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The rebuild behind both buttons (also what the tests call). Without language slots (G0) the behaviour is exactly 1.2: lang must be
	 * '' and anything else is refused. With language slots (D7.11) ONLY the explicit '*' means all languages; a missing, empty, malformed
	 * or unknown value is refused and nothing changes. One language: hard = "from the start" through Scheduler::restartFromScratch($slug),
	 * which also clears the failures of a slot; soft = an ordinary rebuild request. A language that is removed, has no
	 * engine, or a language plugin that does not answer (hold) is refused. A request that could not be queued is never reported as
	 * scheduled (D7.15): all languages shows partial success.
	 *
	 * @param string $lang Language slug, '*' (all) or '' (no language slots).
	 * @param bool   $hard true = from the start.
	 * @return array msg key, text for the message (slug, or the slugs that failed).
	 */
	public static function requestRebuild( $lang, $hard ) {
		$lang = (string) $lang;
		Diagnostics::forgetLanguages();
		$ml   = Diagnostics::languages();
		if ( null === $ml ) {
			if ( '' !== $lang ) {
				return array( 'lang_unavailable', '' );
			}
			if ( $hard ) {
				Scheduler::restartFromScratch();
				return array( 'restart', '' );
			}
			Scheduler::requestRebuild( 'manual', true );
			return array( 'rebuild', '' );
		}
		if ( 'ml' !== $ml['mode'] ) {
			return array( 'lang_unavailable', '' ); // the language plugin does not answer: nothing is rebuilt
		}
		$all = '*' === $lang;
		if ( ! $all && ! isset( $ml['slots'][ $lang ] ) ) {
			return array( 'lang_unknown', '' ); // missing, empty, malformed or unknown: never "all"
		}
		$targets = array();
		foreach ( $ml['slots'] as $slug => $r ) {
			if ( ! $all && (string) $slug !== $lang ) {
				continue;
			}
			if ( 'gone' === $r['state'] ) {
				if ( ! $all ) {
					return array( 'lang_unknown', '' );
				}
				continue;
			}
			if ( null === $r['engine'] ) {
				if ( ! $all ) {
					return array( 'lang_no_engine', (string) $slug );
				}
				continue;
			}
			$targets[] = (string) $slug;
		}
		if ( ! $targets ) {
			return array( 'lang_none', '' );
		}
		$failed = array();
		foreach ( $targets as $slug ) {
			// Queued; the tick carries it out under the lock and clears a limit.
			$ok = $hard ? Scheduler::restartFromScratch( $slug ) : Scheduler::requestRebuild( 'manual', true, $slug );
			if ( ! $ok ) {
				$failed[] = $slug;
			}
		}
		Diagnostics::forgetLanguages(); // the next answer shows the queued state
		if ( $failed ) {
			return array( count( $failed ) === count( $targets ) ? 'queue_failed' : 'queue_partial', implode( ', ', $failed ) );
		}
		return array( ( $hard ? 'restart' : 'rebuild' ) . ( $all ? '_all' : '_lang' ), $all ? '' : $lang );
	}

	public static function dismiss() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nordicsearch_dismiss' );
		$key = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		if ( $key ) {
			$list   = (array) get_user_meta( get_current_user_id(), 'nordicsearch_dismissed', true );
			$list[] = $key;
			update_user_meta( get_current_user_id(), 'nordicsearch_dismissed', array_values( array_unique( array_filter( $list ) ) ) );
		}
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . self::SLUG ) );
		exit;
	}

	/** Search statistics: switch on, "not now", switch off, delete. */
	public static function stats() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nordicsearch_stats' );
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$msg = '';
		switch ( $op ) {
			case 'enable':
				Stats::enable();
				$msg = 'stats_on';
				break;
			case 'notnow':
			case 'disable':
				Stats::disable();
				$msg = 'stats_off';
				break;
			case 'clear':
				Stats::clear();
				$msg = 'stats_cleared';
				break;
		}
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'ns_msg' => $msg ), admin_url( 'admin.php' ) ) . '#nordicsearch-stats' );
		exit;
	}

	private static function statsButton( $op, $label, $type = 'secondary' ) {
		echo '<form class="nsa-s1" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nordicsearch_stats"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		wp_nonce_field( 'nordicsearch_stats' );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/** Statistics section: opt-in box, or the list of submitted searches without results. */
	private static function statsSection() {
		echo '<h2 id="nordicsearch-stats">' . esc_html__( 'Search statistics', 'nordicsearch' ) . '</h2>';
		$state = Stats::state();
		if ( 'on' !== $state ) {
			$box = '' === $state ? 'notice notice-info inline' : '';
			echo '<div class="' . esc_attr( $box ) . ' nsa-s2">';
			echo '<p><strong>' . esc_html__( 'Find out what your customers cannot find', 'nordicsearch' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Count the searches your customers submit, and see which ones give no results. Off by default. Only the search term and the date are stored in your own database, summed per day: no IP addresses, cookies or user ids. Keystrokes in the suggestions are not counted, searches that look like personal data are not stored, and everything is deleted after 90 days.', 'nordicsearch' ) . '</p>';
			self::statsButton( 'enable', __( 'Activate search statistics', 'nordicsearch' ), 'primary' );
			if ( '' === $state ) {
				self::statsButton( 'notnow', __( 'Not now', 'nordicsearch' ) );
			}
			echo '</div>';
			if ( Stats::rows() > 0 ) {
				self::statsButton( 'clear', __( 'Delete statistics', 'nordicsearch' ) );
			}
			return;
		}
		echo '<h3>' . esc_html__( 'Submitted searches without results', 'nordicsearch' ) . '</h3>';
		echo '<p class="description">' . esc_html__( 'The 20 most frequent submitted searches without results in the last 30 days.', 'nordicsearch' ) . '</p>';
		// Language slots (1.3): the list has a language column and a summary per language. Without them (G0) everything is as in 1.2.
		$ml   = 'g0' !== Languages::mode();
		$rows = $ml ? Stats::zeroTopByLang() : Stats::zeroTop();
		if ( $ml ) {
			self::statsPerLanguage();
		}
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No submitted searches without results yet.', 'nordicsearch' ) . '</p>';
		} else {
			$allowed = array(
				'a'      => array( 'href' => true, 'class' => true, 'target' => true, 'rel' => true, 'data-term' => true ),
				'button' => array( 'type' => true, 'class' => true, 'name' => true, 'value' => true, 'data-term' => true, 'data-q' => true, 'data-lang' => true ),
				'form'   => array( 'method' => true, 'action' => true, 'class' => true, 'style' => true ),
				'input'  => array( 'type' => true, 'name' => true, 'value' => true, 'class' => true ),
				'span'   => array( 'class' => true ),
			);
			$nonce = wp_create_nonce( 'nordicsearch_test' );
			echo '<table class="widefat striped nsa-s3"><thead><tr><th>' . esc_html__( 'Search term', 'nordicsearch' ) . '</th>' . ( $ml ? '<th>' . esc_html__( 'Language', 'nordicsearch' ) . '</th>' : '' ) . '<th>' . esc_html__( 'Searches', 'nordicsearch' ) . '</th><th>' . esc_html__( 'Actions', 'nordicsearch' ) . '</th></tr></thead><tbody>';
			foreach ( $rows as $r ) {
				$rlang = '';
				if ( $ml ) {
					list( $rlang, $term, $cnt ) = $r;
				} else {
					list( $term, $cnt ) = $r;
				}
				$test    = self::testLink( $term, $rlang, $nonce );
				$actions = array( 'test' => '<a class="button button-small" href="' . esc_url( $test ) . '">' . esc_html__( 'Test search', 'nordicsearch' ) . '</a>' );
				/**
				 * Extra actions per row of "Submitted searches without results".
				 *
				 * @param array  $actions HTML of the actions, keyed by name (allowed tags: a, button, form, input, span).
				 * @param string $term    Normalised search term.
				 * @param string $lang    Language slug of the searches (1.3), empty without language slots and for history from before them.
				 */
				$actions = Addons::zeroRowActions( $actions, $term, $ml ? $rlang : '' ); // G0: the 1.2 call with two arguments; language mode: the row's language
				echo '<tr><td>' . esc_html( $term ) . '</td>' . ( $ml ? '<td>' . esc_html( '' !== $rlang ? $rlang : __( 'Before language support', 'nordicsearch' ) ) . '</td>' : '' ) . '<td>' . esc_html( number_format_i18n( $cnt ) ) . '</td><td>';
				foreach ( $actions as $html ) {
					echo wp_kses( (string) $html, $allowed ) . ' ';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}
		// Upsell (one discreet link, only without Pro).
		if ( ! defined( 'NORDICSEARCH_PRO_VERSION' ) ) {
			echo '<p><a href="' . esc_url( 'https://nordicsearch.pages.dev/#pro' ) . '" target="_blank" rel="noopener">' . esc_html__( 'Fix them with NordicSearch Pro', 'nordicsearch' ) . '</a></p>';
		}
		echo '<div class="nsa-s4">';
		self::statsButton( 'clear', __( 'Delete statistics', 'nordicsearch' ) );
		self::statsButton( 'disable', __( 'Switch off search statistics', 'nordicsearch' ) );
		echo '</div>';
	}

	/**
	 * Link of the "Test search" action (D7.12). With language slots the language of the row goes along (ns_lang), so the preview runs
	 * in that language. A row from before language support has none: the page then asks the user to choose, it is never assumed to
	 * be the default language.
	 *
	 * @param string $term  Search term.
	 * @param string $lang  Language slug of the row ('' = history or no language slots).
	 * @param string $nonce Nonce of the test form.
	 * @return string
	 */
	public static function testLink( $term, $lang, $nonce ) {
		$args = array(
			'page'     => self::SLUG,
			'ns_q'     => rawurlencode( $term ),
			'ns_nonce' => $nonce,
		);
		if ( '' !== (string) $lang && 'g0' !== Languages::mode() ) {
			$args['ns_lang'] = (string) $lang;
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * The language of a test search: a slug that is a language of the registry (language slots only). null = none chosen or not valid.
	 * Without language slots (G0) it is always ''.
	 *
	 * @param string $raw Value of ns_lang.
	 * @return string|null
	 */
	public static function testLang( $raw ) {
		if ( 'g0' === Languages::mode() ) {
			return '';
		}
		$raw = (string) $raw;
		try {
			$l = Languages::view( Languages::adapter() )['registry']->languages();
		} catch ( \Throwable $e ) {
			return null;
		}
		return '' !== $raw && isset( $l[ $raw ] ) ? $raw : null;
	}

	/** Language slots only: searches and searches without results per language over the last 30 days. */
	private static function statsPerLanguage() {
		$tot = Stats::langTotals();
		if ( ! $tot ) {
			return;
		}
		echo '<h3>' . esc_html__( 'Searches per language', 'nordicsearch' ) . '</h3>';
		echo '<table class="widefat striped nsa-s3"><thead><tr><th>' . esc_html__( 'Language', 'nordicsearch' ) . '</th><th>' . esc_html__( 'Searches', 'nordicsearch' ) . '</th><th>' . esc_html__( 'Without results', 'nordicsearch' ) . '</th></tr></thead><tbody>';
		foreach ( $tot as $lang => $c ) {
			echo '<tr><td>' . esc_html( '' !== (string) $lang ? (string) $lang : __( 'Before language support', 'nordicsearch' ) ) . '</td><td>' . esc_html( number_format_i18n( $c['n'] ) ) . '</td><td>' . esc_html( number_format_i18n( $c['zero'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function dismissed( $key ) {
		return in_array( $key, (array) get_user_meta( get_current_user_id(), 'nordicsearch_dismissed', true ), true );
	}

	/** Notices about standard search being active (dismissible). */
	public static function notices() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( 'g0' !== Languages::mode() ) {
			// Language slots: slot '' is the old 1.2 index (retired or gone), so its notices would be false.
			return;
		}
		list( $state, $detail ) = Scheduler::status();
		if ( 'standard' !== $state || 'not_built' === $detail ) {
			return;
		}
		$key = 'standard_' . $detail;
		if ( self::dismissed( $key ) ) {
			return;
		}
		$link = wp_nonce_url( admin_url( 'admin-post.php?action=nordicsearch_dismiss&notice=' . $key ), 'nordicsearch_dismiss' );
		echo '<div class="notice notice-warning"><p>' . esc_html( self::detailText( $detail ) ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Dismiss', 'nordicsearch' ) . '</a></p></div>';
	}

	private static function detailText( $detail ) {
		switch ( $detail ) {
			case 'unsupported_language':
				return __( 'NordicSearch supports Danish, German, Swedish, Dutch, French, Norwegian, Spanish and Italian stores. Your store language is not supported, so the standard WooCommerce search is used.', 'nordicsearch' );
			case 'postings_limit':
				return __( 'The search index would be larger than the technical limit. NordicSearch is not used and the standard WooCommerce search is active.', 'nordicsearch' );
			case 'old_serves':
				return __( 'The previous index keeps serving visitors until the new one is complete.', 'nordicsearch' );
			case 'no_index_yet':
				return __( 'The first index is being built. Until then the standard WooCommerce search is used.', 'nordicsearch' );
			case 'not_built':
				return __( 'The index has not been built yet. The standard WooCommerce search is used until it is ready.', 'nordicsearch' );
			default:
				return (string) $detail;
		}
	}

	/** Readable text for the stored error code or message. */
	private static function errorText( $e ) {
		if ( 'interrupted' === $e ) {
			return __( 'The rebuild was interrupted several times (timeout or server restart). It resumes where it stopped.', 'nordicsearch' );
		}
		if ( 'stalled' === $e ) {
			return __( 'The rebuild made no progress for 15 minutes and was released. It resumes where it stopped.', 'nordicsearch' );
		}
		return (string) $e;
	}

	private static function label( $state ) {
		$map = array(
			'ok'         => __( 'Up to date', 'nordicsearch' ),
			'pending'    => __( 'Update pending', 'nordicsearch' ),
			'building'   => __( 'Rebuilding', 'nordicsearch' ),
			'error'      => __( 'Error', 'nordicsearch' ),
			'standard'   => __( 'Standard search active', 'nordicsearch' ),
			'unreadable' => __( 'Could not be read', 'nordicsearch' ),
		);
		return isset( $map[ $state ] ) ? $map[ $state ] : $state;
	}

	/** Word for the state of a language slot. */
	private static function slotLabel( $state ) {
		$map = array(
			'ready'      => __( 'Ready', 'nordicsearch' ),
			'pending'    => __( 'Update pending', 'nordicsearch' ),
			'building'   => __( 'Rebuilding', 'nordicsearch' ),
			'inactive'   => __( 'Index not in use', 'nordicsearch' ),
			'fallback'   => __( 'Standard search active', 'nordicsearch' ),
			'error'      => __( 'Error', 'nordicsearch' ),
			'unreadable' => __( 'Could not be read', 'nordicsearch' ),
			'gone'       => __( 'Language removed', 'nordicsearch' ),
		);
		return isset( $map[ $state ] ) ? $map[ $state ] : $state;
	}

	/** The explanation next to the state of a language slot. */
	private static function slotNote( array $r ) {
		switch ( $r['state'] ) {
			case 'building':
				$note = self::detailText( $r['detail'] );
				if ( $r['building'] ) {
					$note .= ' ' . sprintf(
						/* translators: 1: phase name, 2: number of products read so far, 3: last processed product id */
						__( 'Phase: %1$s, products read: %2$d, last product id: %3$d', 'nordicsearch' ),
						$r['building']['phase'],
						$r['building']['read'],
						$r['building']['pid']
					);
				}
				return $note;
			case 'fallback':
				if ( 'unsupported_language' === $r['detail'] ) {
					return __( 'NordicSearch has no search engine for this language. The standard WooCommerce search serves it, limited to this language.', 'nordicsearch' );
				}
				return __( 'The index of this language has not been built yet. The standard WooCommerce search is used for it until the index is ready.', 'nordicsearch' );
			case 'inactive':
				$why = array(
					'hold'            => __( 'the language plugin does not answer', 'nordicsearch' ),
					'pointer_stale'   => __( 'the index pointer is out of date', 'nordicsearch' ),
					'engine_mismatch' => __( 'the index was built for another language engine', 'nordicsearch' ),
					'engine_version'  => __( 'the index was built by an older engine version', 'nordicsearch' ),
					'retired'         => __( 'the index has been retired', 'nordicsearch' ),
					'no_generation'   => __( 'no index is active', 'nordicsearch' ),
				);
				if ( 'hold' === $r['serve_reason'] ) {
					// No promise of a fallback: while the language plugin does not answer, a search may return nothing.
					return __( 'The index of this language is not serving searches because the language plugin does not answer. Searches may return no results until it answers again.', 'nordicsearch' );
				}
				return sprintf(
					/* translators: %s: the reason */
					__( 'The index of this language is not serving searches: %s. The standard WooCommerce search is used for it, when the language can be determined.', 'nordicsearch' ),
					isset( $why[ $r['serve_reason'] ] ) ? $why[ $r['serve_reason'] ] : (string) $r['serve_reason']
				);
			case 'error':
				return self::errorText( $r['error'] );
			case 'unreadable':
				return __( 'The index status of this language could not be read. Nothing was changed. Try again in a moment.', 'nordicsearch' );
			case 'gone':
				return __( 'The language has been removed. Its index is cleaned up automatically.', 'nordicsearch' );
		}
		return '';
	}

	/** A small post form with one button (rebuild a language, or all). */
	private static function rebuildForm( $lang, $label, $primary = false ) {
		echo '<form class="nsa-s5" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nordicsearch_restart"><input type="hidden" name="lang" value="' . esc_attr( $lang ) . '">';
		wp_nonce_field( 'nordicsearch_restart' );
		submit_button( $label, $primary ? 'primary' : 'secondary', 'submit', false );
		echo '</form>';
	}

	/** Index status with language slots: one row per language, "Rebuild" per language and for all, support information. */
	private static function languagePanel( array $d ) {
		$ml = $d['languages'];
		echo '<h2>' . esc_html__( 'Index status', 'nordicsearch' ) . '</h2>';
		if ( 'hold' === $ml['mode'] ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The language plugin does not answer right now. The last known languages are shown. Nothing is changed or rebuilt until it answers again.', 'nordicsearch' ) . '</p></div>';
		}
		if ( $ml['unverified'] ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: names of the language plugin extensions */
					__( 'The integration with %s has not been verified.', 'nordicsearch' ),
					implode( ', ', $ml['unverified'] )
				)
			) . '</p></div>';
		}
		echo '<table class="widefat striped nordicsearch-languages nsa-s6"><thead><tr>';
		foreach ( array( __( 'Language', 'nordicsearch' ), __( 'Status', 'nordicsearch' ), __( 'Indexed products', 'nordicsearch' ), __( 'Last update', 'nordicsearch' ), __( 'Pending changes', 'nordicsearch' ), '' ) as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		$can = 'ml' === $ml['mode'];
		foreach ( $ml['slots'] as $slug => $r ) {
			$name = $r['name'] . ' (' . $slug . ')' . ( $r['default'] ? ' - ' . __( 'default', 'nordicsearch' ) : '' );
			echo '<tr data-lang="' . esc_attr( (string) $slug ) . '"><td><strong>' . esc_html( $name ) . '</strong></td>';
			echo '<td><strong>' . esc_html( self::slotLabel( $r['state'] ) ) . '</strong>';
			$note = self::slotNote( $r );
			if ( '' !== $note ) {
				echo '<br>' . esc_html( $note );
			}
			if ( 'error' !== $r['state'] && '' !== $r['error'] && $r['fails'] > 0 ) {
				echo '<br>' . esc_html( self::errorText( $r['error'] ) ) . ' (' . esc_html( sprintf( /* translators: %d: number of failed attempts */ __( '%d failed attempt(s)', 'nordicsearch' ), $r['fails'] ) ) . ')';
			}
			if ( is_array( $r['sweep'] ) && $r['sweep']['completed'] > 0 ) {
				echo '<br><span class="description">' . esc_html(
					sprintf(
						/* translators: 1: date of the last completed check, 2: number of products repaired */
						__( 'Last full check: %1$s, repaired: %2$d', 'nordicsearch' ),
						wp_date( get_option( 'date_format' ), (int) $r['sweep']['completed'] ),
						(int) $r['sweep']['repaired']
					)
				) . ( $r['sweep']['with_errors'] ? ' ' . esc_html__( '(with errors)', 'nordicsearch' ) : '' ) . '</span>';
			}
			echo '</td>';
			if ( 'unreadable' === $r['state'] ) {
				echo '<td>-</td><td>-</td><td>-</td>';
			} else {
				echo '<td>' . esc_html(
					sprintf(
						/* translators: 1: indexed products, 2: published products */
						__( '%1$s of %2$s', 'nordicsearch' ),
						number_format_i18n( $r['indexed'] ),
						number_format_i18n( $r['total'] )
					)
				) . '</td>';
				echo '<td>' . ( $r['last'] ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $r['last'] ) ) : esc_html__( 'Never', 'nordicsearch' ) ) . '</td>';
				echo '<td>' . esc_html( number_format_i18n( $r['pending'] ) ) . '</td>';
			}
			echo '<td>';
			if ( $can && null !== $r['engine'] && 'gone' !== $r['state'] ) {
				self::rebuildForm( (string) $slug, __( 'Rebuild', 'nordicsearch' ), 'error' === $r['state'] );
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<div class="nsa-s7">';
		if ( $can ) {
			self::rebuildForm( '*', __( 'Rebuild all languages', 'nordicsearch' ) );
		}
		echo '<button type="button" class="button" id="nordicsearch-copy-support" data-target="nordicsearch-support-info" data-done="' . esc_attr__( 'Copied', 'nordicsearch' ) . '">' . esc_html__( 'Copy support info', 'nordicsearch' ) . '</button>';
		echo '</div>';
		echo '<textarea id="nordicsearch-support-info" class="large-text code nsa-s6" rows="' . esc_attr( (string) ( 9 + count( $ml['slots'] ) ) ) . '" readonly aria-label="' . esc_attr__( 'Support information', 'nordicsearch' ) . '">' . esc_textarea( Diagnostics::supportInfo() ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'The support information contains versions, product counts, status, language and the last error. No URLs, customer data or searches.', 'nordicsearch' ) . '</p>';
	}

	/** Index diagnostics: status, counts, last update, language pack, pending changes, errors, actions, support info. */
	private static function statusPanel( $state, $detail ) {
		$d = Diagnostics::status();
		if ( isset( $d['languages'] ) ) {
			self::languagePanel( $d );
			return;
		}
		echo '<h2>' . esc_html__( 'Index status', 'nordicsearch' ) . '</h2><table class="widefat striped nsa-s3"><tbody>';
		echo '<tr><th>' . esc_html__( 'Status', 'nordicsearch' ) . '</th><td><strong>' . esc_html( self::label( $state ) ) . '</strong>';
		if ( $detail && 'error' !== $state ) {
			echo '<br>' . esc_html( self::detailText( $detail ) );
		} elseif ( 'error' === $state ) {
			echo '<br>' . esc_html( self::errorText( $detail ) );
		}
		if ( $d['building'] ) {
			echo '<br>' . esc_html(
				sprintf(
					/* translators: 1: phase name, 2: number of products read so far, 3: last processed product id */
					__( 'Phase: %1$s, products read: %2$d, last product id: %3$d', 'nordicsearch' ),
					$d['building']['phase'],
					$d['building']['read'],
					$d['building']['pid']
				)
			);
		}
		echo '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Indexed products', 'nordicsearch' ) . '</th><td>' . esc_html(
			sprintf(
				/* translators: 1: indexed products, 2: published products */
				__( '%1$s of %2$s', 'nordicsearch' ),
				number_format_i18n( $d['indexed'] ),
				number_format_i18n( $d['total'] )
			)
		) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Last update', 'nordicsearch' ) . '</th><td>' . ( $d['last'] ? esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $d['last'] ) ) : esc_html__( 'Never', 'nordicsearch' ) ) . '</td></tr>';
		$lang_names = array(
			'da' => __( 'Danish', 'nordicsearch' ),
			'de' => __( 'German', 'nordicsearch' ),
			'sv' => 'Svenska',
			'nl' => 'Nederlands',
			'fr' => "Fran\u{e7}ais",
			'nb' => "Norsk (bokm\u{e5}l)",
			'es' => "Espa\u{f1}ol",
			'it' => 'Italiano',
		);
		$lang_name  = $d['lang'] ? ( isset( $lang_names[ $d['lang'] ] ) ? $lang_names[ $d['lang'] ] : $d['lang'] ) : __( 'Not supported', 'nordicsearch' );
		echo '<tr><th>' . esc_html__( 'Language pack', 'nordicsearch' ) . '</th><td>' . esc_html( $lang_name ) . ( $d['lang'] ? ' (' . esc_html( $d['lang'] ) . ', ' . esc_html( sprintf( /* translators: %d: engine version */ __( 'engine %d', 'nordicsearch' ), Scheduler::ENGINE_VER ) ) . ')' : '' ) . '</td></tr>';
		echo '<tr><th>' . esc_html__( 'Pending changes', 'nordicsearch' ) . '</th><td>' . esc_html( number_format_i18n( $d['pending'] ) ) . ( $d['rebuild'] ? ' ' . esc_html__( '(a rebuild is planned)', 'nordicsearch' ) : '' ) . '</td></tr>';
		if ( ! empty( $d['gtin_dups'] ) ) {
			echo '<tr><th>' . esc_html__( 'Duplicate GTINs', 'nordicsearch' ) . '</th><td><strong>' . esc_html(
				sprintf(
					/* translators: %d: number of GTINs shared by more than one product */
					_n( 'Warning: %d GTIN is used by more than one product. A GTIN search shows the first visible product.', 'Warning: %d GTINs are used by more than one product. A GTIN search shows the first visible product.', (int) $d['gtin_dups'], 'nordicsearch' ),
					(int) $d['gtin_dups']
				)
			) . '</strong></td></tr>';
		}
		if ( empty( $d['flush_runtime'] ) ) {
			echo '<tr><th>' . esc_html__( 'GTIN lookup limit', 'nordicsearch' ) . '</th><td>' . esc_html(
				sprintf(
					/* translators: %d: most products that may share one GTIN */
					__( 'Your object cache cannot empty its in-memory layer, so a GTIN is looked up only when at most %d products share it.', 'nordicsearch' ),
					(int) $d['gtin_cap']
				)
			);
			if ( ! empty( $d['gtin_over_cap'] ) ) {
				echo '<br><strong>' . esc_html(
					sprintf(
						/* translators: %d: number of GTINs above the limit */
						_n( 'Warning: %d GTIN is shared by more products than that. A search for it shows the ordinary search result.', 'Warning: %d GTINs are shared by more products than that. A search for them shows the ordinary search result.', (int) $d['gtin_over_cap'], 'nordicsearch' ),
						(int) $d['gtin_over_cap']
					)
				) . '</strong>';
			}
			echo '</td></tr>';
		}
		echo '<tr><th>' . esc_html__( 'Errors', 'nordicsearch' ) . '</th><td>' . ( '' !== $d['error'] && $d['fails'] > 0 ? esc_html( self::errorText( $d['error'] ) ) . ' (' . esc_html( sprintf( /* translators: %d: number of failed attempts */ __( '%d failed attempt(s)', 'nordicsearch' ), $d['fails'] ) ) . ')' : esc_html__( 'None', 'nordicsearch' ) ) . '</td></tr>';
		echo '</tbody></table>';
		echo '<div class="nsa-s7">';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nordicsearch_rebuild">';
		wp_nonce_field( 'nordicsearch_rebuild' );
		submit_button( __( 'Rebuild now', 'nordicsearch' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( 'error' === $state || $d['stalled'] || $d['building'] ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="nordicsearch_restart">';
			wp_nonce_field( 'nordicsearch_restart' );
			submit_button( __( 'Rebuild from start', 'nordicsearch' ), 'error' === $state ? 'primary' : 'secondary', 'submit', false );
			echo '</form>';
		}
		echo '<button type="button" class="button" id="nordicsearch-copy-support" data-target="nordicsearch-support-info" data-done="' . esc_attr__( 'Copied', 'nordicsearch' ) . '">' . esc_html__( 'Copy support info', 'nordicsearch' ) . '</button>';
		echo '</div>';
		echo '<textarea id="nordicsearch-support-info" class="large-text code nsa-s3" rows="9" readonly aria-label="' . esc_attr__( 'Support information', 'nordicsearch' ) . '">' . esc_textarea( Diagnostics::supportInfo() ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'The support information contains versions, product counts, status, language and the last error. No URLs, customer data or searches.', 'nordicsearch' ) . '</p>';
	}

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		list( $state, $detail ) = Scheduler::status();
		$s = Settings::get();
		echo '<div class="wrap"><h1>' . esc_html__( 'NordicSearch', 'nordicsearch' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$msg = isset( $_GET['ns_msg'] ) ? sanitize_key( wp_unslash( $_GET['ns_msg'] ) ) : '';
		$msgs = array(
			'rebuild'       => __( 'A rebuild has been scheduled. It runs in the background.', 'nordicsearch' ),
			'restart'       => __( 'The failed rebuild was discarded and a new rebuild from the start has been scheduled. Visitors keep using the previous index.', 'nordicsearch' ),
			'rebuild_all'      => __( 'A rebuild of all languages has been scheduled. It runs in the background.', 'nordicsearch' ),
			'restart_all'      => __( 'A new rebuild from the start of all languages has been scheduled. Visitors keep using the previous indexes, or the standard WooCommerce search for a language that has none.', 'nordicsearch' ),
			'lang_unavailable' => __( 'Nothing was changed. The language plugin does not answer right now.', 'nordicsearch' ),
			'lang_no_engine'   => __( 'Nothing was changed. NordicSearch has no search engine for this language.', 'nordicsearch' ),
			'lang_unknown'     => __( 'Nothing was changed. The language is not known.', 'nordicsearch' ),
			'lang_none'        => __( 'Nothing was changed. No language can be rebuilt.', 'nordicsearch' ),
			'queue_failed'     => __( 'The rebuild could not be scheduled. Nothing was changed. Try again in a moment.', 'nordicsearch' ),
			'mig_switched'  => __( 'NordicSearch is switched on and FiboSearch is deactivated. The self-test is running.', 'nordicsearch' ),
			'mig_takeover'   => __( 'NordicSearch now shows its search field where FiboSearch fields were placed. FiboSearch was not touched.', 'nordicsearch' ),
			'mig_untakeover' => __( 'NordicSearch no longer takes over FiboSearch fields.', 'nordicsearch' ),
			'mig_back'      =>__( 'Switched back. FiboSearch is active again.', 'nordicsearch' ),
			'mig_test'      => __( 'The self-test is running.', 'nordicsearch' ),
			'mig_confirm'   => __( 'Nothing was changed. Tick the confirmation box to switch.', 'nordicsearch' ),
			'mig_index'     => __( 'Nothing was changed. The index is not up to date yet.', 'nordicsearch' ),
			'mig_network'   => __( 'FiboSearch is network-activated, so it cannot be switched off from a single site. Nothing was changed.', 'nordicsearch' ),
			'mig_failed'    => __( 'The switch could not be completed. Nothing was changed.', 'nordicsearch' ),
			'stats_on'      => __( 'Search statistics are on. Submitted searches are counted from now on.', 'nordicsearch' ),
			'stats_off'     => __( 'Search statistics are off. Nothing is stored.', 'nordicsearch' ),
			'stats_cleared' => __( 'The search statistics have been deleted.', 'nordicsearch' ),
		);
		if ( in_array( $msg, array( 'rebuild_lang', 'restart_lang' ), true ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$ml_slug = isset( $_GET['ns_lang'] ) ? sanitize_key( wp_unslash( $_GET['ns_lang'] ) ) : '';
			$ml_name = $ml_slug;
			try {
				$ml_langs = Languages::view( Languages::adapter() )['registry']->languages();
				if ( isset( $ml_langs[ $ml_slug ]['name'] ) && '' !== (string) $ml_langs[ $ml_slug ]['name'] ) {
					$ml_name = (string) $ml_langs[ $ml_slug ]['name'];
				}
			} catch ( \Throwable $e ) {
				$ml_name = $ml_slug; // only the name is looked up
			}
			if ( 'restart_lang' === $msg ) {
				/* translators: %s: language name */
				$text = __( 'A new rebuild from the start of %s has been scheduled. Until it is ready, visitors keep using the previous index, or the standard WooCommerce search for this language.', 'nordicsearch' );
			} else {
				/* translators: %s: language name */
				$text = __( 'A rebuild of %s has been scheduled. It runs in the background.', 'nordicsearch' );
			}
			echo '<div class="notice notice-success"><p>' . esc_html( sprintf( $text, $ml_name ) ) . '</p></div>';
		} elseif ( 'queue_partial' === $msg ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$failed = isset( $_GET['ns_lang'] ) ? sanitize_text_field( wp_unslash( $_GET['ns_lang'] ) ) : '';
			/* translators: %s: the languages whose rebuild could not be scheduled */
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( 'The rebuild was scheduled for some languages, but could not be scheduled for: %s. Try again for those.', 'nordicsearch' ), $failed ) ) . '</p></div>';
		} elseif ( 'queue_failed' === $msg ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $msgs[ $msg ] ) . '</p></div>';
		} elseif ( isset( $msgs[ $msg ] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( $msgs[ $msg ] ) . '</p></div>';
		}

		self::statusPanel( $state, $detail );

		Migration::render();
		Check::render();

		// Test your search (one search, side by side).
		echo '<h2>' . esc_html__( 'Test your search', 'nordicsearch' ) . '</h2>';
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '">';
		wp_nonce_field( 'nordicsearch_test', 'ns_nonce' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$tq = isset( $_GET['ns_q'], $_GET['ns_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['ns_nonce'] ) ), 'nordicsearch_test' ) ? sanitize_text_field( wp_unslash( $_GET['ns_q'] ) ) : '';
		echo '<input type="search" name="ns_q" class="regular-text" value="' . esc_attr( $tq ) . '"> ';
		$tl = '';
		if ( 'g0' !== Languages::mode() ) {
			// Language slots (D7.12): the test runs in ONE chosen language; a history row without a language leaves the choice to the user.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$tl = self::testLang( isset( $_GET['ns_lang'] ) ? sanitize_text_field( wp_unslash( $_GET['ns_lang'] ) ) : '' );
			echo '<select name="ns_lang" aria-label="' . esc_attr__( 'Language', 'nordicsearch' ) . '"><option value="">' . esc_html__( 'Choose language', 'nordicsearch' ) . '</option>';
			try {
				foreach ( Languages::view( Languages::adapter() )['registry']->languages() as $slug => $l ) {
					echo '<option value="' . esc_attr( (string) $slug ) . '"' . selected( (string) $tl, (string) $slug, false ) . '>' . esc_html( ( isset( $l['name'] ) && '' !== (string) $l['name'] ? $l['name'] : $slug ) . ' (' . $slug . ')' ) . '</option>';
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // the list of languages is only a convenience here
			}
			echo '</select> ';
		}
		submit_button( __( 'Search', 'nordicsearch' ), 'primary', '', false );
		echo '</form>';
		if ( '' !== $tq ) {
			if ( null === $tl ) {
				echo '<p>' . esc_html__( 'Choose a language to test the search.', 'nordicsearch' ) . '</p>';
			} else {
				self::compare( $tq, '' === $tl ? null : $tl );
			}
		}

		self::statsSection();

		// Settings.
		echo '<h2>' . esc_html__( 'Settings', 'nordicsearch' ) . '</h2>';
		echo '<form method="post" action="options.php">';
		settings_fields( 'nordicsearch' );
		$o = Settings::OPTION;
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="ns_language">' . esc_html__( 'Language', 'nordicsearch' ) . '</label></th><td><select id="ns_language" name="' . esc_attr( $o ) . '[language]">';
		foreach ( array(
			'auto' => __( 'Automatic (store language)', 'nordicsearch' ),
			'da'   => __( 'Danish', 'nordicsearch' ),
			'de'   => __( 'German', 'nordicsearch' ),
			'sv'   => 'Svenska',
			'nl'   => 'Nederlands',
			'fr'   => "Fran\u{e7}ais",
			'nb'   => "Norsk (bokm\u{e5}l)",
			'es'   => "Espa\u{f1}ol",
			'it'   => 'Italiano',
		) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['language'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select></td></tr>';
		self::checkbox( 'replace_search_forms', __( 'Replace the theme search field', 'nordicsearch' ), $s, __( 'Replace the WooCommerce and WordPress search fields with the NordicSearch field.', 'nordicsearch' ) );
		echo '<tr><th scope="row"><label for="ns_sugg">' . esc_html__( 'Number of suggestions', 'nordicsearch' ) . '</label></th><td><input id="ns_sugg" type="number" min="1" max="20" name="' . esc_attr( $o ) . '[suggestions]" value="' . esc_attr( (string) $s['suggestions'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="ns_min">' . esc_html__( 'Minimum characters', 'nordicsearch' ) . '</label></th><td><input id="ns_min" type="number" min="2" max="3" name="' . esc_attr( $o ) . '[min_chars]" value="' . esc_attr( (string) $s['min_chars'] ) . '"></td></tr>';
		self::checkbox( 'show_sku', __( 'Show SKU', 'nordicsearch' ), $s );
		self::checkbox( 'show_price', __( 'Show price', 'nordicsearch' ), $s );
		self::checkbox( 'show_image', __( 'Show image', 'nordicsearch' ), $s );
		self::checkbox( 'show_excerpt', __( 'Show short description', 'nordicsearch' ), $s );
		self::checkbox( 'suggest_terms', __( 'Show category and brand suggestions', 'nordicsearch' ), $s, __( 'Show up to 3 matching categories and 2 brands above the products. The product list does not change.', 'nordicsearch' ) );
		echo '<tr><th scope="row"><label for="ns_ph">' . esc_html__( 'Placeholder text', 'nordicsearch' ) . '</label></th><td><input id="ns_ph" type="text" class="regular-text" name="' . esc_attr( $o ) . '[placeholder]" value="' . esc_attr( $s['placeholder'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="ns_col">' . esc_html__( 'Accent color', 'nordicsearch' ) . '</label></th><td><input id="ns_col" type="text" name="' . esc_attr( $o ) . '[accent_color]" value="' . esc_attr( $s['accent_color'] ) . '" placeholder="#0073aa"> <span class="description">' . esc_html__( 'Hex color, empty = inherit from theme.', 'nordicsearch' ) . '</span></td></tr>';
		echo '<tr><th scope="row"><label for="ns_cm">' . esc_html__( 'Color mode', 'nordicsearch' ) . '</label></th><td><select id="ns_cm" name="' . esc_attr( $o ) . '[color_mode]">';
		foreach ( array(
			'auto'  => __( 'Automatic (match the store)', 'nordicsearch' ),
			'light' => __( 'Light', 'nordicsearch' ),
			'dark'  => __( 'Dark', 'nordicsearch' ),
		) as $k => $l ) {
			echo '<option value="' . esc_attr( $k ) . '"' . selected( $s['color_mode'], $k, false ) . '>' . esc_html( $l ) . '</option>';
		}
		echo '</select> <span class="description">' . esc_html__( 'Automatic reads the background behind the search field and picks the light or dark colors.', 'nordicsearch' ) . '</span></td></tr>';
		echo '</tbody></table>';
		submit_button();
		echo '</form></div>';
	}

	private static function checkbox( $key, $label, array $s, $desc = '' ) {
		$name = Settings::OPTION . '[' . $key . ']';
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input type="checkbox" name="' . esc_attr( $name ) . '" value="1"' . checked( ! empty( $s[ $key ] ), true, false ) . '> ' . esc_html( $desc ? $desc : __( 'Enabled', 'nordicsearch' ) ) . '</label></td></tr>';
	}

	/** Side by side: NordicSearch and WooCommerce default search. */
	private static function compare( $q, $slug = null ) {
		// With language slots the preview runs in the chosen language, the same way the REST search does (Search takes the slug).
		$ids = null === $slug ? Search::ids( $q, 10 ) : Search::ids( $q, 10, $slug );
		$wc  = null === $slug ? Search::wooSearch( $q, 10 ) : Search::wooSearch( $q, 10, $slug );
		// The same final language guard as REST (D5.2): only products confirmed to be in the language are shown.
		if ( null !== $slug ) {
			$ids         = null === $ids ? null : Search::languageChecked( $ids, $slug );
			$wc['ids'] = Search::languageChecked( $wc['ids'], $slug );
		}
		echo '<div class="nsa-s8">';
		echo '<div class="nsa-s9"><h3>' . esc_html__( 'NordicSearch', 'nordicsearch' ) . '</h3>';
		if ( null === $ids ) {
			echo '<p>' . esc_html__( 'NordicSearch is not active for this store at the moment (standard search is used).', 'nordicsearch' ) . '</p>';
		} else {
			self::listIds( $ids );
		}
		echo '</div><div class="nsa-s9"><h3>' . esc_html__( 'WooCommerce default search', 'nordicsearch' ) . '</h3>';
		self::listIds( $wc['ids'] );
		echo '</div></div>';
	}

	private static function listIds( array $ids ) {
		if ( ! $ids ) {
			echo '<p>' . esc_html__( 'No results.', 'nordicsearch' ) . '</p>';
			return;
		}
		echo '<ol>';
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( $p ) {
				echo '<li><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( $p->get_name() ) . '</a>' . ( $p->get_sku() ? ' <code>' . esc_html( $p->get_sku() ) . '</code>' : '' ) . '</li>';
			}
		}
		echo '</ol>';
	}
}
