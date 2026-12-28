<?php
/**
 * Theme integrations (F3): replace the header search field of known themes when "Replace the theme search field" is on.
 *
 * The theme's own filter is used where there is one. Otherwise the generic filters get_product_search_form,
 * get_search_form and render_block (see Frontend) take care of it. Themes that print their search form in a template
 * without any filter get the NordicSearch autocomplete attached to their existing field (no markup is replaced).
 *
 * `verified` says whether the integration was tested against the real theme.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Themes {

	/**
	 * Known themes by template (parent theme) slug.
	 *
	 * @return array slug => array( name, filters (hook => priority), attach (CSS selectors of the theme's search forms), verified )
	 */
	public static function known() {
		return array(
			'astra'           => array(
				'name'     => 'Astra',
				'filters'  => array( 'astra_get_search_form' ),
				'attach'   => array(),
				'verified' => true,
			),
			'hello-elementor' => array(
				'name'     => 'Hello Elementor',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => true,
			),
			'storefront'      => array(
				'name'     => 'Storefront',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => true,
			),
			'kadence'         => array(
				'name'     => 'Kadence',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => true,
			),
			'blocksy'         => array(
				'name'     => 'Blocksy',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => true,
			),
			'generatepress'   => array(
				'name'     => 'GeneratePress',
				'filters'  => array(),
				'attach'   => array( 'form.navigation-search' ), // Its menu search prints its own form (no filter).
				'verified' => true,
			),
			'oceanwp'         => array(
				'name'     => 'OceanWP',
				'filters'  => array(),
				'attach'   => array( 'form.mobile-searchform' ), // The mobile menu search prints its own form (no filter).
				'input_class' => 'field', // Its drop-down script focuses `input.field` in the form and throws when it is missing.
				'verified' => true,
			),
			'neve'            => array(
				'name'     => 'Neve',
				'filters'  => array(),
				'attach'   => array(),
				'input_class' => 'search-field', // Its search focus trap focuses `.search-field` and throws when it is missing.
				'verified' => true,
			),
			'botiga'          => array(
				'name'     => 'Botiga',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => false,
			),
			'twentytwentyfive' => array(
				'name'     => 'Twenty Twenty-Five',
				'filters'  => array(),
				'attach'   => array(),
				'verified' => false,
			),
			'divi'            => array(
				'name'     => 'Divi',
				'filters'  => array(),
				'attach'   => array(), // Not attached until verified (was '#et_top_search form.et-search-form', 'form.et-search-form').
				'verified' => false,
			),
			'woodmart'        => array(
				'name'     => 'WoodMart',
				'filters'  => array(),
				'attach'   => array(), // Not attached until verified: it has its own AJAX dropdown (was '.wd-search-form form.searchform', 'form.woodmart-ajax-search').
				'verified' => false,
			),
			'flatsome'        => array(
				'name'     => 'Flatsome',
				'filters'  => array(),
				'attach'   => array( '.header-search-form form.searchform', '.search-form form.searchform' ),
				'verified' => false,
			),
		);
	}

	/** The profile of the active theme (child themes use their parent's template slug), or null. */
	public static function current() {
		$slug  = (string) get_template();
		$known = self::known();
		return isset( $known[ $slug ] ) ? array_merge( array( 'slug' => $slug ), $known[ $slug ] ) : null;
	}

	/** Called when "Replace the theme search field" is on. */
	public static function register() {
		add_filter( 'render_block_woocommerce/product-search', array( __CLASS__, 'productSearchBlock' ), 20 );
		$p = self::current();
		if ( ! $p ) {
			return;
		}
		foreach ( $p['filters'] as $hook ) {
			add_filter( $hook, array( __CLASS__, 'themeForm' ), 20 );
		}
	}

	/** A theme's own search-form filter: ours replaces the form, once. */
	public static function themeForm( $form ) {
		if ( is_string( $form ) && false !== strpos( $form, 'data-nordicsearch' ) ) {
			return $form;
		}
		return Frontend::render_form( array( 'theme_form' => true ) );
	}

	/** The WooCommerce Product Search block. */
	public static function productSearchBlock( $content ) {
		return Frontend::render_form( array( 'theme_form' => true ) );
	}

	/** Extra CSS class for our search input, when the theme's own script looks for its field by class. */
	public static function inputClass() {
		$p = self::current();
		return $p && ! empty( $p['input_class'] ) ? sanitize_html_class( $p['input_class'] ) : '';
	}

	/** CSS selectors for the front end script (themes without a filter). */
	public static function attachSelectors() {
		$p = self::current();
		return $p ? array_values( $p['attach'] ) : array();
	}
}
