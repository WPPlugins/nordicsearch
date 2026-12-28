<?php
/**
 * Plugin settings (option nordicsearch_settings).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Settings {

	const OPTION = 'nordicsearch_settings';

	public static function defaults() {
		return array(
			'language'             => 'auto',
			'replace_search_forms' => false,
			'suggestions'          => 8,
			'show_sku'             => false,
			'show_price'           => true,
			'show_image'           => true,
			'show_excerpt'         => false,
			'suggest_terms'        => true,
			'min_chars'            => 2,
			'placeholder'          => '',
			'accent_color'         => '',
			'color_mode'           => 'auto',
		);
	}

	/**
	 * Upgrade step (runs once when the schema version changes). Before 1.1.0 SKU was on by default and an
	 * unsaved option had no show_sku key: existing stores keep showing SKUs, only new installs start with it off.
	 */
	public static function upgrade() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) { // never saved (false/null) or damaged: start from an empty array
			$stored = array();
		}
		if ( ! array_key_exists( 'show_sku', $stored ) ) { // an explicit false is kept
			$stored['show_sku'] = true;
			update_option( self::OPTION, $stored, false );
		}
	}

	/** @return array Settings merged with defaults and normalised. */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		return self::sanitize( array_merge( self::defaults(), $stored ) );
	}

	/**
	 * Sanitise a settings array (used for the settings form and when reading).
	 *
	 * @param mixed $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$d   = self::defaults();
		$in  = is_array( $in ) ? array_merge( $d, $in ) : $d;
		$out = array();
		$out['language'] = in_array( $in['language'], array( 'auto', 'da', 'de', 'sv', 'nl', 'fr', 'nb', 'es', 'it' ), true ) ? $in['language'] : 'auto';
		foreach ( array( 'replace_search_forms', 'show_sku', 'show_price', 'show_image', 'show_excerpt', 'suggest_terms' ) as $k ) {
			$out[ $k ] = filter_var( $in[ $k ], FILTER_VALIDATE_BOOLEAN );
		}
		$out['suggestions']  = max( 1, min( 20, (int) $in['suggestions'] ) );
		$out['min_chars']    = max( 2, min( 3, (int) $in['min_chars'] ) );
		$out['placeholder']  = sanitize_text_field( (string) $in['placeholder'] );
		$out['color_mode']   = in_array( $in['color_mode'], array( 'auto', 'light', 'dark' ), true ) ? $in['color_mode'] : 'auto';
		$color               = sanitize_hex_color( (string) $in['accent_color'] );
		$out['accent_color'] = $color ? $color : '';
		return $out;
	}

	/**
	 * Engine language for this site: 'da', 'de', 'sv', 'nl', 'fr', 'nb', 'es', 'it' or null (unsupported: WooCommerce keeps the search).
	 *
	 * @return string|null
	 */
	public static function engineLanguage() {
		$s = self::get();
		if ( in_array( $s['language'], array( 'da', 'de', 'sv', 'nl', 'fr', 'nb', 'es', 'it' ), true ) ) {
			return $s['language'];
		}
		return self::engineLanguageForLocale( (string) get_locale() );
	}

	/**
	 * Engine language of a locale (1.3: the locale of a language slot, which is not the site locale), null when unsupported.
	 *
	 * @param string $loc Locale such as da_DK.
	 * @return string|null
	 */
	public static function engineLanguageForLocale( $loc ) {
		$loc = (string) $loc;
		if ( 0 === strpos( $loc, 'da' ) ) {
			return 'da';
		}
		if ( 0 === strpos( $loc, 'de' ) ) {
			return 'de';
		}
		if ( 0 === strpos( $loc, 'sv_' ) || 'sv' === $loc ) { // sv_SE, sv_FI.
			return 'sv';
		}
		if ( 0 === strpos( $loc, 'nl_' ) || 'nl' === $loc ) { // nl_NL, nl_BE, nl_NL_formal.
			return 'nl';
		}
		if ( 0 === strpos( $loc, 'fr_' ) || 'fr' === $loc ) { // fr_FR, fr_BE, fr_CH, fr_CA ...
			return 'fr';
		}
		if ( 0 === strpos( $loc, 'nb' ) || 0 === strpos( $loc, 'nn' ) || 'no' === $loc || 0 === strpos( $loc, 'no_' ) ) { // nb_NO, nn_NO, no.
			return 'nb';
		}
		if ( 0 === strpos( $loc, 'es_' ) || 'es' === $loc ) { // es_ES, es_MX, es_AR, es_CO ...
			return 'es';
		}
		if ( 0 === strpos( $loc, 'it_' ) || 'it' === $loc ) { // it_IT, it_CH ...
			return 'it';
		}
		return null;
	}
}
