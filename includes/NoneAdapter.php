<?php
/**
 * Adapter for sites without a (supported) multilingual plugin: 1.2 behaviour. Also used when WPML is installed,
 * since 1.3 has no WPML adapter. In both cases the registry is ABSENT.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class NoneAdapter extends LangAdapterBase {

	/** @var string Why this adapter was chosen (diagnostics), e.g. none_installed, wpml_installed. */
	private $why;
	/** @var bool True before plugins_loaded: we cannot know yet whether a language plugin exists (NOT_READY). */
	private $pending;

	public function __construct( $why = 'none_installed', $pending = false ) {
		$this->why     = (string) $why;
		$this->pending = (bool) $pending;
	}

	public function id() {
		return 'none';
	}

	public function version() {
		return '';
	}

	public function why() {
		return $this->why;
	}

	/** ABSENT (1.2 behaviour), or NOT_READY while it is too early to know. */
	public function registry() {
		return $this->pending ? LangRegistry::notReady( 'none', $this->why ) : LangRegistry::absent( 'none', $this->why );
	}

	public function current() {
		return null;
	}

	/** There is no language concept without a language plugin: the lookup cannot answer, so it never says NONE. */
	public function postLanguage( $pid ) {
		return LangResult::failed( $this->pending ? 'too_early' : 'no_language_plugin' );
	}

	public function group( $pid ) {
		return LangResult::failed( $this->pending ? 'too_early' : 'no_language_plugin' );
	}

	public function queryArgs( $slug, array $callerArgs = array() ) {
		return $this->pending ? $this->unsatisfiable( $callerArgs ) : $callerArgs;
	}

	public function termName( $termId, $taxonomy, $slug ) {
		if ( $this->pending ) {
			return LangResult::failed( 'too_early' );
		}
		$t = get_term( (int) $termId, (string) $taxonomy );
		return ( $t instanceof \WP_Term ) ? LangResult::known( $t->name ) : LangResult::failed( 'term_not_found' );
	}

	public function permalink( $pid, $slug ) {
		if ( $this->pending ) {
			return LangResult::failed( 'too_early' );
		}
		$u = get_permalink( (int) $pid );
		return is_string( $u ) && '' !== $u ? LangResult::known( $u ) : LangResult::failed( 'no_permalink' );
	}

	public function homeUrl( $slug ) {
		return $this->pending ? LangResult::failed( 'too_early' ) : LangResult::known( home_url( '/' ) );
	}

	public function formTarget( $slug ) {
		if ( $this->pending ) {
			return LangResult::failed( 'too_early' );
		}
		return LangResult::known(
			array(
				'action' => home_url( '/' ),
				'hidden' => array(),
			)
		);
	}

	public function translatesPostType( $postType ) {
		return $this->pending ? null : false;
	}

	public function translatesTaxonomy( $taxonomy ) {
		return $this->pending ? null : false;
	}
}
