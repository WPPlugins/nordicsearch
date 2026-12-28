<?php
/**
 * Uninstall: remove tables, options, user meta, transients and every Action Scheduler trace, on every site of a
 * multisite network.
 *
 * @package NordicSearch
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Remove the data of the current site (tables and options use the site's own prefix).
 *
 * @return void
 */
function nordicsearch_uninstall_site() {
	global $wpdb;

	// Action Scheduler (may not be loaded during uninstall): all actions of our hooks in every status, their log rows
	// and our group.
	$hooks = array( 'nordicsearch_tick', 'nordicsearch_watchdog', 'nordicsearch_stats_cleanup' );
	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		foreach ( $hooks as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}
	$actions = $wpdb->prefix . 'actionscheduler_actions';
	$logs    = $wpdb->prefix . 'actionscheduler_logs';
	$groups  = $wpdb->prefix . 'actionscheduler_groups';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $actions ) ) ) === $actions ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE l FROM %i l INNER JOIN %i a ON a.action_id=l.action_id WHERE a.hook IN (%s,%s,%s)", $logs, $actions, $hooks[0], $hooks[1], $hooks[2] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE hook IN (%s,%s,%s)", $actions, $hooks[0], $hooks[1], $hooks[2] ) );
		// The group is ours alone, but only removed when nothing refers to it any more.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE g FROM %i g WHERE g.slug=%s AND NOT EXISTS (SELECT 1 FROM %i a WHERE a.group_id=g.group_id)", $groups, 'nordicsearch', $actions ) );
	}

	// Tables.
	foreach ( array( 'gen', 'docs', 'items', 'words', 'vocab', 'post', 'suffix', 'skus', 'gtins', 'changes', 'stats' ) as $name ) {
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'nordicsearch_' . $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}

	// Options and rate limit transients (current and the older `ns_rl_` names).
	foreach ( array( 'nordicsearch_settings', 'nordicsearch_active', 'nordicsearch_sched', 'nordicsearch_db_version', 'nordicsearch_stats', 'nordicsearch_progress', 'nordicsearch_term_keys', 'nordicsearch_migration', 'nordicsearch_watchdog_v', 'nordicsearch_group_retry', 'nordicsearch_sweep_req', 'nordicsearch_lang_stale', 'nordicsearch_lang_registry', 'nordicsearch_slots', 'nordicsearch_owner', 'nordicsearch_slots_error', 'nordicsearch_legacy_slug', 'nordicsearch_limits_cleared' ) as $option ) {
		delete_option( $option );
	}
	// Last good product count per language slot (1.3, LangItemSource::count).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'nordicsearch_lc_' ) . '%' ) );
	// Category and brand suggestions per language (1.3 commit 6: nordicsearch_term_keys__<slug>).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'nordicsearch_term_keys__' ) . '%' ) );
	// Language registry bookkeeping (1.3): the absence map per adapter and version (nordicsearch_lang_absent__*), the per-slot progress and queued
	// rebuild requests, and the retry queue of the group lookups (one row per product).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'nordicsearch_lang_absent__' ) . '%', $wpdb->esc_like( 'nordicsearch_progress__' ) . '%', $wpdb->esc_like( 'nordicsearch_rreq_' ) . '%', $wpdb->esc_like( 'nordicsearch_gretry_' ) . '%' ) );
	// Per-slot options (1.3: nordicsearch_active__<slug>, nordicsearch_sched__<slug>).
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->options, $wpdb->esc_like( 'nordicsearch_active__' ) . '%', $wpdb->esc_like( 'nordicsearch_sched__' ) . '%' ) );
	foreach ( array( 'nordicsearch_rl_', 'ns_rl_', 'nordicsearch_lc_' ) as $prefix ) { // nordicsearch_lc_: product count per language slot (1.3)
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->options, $wpdb->esc_like( '_transient_' . $prefix ) . '%', $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%' ) );
	}
}

if ( is_multisite() ) {
	// phpcs:ignore WordPress.WP.DeprecatedFunctions
	$nordicsearch_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $nordicsearch_sites as $nordicsearch_site_id ) {
		switch_to_blog( (int) $nordicsearch_site_id );
		nordicsearch_uninstall_site();
		restore_current_blog();
	}
} else {
	nordicsearch_uninstall_site();
}

// User meta is shared by the whole network.
delete_metadata( 'user', 0, 'nordicsearch_dismissed', '', true );
