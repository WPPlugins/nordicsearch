<?php
/**
 * WP-CLI: wp nordicsearch status | rebuild
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Cli {

	/**
	 * Show index status.
	 *
	 * @param array $args       Positional.
	 * @param array $assoc_args Flags.
	 */
	public function status( $args, $assoc_args ) {
		$ml = Diagnostics::languages();
		if ( null === $ml ) {
			// 1.2 (G0): one index, one line. Unchanged.
			list( $state, $detail ) = Scheduler::status();
			$a                       = Scheduler::active( '' );
			\WP_CLI::log( sprintf( 'status=%s detail=%s generation=%d products=%d', $state, $detail, $a['g'], $a['n'] ) );
			return;
		}
		// Language slots (1.3): the adapter, then one line per language. A pointer that cannot be read is reported, never fatal.
		\WP_CLI::log(
			sprintf(
				'languages=%s adapter=%s registry=%s default=%s unverified=%s',
				implode( ',', array_keys( $ml['slots'] ) ),
				$ml['adapter'],
				$ml['registry'],
				'' !== $ml['default'] ? $ml['default'] : '-',
				$ml['unverified'] ? str_replace( ' ', '_', implode( ',', $ml['unverified'] ) ) : 'none'
			)
		);
		foreach ( $ml['slots'] as $slug => $r ) {
			if ( 'unreadable' === $r['state'] ) {
				\WP_CLI::log( sprintf( 'language=%s state=unreadable status=unreadable detail=%s generation=? products=?', $slug, 'could_not_be_read' ) );
				continue;
			}
			\WP_CLI::log(
				sprintf(
					'language=%s state=%s status=%s detail=%s generation=%d products=%d total=%d pending=%d fails=%d engine=%s serves=%s',
					$slug,
					$r['state'],
					$r['status'],
					$r['detail'],
					$r['g'],
					$r['indexed'],
					$r['total'],
					$r['pending'],
					$r['fails'],
					$r['engine'] ? $r['engine'] : 'none',
					$r['serves'] ? 'yes' : ( '' !== $r['serve_reason'] ? 'no:' . $r['serve_reason'] : 'no' )
				)
			);
		}
	}

	/**
	 * One tick that waits for the lock (opus 7): the scheduled tick (or another command) may hold it. A tick that never got the lock did
	 * nothing, so after the waiting time the command stops with a clear message instead of running its ticks without building anything.
	 */
	private function tick() {
		for ( $i = 0; $i < 3; $i++ ) {
			Scheduler::tick( 60 );
			if ( ! Scheduler::$lockMissed ) {
				return;
			}
		}
		\WP_CLI::error( 'Another NordicSearch process holds the indexing lock (waited 3 minutes): nothing was built. Try again in a moment.' );
	}

	/**
	 * Rebuild the index synchronously (runs the scheduler slices in a loop; for maintenance and tests).
	 *
	 * With language slots (a READY language plugin) the rebuild covers the languages: every language, or one with --lang. It is the manual
	 * way to start over. Without language slots there is one index and --lang is an error.
	 *
	 * ## OPTIONS
	 *
	 * [--lang=<slug>]
	 * : Rebuild only this language (the language plugin's slug), in multi-language mode.
	 *
	 * [--max-ticks=<n>]
	 * : Safety limit on slices. Default 100000 (one index) or 20000 (per run with language slots).
	 */
	public function rebuild( $args, $assoc_args ) {
		$mode = Languages::mode();
		$lang = isset( $assoc_args['lang'] ) ? (string) $assoc_args['lang'] : '';
		if ( 'g0' === $mode ) {
			if ( '' !== $lang ) {
				\WP_CLI::error( 'No language slots are active on this site: --lang does not apply.' );
			}
			$max = isset( $assoc_args['max-ticks'] ) ? (int) $assoc_args['max-ticks'] : 100000;
			Scheduler::requestRebuild( 'cli', true );
			if ( null === Settings::engineLanguage() ) {
				\WP_CLI::error( 'The site language has no search engine (WooCommerce search serves it): nothing to rebuild.' );
			}
			for ( $i = 0; $i < $max; $i++ ) {
				$this->tick();
				$s = Scheduler::sched();
				if ( ! $s['building'] && ! $s['policy']['pending'] ) {
					break;
				}
			}
			$this->status( array(), array() );
			return;
		}
		if ( 'ml' !== $mode ) {
			\WP_CLI::error( 'The language plugin does not answer right now (NOT_READY): nothing was rebuilt. Try again when it does.' );
		}
		$reg   = Languages::adapter()->registry();
		$slugs = $reg->slugs();
		if ( '' !== $lang ) {
			if ( ! in_array( $lang, $slugs, true ) ) {
				\WP_CLI::error( 'Unknown language slot: ' . $lang . ' (available: ' . implode( ', ', $slugs ) . ')' );
			}
			$slugs = array( $lang );
		}
		$targets = array();
		foreach ( $slugs as $slug ) {
			$l = $reg->languages();
			if ( null !== Settings::engineLanguageForLocale( (string) $l[ $slug ]['locale'] ) ) {
				$targets[] = $slug;
			} elseif ( '' !== $lang ) {
				\WP_CLI::error( 'The language ' . $lang . ' has no search engine (WooCommerce search serves it): nothing to rebuild.' );
			}
		}
		$max = isset( $assoc_args['max-ticks'] ) ? (int) $assoc_args['max-ticks'] : 20000;
		foreach ( $targets as $slug ) {
			Scheduler::restartFromScratch( $slug ); // queued; the tick carries it out under the lock and clears failures
		}
		for ( $i = 0; $i < $max; $i++ ) {
			$this->tick();
			$done = true;
			foreach ( $targets as $slug ) {
				$s = Scheduler::sched( $slug );
				if ( $s['building'] || $s['policy']['pending'] || Scheduler::requestRows( $slug ) ) {
					$done = false;
				}
			}
			if ( $done ) {
				break;
			}
		}
		$this->status( array(), array() );
	}
}
