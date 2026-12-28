<?php
/**
 * Index diagnostics (F4): progress of a rebuild (resume point), stall detection and support information.
 *
 * The progress is an option written after every committed batch. The generation row stays the authority for where a
 * rebuild resumes; the option tells the scheduler whether a run is alive, and tells the admin what it is doing.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Diagnostics {

	const OPTION = 'nordicsearch_progress';
	/** Seconds without progress before a running job counts as stuck and its lock is released. */
	const STALL  = 900;
	/** Failed attempts (interruptions or errors without progress in between) before the status is "Error". */
	const MAX_FAILS = 3;

	/**
	 * Option of a slot's progress (D4.7): slot '' keeps the 1.2 name, a slug has its own, so one slot's build, beat, reset and
	 * stall never touch another slot's progress.
	 */
	public static function optionFor( $slug = '' ) {
		$slug = Scheduler::slot( $slug );
		return '' === $slug ? self::OPTION : self::OPTION . '__' . $slug;
	}

	public static function get( $slug = '' ) {
		$p = get_option( self::optionFor( $slug ), array() );
		return wp_parse_args(
			is_array( $p ) ? $p : array(),
			array(
				'ts'      => 0,
				'g'       => 0,
				'phase'   => '',
				'cur'     => '',
				'pid'     => 0,
				'running' => false,
				'started' => 0,
			)
		);
	}

	private static function save( array $p, $slug = '' ) {
		update_option( self::optionFor( $slug ), $p, false );
	}

	/** A tick took the lock. Returns true when the previous tick never finished (it was interrupted). */
	public static function start( $slug = '' ) {
		$p           = self::get( $slug );
		$interrupted = (bool) $p['running'];
		$p['running'] = true;
		$p['started'] = time();
		$p['ts']      = time();
		self::save( $p, $slug );
		return $interrupted;
	}

	/** A tick ended normally. */
	public static function finish( $slug = '' ) {
		$p            = self::get( $slug );
		$p['running'] = false;
		$p['ts']      = time();
		self::save( $p, $slug );
	}

	/**
	 * Progress after a committed batch: generation, phase, resume cursor and the last processed product id.
	 *
	 * @param int    $g     Generation.
	 * @param string $phase Phase reached.
	 * @param string $cur   Resume cursor of the phase.
	 * @param int    $pid   Last processed product id (0 = unchanged).
	 * @param string $slug  Slot (D4.7: progress is per slot).
	 */
	public static function beat( $g, $phase, $cur, $pid = 0, $slug = '' ) {
		$p          = self::get( $slug );
		$p['g']     = (int) $g;
		$p['phase'] = (string) $phase;
		$p['cur']   = (string) $cur;
		if ( $pid > 0 ) {
			$p['pid'] = (int) $pid;
		}
		$p['ts'] = time();
		self::save( $p, $slug );
	}

	/** Forget the progress of one slot (a rebuild from the start). Other slots are untouched (D4.7). */
	public static function reset( $slug = '' ) {
		update_option(
			self::optionFor( $slug ),
			array(
				'ts'      => 0,
				'g'       => 0,
				'phase'   => '',
				'cur'     => '',
				'pid'     => 0,
				'running' => false,
				'started' => 0,
			),
			false
		);
	}

	/** Is a running tick without progress for longer than STALL? */
	public static function stalled( $now = null, $slug = '' ) {
		$p = self::get( $slug );
		$now = null === $now ? time() : (int) $now;
		return $p['running'] && $p['ts'] > 0 && ( $now - (int) $p['ts'] ) > self::STALL;
	}

	/**
	 * A stuck run has been counted: start a new 15 minute window, so it is counted once per window. No database
	 * connection is ever killed; the advisory lock is released by MySQL when the hung connection ends (wait_timeout).
	 */
	public static function restartWindow( $slug = '' ) {
		$p       = self::get( $slug );
		$p['ts'] = time();
		self::save( $p, $slug );
	}

	// ---------------------------------------------------------------- status

	/**
	 * Everything the status panel shows.
	 *
	 * @return array
	 */
	public static function status() {
		$store  = new Store();
		$sched  = Scheduler::sched( '' );
		$active = Scheduler::active( '' );
		$lang   = Settings::engineLanguage();
		$source = new WooItemSource();
		$gen    = $active['g'] ? $store->gen( (int) $active['g'], true ) : null;
		$applied = $gen ? (int) $gen['applied_ver'] : 0;
		$max     = $active['g'] ? $store->maxVer() : 0;
		$lastTs  = (int) $active['built'];
		if ( $gen && $applied > 0 ) {
			$ts = $store->changeTs( $applied );
			if ( $ts && (int) $ts > $lastTs ) {
				$lastTs = (int) $ts;
			}
		}
		$build = null;
		if ( $sched['building'] ) {
			$bg = $store->gen( (int) $sched['building'], true );
			if ( $bg ) {
				$prog  = self::get();
				$build = array(
					'g'     => (int) $sched['building'],
					'phase' => (string) $bg['phase'],
					'cur'   => (string) $bg['cur'],
					'read'  => (int) $bg['next_d'],
					'pid'   => (int) $prog['pid'],
					'ts'    => (int) $prog['ts'],
				);
			}
		}
		list( $state, $detail ) = Scheduler::status();
		$out = array(
			'state'         => $state,
			'detail'        => $detail,
			'indexed'       => (int) $active['n'],
			'total'         => $source->count(),
			'last'          => $lastTs,
			'lang'          => $lang,
			'gtin_dups'     => $active['g'] ? $store->gtinDuplicates( (int) $active['g'] ) : 0,
			'flush_runtime' => Memory::supportsRuntimeFlush(),
			'gtin_cap'      => Search::noFlushCap(),
			'gtin_over_cap' => ( $active['g'] && ! Memory::supportsRuntimeFlush() ) ? $store->gtinOverCap( (int) $active['g'], Search::noFlushCap() ) : 0,
			'engine'        => (int) $active['engine'],
			'pending'       => max( 0, $max - $applied ),
			'rebuild'       => (bool) $sched['policy']['pending'],
			'fails'         => (int) $sched['fails'],
			'error'         => (string) $sched['error'],
			'building'      => $build,
			'stalled'       => self::stalled(),
			// 1.3: last completed reconciliation sweep per language slot (empty without language slots).
			'sweeps'        => self::sweeps(),
		);
		// 1.3 commit 7: the language slots. Only outside G0: without language slots the array is exactly the 1.2 one.
		$langs = self::languages();
		if ( null !== $langs ) {
			$out['languages'] = $langs;
			$out['addons']    = Addons::status(); // D7.1: the state of the add-ons (Pro) in language mode only
		}
		return $out;
	}

	/**
	 * Language plugin extensions that were not verified (design section 0, 8): Polylang Pro and Polylang for WooCommerce. All safety
	 * guarantees apply to them, but no special code is built on assumptions about their internals.
	 *
	 * @return string[] Names of the active extensions (empty when none).
	 */
	public static function unverifiedExtensions() {
		$out = array();
		if ( defined( 'POLYLANG_PRO' ) && POLYLANG_PRO ) {
			$out[] = 'Polylang Pro';
		}
		if ( defined( 'PLLWC_VERSION' ) ) {
			$out[] = 'Polylang for WooCommerce';
		}
		return $out;
	}

	/**
	 * Status of every language slot for the admin page, WP-CLI and the support information. null in G0 (no language slots: the 1.2
	 * pages are unchanged). A pointer that cannot be read gives the state 'unreadable' for that slot, never an exception (D5.3).
	 *
	 * Slot state: ready, pending (changes waiting), building, fallback (WooCommerce search serves the
	 * language: no engine for it, or no index yet), error, unreadable, gone (the language has been removed).
	 *
	 * @return array|null mode (ml|hold), adapter, registry (state), default, unverified (names), slots (slug => row).
	 */
	public static function languages() {
		if ( null !== self::$langMemo ) {
			return self::$langMemo['v']; // one answer per request: the page asks several times (reset by forgetLanguages)
		}
		$v              = self::computeLanguages();
		self::$langMemo = array( 'v' => $v );
		return $v;
	}

	/** @var array|null Memo of languages() for this request. */
	private static $langMemo = null;

	/** Forget the memo (after a change that the next answer must show, and in tests that change state inside one process). */
	public static function forgetLanguages() {
		self::$langMemo = null;
	}

	private static function computeLanguages() {
		$mode = Languages::mode();
		if ( 'g0' === $mode ) {
			return null;
		}
		$ad   = Languages::adapter();
		$view = Languages::view( $ad );
		$reg  = $view['registry'];
		$langs = $reg->languages();
		$slugs = array_keys( $langs );
		foreach ( Scheduler::slots() as $slot ) {
			if ( '' !== $slot && ! isset( $langs[ $slot ] ) ) {
				$slugs[] = $slot; // a slot that still has state, but whose language is gone
			}
		}
		sort( $slugs );
		$slots = array();
		foreach ( $slugs as $slug ) {
			$slots[ $slug ] = self::slotRow( (string) $slug, isset( $langs[ $slug ] ) ? $langs[ $slug ] : null, $reg, 'hold' === $mode );
		}
		return array(
			'mode'       => $mode,
			'adapter'    => $ad->id(),
			'registry'   => 'snapshot' === $view['source'] ? LangRegistry::NOT_READY : $reg->state(), // a snapshot stands for an adapter that does not answer
			'default'    => $reg->defaultLang(),
			'unverified' => self::unverifiedExtensions(),
			'slots'      => $slots,
		);
	}

	/**
	 * One row of the language table.
	 *
	 * @param string          $slug Slot.
	 * @param array|null      $lang Registry entry (locale, name), null for a removed language.
	 * @param LangRegistry    $reg  Registry the row is read against.
	 * @param bool            $hold The adapter does not answer (the row comes from a snapshot): nothing is shown as serving.
	 * @return array
	 */
	private static function slotRow( $slug, $lang, LangRegistry $reg, $hold = false ) {
		try {
			return self::slotRowRead( $slug, $lang, $reg, $hold );
		} catch ( \Throwable $e ) {
			// Anything that cannot be read (a database error in the store, a throwing adapter) is 'could not be read', never fatal.
			$row           = self::slotRowBase( $slug, $lang, $reg );
			$row['detail'] = 'read_failed';
			return $row;
		}
	}

	private static function slotRowRead( $slug, $lang, LangRegistry $reg, $hold = false ) {
		$row = self::slotRowBase( $slug, $lang, $reg );
		$sched = Scheduler::sched( $slug );
		try {
			$active = Scheduler::active( $slug );
		} catch ( PointerReadFailed $e ) {
			// Could not be read: shown as such, never as a fatal error and never as "no index".
			$row['detail'] = 'pointer_unreadable';
			return $row;
		}
		return self::slotRowFill( $row, $slug, $lang, $sched, $active, $hold );
	}

	private static function slotRowBase( $slug, $lang, LangRegistry $reg ) {
		$locale = is_array( $lang ) && isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
		$row    = array(
			'slug'     => $slug,
			'name'     => is_array( $lang ) && isset( $lang['name'] ) && '' !== (string) $lang['name'] ? (string) $lang['name'] : $slug,
			'locale'   => $locale,
			'default'  => $slug === $reg->defaultLang(),
			'engine'   => '' !== $locale ? Settings::engineLanguageForLocale( $locale ) : null,
			'state'    => 'unreadable',
			'detail'   => '',
			'status'   => 'unreadable',
			'g'        => 0,
			'indexed'  => 0,
			'total'    => 0,
			'last'     => 0,
			'pending'  => 0,
			'building' => null,
			'fails'    => 0,
			'error'    => '',
			'repaired' => 0,
			'sweep'    => null,
			'gone'     => null === $lang,
			'serves'   => null, // true: serves searches; false: an index exists but does not serve (serve_reason); null: could not be read
			'serve_reason' => '',
		);
		return $row;
	}

	private static function slotRowFill( array $row, $slug, $lang, array $sched, array $active, $hold ) {
		list( $status, $detail ) = Scheduler::status( $slug );
		$row['status'] = $status;
		$row['detail'] = $detail;
		$row['fails']  = (int) $sched['fails'];
		$row['error']  = (string) $sched['error'];
		$row['g']      = (int) $active['g'];
		$store          = new Store();
		$gen            = $active['g'] ? $store->gen( (int) $active['g'], true ) : null;
		// D7.14: the generation table is authoritative (the pointer is only a pointer): the number of documents is the generation's own.
		$row['indexed'] = $gen ? (int) $gen['n_docs'] : 0;
		list( $row['serves'], $row['serve_reason'] ) = self::serves( $slug, $active, $gen, $row['engine'], $hold );
		$applied        = $gen ? (int) $gen['applied_ver'] : 0;
		$row['pending'] = $active['g'] ? max( 0, $store->maxVer() - $applied ) : 0;
		$last           = (int) $active['built'];
		if ( $gen && $applied > 0 ) {
			$ts = $store->changeTs( $applied );
			if ( $ts && (int) $ts > $last ) {
				$last = (int) $ts;
			}
		}
		$row['last'] = $last;
		if ( $sched['building'] ) {
			$bg = $store->gen( (int) $sched['building'], true );
			if ( $bg ) {
				$prog           = self::get( $slug );
				$row['building'] = array(
					'g'     => (int) $sched['building'],
					'phase' => (string) $bg['phase'],
					'read'  => (int) $bg['next_d'],
					'pid'   => (int) $prog['pid'],
				);
			}
		}
		$sw              = Scheduler::sweepStatus( $slug );
		$row['sweep']    = $sw;
		$row['repaired'] = (int) $sw['repaired'];
		try {
			$row['total'] = null === $lang ? 0 : ( new LangItemSource( $slug ) )->count();
		} catch ( \Throwable $e ) {
			$row['total'] = 0; // diagnostics only
		}
		$row['state'] = self::slotState( $row, $sched );
		if ( in_array( $row['state'], array( 'ready', 'pending' ), true ) && ! $row['serves'] ) {
			$row['state'] = 'inactive'; // exists, but does not serve searches: never shown as ready, and a hold never serves
		}
		return $row;
	}

	/**
	 * Does the slot serve searches? The same contract as Search (commit 6): the pointer is validated against the generation table (status
	 * active, site_lang equal to the slot, engine language equal to the language's engine, engine version). A hold never serves.
	 *
	 * @param string      $slug   Slot.
	 * @param array       $active Active pointer.
	 * @param array|null  $gen    Generation row of the pointer (null: none).
	 * @param string|null $engine Engine language of the slot's language.
	 * @param bool        $hold   The adapter does not answer.
	 * @return array serves (bool), reason
	 */
	private static function serves( $slug, array $active, $gen, $engine, $hold ) {
		if ( $hold ) {
			return array( false, 'hold' );
		}
		// D7.14.1: ONE contract, Search's (usableIn): the pointer, then the generation row with its engine_ver and data_ver.
		$why = Search::pointerVerdict( $slug, $active, $engine );
		if ( '' === $why ) {
			$why = Search::rowVerdict( $slug, $active, $engine, $gen );
		}
		return '' === $why ? array( true, '' ) : array( false, $why );
	}

	/** Maps the status of a slot to the one word the pages show. */
	private static function slotState( array $row, array $sched ) {
		if ( $row['gone'] || ! empty( $sched['gone'] ) ) {
			return 'gone';
		}
		switch ( $row['status'] ) {
			case 'unreadable':
				return 'unreadable';
			case 'error':
				return 'error';
			case 'building':
				return 'building';
			case 'pending':
				return 'pending';
			case 'ok':
				return 'ready';
		}
		return 'fallback';
	}

	/** @return array slug => Scheduler::sweepStatus() for the slots with a slug that have a sweep state. */
	private static function sweeps() {
		$out = array();
		foreach ( Scheduler::slots() as $slot ) {
			if ( '' !== $slot ) {
				$out[ $slot ] = Scheduler::sweepStatus( $slot );
			}
		}
		return $out;
	}

	/**
	 * The support information lines of the language slots: the adapter state, then one line per language.
	 *
	 * @param array $ml Diagnostics::languages().
	 * @return string[]
	 */
	public static function languageLines( array $ml ) {
		$head = 'Languages: adapter ' . $ml['adapter'] . ' (registry ' . $ml['registry'] . ( 'hold' === $ml['mode'] ? ', not answering: last known list, nothing is changed' : '' ) . '), default ' . ( '' !== $ml['default'] ? $ml['default'] : '-' );
		if ( $ml['unverified'] ) {
			$head .= ', unverified: ' . implode( ', ', $ml['unverified'] );
		}
		$lines = array( $head );
		foreach ( $ml['slots'] as $slug => $r ) {
			$name = 'Language ' . $slug . ( $r['default'] ? ' (default)' : '' ) . ': ';
			if ( 'unreadable' === $r['state'] ) {
				$lines[] = $name . 'could not be read (index pointer)';
				continue;
			}
			$line = $name . $r['state'] . ', engine ' . ( $r['engine'] ? $r['engine'] : 'none (WooCommerce search)' );
			if ( false === $r['serves'] && 'no_generation' !== $r['serve_reason'] ) {
				$line .= ', not serving (' . $r['serve_reason'] . ')';
			}
			if ( in_array( $r['state'], array( 'ready', 'pending', 'building', 'error' ), true ) || $r['indexed'] > 0 ) {
				$line .= ', indexed ' . $r['indexed'] . ' of ' . $r['total'] . ', pending ' . $r['pending'];
			}
			$line .= ', last update ' . ( $r['last'] ? gmdate( 'Y-m-d H:i', $r['last'] ) . ' UTC' : 'never' );
			if ( $r['building'] ) {
				$line .= ', rebuild phase ' . $r['building']['phase'] . ' read ' . $r['building']['read'];
			}
			$line .= ', failed attempts ' . $r['fails'];
			if ( is_array( $r['sweep'] ) ) {
				$line .= ', sweep ' . ( $r['sweep']['completed'] ? 'completed ' . gmdate( 'Y-m-d', (int) $r['sweep']['completed'] ) . ' repaired ' . $r['sweep']['repaired'] : 'not completed yet' ) . ( $r['sweep']['with_errors'] ? ' (with errors)' : '' );
			}
			if ( '' !== $r['error'] && in_array( $r['state'], array( 'error', 'fallback' ), true ) ) {
				$line .= ', error ' . self::clean( $r['error'] );
			}
			$lines[] = $line;
		}
		return $lines;
	}

	/** Strip paths and URLs from a message that goes into support information. */
	private static function clean( $s ) {
		$s = str_replace( array( ABSPATH, WP_CONTENT_DIR ), '[path]/', (string) $s );
		$s = preg_replace( '#https?://\S+#i', '[url]', $s );
		return mb_substr( trim( (string) $s ), 0, 200 );
	}

	/**
	 * Text for "Copy support information": versions, counts, status, language, active search plugins, last error.
	 * No URLs, customer data or searches.
	 *
	 * @return string
	 */
	public static function supportInfo() {
		global $wpdb;
		$st   = self::status();
		$plug = array();
		foreach ( Competitors::active() as $c ) {
			$plug[] = $c['name'] . ( $c['version'] ? ' ' . $c['version'] : '' ) . ( $c['pro'] ? ' (Pro)' : '' );
		}
		$db = (string) $wpdb->db_version();
		$srv = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		$db_name = ( false !== stripos( $srv, 'mariadb' ) ) ? 'MariaDB' : 'MySQL';
		$lines = array(
			'NordicSearch ' . NORDICSEARCH_VERSION . ' (engine ' . Scheduler::ENGINE_VER . ')' . ( defined( 'NORDICSEARCH_PRO_VERSION' ) ? ', Pro ' . NORDICSEARCH_PRO_VERSION : '' ),
			'WordPress ' . get_bloginfo( 'version' ) . ', WooCommerce ' . ( defined( 'WC_VERSION' ) ? WC_VERSION : '-' ) . ', PHP ' . PHP_VERSION . ', ' . $db_name . ' ' . $db,
			'Locale ' . get_locale() . ', search language ' . ( $st['lang'] ? $st['lang'] : 'unsupported' ),
			'Published products ' . $st['total'] . ', indexed ' . $st['indexed'],
			'Status ' . $st['state'] . ( $st['detail'] && 'error' !== $st['state'] ? ' (' . $st['detail'] . ')' : '' ),
			'Last update ' . ( $st['last'] ? gmdate( 'Y-m-d H:i', $st['last'] ) . ' UTC' : 'never' ),
			'Pending changes ' . $st['pending'] . ', rebuild planned ' . ( $st['rebuild'] ? 'yes' : 'no' ),
		);
		if ( isset( $st['languages'] ) ) {
			// Language slots (1.3): the single index of slot '' says nothing here. One line per language instead.
			$lines = array_slice( $lines, 0, 3 );
			$lines[] = 'Published products ' . $st['total'] . ' (all languages)';
			foreach ( self::languageLines( $st['languages'] ) as $l ) {
				$lines[] = $l;
			}
			if ( isset( $st['addons'] ) ) {
				$ad      = $st['addons'];
				$lines[] = 'Add-ons: state ' . $ad['state'] . ', without language support ' . ( $ad['present'] ? 'yes' : 'no' ) . ', language aware ' . ( $ad['aware'] ? 'yes' : 'no' ) . ', legacy_slug ' . ( '' !== $ad['legacy_slug'] ? $ad['legacy_slug'] : '-' ) . ', isolated ' . ( $ad['isolated'] ? 'yes' : 'no' ) . ( ! empty( $ad['legacy_missing'] ) ? ', legacy language removed' : '' );
			}
		}
		if ( $st['building'] && ! isset( $st['languages'] ) ) {
			$lines[] = 'Rebuild: phase ' . $st['building']['phase'] . ', products read ' . $st['building']['read'] . ', last product id ' . $st['building']['pid'];
		}
		if ( $st['gtin_dups'] > 0 ) {
			$lines[] = 'Duplicate GTINs ' . $st['gtin_dups'];
		}
		if ( ! $st['flush_runtime'] ) {
			$lines[] = 'Object cache without flush_runtime: GTIN lookup limit ' . $st['gtin_cap'] . ' products per GTIN, GTINs above it ' . $st['gtin_over_cap'];
		}
		if ( ! isset( $st['languages'] ) ) {
			$lines[] = 'Failed attempts ' . $st['fails']; // in language mode the failures are per language (above)
		}
		$retry   = Schema::retryState();
		$lines[] = 'Database schema ' . (string) get_option( 'nordicsearch_db_version', '-' ) . ' (expected ' . Schema::DB_VERSION . ')' . ( $retry ? ', upgrade failed ' . gmdate( 'Y-m-d H:i', (int) $retry['ts'] ) . ' UTC, retry after one hour: ' . self::clean( (string) $retry['error'] ) : '' );
		$lines[] = 'Search plugins: ' . ( $plug ? implode( ', ', $plug ) : 'none besides WooCommerce' );
		if ( ! isset( $st['languages'] ) ) {
			$lines[] = 'Last error: ' . ( '' !== $st['error'] ? self::clean( $st['error'] ) : 'none' );
		}
		return implode( "\n", $lines );
	}
}
