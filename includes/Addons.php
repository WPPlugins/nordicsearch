<?php
/**
 * Bridge to add-ons that hook the search filters (NordicSearch Pro and others), language aware (1.3 commit 8, D7.1, D7.17-D7.21).
 *
 * Free never calls an add-on's code by name and never reads an add-on's data. Everything goes through the public filters. This class
 * never decides the language of a search: every function takes the language slug the caller (Search) passes. The one place that decides
 * it is Search::scope() (D7.18); Search has no language of its own: no request parameter and no context stack.
 *
 * Three states (state()):
 *  - g0:   no language plugin READY, or the gate is closed: exactly as in 1.2. Every callback runs, the slug is ''.
 *  - ml:   multi-language mode, the adapter is READY and legacy_slug is settled (stored and read back, D7.20). A callback runs for the
 *          language of the search when it is registered as language aware (see below), and for legacy_slug otherwise. An unknown language
 *          runs nothing.
 *  - hold: the adapter is NOT_READY in a store that is established as multi-language, or READY while legacy_slug is not yet settled.
 *          NOTHING runs: no add-on filter and no redirect. A hold is never read as g0 (D7.17).
 *
 * Language awareness is per callback (D7.21): an add-on registers the callbacks that keep their data per language through the filter
 * nordicsearch_lang_aware_callbacks (list of "Class::method" strings). Every other callback is "not language aware" (Pro 1.1/1.2, unknown
 * add-ons, closures) and only runs for legacy_slug. Add-on filters get the slug as the LAST argument.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Addons {

	/** Option: the language the unscoped (1.x) add-on rules belong to. Settled once, by the ownership migration (Scheduler::ownerForward). */
	const LEGACY_OPTION = 'nordicsearch_legacy_slug';
	/** Option an add-on may keep with its own binding of the unscoped rules (read only by Free, see settleLegacy). */
	const MIRROR_OPTION = 'nordicsearch_pro_legacy_slug';
	/** Slug syntax of a language slot (as in Scheduler). */
	const SLUG_RE = '/^[a-z0-9_-]{2,10}$/';
	/** The filters that go through this bridge. */
	const HOOKS = array( 'nordicsearch_query', 'nordicsearch_extra_k', 'nordicsearch_result_ids', 'nordicsearch_results', 'nordicsearch_zero_row_actions' );

	/** @var string[]|null Per-request list of language aware callback keys. */
	private static $aware = null;
	/** @var bool Tests only: the next settleLegacy() fails to persist. */
	public static $testFailPersist = false;

	public static function hooks() {
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Forget remembered answers (tests that change the add-on setup inside one process). */
	public static function resetMemo() {
		self::$aware = null;
	}

	/* ---------- state ---------- */

	/**
	 * @return string g0|ml|hold
	 */
	public static function state() {
		// The same contract as Search::scope() (commit 6, D5.4, D5.13): gate shut or no language plugin = g0; a live READY registry = ml;
		// NOT_READY in an established site (owner ml, or a READY snapshot without a finished ownerBack) = hold, never g0.
		if ( ! Languages::gate() ) {
			return 'g0';
		}
		$reg = Languages::liveRegistry();
		if ( LangRegistry::ABSENT === $reg->state() ) {
			return 'g0';
		}
		if ( ! $reg->isReady() ) {
			return Languages::held() ? 'hold' : 'g0';
		}
		// ml: an unsettled legacy marker is never g0, it is a hold.
		return '' === self::legacySlug() ? 'hold' : 'ml';
	}

	/** @return string The settled legacy slug, '' when not settled. */
	public static function legacySlug() {
		$stored = get_option( self::LEGACY_OPTION, null );
		return is_string( $stored ) && preg_match( self::SLUG_RE, $stored ) ? $stored : '';
	}

	/**
	 * Settle legacy_slug (called by the ownership migration, under the tick lock, at the first authoritative step to multi-language mode).
	 * Already settled: kept. Otherwise stored and READ BACK from the database; false when that does not confirm.
	 *
	 * @param string $default Default language slug of the READY registry.
	 * @return bool True when legacy_slug is settled.
	 */
	public static function settleLegacy( $default ) {
		global $wpdb;
		if ( '' !== self::legacySlug() ) {
			return true;
		}
		// D7.20.1: an existing, valid mirror of an add-on's own legacy binding (an option, read only; no add-on code) wins over the default
		// language, so a reinstalled Free or a changed default never moves rules that were written for another language.
		$hint = get_option( self::MIRROR_OPTION, '' );
		if ( is_string( $hint ) && preg_match( self::SLUG_RE, $hint ) ) {
			$default = $hint;
		}
		if ( ! is_string( $default ) || ! preg_match( self::SLUG_RE, $default ) || self::$testFailPersist ) {
			return false;
		}
		delete_option( self::LEGACY_OPTION ); // A stale or invalid value is replaced.
		add_option( self::LEGACY_OPTION, $default, '', false );
		wp_cache_delete( self::LEGACY_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = %s", $wpdb->options, self::LEGACY_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$ok  = $raw === $default && $default === self::legacySlug();
		if ( $ok ) {
			/**
			 * legacy_slug has been settled and confirmed: add-ons that keep their own binding mirror it now.
			 *
			 * @param string $slug The language the unscoped add-on rules belong to.
			 */
			do_action( 'nordicsearch_legacy_settled', $default );
		}
		return $ok;
	}

	/** Is $slug a language of the READY registry? */
	private static function known( $slug ) {
		if ( ! is_string( $slug ) || '' === $slug ) {
			return false;
		}
		$reg = Languages::liveRegistry();
		return $reg->isReady() && $reg->has( $slug );
	}

	/* ---------- language aware callbacks ---------- */

	/** @return string[] Keys of the callbacks that declare language support. */
	private static function awareKeys() {
		if ( null === self::$aware ) {
			self::$aware = array();
			try {
				$l = apply_filters( 'nordicsearch_lang_aware_callbacks', array() );
				if ( is_array( $l ) ) {
					self::$aware = array_values( array_filter( $l, 'is_string' ) );
				}
			} catch ( \Throwable $e ) {
				self::$aware = array();
			}
		}
		return self::$aware;
	}

	/** Key of a callback: "Class::method" or the function name; null for closures. */
	private static function callbackKey( $fn ) {
		if ( is_string( $fn ) ) {
			return ltrim( $fn, '\\' );
		}
		if ( is_array( $fn ) && isset( $fn[0], $fn[1] ) && is_string( $fn[1] ) ) {
			return ( is_object( $fn[0] ) ? get_class( $fn[0] ) : ltrim( (string) $fn[0], '\\' ) ) . '::' . $fn[1];
		}
		return null;
	}

	/** @return array total and unaware callbacks on the bridge's filters. */
	private static function census() {
		global $wp_filter;
		$unaware = 0;
		$aware   = 0;
		$keys    = self::awareKeys();
		foreach ( self::HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $cbs ) {
				foreach ( $cbs as $cb ) {
					$k = self::callbackKey( $cb['function'] );
					if ( null !== $k && in_array( $k, $keys, true ) ) {
						++$aware;
					} else {
						++$unaware;
					}
				}
			}
		}
		return array( 'unaware' => $unaware, 'aware' => $aware );
	}

	/**
	 * Run a filter like apply_filters(), but per callback and with the slug as the last argument.
	 *
	 * @param string      $hook  Hook.
	 * @param mixed       $value Value.
	 * @param array       $args  Further arguments (between value and slug).
	 * @param string|null $slug  Language of the search ('' = g0).
	 * @return mixed
	 */
	private static function run( $hook, $value, array $args, $slug ) {
		global $wp_filter;
		$st = self::state();
		if ( 'g0' === $st ) {
			// D7.21.1: G0 is the real apply_filters with exactly the 1.2 arguments (current_filter(), removal of later callbacks, everything).
			return apply_filters( $hook, $value, ...$args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the add-on filters are the plugin's own public hooks.
		}
		if ( 'hold' === $st || ! self::known( $slug ) || ! isset( $wp_filter[ $hook ] ) || empty( $wp_filter[ $hook ]->callbacks ) ) {
			return $value;
		}
		// ml: per callback, the slug as the last argument. WordPress' current filter stack is kept right while the callbacks run.
		global $wp_current_filter;
		$legacy = self::legacySlug();
		$keys   = self::awareKeys();
		$call   = array_merge( array( $value ), $args, array( (string) $slug ) );
		$cbs    = $wp_filter[ $hook ]->callbacks;
		ksort( $cbs );
		$wp_current_filter[] = $hook;
		try {
			foreach ( $cbs as $prio => $list ) {
				foreach ( $list as $idx => $cb ) {
					if ( ! isset( $wp_filter[ $hook ]->callbacks[ $prio ][ $idx ] ) ) {
						continue; // Removed by an earlier callback while this run was going.
					}
					if ( $slug !== $legacy ) {
						$k = self::callbackKey( $cb['function'] );
						if ( null === $k || ! in_array( $k, $keys, true ) ) {
							continue; // Not language aware: only legacy_slug.
						}
					}
					$call[0] = $value;
					$value   = call_user_func_array( $cb['function'], 0 === (int) $cb['accepted_args'] ? array() : array_slice( $call, 0, (int) $cb['accepted_args'] ) );
				}
			}
		} finally {
			array_pop( $wp_current_filter );
		}
		return $value;
	}

	/**
	 * Redirect isolation (Search::normalKey()/clauses()): should the answer be null? $explicit is true when the caller passed the language
	 * itself (a language aware caller such as Pro 1.3). A caller that does not (Pro 1.1/1.2) only gets an answer for legacy_slug.
	 *
	 * @param string|null $slug     Language of the search.
	 * @param bool        $explicit Did the caller pass the slug?
	 * @return bool
	 */
	public static function denied( $slug, $explicit = false ) {
		$st = self::state();
		if ( 'g0' === $st ) {
			return false;
		}
		if ( 'hold' === $st || ! self::known( $slug ) ) {
			return true;
		}
		return ! $explicit && self::legacySlug() !== $slug;
	}

	/* ---------- the filters, each with the slug as last argument ---------- */

	/** @return string The rewritten query, or $q unchanged. */
	public static function query( $q, $slug ) {
		return self::run( 'nordicsearch_query', $q, array(), $slug );
	}

	/** @return mixed Extra ids to fetch (the caller sanitises). */
	public static function extraK( $q, $slug ) {
		return self::run( 'nordicsearch_extra_k', 0, array( $q ), $slug );
	}

	/** @return mixed Filtered ids (the caller enforces the intersection). */
	public static function resultIds( array $ids, $q, $q_soegt, $slug ) {
		return self::run( 'nordicsearch_result_ids', $ids, array( $q, $q_soegt ), $slug );
	}

	/** @return mixed The payload with add-on additions. */
	public static function results( array $out, $q, $slug ) {
		return self::run( 'nordicsearch_results', $out, array( $q ), $slug );
	}

	/**
	 * Extra actions per row of "Submitted searches without results" (filter nordicsearch_zero_row_actions): Free's admin calls this instead of
	 * apply_filters(). The row's language is passed; a historic row ('' in multi-language mode) gets no add-on actions (D7.12), and a callback
	 * that is not language aware only runs for legacy_slug.
	 *
	 * @param array       $actions Actions.
	 * @param string      $term    Term.
	 * @param string|null $lang    Language of the row ('' without a language plugin).
	 * @return array
	 */
	public static function zeroRowActions( array $actions, $term, $lang ) {
		$out = self::run( 'nordicsearch_zero_row_actions', $actions, array( $term ), $lang );
		return is_array( $out ) ? $out : $actions;
	}

	/* ---------- admin ---------- */

	/**
	 * Languages of the store for add-on admin pages (state ml only).
	 *
	 * @return array slug => name.
	 */
	public static function languages() {
		if ( 'ml' !== self::state() ) {
			return array();
		}
		$out = array();
		foreach ( Languages::adapter()->registry()->languages() as $slug => $info ) {
			$out[ (string) $slug ] = is_array( $info ) && isset( $info['name'] ) && is_string( $info['name'] ) && '' !== $info['name'] ? $info['name'] : (string) $slug;
		}
		return $out;
	}

	/** @return string Default language slug (state ml), otherwise ''. */
	public static function defaultSlug() {
		if ( 'ml' !== self::state() ) {
			return '';
		}
		$def = Languages::adapter()->registry()->defaultLang();
		return is_string( $def ) ? $def : '';
	}

	/**
	 * Status for diagnostics and support info.
	 *
	 * @return array state (g0|ml|hold), present (a callback without language support is hooked), aware (language aware callbacks hooked),
	 *               legacy_slug ('' when not settled), isolated (not language aware callbacks are limited to legacy_slug right now).
	 */
	public static function status() {
		$st = self::state();
		$c  = self::census();
		return array(
			'state'       => $st,
			'present'     => $c['unaware'] > 0,
			'aware'       => $c['aware'] > 0,
			'legacy_slug' => self::legacySlug(),
			'isolated'    => 'ml' === $st && $c['unaware'] > 0,
			// D4 (Opus): the language the 1.x rules were written for has been removed from the store: those rules are not used.
			'legacy_missing' => 'ml' === $st && '' !== self::legacySlug() && ! self::known( self::legacySlug() ),
		);
	}

	/** Upgrade notice on the NordicSearch pages: an add-on without language support in a multi-language store. */
	public static function notice() {
		try {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page check.
			$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
			if ( 0 !== strpos( $page, 'nordicsearch' ) || ! current_user_can( 'manage_woocommerce' ) ) {
				return;
			}
			$st = self::status();
			if ( $st['legacy_missing'] && ( $st['present'] || $st['aware'] ) ) {
				echo '<div class="notice notice-warning"><p>' . esc_html(
					sprintf(
						/* translators: %s: language slug */
						__( 'The language %s that your NordicSearch Pro rules were written for no longer exists in the store. Those rules are not used any more.', 'nordicsearch' ),
						$st['legacy_slug']
					)
				) . '</p></div>';
			}
			if ( ! $st['isolated'] ) {
				return;
			}
			$langs = Languages::adapter()->registry()->languages();
			$name  = $st['legacy_slug'];
			if ( isset( $langs[ $name ]['name'] ) && is_string( $langs[ $name ]['name'] ) && '' !== $langs[ $name ]['name'] ) {
				$name = $langs[ $name ]['name'] . ' (' . $name . ')';
			}
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %s: language name */
					__( 'Your NordicSearch Pro version has no language support. Its rules apply to %s only. Update Pro.', 'nordicsearch' ),
					$name
				)
			) . '</p></div>';
		} catch ( \Throwable $e ) {
			return;
		}
	}
}
