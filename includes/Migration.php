<?php
/**
 * Safe migration from FiboSearch (F2). A bounded adapter with the invariants M1-M8:
 *
 *  M1  No [fibosearch] / [wcas-search-form] shortcode is registered while FiboSearch is active.
 *  M2  The switch needs an explicit click (and a confirmed checkbox).
 *  M3  FiboSearch's options and tables are only ever read.
 *  M4  Only a whitelist of settings is imported (suggestions, price, SKU, image, placeholder, minimum characters, synonyms).
 *  M5  What cannot be moved (widgets, menu items, page builder widgets, theme code, custom CSS) is shown as a limitation.
 *  M6  When FiboSearch is activated again, our shortcode alias is off.
 *  M7  The index must be up to date before the front end is switched.
 *  M9  Settings that are not imported are listed by name in the report ("Not transferred"); nothing is dropped silently.
 *  M10 While FiboSearch is inactive, its shortcodes, blocks, classic widget and menu item show our field (alias), so
 *      nothing is left behind as a dead shortcode, an empty block or a visible placeholder text.
 *  M8  After the switch a self-test fetches the front page and looks for our field; if it cannot be confirmed (cache?)
 *      the result says "not confirmed", never "completed".
 *
 * The previous state is saved as ONE option before the switch; "Switch back" restores exactly that.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Migration {

	const OPTION = 'nordicsearch_migration';
	/** Fibo's options (read only). */
	const FIBO_OPTION = 'dgwt_wcas_settings';

	/**
	 * Whitelist: our setting => array( Fibo key, type ). Nothing else is ever read from FiboSearch.
	 */
	public static function whitelist() {
		return array(
			'suggestions'  => array( 'suggestions_limit', 'int' ),
			'show_price'   => array( 'show_product_price', 'bool' ),
			'show_sku'     => array( 'show_product_sku', 'bool' ),
			'show_image'   => array( 'show_product_image', 'bool' ),
			'placeholder'  => array( 'search_placeholder', 'text' ),
			'min_chars'    => array( 'min_chars', 'int' ),
		);
	}

	public static function hooks() {
		add_action( 'init', array( __CLASS__, 'aliases' ), 5 );
		add_action( 'widgets_init', array( __CLASS__, 'aliasWidget' ) );
		add_action( 'init', array( __CLASS__, 'endTakeover' ), 4 );
		add_action( 'admin_init', array( __CLASS__, 'reconcile' ) );
		add_action( 'admin_post_nordicsearch_migrate', array( __CLASS__, 'handle' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'nordicsearch/v1',
			'/migration/selftest',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( __CLASS__, 'restSelftest' ),
				'permission_callback' => function () {
					return current_user_can( Admin::CAP );
				},
			)
		);
	}

	// ------------------------------------------------------------------ state

	public static function state() {
		$s = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $s ) ? $s : array(),
			array(
				// Explicit states: '' (never migrated), 'switched' (migration completed, not rolled back), 'reverted' (rolled back).
				'status'   => '',
				'takeover' => false,   // The owner's explicit opt-in "Take over existing FiboSearch fields" (no migration).
				'snapshot' => array(), // The one saved previous state.
				'imported' => array(),
				'pending_synonyms' => array(),
				'selftest' => array(),
				'report'   => array(),
			)
		);
	}

	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/** Is FiboSearch installed on disk (active or not)? Read only. */
	public static function fiboInstalled() {
		$def = Competitors::known();
		foreach ( $def['fibosearch'][1] as $prefix ) {
			if ( is_dir( WP_PLUGIN_DIR . '/' . rtrim( $prefix, '/' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The alias mode (M10). Explicit rules, nothing implicit:
	 *  - FiboSearch active: 'off' (M1, M6).
	 *  - status 'switched' (migration completed, not rolled back) or the owner's explicit takeover opt-in: the alias is on.
	 *    'ns' when the index is usable (M7), otherwise 'woo': the saved FiboSearch content shows WooCommerce's standard
	 *    product search form (it works without our index) instead of a dead shortcode or a field that cannot answer.
	 *  - status 'reverted', or never migrated without opt-in: 'off'.
	 *
	 * @return string off|ns|woo
	 */
	public static function aliasMode() {
		if ( Competitors::fiboActive() ) {
			return 'off';
		}
		$s  = self::state();
		$on = 'switched' === $s['status'] || ( 'switched' !== $s['status'] && ! empty( $s['takeover'] ) && self::fiboInstalled() );
		if ( ! $on ) {
			return 'off';
		}
		list( $state ) = Scheduler::status();
		return 'ok' === $state ? 'ns' : 'woo';
	}

	public static function aliasActive() {
		return 'off' !== self::aliasMode();
	}

	/** What the alias shows: our field, or WooCommerce's standard product search form while the index is not usable. */
	public static function aliasRender() {
		if ( 'woo' === self::aliasMode() ) {
			$id = wp_unique_id( 'nordicsearch-fallback-' ); // One id per form: several forms on a page must not share it.
			return '<form role="search" method="get" class="nordicsearch-alias-fallback" action="' . esc_url( home_url( '/' ) ) . '"><label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search products', 'nordicsearch' ) . '</label><input type="search" id="' . esc_attr( $id ) . '" name="s" value="" placeholder="' . esc_attr__( 'Search products…', 'nordicsearch' ) . '" /><input type="hidden" name="post_type" value="product" /><button type="submit">' . esc_html__( 'Search', 'nordicsearch' ) . '</button></form>';
		}
		return Frontend::render_form( array() );
	}

	/** M1/M6/M10: the aliases are registered only when FiboSearch is not active. */
	public static function aliases() {
		if ( ! self::aliasActive() ) {
			return;
		}
		if ( ! shortcode_exists( 'fibosearch' ) ) {
			add_shortcode( 'fibosearch', array( __CLASS__, 'aliasShortcode' ) );
		}
		if ( ! shortcode_exists( 'wcas-search-form' ) ) {
			add_shortcode( 'wcas-search-form', array( __CLASS__, 'aliasShortcode' ) );
		}
		// FiboSearch's blocks are NOT registered (we do not claim the namespace): the render filter also runs for blocks
		// that have no registered type, standalone and nested.
		add_filter( 'render_block_fibosearch/search', array( __CLASS__, 'aliasBlock' ), 50 );
		add_filter( 'render_block_fibosearch/search-nav', array( __CLASS__, 'aliasBlock' ), 50 );
		// FiboSearch's menu item ("FiboSearch bar") is a custom link titled dgwt_wcas_search_box.
		add_filter( 'walker_nav_menu_start_el', array( __CLASS__, 'aliasMenuItem' ), 50, 2 );
		// The same item in a block theme's Navigation block (a core/navigation-link labelled dgwt_wcas_search_box).
		add_filter( 'render_block_core/navigation-link', array( __CLASS__, 'aliasNavLink' ), 50, 2 );
		// The widget stand-in must not be offered for new instances (it only renders existing ones).
		add_filter( 'widget_types_to_hide_from_legacy_widget_block', array( __CLASS__, 'hideAliasWidget' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'hideAliasWidgetCss' ) );
	}

	public static function hideAliasWidget( $types ) {
		$types   = is_array( $types ) ? $types : array();
		$types[] = 'dgwt_wcas_ajax_search';
		return $types;
	}

	/** Hides the stand-in widget from the classic widget list. */
	public static function hideAliasWidgetCss( $hook_suffix = '' ) {
		if ( 'widgets.php' !== $hook_suffix ) {
			return;
		}
		wp_register_style( 'nordicsearch-widgets', false, array(), NORDICSEARCH_VERSION );
		wp_enqueue_style( 'nordicsearch-widgets' );
		wp_add_inline_style( 'nordicsearch-widgets', '#widget-list [id$="_dgwt_wcas_ajax_search-__i__"]{display:none}' );
	}

	/** Exactly FiboSearch's menu item: a custom link titled dgwt_wcas_search_box without a real address. */
	private static function isFiboMenuLink( $title, $type, $url ) {
		$url = trim( (string) $url );
		return 'dgwt_wcas_search_box' === $title && 'custom' === $type && ( '' === $url || '#' === $url );
	}

	/** Navigation block link: decided by the block's attributes, never by the HTML. */
	public static function aliasNavLink( $content, $block = array() ) {
		$a = is_array( $block ) && isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$label = isset( $a['label'] ) && is_string( $a['label'] ) ? $a['label'] : '';
		$type  = isset( $a['type'] ) && is_string( $a['type'] ) ? $a['type'] : ( isset( $a['kind'] ) && is_string( $a['kind'] ) ? $a['kind'] : 'custom' );
		$url   = isset( $a['url'] ) && is_string( $a['url'] ) ? $a['url'] : '';
		if ( self::isFiboMenuLink( $label, $type, $url ) ) {
			return '<li class="wp-block-navigation-item nordicsearch-nav-item">' . self::aliasRender() . '</li>';
		}
		return $content;
	}

	public static function aliasShortcode( $atts = array() ) {
		return self::aliasRender();
	}

	/** FiboSearch's blocks (fibosearch/search, fibosearch/search-nav): replaced as rendered, unregistered. */
	public static function aliasBlock( $content ) {
		return self::aliasRender();
	}

	/** The FiboSearch menu item shows our field instead of the placeholder text. Decided by the menu item, never by the HTML. */
	public static function aliasMenuItem( $output, $item = null ) {
		if ( is_object( $item ) && isset( $item->title, $item->type ) && self::isFiboMenuLink( (string) $item->title, (string) $item->type, isset( $item->url ) ? $item->url : '' ) ) {
			return self::aliasRender();
		}
		return $output;
	}

	/** FiboSearch's classic widget (id base dgwt_wcas_ajax_search) shows our field while FiboSearch is inactive. */
	public static function aliasWidget() {
		if ( self::aliasActive() ) {
			register_widget( 'NordicSearch\AliasWidget' ); // Autoloaded from includes/AliasWidget.php.
		}
	}

	// ------------------------------------------------------------------ read FiboSearch (M3: read only)

	/** FiboSearch's installed plugin file (active or not), or ''. */
	public static function fiboFile() {
		foreach ( Competitors::active() as $k => $c ) {
			if ( 'fibosearch' === $k ) {
				return $c['file'];
			}
		}
		return '';
	}

	/** @return array Fibo's settings (read only), or an empty array. */
	public static function fiboSettings() {
		$o = get_option( self::FIBO_OPTION, array() );
		return is_array( $o ) ? $o : array();
	}

	/**
	 * The whitelist values that exist in FiboSearch's settings, converted to our types.
	 *
	 * @return array our key => value
	 */
	public static function importable() {
		$plan = self::importPlan();
		return $plan['values'];
	}

	/**
	 * The import plan. A damaged value (an array, text where a number is expected) is never imported and never
	 * crashes: our own value stays and the setting is reported as invalid. A number outside our range is clamped by
	 * Settings::sanitize() and reported as adjusted.
	 *
	 * @return array values (our key => value), adjusted (list of ours, key, from, to), invalid (list of ours, key, value)
	 */
	public static function importPlan() {
		$f    = self::fiboSettings();
		$plan = array( 'values' => array(), 'adjusted' => array(), 'invalid' => array() );
		foreach ( self::whitelist() as $ours => $def ) {
			list( $key, $type ) = $def;
			if ( ! array_key_exists( $key, $f ) ) {
				continue;
			}
			$raw = $f[ $key ];
			if ( ! is_scalar( $raw ) ) {
				$plan['invalid'][] = array( 'ours' => $ours, 'key' => $key, 'value' => self::show( $raw ) );
				continue;
			}
			if ( 'bool' === $type ) {
				$t = strtolower( trim( (string) $raw ) );
				if ( in_array( $t, array( 'on', '1', 'yes', 'true' ), true ) ) {
					$v = true;
				} elseif ( in_array( $t, array( 'off', '0', 'no', 'false', '' ), true ) ) {
					$v = false;
				} else {
					$plan['invalid'][] = array( 'ours' => $ours, 'key' => $key, 'value' => self::show( $raw ) );
					continue;
				}
			} elseif ( 'int' === $type ) {
				// A real whole number only: "3.9" and "1e3" are damaged values, not numbers we may guess at.
				if ( ! ( is_int( $raw ) || ( is_string( $raw ) && 1 === preg_match( '/^\s*-?\d{1,9}\s*$/', $raw ) ) ) ) {
					$plan['invalid'][] = array( 'ours' => $ours, 'key' => $key, 'value' => self::show( $raw ) );
					continue;
				}
				$v       = (int) $raw;
				$clamped = Settings::sanitize( array( $ours => $v ) );
				$clamped = $clamped[ $ours ];
				if ( $clamped !== $v ) {
					$plan['adjusted'][] = array( 'ours' => $ours, 'key' => $key, 'from' => $v, 'to' => $clamped );
					$v                  = $clamped;
				}
			} else {
				$v = sanitize_text_field( (string) $raw );
			}
			$plan['values'][ $ours ] = $v;
		}
		return $plan;
	}

	/** A short, safe text form of any value for the report. */
	private static function show( $v ) {
		if ( is_bool( $v ) ) {
			return $v ? 'on' : 'off';
		}
		if ( is_scalar( $v ) ) {
			$s = (string) $v;
		} else {
			$s = (string) wp_json_encode( $v );
		}
		$s = sanitize_text_field( $s );
		return function_exists( 'mb_strimwidth' ) ? mb_strimwidth( $s, 0, 80, '…' ) : substr( $s, 0, 80 );
	}

	/** Most entries kept per list in the stored report; the number left out is always shown. */
	const REPORT_CAP = 300;

	/**
	 * The value of a FiboSearch setting as it may appear in the permanent report: unknown keys (Pro fields, other plugins'
	 * additions) show their name only, and anything that looks like a secret is masked.
	 *
	 * @return string|null null = value not shown.
	 */
	private static function reportValue( $key, $v ) {
		if ( ! array_key_exists( (string) $key, self::fiboDefaults() ) ) {
			return null;
		}
		if ( 1 === preg_match( '/key|token|licen[sc]e|secret|passw|api/i', (string) $key ) ) {
			return '•••';
		}
		return self::show( $v );
	}

	/**
	 * FiboSearch Free defaults (1.34). A value that differs, or a key that is not in this list, counts as "changed" in the
	 * report. Differences between FiboSearch versions may affect which settings are classified as changed.
	 */
	private static function fiboDefaults() {
		return array(
			'min_chars' => 3, 'max_form_width' => 600, 'show_submit_button' => 'off', 'search_submit_text' => 'Search',
			'bg_submit_color' => '', 'text_submit_color' => '', 'search_placeholder' => 'Search for products...',
			'search_style' => 'pirx', 'search_layout' => 'classic', 'mobile_breakpoint' => 992, 'search_icon_color' => '',
			'enable_mobile_overlay' => 'on', 'mobile_overlay_breakpoint' => 992, 'darken_background' => 'off',
			'bg_input_underlay_color' => '', 'bg_input_color' => '', 'text_input_color' => '', 'border_input_color' => '',
			'show_preloader' => 'on', 'preloader_url' => '', 'suggestions_limit' => 7, 'search_no_results_text' => 'No results',
			'show_product_image' => 'on', 'show_product_price' => 'off', 'show_product_desc' => 'off', 'show_product_sku' => 'off',
			'search_see_all_results_text' => 'See all products...', 'show_product_tax_product_cat' => 'on',
			'show_product_tax_product_cat_images' => 'off', 'show_product_tax_product_tag' => 'off', 'show_matching_posts' => 'off',
			'show_matching_pages' => 'off', 'show_details_box' => 'off', 'show_user_history' => 'off', 'sug_bg_color' => '',
			'sug_hover_color' => '', 'sug_text_color' => '', 'sug_highlight_color' => '', 'sug_border_color' => '',
			'search_in_product_content' => 'off', 'search_in_product_excerpt' => 'off', 'search_in_product_sku' => 'off',
			'search_in_product_global_unique_id' => 'off', 'search_in_product_attributes' => 'off',
			'search_in_product_tax_product_cat' => 'off', 'search_in_product_tax_product_tag' => 'off', 'search_in_custom_fields' => '',
			'exclude_out_of_stock' => 'off', 'fuzziness_enabled_demo' => 'off', 'search_synonyms' => '', 'filter_products_mode' => 'exclude',
			'filter_products_rules' => '[]', 'search_engine_build' => '', 'indexer_schedule' => 'off', 'indexer_schedule_interval' => 'weekly',
			'indexer_schedule_start_time' => 3, 'analytics_enabled' => 'off', 'analytics_critical_searches_widget_enabled' => 'off',
		);
	}

	/**
	 * FiboSearch settings that NordicSearch does not take over, by name (M9). Layout and heading fields without a value are
	 * not listed. Synonyms are not listed here: they are kept for Pro (see pending_synonyms).
	 *
	 * @param bool|null $imported Whether the whitelist is imported (when it is not, the whitelist keys are listed too).
	 *                            null = unknown (a switch made by 1.1.0): a whitelist key counts as imported when our current
	 *                            value equals what the import would give.
	 * @return array changed (list of key, value), at_default (int), invalid, adjusted (from importPlan), available (bool)
	 */
	public static function notTransferred( $imported = true ) {
		$f    = self::fiboSettings();
		$def  = self::fiboDefaults();
		$plan = self::importPlan();
		$wl   = array();
		$cur  = Settings::get();
		foreach ( self::whitelist() as $ours => $d ) {
			$wl[ $d[0] ] = $ours;
		}
		$changed = array();
		$same    = 0;
		foreach ( $f as $k => $v ) {
			$k = (string) $k;
			if ( '' === $k || '_head' === substr( $k, -5 ) || ( 'search_synonyms' === $k && is_string( $v ) ) ) {
				continue;
			}
			$in_wl = isset( $wl[ $k ] );
			if ( $in_wl && true === $imported ) {
				continue;
			}
			if ( $in_wl && null === $imported ) {
				$o = $wl[ $k ];
				if ( array_key_exists( $o, $plan['values'] ) && $plan['values'][ $o ] === $cur[ $o ] ) {
					continue;
				}
			}
			$same_as_default = array_key_exists( $k, $def ) && is_scalar( $v ) && (string) $v === (string) $def[ $k ];
			if ( ! $in_wl && ( 'how_to_use' === $k || 'search_form' === $k || 'pro_features' === $k ) ) {
				continue;
			}
			if ( $same_as_default ) {
				++$same;
				continue;
			}
			if ( ! array_key_exists( $k, $def ) && ( '' === $v || array() === $v || null === $v ) ) {
				continue; // An unknown field without a value says nothing.
			}
			$changed[] = array( 'key' => $k, 'value' => self::reportValue( $k, $v ) );
		}
		$omitted = max( 0, count( $changed ) - self::REPORT_CAP );
		return array(
			'omitted'    => $omitted,
			'changed'    => array_slice( $changed, 0, self::REPORT_CAP ),
			'at_default' => $same,
			'invalid'    => $plan['invalid'],
			'adjusted'   => $plan['adjusted'],
			'available'  => array() !== $f,
		);
	}

	/** Synonym lines of FiboSearch Pro (if the option exists), as one-way pairs from => to. */
	public static function fiboSynonyms() {
		$f = self::fiboSettings();
		if ( empty( $f['search_synonyms'] ) || ! is_string( $f['search_synonyms'] ) ) {
			return array();
		}
		$out = array();
		foreach ( preg_split( '/\r\n|\r|\n/', $f['search_synonyms'] ) as $line ) {
			$parts = array_values( array_filter( array_map( 'trim', explode( ',', $line ) ) ) );
			if ( count( $parts ) < 2 ) {
				continue;
			}
			$to = array_shift( $parts );
			foreach ( $parts as $from ) {
				$out[] = array( 'from' => mb_strtolower( $from ), 'to' => mb_strtolower( $to ) );
			}
		}
		return array_slice( $out, 0, 500 );
	}

	/**
	 * What FiboSearch is used for on this site (step 1 of the flow).
	 *
	 * @return array supported (list of array(kind,label,where)), limitations (same shape, plus 'help')
	 */
	public static function scan() {
		global $wpdb;
		$sup = array();
		$lim = array();

		// Shortcodes and blocks in posts, pages and templates.
		$like = array( '%[fibosearch%', '%[wcas-search-form%', '%dgwt-wcas%', '%fibosearch/search%' );
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				"SELECT ID, post_title, post_type, post_content FROM %i WHERE post_status IN ('publish','draft','private','pending','future') AND post_type NOT IN ('revision','attachment','nav_menu_item') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) LIMIT 201",
				$wpdb->posts,
				$like[0],
				$like[1],
				$like[2],
				$like[3]
			)
		);
		$truncated = count( (array) $rows ) > 200; // The scan reads at most 200 pages and posts; the report says so.
		foreach ( array_slice( (array) $rows, 0, 200 ) as $r ) {
			$c     = (string) $r->post_content;
			$title = '' !== $r->post_title ? $r->post_title : '#' . $r->ID;
			if ( false !== stripos( $c, '[fibosearch' ) || false !== stripos( $c, '[wcas-search-form' ) ) {
				$sup[] = array( 'kind' => 'shortcode', 'where' => $title );
			}
			if ( false !== stripos( $c, 'fibosearch/search' ) ) {
				$sup[] = array(
					'kind'  => 'block',
					'where' => $title,
					'note'  => __( 'Supported: the FiboSearch block shows the NordicSearch field. It cannot be edited as a FiboSearch block; replace it with the NordicSearch block when convenient.', 'nordicsearch' ),
				);
			} elseif ( false !== stripos( $c, 'dgwt-wcas' ) && false === stripos( $c, '[fibosearch' ) && false === stripos( $c, '[wcas-search-form' ) ) {
				$lim[] = array(
					'kind'  => 'class',
					'where' => $title,
					'help'  => __( 'Custom HTML uses FiboSearch CSS classes. Replace the field with the NordicSearch block or the [nordicsearch] shortcode.', 'nordicsearch' ),
				);
			}
		}

		// Classic widgets.
		$sidebars = (array) get_option( 'sidebars_widgets', array() );
		foreach ( $sidebars as $sid => $ids ) {
			foreach ( (array) $ids as $wid ) {
				if ( is_string( $wid ) && 0 === strpos( $wid, 'dgwt_wcas' ) ) {
					$sup[] = array(
						'kind'  => 'widget',
						'where' => (string) $sid,
						'note'  => __( 'Supported: the FiboSearch widget keeps its place and shows the NordicSearch field.', 'nordicsearch' ),
					);
				}
			}
		}

		// Menu items.
		// FiboSearch's own menu item is a custom link titled dgwt_wcas_search_box.
		$menu = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type='nav_menu_item' AND post_status='publish' AND post_title='dgwt_wcas_search_box'", $wpdb->posts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) $menu > 0 ) {
			$sup[] = array(
				'kind'  => 'menu',
				'where' => __( 'Navigation menu', 'nordicsearch' ),
				'note'  => __( 'Supported: the FiboSearch bar in the menu shows the NordicSearch field.', 'nordicsearch' ),
			);
		}
		$cm = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE meta_key='_menu_item_classes' AND meta_value LIKE %s", $wpdb->postmeta, '%dgwt-wcas%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( (int) $cm > 0 ) {
			$lim[] = array(
				'kind'  => 'menu',
				'where' => __( 'Navigation menu (CSS class)', 'nordicsearch' ),
				'help'  => __( 'A menu item uses a FiboSearch CSS class. Turn on "Replace the theme search field", or add the [nordicsearch] shortcode to the menu.', 'nordicsearch' ),
			);
		}

		// Page builder widgets (Elementor stores its widgets as JSON).
		$builder = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key IN ('_elementor_data') AND (meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s)", $wpdb->postmeta, '%fibosearch%', '%dgwt_wcas%', '%wcas-search-form%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $builder > 0 ) {
			$lim[] = array(
				'kind'  => 'builder',
				'where' => sprintf(
					/* translators: %d: number of pages */
					__( 'Elementor (%d pages)', 'nordicsearch' ),
					$builder
				),
				'help'  => __( 'FiboSearch widgets in page builders are not replaced. Use the NordicSearch Elementor widget or the shortcode in the same place.', 'nordicsearch' ),
			);
		}

		// Theme files that call FiboSearch.
		$theme_files = self::themeCalls();
		if ( count( $theme_files ) > 20 ) {
			$truncated   = true;
			$theme_files = array_slice( $theme_files, 0, 20 );
		}
		foreach ( $theme_files as $file ) {
			$lim[] = array(
				'kind'  => 'theme',
				'where' => $file,
				'help'  => __( 'The theme calls FiboSearch in PHP (do_shortcode or a FiboSearch function). Change the call to nordicsearch_form() in a child theme.', 'nordicsearch' ),
			);
		}

		// Custom CSS targeting FiboSearch classes.
		$css = function_exists( 'wp_get_custom_css' ) ? (string) wp_get_custom_css() : '';
		if ( false !== stripos( $css, 'dgwt-wcas' ) ) {
			$lim[] = array(
				'kind'  => 'css',
				'where' => __( 'Additional CSS', 'nordicsearch' ),
				'help'  => __( 'Your custom CSS styles FiboSearch classes. The NordicSearch field uses its own classes (.nordicsearch-form) and the theme typography.', 'nordicsearch' ),
			);
		}

		return array(
			'supported'   => $sup,
			'limitations' => $lim,
			'importable'  => self::importable(),
			'synonyms'    => count( self::fiboSynonyms() ),
			'truncated'   => $truncated,
		);
	}

	/** Theme PHP files (active theme and parent) that mention FiboSearch. Read only, bounded. */
	public static function themeCalls() {
		$dirs = array_unique( array( get_stylesheet_directory(), get_template_directory() ) );
		$out  = array();
		foreach ( $dirs as $dir ) {
			$files = glob( rtrim( $dir, '/\\' ) . '/*.php' );
			$files = array_merge( (array) $files, (array) glob( rtrim( $dir, '/\\' ) . '/*/*.php' ) );
			$n     = 0;
			foreach ( $files as $f ) {
				if ( ++$n > 250 || ! is_readable( $f ) || filesize( $f ) > 400000 ) {
					continue;
				}
				$c = (string) file_get_contents( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
				if ( preg_match( '/fibosearch|wcas-search-form|dgwt_wcas|DGWT_WCAS/i', $c ) ) {
					$out[] = basename( $dir ) . '/' . ltrim( str_replace( array( rtrim( $dir, '/\\' ), '\\' ), array( '', '/' ), $f ), '/' );
				}
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 21 );
	}

	// ------------------------------------------------------------------ the switch

	/**
	 * Can we switch? M7: the index must be up to date.
	 *
	 * @return string '' when yes, otherwise a code: index, fibo
	 */
	public static function blocker() {
		if ( ! Competitors::fiboActive() ) {
			return 'fibo';
		}
		if ( self::networkActive( self::fiboFile() ) ) {
			return 'network';
		}
		list( $state ) = Scheduler::status();
		if ( 'ok' !== $state ) {
			return 'index';
		}
		return '';
	}

	/**
	 * Switch: save the previous state, import the whitelist, replace the theme field, set the alias, deactivate FiboSearch.
	 *
	 * @param bool $import Import the whitelisted settings.
	 * @return string|true Error code or true.
	 */
	public static function doSwitch( $import = true ) {
		$b = self::blocker();
		if ( '' !== $b ) {
			return $b;
		}
		$st   = self::state();
		$file = self::fiboFile();
		$prev = get_option( Settings::OPTION, array() );
		$s    = array(
			'status'   => 'switched',
			'snapshot' => array(
				'at'          => time(),
				'fibo_file'   => $file,
				'fibo_active' => true,
				'ns_settings' => is_array( $prev ) ? $prev : array(),
				'ns_had_settings' => false !== get_option( Settings::OPTION, false ),
			),
			'imported' => array(),
			'pending_synonyms' => array(),
			'selftest' => array(),
		);
		self::save( $s ); // The previous state is on record before anything changes.

		$cur = Settings::get();
		if ( $import ) {
			$imp = self::importable();
			foreach ( $imp as $k => $v ) {
				$cur[ $k ] = $v;
			}
			$s['imported'] = $imp;
			$syn           = self::fiboSynonyms();
			if ( $syn ) {
				/**
				 * Pro stores the synonyms (one-way pairs) and returns those it did not take.
				 *
				 * @param array $syn List of array( from, to ).
				 */
				$s['pending_synonyms'] = (array) apply_filters( 'nordicsearch_import_synonyms', $syn );
			}
		}
		$cur['replace_search_forms'] = true;
		update_option( Settings::OPTION, Settings::sanitize( $cur ) );

		// The report stays on record after FiboSearch is gone: what was not moved, by name (M9).
		$scan        = self::scan();
		$s['report'] = array(
			'at'              => time(),
			'imported'        => (bool) $import,
			'not_transferred' => self::notTransferred( (bool) $import ),
			'supported'       => array_slice( $scan['supported'], 0, self::REPORT_CAP ),
			'limitations'     => array_slice( $scan['limitations'], 0, self::REPORT_CAP ),
			'omitted'         => max( 0, count( $scan['supported'] ) - self::REPORT_CAP ) + max( 0, count( $scan['limitations'] ) - self::REPORT_CAP ),
			'scan_truncated'  => ! empty( $scan['truncated'] ),
		);
		self::save( $s );

		if ( ! function_exists( 'deactivate_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		deactivate_plugins( $file, false, false ); // WordPress' own deactivation, for this site only.
		return true;
	}

	/** "Switch back": FiboSearch on again, our settings as before, alias off. */
	public static function doBack() {
		$st = self::state();
		if ( 'switched' !== $st['status'] ) {
			return 'state';
		}
		$snap = $st['snapshot'];
		if ( ! function_exists( 'activate_plugin' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$back_file = self::backFile( $snap );
		if ( '' !== $back_file && ! Competitors::fiboActive() ) {
			$r = activate_plugin( $back_file );
			if ( is_wp_error( $r ) ) {
				return 'activate';
			}
		}
		self::restoreOurState( $snap );
		$st['status']           = 'reverted';
		$st['takeover']         = false;
		$st['pending_synonyms'] = array();
		self::save( $st );
		return true;
	}

	/** Put our own options back exactly as they were before the switch. */
	private static function restoreOurState( array $snap ) {
		// Exactly as it was: no normalisation by the settings sanitizer.
		remove_all_filters( 'sanitize_option_' . Settings::OPTION );
		if ( ! empty( $snap['ns_had_settings'] ) ) {
			update_option( Settings::OPTION, $snap['ns_settings'] );
		} else {
			delete_option( Settings::OPTION );
		}
	}

	/** FiboSearch was activated again by hand: our side goes back too, so there is only one search field (M6). */
	public static function reconcile() {
		$st = self::state();
		if ( 'switched' === $st['status'] && Competitors::fiboActive() ) {
			self::restoreOurState( $st['snapshot'] );
			$st['status']   = 'reverted';
			$st['takeover'] = false;
			self::save( $st );
		} elseif ( ! empty( $st['takeover'] ) && Competitors::fiboActive() ) {
			$st['takeover'] = false; // FiboSearch is back: the opt-in ends with it.
			self::save( $st );
		}
	}

	/** FiboSearch is active again: the opt-in ends, so it cannot come back unasked if FiboSearch is deactivated later. */
	public static function endTakeover() {
		$st = self::state();
		if ( ! empty( $st['takeover'] ) && Competitors::fiboActive() ) {
			$st['takeover'] = false;
			self::save( $st );
		}
	}

	/**
	 * The explicit opt-in "Take over existing FiboSearch fields" (no migration: FiboSearch stays as it is, deactivated by
	 * the owner). It needs FiboSearch installed but inactive and, like the switch, an up-to-date index (M7).
	 *
	 * @param bool $on Turn on or off.
	 * @return string|true Error code (fibo|index) or true.
	 */
	public static function setTakeover( $on ) {
		$st = self::state();
		if ( $on ) {
			if ( Competitors::fiboActive() || ! self::fiboInstalled() || 'switched' === $st['status'] ) {
				return 'fibo';
			}
			list( $state ) = Scheduler::status();
			if ( 'ok' !== $state ) {
				return 'index';
			}
		}
		$st['takeover'] = (bool) $on;
		self::save( $st );
		return true;
	}

	// ------------------------------------------------------------------ self-test (M8)

	/**
	 * Record the result of the self-test: did the front page (as a visitor sees it) contain our field?
	 *
	 * @param string $html    Front page HTML.
	 * @param int    $code    HTTP status.
	 * @return array result
	 */
	public static function recordSelftest( $html, $code = 200 ) {
		$st    = self::state();
		$found = 200 === (int) $code && false !== strpos( (string) $html, 'data-nordicsearch' );
		// A page that still shows FiboSearch's markup is a stale cache: not confirmed.
		$stale = false !== strpos( (string) $html, 'dgwt-wcas' );
		$st['selftest'] = array(
			'ok'   => $found && ! $stale,
			'at'   => time(),
			'code' => (int) $code,
		);
		self::save( $st );
		return $st['selftest'];
	}

	public static function restSelftest( \WP_REST_Request $req ) {
		$found = (bool) $req->get_param( 'found' );
		$stale = (bool) $req->get_param( 'stale' );
		$code  = (int) $req->get_param( 'code' );
		// The browser reports what a visitor gets: our field somewhere, and no leftover FiboSearch markup.
		$st             = self::state();
		$st['selftest'] = array(
			'ok'   => $found && ! $stale && 200 === $code,
			'at'   => time(),
			'code' => $code,
		);
		self::save( $st );
		return new \WP_REST_Response( $st['selftest'] );
	}

	// ------------------------------------------------------------------ admin UI

	public static function scriptData() {
		return array(
			'migration' => array(
				'selftest' => esc_url_raw( rest_url( 'nordicsearch/v1/migration/selftest' ) ),
				'urls'     => self::selftestUrls(),
				'run'      => isset( $_GET['ns_selftest'] ), // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				'i18n'     => array(
					'ok'     => __( 'Confirmed: the NordicSearch field is on your front page.', 'nordicsearch' ),
					'failed' => __( 'Not confirmed (cache?). The NordicSearch field was not found on the front page a visitor gets. Clear your page cache and run the self-test again.', 'nordicsearch' ),
					'run'    => __( 'Checking your front page…', 'nordicsearch' ),
				),
			),
		);
	}

	/** Pages the self-test fetches as a visitor: the front page and up to 3 pages that used a FiboSearch shortcode. */
	public static function selftestUrls() {
		$urls = array( home_url( '/' ) );
		global $wpdb;
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_status='publish' AND post_type IN ('page','post') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT 3", $wpdb->posts, '%[fibosearch%', '%[wcas-search-form%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( (array) $ids as $id ) {
			$urls[] = get_permalink( (int) $id );
		}
		return array_values( array_unique( array_filter( array_map( 'esc_url_raw', $urls ) ) ) );
	}

	/**
	 * May the current user run the migration? It switches plugins on and off, so shop manager rights are not enough:
	 * activating and deactivating FiboSearch needs the plugin capabilities.
	 *
	 * @param string $op switch|back|selftest
	 * @return string '' when allowed, otherwise perm|network
	 */
	public static function authorize( $op ) {
		if ( ! current_user_can( Admin::CAP ) ) {
			return 'perm';
		}
		if ( 'switch' === $op ) {
			// Deactivating FiboSearch: the capability for that operation on that plugin file.
			$file = self::fiboFile();
			if ( '' !== $file ) {
				if ( ! current_user_can( 'deactivate_plugin', $file ) ) {
					return 'perm';
				}
				if ( self::networkActive( $file ) ) {
					return 'network';
				}
			}
			return '';
		}
		if ( 'back' === $op ) {
			// Activating the FiboSearch file that was recorded at the switch (only needed if it is not active already).
			$st   = self::state();
			$file = isset( $st['snapshot'] ) && is_array( $st['snapshot'] ) ? self::backFile( $st['snapshot'] ) : '';
			if ( '' !== $file && ! Competitors::fiboActive() && ! current_user_can( 'activate_plugin', $file ) ) {
				return 'perm';
			}
			return '';
		}
		return '';
	}

	/**
	 * The plugin file to activate when switching back: the one recorded at the switch, normalised with plugin_basename and only if
	 * it is a FiboSearch file that is installed. '' when there is nothing safe to activate.
	 *
	 * @param array $snap Snapshot saved by doSwitch.
	 * @return string Plugin basename or ''.
	 */
	private static function backFile( array $snap ) {
		if ( empty( $snap['fibo_file'] ) || ! is_string( $snap['fibo_file'] ) ) {
			return '';
		}
		$file = plugin_basename( $snap['fibo_file'] );
		if ( '' === $file || 0 !== validate_file( $file ) || '.php' !== substr( $file, -4 ) ) {
			return '';
		}
		$known = false;
		foreach ( Competitors::known()['fibosearch'][1] as $prefix ) {
			if ( 0 === strpos( $file, $prefix ) ) {
				$known = true;
				break;
			}
		}
		if ( ! $known || ! is_readable( WP_PLUGIN_DIR . '/' . $file ) ) {
			return '';
		}
		return $file;
	}

	/** Is the plugin active for the whole network (multisite)? Then a single site must not deactivate it. */
	/** @var bool|null Tests only: force the answer of networkActive(). */
	public static $forceNetwork = null;

	public static function networkActive( $file ) {
		if ( null !== self::$forceNetwork ) {
			return (bool) self::$forceNetwork;
		}
		if ( ! is_multisite() ) {
			return false;
		}
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return is_plugin_active_for_network( $file );
	}

	public static function handle() {
		if ( ! current_user_can( Admin::CAP ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'nordicsearch_migrate' );
		$op0  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$auth = self::authorize( $op0 );
		if ( 'perm' === $auth ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'nordicsearch' ), '', array( 'response' => 403 ) );
		}
		if ( 'network' === $auth ) {
			wp_safe_redirect( add_query_arg( array( 'page' => Admin::SLUG, 'ns_msg' => 'mig_network' ), admin_url( 'admin.php' ) ) . '#nordicsearch-migration' );
			exit;
		}
		$op   = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$msg  = '';
		$args = array( 'page' => Admin::SLUG );
		if ( 'switch' === $op ) {
			// M2: an explicit confirmation is required.
			if ( empty( $_POST['confirm'] ) ) {
				$msg = 'mig_confirm';
			} else {
				$r = self::doSwitch( ! empty( $_POST['import'] ) );
				if ( true === $r ) {
					$msg                 = 'mig_switched';
					$args['ns_selftest'] = 1;
				} else {
					$msg = 'index' === $r ? 'mig_index' : 'mig_failed';
				}
			}
		} elseif ( 'back' === $op ) {
			$msg = true === self::doBack() ? 'mig_back' : 'mig_failed';
		} elseif ( 'selftest' === $op ) {
			$args['ns_selftest'] = 1;
			$msg                 = 'mig_test';
		} elseif ( 'takeover' === $op ) {
			if ( empty( $_POST['confirm'] ) ) {
				$msg = 'mig_confirm';
			} else {
				$r   = self::setTakeover( true );
				$msg = true === $r ? 'mig_takeover' : ( 'index' === $r ? 'mig_index' : 'mig_failed' );
			}
		} elseif ( 'untakeover' === $op ) {
			self::setTakeover( false );
			$msg = 'mig_untakeover';
		}
		$args['ns_msg'] = $msg;
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) . '#nordicsearch-migration' );
		exit;
	}

	private static function form( $op, $label, $type = 'secondary', $extra = '' ) {
		echo '<form class="nsa-s13" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="nordicsearch_migrate"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		wp_nonce_field( 'nordicsearch_migrate' );
		echo wp_kses(
			$extra,
			array(
				'label' => array(),
				'input' => array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true ),
				'p'     => array(),
			)
		);
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	private static function kindLabel( $k ) {
		$map = array(
			'shortcode' => __( 'Shortcode', 'nordicsearch' ),
			'block'     => __( 'Block', 'nordicsearch' ),
			'widget'    => __( 'Widget', 'nordicsearch' ),
			'menu'      => __( 'Menu', 'nordicsearch' ),
			'builder'   => __( 'Page builder', 'nordicsearch' ),
			'theme'     => __( 'Theme code', 'nordicsearch' ),
			'css'       => __( 'Custom CSS', 'nordicsearch' ),
			'class'     => __( 'Custom HTML', 'nordicsearch' ),
		);
		return isset( $map[ $k ] ) ? $map[ $k ] : $k;
	}

	/**
	 * The "Not transferred" section: FiboSearch settings that NordicSearch does not take over, by name (M9).
	 *
	 * @param array $nt Result of notTransferred().
	 */
	private static function renderNotTransferred( array $nt ) {
		echo '<h3 id="nordicsearch-not-transferred">' . esc_html__( 'Not transferred', 'nordicsearch' ) . '</h3>';
		$changed = isset( $nt['changed'] ) ? (array) $nt['changed'] : array();
		$invalid = isset( $nt['invalid'] ) ? (array) $nt['invalid'] : array();
		$adjust  = isset( $nt['adjusted'] ) ? (array) $nt['adjusted'] : array();
		if ( ! $changed && ! $invalid && ! $adjust ) {
			if ( isset( $nt['available'] ) && ! $nt['available'] ) {
				echo '<p>' . esc_html__( 'FiboSearch settings are not available (FiboSearch was never configured, or its settings were removed), so no list can be shown.', 'nordicsearch' ) . '</p>';
			} else {
				echo '<p>' . esc_html__( 'No changed FiboSearch settings are left behind.', 'nordicsearch' ) . '</p>';
			}
			return;
		}
		echo '<p>' . esc_html__( 'These FiboSearch settings have no equivalent in NordicSearch Free. They are listed here so that nothing disappears unnoticed. FiboSearch keeps them (it is deactivated, not deleted).', 'nordicsearch' ) . '</p>';
		echo '<ul class="nsa-s14">';
		foreach ( $changed as $r ) {
			echo '<li><code>' . esc_html( (string) $r['key'] ) . '</code>' . ( isset( $r['value'] ) && null !== $r['value'] ? ': <code>' . esc_html( (string) $r['value'] ) . '</code>' : ' ' . esc_html__( '(unknown setting, value not shown)', 'nordicsearch' ) ) . '</li>';
		}
		foreach ( $invalid as $r ) {
			echo '<li><code>' . esc_html( (string) $r['key'] ) . '</code>: <code>' . esc_html( (string) $r['value'] ) . '</code> ' . esc_html__( '(damaged value, not imported; the NordicSearch value is kept)', 'nordicsearch' ) . '</li>';
		}
		foreach ( $adjust as $r ) {
			echo '<li><code>' . esc_html( (string) $r['key'] ) . '</code>: ' . esc_html( sprintf( /* translators: 1: FiboSearch value, 2: imported value */ __( '%1$s is outside what NordicSearch allows; %2$s was imported', 'nordicsearch' ), (string) $r['from'], (string) $r['to'] ) ) . '</li>';
		}
		echo '</ul>';
		if ( ! empty( $nt['omitted'] ) ) {
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %d: number of settings */
					__( '%d more changed settings are not listed here (the list is capped). FiboSearch still has them.', 'nordicsearch' ),
					(int) $nt['omitted']
				)
			) . '</strong></p>';
		}
		echo '<p><em>' . esc_html__( '"Changed" is judged against FiboSearch Free\'s built-in default values (version 1.34), which are fixed in NordicSearch. Differences between FiboSearch versions may affect which settings are classified as changed. Values of unknown settings are not shown, and anything that looks like a key or a licence is hidden.', 'nordicsearch' ) . '</em></p>';
		if ( ! empty( $nt['at_default'] ) ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of settings */
					__( '%d further FiboSearch settings are at their defaults and have no equivalent either.', 'nordicsearch' ),
					(int) $nt['at_default']
				)
			) . '</p>';
		}
	}

	/** The migration section on the admin page. Shown while FiboSearch is active or after a switch. */
	public static function render() {
		$st = self::state();
		if ( ! Competitors::fiboActive() && '' === $st['status'] && ! self::fiboInstalled() ) {
			return;
		}
		// Only for users who may activate and deactivate plugins.
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<h2 id="nordicsearch-migration">' . esc_html__( 'Switch from FiboSearch', 'nordicsearch' ) . '</h2>';

		if ( 'switched' === $st['status'] ) {
			echo '<div class="notice notice-info inline"><p><strong>' . esc_html__( 'NordicSearch is switched on in place of FiboSearch.', 'nordicsearch' ) . '</strong> ' . esc_html__( 'FiboSearch is deactivated, not deleted. Its settings and data are untouched.', 'nordicsearch' ) . '</p></div>';
			echo '<p id="nordicsearch-selftest-out" aria-live="polite">';
			$t = $st['selftest'];
			if ( $t && ! empty( $t['ok'] ) ) {
				echo esc_html__( 'Confirmed: the NordicSearch field is on your front page.', 'nordicsearch' );
			} elseif ( $t ) {
				echo esc_html__( 'Not confirmed (cache?). The NordicSearch field was not found on the front page a visitor gets. Clear your page cache and run the self-test again.', 'nordicsearch' );
			} else {
				echo esc_html__( 'Not yet checked.', 'nordicsearch' );
			}
			echo '</p>';
			self::form( 'selftest', __( 'Run self-test', 'nordicsearch' ) );
			// Switched with an older version: no stored report, so read it from FiboSearch's settings, which are still there.
			self::renderNotTransferred( ! empty( $st['report']['not_transferred'] ) ? (array) $st['report']['not_transferred'] : self::notTransferred( null ) );
			if ( ! empty( $st['report']['limitations'] ) ) {
				echo '<h3>' . esc_html__( 'Not moved (limitations)', 'nordicsearch' ) . '</h3><ul class="nsa-s14">';
				foreach ( (array) $st['report']['limitations'] as $r ) {
					echo '<li>' . esc_html( self::kindLabel( isset( $r['kind'] ) ? $r['kind'] : '' ) ) . ' (' . esc_html( isset( $r['where'] ) ? (string) $r['where'] : '' ) . '): ' . esc_html( isset( $r['help'] ) ? (string) $r['help'] : '' ) . '</li>';
				}
				echo '</ul>';
			}
			if ( ! empty( $st['report']['omitted'] ) ) {
				echo '<p><strong>' . esc_html( sprintf( /* translators: %d: number of entries */ __( '%d more entries are not listed (the list is capped).', 'nordicsearch' ), (int) $st['report']['omitted'] ) ) . '</strong></p>';
			}
			if ( ! empty( $st['report']['scan_truncated'] ) ) {
				echo '<p><strong>' . esc_html__( 'The scan stopped at its limits (200 pages and posts, 20 theme files); more places may use FiboSearch.', 'nordicsearch' ) . '</strong></p>';
			}
			if ( $st['pending_synonyms'] ) {
				echo '<p>' . esc_html(
					sprintf(
						/* translators: %d: number of synonyms */
						__( '%d FiboSearch synonyms are ready for NordicSearch Pro. They are kept and not lost.', 'nordicsearch' ),
						count( $st['pending_synonyms'] )
					)
				) . '</p>';
			}
			self::form( 'back', __( 'Switch back to FiboSearch', 'nordicsearch' ) );
			return;
		}

		if ( 'reverted' === $st['status'] ) {
			echo '<div class="notice notice-success inline"><p>' . esc_html__( 'Switched back: FiboSearch is active again and NordicSearch settings are as they were before the switch.', 'nordicsearch' ) . '</p></div>';
		}
		if ( ! Competitors::fiboActive() ) {
			// FiboSearch is installed but inactive and was not switched by us: an explicit opt-in is the only way its
			// fields are taken over (nothing happens on its own).
			if ( self::fiboInstalled() ) {
				echo '<h3>' . esc_html__( 'Take over existing FiboSearch fields', 'nordicsearch' ) . '</h3>';
				if ( ! empty( $st['takeover'] ) ) {
					echo '<div class="notice notice-info inline"><p>' . esc_html__( 'NordicSearch shows its field where FiboSearch shortcodes, blocks, widgets and menu items were placed. FiboSearch itself is untouched.', 'nordicsearch' ) . '</p></div>';
					self::form( 'untakeover', __( 'Stop taking over', 'nordicsearch' ) );
				} else {
					echo '<p>' . esc_html__( 'FiboSearch is installed but inactive. Its shortcodes, blocks, widgets and menu items are not shown now. You can let NordicSearch show its own field in their place. FiboSearch settings are not imported and nothing is deleted.', 'nordicsearch' ) . '</p>';
					list( $ix ) = Scheduler::status();
					if ( 'ok' !== $ix ) {
						echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The index must be up to date first. Wait until the status above says "Up to date".', 'nordicsearch' ) . '</p></div>';
					} else {
						self::form( 'takeover', __( 'Take over FiboSearch fields', 'nordicsearch' ), 'secondary', '<p><label><input type="checkbox" name="confirm" value="1"> ' . esc_html__( 'I want NordicSearch to show its field where FiboSearch fields were placed.', 'nordicsearch' ) . '</label></p>' );
					}
				}
			}
			return;
		}
		$scan = self::scan();
		echo '<p>' . esc_html__( 'Nothing changes until you click "Switch". FiboSearch is deactivated, not deleted, and you can switch back at any time.', 'nordicsearch' ) . '</p>';

		echo '<h3>' . esc_html__( 'What FiboSearch is used for on this site', 'nordicsearch' ) . '</h3>';
		echo '<table class="widefat striped nsa-s10"><thead><tr><th>' . esc_html__( 'Type', 'nordicsearch' ) . '</th><th>' . esc_html__( 'Where', 'nordicsearch' ) . '</th><th>' . esc_html__( 'What happens', 'nordicsearch' ) . '</th></tr></thead><tbody>';
		echo '<tr><td>' . esc_html__( 'Theme search field', 'nordicsearch' ) . '</td><td>' . esc_html( wp_get_theme()->get( 'Name' ) ) . '</td><td>' . esc_html__( 'Replaced by NordicSearch (the setting "Replace the theme search field" is turned on).', 'nordicsearch' ) . '</td></tr>';
		foreach ( $scan['supported'] as $r ) {
			echo '<tr><td>' . esc_html( self::kindLabel( $r['kind'] ) ) . '</td><td>' . esc_html( $r['where'] ) . '</td><td>' . esc_html( isset( $r['note'] ) ? $r['note'] : __( 'Supported: [fibosearch] and [wcas-search-form] show the NordicSearch field.', 'nordicsearch' ) ) . '</td></tr>';
		}
		foreach ( $scan['limitations'] as $r ) {
			echo '<tr class="ns-limit"><td>' . esc_html( self::kindLabel( $r['kind'] ) ) . '</td><td>' . esc_html( $r['where'] ) . '</td><td><strong>' . esc_html__( 'Limitation:', 'nordicsearch' ) . '</strong> ' . esc_html( $r['help'] ) . '</td></tr>';
		}
		echo '</tbody></table>';

		echo '<h3>' . esc_html__( 'Settings that are imported', 'nordicsearch' ) . '</h3>';
		if ( $scan['importable'] ) {
			echo '<ul class="nsa-s14">';
			foreach ( $scan['importable'] as $k => $v ) {
				echo '<li>' . esc_html( $k ) . ': <code>' . esc_html( is_bool( $v ) ? ( $v ? 'on' : 'off' ) : (string) $v ) . '</code></li>';
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No settings found to import.', 'nordicsearch' ) . '</p>';
		}
		self::renderNotTransferred( self::notTransferred( true ) );
		if ( $scan['synonyms'] ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of synonyms */
					defined( 'NORDICSEARCH_PRO_VERSION' ) ? __( '%d synonyms are imported into NordicSearch Pro.', 'nordicsearch' ) : __( '%d synonyms are ready for NordicSearch Pro. They are kept and not lost.', 'nordicsearch' ),
					$scan['synonyms']
				)
			) . '</p>';
		}

		echo '<h3>' . esc_html__( 'Preview of the NordicSearch field', 'nordicsearch' ) . '</h3>';
		echo '<div class="nsa-s15">';
		Frontend::output_form( array( 'class' => 'nordicsearch-preview' ) );
		echo '</div>';

		$b = self::blocker();
		if ( 'network' === $b ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'FiboSearch is network-activated. It cannot be switched off from a single site; ask the network administrator.', 'nordicsearch' ) . '</p></div>';
			return;
		}
		if ( 'index' === $b ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The index must be up to date before you switch. Wait until the status above says "Up to date".', 'nordicsearch' ) . '</p></div>';
			return;
		}
		self::form(
			'switch',
			__( 'Switch to NordicSearch', 'nordicsearch' ),
			'primary',
			'<p><label><input type="checkbox" name="import" value="1" checked> ' . esc_html__( 'Import the settings listed above', 'nordicsearch' ) . '</label></p>'
			. '<p><label><input type="checkbox" name="confirm" value="1"> ' . esc_html__( 'I understand that FiboSearch is deactivated and that the limitations above are not moved.', 'nordicsearch' ) . '</label></p>'
		);
	}
}
