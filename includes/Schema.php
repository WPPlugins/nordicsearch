<?php
/**
 * Database schema (InnoDB, created with dbDelta).
 *
 * Everything belongs to a generation (column g). The active generation serves customers while a new one is built.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Schema {

	const DB_VERSION = '5';

	/** Transient: set for an hour after a failed install/upgrade, so a permanent failure does not repeat the full install on every request. */
	const RETRY = 'nordicsearch_schema_retry';

	/** Short table names (without prefix). */
	public static function names() {
		return array( 'gen', 'docs', 'items', 'words', 'vocab', 'post', 'suffix', 'skus', 'gtins', 'changes' );
	}

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 * @return string
	 */
	public static function t( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'nordicsearch_' . $name;
	}

	/** Create or upgrade the tables. */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$cc = $wpdb->get_charset_collate();
		$t  = array();
		foreach ( self::names() as $n ) {
			$t[ $n ] = self::t( $n );
		}

		// Generation registry and counters (one row per generation).
		dbDelta( "CREATE TABLE {$t['gen']} (
  g int(10) unsigned NOT NULL AUTO_INCREMENT,
  status varchar(12) NOT NULL DEFAULT 'building',
  lang varchar(5) NOT NULL DEFAULT 'da',
  engine_ver int(10) unsigned NOT NULL DEFAULT 1,
  data_ver int(10) unsigned NOT NULL DEFAULT 1,
  phase varchar(12) NOT NULL DEFAULT 'items',
  cur varchar(190) NOT NULL DEFAULT '',
  n_docs int(10) unsigned NOT NULL DEFAULT 0,
  s0 bigint(20) unsigned NOT NULL DEFAULT 0,
  s1 bigint(20) unsigned NOT NULL DEFAULT 0,
  s2 bigint(20) unsigned NOT NULL DEFAULT 0,
  s3 bigint(20) unsigned NOT NULL DEFAULT 0,
  s4 bigint(20) unsigned NOT NULL DEFAULT 0,
  s5 bigint(20) unsigned NOT NULL DEFAULT 0,
  next_d int(10) unsigned NOT NULL DEFAULT 0,
  next_word int(10) unsigned NOT NULL DEFAULT 0,
  next_term int(10) unsigned NOT NULL DEFAULT 0,
  postings bigint(20) unsigned NOT NULL DEFAULT 0,
  applied_ver bigint(20) unsigned NOT NULL DEFAULT 0,
  start_ver bigint(20) unsigned NOT NULL DEFAULT 0,
  created int(10) unsigned NOT NULL DEFAULT 0,
  built int(10) unsigned NOT NULL DEFAULT 0,
  site_lang varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY  (g)
) ENGINE=InnoDB $cc;" );

		// Document statistics: one row per indexed product (d = document number).
		dbDelta( "CREATE TABLE {$t['docs']} (
  g int(10) unsigned NOT NULL,
  d int(10) unsigned NOT NULL,
  pid bigint(20) unsigned NOT NULL,
  price double DEFAULT NULL,
  stock tinyint(1) NOT NULL DEFAULT 0,
  f0 int(10) unsigned NOT NULL DEFAULT 1,
  f1 int(10) unsigned NOT NULL DEFAULT 1,
  f2 int(10) unsigned NOT NULL DEFAULT 1,
  f3 int(10) unsigned NOT NULL DEFAULT 1,
  f4 int(10) unsigned NOT NULL DEFAULT 1,
  f5 int(10) unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY  (g,d),
  KEY gpid (g,pid)
) ENGINE=InnoDB $cc;" );

		// Compressed item snapshot used to remove old postings and to rebuild without re-reading WooCommerce.
		dbDelta( "CREATE TABLE {$t['items']} (
  g int(10) unsigned NOT NULL,
  d int(10) unsigned NOT NULL,
  data mediumblob NOT NULL,
  PRIMARY KEY  (g,d)
) ENGINE=InnoDB $cc;" );

		// Raw words of the strong fields with reference counts (the vocabulary that decides rebuilds).
		dbDelta( "CREATE TABLE {$t['words']} (
  g int(10) unsigned NOT NULL,
  word varbinary(100) NOT NULL,
  cnt int(10) unsigned NOT NULL DEFAULT 0,
  ord int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (g,word),
  KEY gord (g,ord)
) ENGINE=InnoDB $cc;" );

		// Frozen vocabulary of a generation: stem keys (cnt) and loose keys (cntl), in first-appearance order (ord).
		dbDelta( "CREATE TABLE {$t['vocab']} (
  g int(10) unsigned NOT NULL,
  k varbinary(100) NOT NULL,
  cnt int(10) unsigned NOT NULL DEFAULT 0,
  cntl int(10) unsigned NOT NULL DEFAULT 0,
  ord int(10) unsigned NOT NULL DEFAULT 0,
  len smallint(5) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (g,k),
  KEY glen (g,len,ord)
) ENGINE=InnoDB $cc;" );

		// Packed postings: one row per term and document chunk.
		dbDelta( "CREATE TABLE {$t['post']} (
  g int(10) unsigned NOT NULL,
  term varbinary(100) NOT NULL,
  chunk int(10) unsigned NOT NULL,
  ord int(10) unsigned NOT NULL DEFAULT 0,
  n int(10) unsigned NOT NULL DEFAULT 0,
  data mediumblob NOT NULL,
  PRIMARY KEY  (g,term,chunk)
) ENGINE=InnoDB $cc;" );

		// Suffix index: compound-word endings (h) to the terms that end with them.
		dbDelta( "CREATE TABLE {$t['suffix']} (
  g int(10) unsigned NOT NULL,
  h varbinary(100) NOT NULL,
  ord int(10) unsigned NOT NULL,
  t varbinary(100) NOT NULL,
  PRIMARY KEY  (g,h,ord),
  KEY gt (g,t)
) ENGINE=InnoDB $cc;" );

		// Exact SKU lookup.
		dbDelta( "CREATE TABLE {$t['skus']} (
  g int(10) unsigned NOT NULL,
  sku varbinary(100) NOT NULL,
  d int(10) unsigned NOT NULL,
  PRIMARY KEY  (g,sku),
  KEY gd (g,d)
) ENGINE=InnoDB $cc;" );

		// Exact GTIN lookup. Separate from skus on purpose: several documents may share a GTIN, so the key includes d.
		dbDelta( "CREATE TABLE {$t['gtins']} (
  g int(10) unsigned NOT NULL,
  gtin varbinary(14) NOT NULL,
  d int(10) unsigned NOT NULL,
  PRIMARY KEY  (g,gtin,d),
  KEY gd (g,d)
) ENGINE=InnoDB $cc;" );

		// Versioned change log (ver is monotone).
		dbDelta( "CREATE TABLE {$t['changes']} (
  ver bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  pid bigint(20) unsigned NOT NULL,
  op char(1) NOT NULL DEFAULT 'u',
  ts int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (ver),
  KEY pid (pid)
) ENGINE=InnoDB $cc;" );

		$old = get_option( 'nordicsearch_db_version', false );
		// Version 5: gen.site_lang and statistics with a language column and primary key (day, lang, term). dbDelta does not report
		// failures and cannot change a primary key, so both are verified (and the key changed by explicit ALTER TABLE in Stats::migrate)
		// before the version is stamped. A failure leaves the version unchanged and starts a one hour back-off.
		// The settings step (1.1 stores keep their SKU default) does not depend on schema 5, so it runs first and again on every retry
		// (Settings::upgrade is idempotent); only the stamp waits for the verification.
		self::upgradeSettings();
		$problem = self::ensureSiteLang();
		if ( '' === $problem && ! Stats::migrate() ) {
			$problem = Stats::$error;
		}
		if ( '' !== $problem ) {
			set_transient( self::RETRY, array( 'error' => $problem, 'ts' => time() ), HOUR_IN_SECONDS );
			self::gtinData( $old );
			return;
		}
		delete_transient( self::RETRY );
		self::migrate();
		self::gtinData( $old );
	}

	/** Boot entry: install/upgrade when the stored version differs, unless a failed attempt is still in its back-off hour. */
	public static function maybeInstall() {
		if ( get_option( 'nordicsearch_db_version' ) !== self::DB_VERSION && false === get_transient( self::RETRY ) ) {
			self::install();
		}
		self::clearLegacyLimits();
	}

	/**
	 * One-time cleanup after the upgrade to 1.3.2, which has no limits: a language slot that 1.3.0 or 1.3.1 had put at a limit loses
	 * that state and the retry bookkeeping, and is rebuilt (Policy::noteForce) so it does not stay on the standard search.
	 */
	public static function clearLegacyLimits() {
		if ( get_option( 'nordicsearch_limits_cleared' ) ) {
			return;
		}
		foreach ( Scheduler::slots() as $slug ) {
			$name = Scheduler::optSched( $slug );
			$s    = get_option( $name, null );
			if ( ! is_array( $s ) ) {
				continue;
			}
			$had = isset( $s['limit'] ) && '' !== $s['limit'];
			$set = false;
			foreach ( array( 'limit', 'limit_tries', 'limit_at', 'limit_sig' ) as $k ) {
				if ( array_key_exists( $k, $s ) ) {
					unset( $s[ $k ] );
					$set = true;
				}
			}
			if ( $had ) {
				$s['policy'] = Policy::noteForce( isset( $s['policy'] ) && is_array( $s['policy'] ) ? $s['policy'] : Policy::fresh(), time() );
				$s['reason'] = 'manual';
			}
			if ( $set ) {
				update_option( $name, $s, false );
			}
		}
		update_option( 'nordicsearch_limits_cleared', '1', false );
	}

	/** @return array|null Failed upgrade ( error, ts ) while the back-off is active, else null. */
	public static function retryState() {
		$r = get_transient( self::RETRY );
		return is_array( $r ) ? $r : null;
	}

	/**
	 * Verify gen.site_lang (varchar(20) NOT NULL DEFAULT ''), adding it explicitly when dbDelta did not.
	 *
	 * @return string Empty when verified, otherwise the problem. A failed lookup is a problem, never "absent".
	 */
	private static function ensureSiteLang() {
		global $wpdb;
		$gen = self::t( 'gen' );
		$st  = self::siteLangState();
		if ( true === $st ) {
			return '';
		}
		if ( null === $st ) {
			return 'gen.site_lang lookup failed: ' . $wpdb->last_error;
		}
		if ( 'absent' === $st ) {
			$prev = $wpdb->suppress_errors( true );
			try {
				$wpdb->query( $wpdb->prepare( "ALTER TABLE %i ADD COLUMN site_lang varchar(20) NOT NULL DEFAULT ''", $gen ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
				$err = $wpdb->last_error;
			} finally {
				$wpdb->suppress_errors( $prev );
			}
			if ( true === self::siteLangState() ) {
				return '';
			}
			return 'gen.site_lang could not be added: ' . $err;
		}
		return 'gen.site_lang has an unexpected definition';
	}

	/** @return bool|string|null True when verified, 'absent', 'wrong' (exists with another definition), null when the lookup failed. */
	public static function siteLangState() {
		global $wpdb;
		$gen = self::t( 'gen' );
		$row = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $gen, 'site_lang' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}
		if ( empty( $row ) ) {
			return 'absent';
		}
		$ok = 'varchar(20)' === strtolower( (string) $row['Type'] ) && 'NO' === strtoupper( (string) $row['Null'] ) && null !== $row['Default'] && in_array( $row['Default'], array( '', "''" ), true );
		return $ok ? true : 'wrong';
	}

	/**
	 * GTIN data stamp. The data version belongs to a generation (gen.data_ver, set when the generation is created by code that
	 * fills the gtins table). Here the active option is kept in step with the active generation's row, and the GTIN data is
	 * invalidated, for every generation (active or still building), when an older plugin version (1.1, which does not write gtins) has run since: version 1.1 stores db version 2
	 * when it loads, so a stored version below 3 while a generation exists means 1.1 may have changed the catalog index
	 * without updating gtins. The generation then keeps serving search, GTIN lookup stays off, and a rebuild is planned.
	 *
	 * @param mixed $old Db version stored before this install ran (false on a fresh install).
	 */
	private static function gtinData( $old ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return;
		}
		$gen = self::t( 'gen' );
		if ( false !== $old && version_compare( (string) $old, '3', '<' ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET data_ver=1 WHERE data_ver>1', $gen ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$a = get_option( 'nordicsearch_active', array() );
		if ( is_array( $a ) && ! empty( $a['g'] ) ) {
			$dv = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT data_ver FROM %i WHERE g=%d', $gen, (int) $a['g'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( ! isset( $a['data'] ) || (int) $a['data'] !== max( 1, $dv ) ) {
				$a['data'] = max( 1, $dv );
				update_option( 'nordicsearch_active', $a, true );
			}
		}
	}

	/**
	 * Existing stores (an older db version is stored, below 2) keep their old SKU default. Fresh installs have no version yet,
	 * and a reactivation at version 2 must not touch the settings. Idempotent (an existing show_sku key is never changed).
	 */
	public static function upgradeSettings() {
		$old_version = get_option( 'nordicsearch_db_version', false );
		if ( false !== $old_version && version_compare( (string) $old_version, '2', '<' ) ) {
			Settings::upgrade();
		}
	}

	/** Settings migration and version stamp (split out so it can be tested without a database). */
	public static function migrate() {
		self::upgradeSettings();
		update_option( 'nordicsearch_db_version', self::DB_VERSION, false );
	}

	/** Drop all tables (uninstall and tests). */
	public static function drop() {
		global $wpdb;
		foreach ( self::names() as $n ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', self::t( $n ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}
	}
}
