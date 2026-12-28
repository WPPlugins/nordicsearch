<?php
/**
 * NordicSearch frontend: search form, shortcode, template function, block and assets.
 *
 * @package NordicSearch
 */

namespace NordicSearch {

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Frontend {

	const SCRIPT = 'nordicsearch-autocomplete';
	const STYLE  = 'nordicsearch-form';

	/** @var bool */
	private static $inited = false;

	/** @var int */
	private static $counter = 0;

	/** @var bool */
	private static $localized = false;

	/**
	 * Hook everything up. Called on plugins_loaded.
	 */
	public static function init() {
		if ( self::$inited ) {
			return;
		}
		self::$inited = true;

		add_action( 'init', array( __CLASS__, 'register' ) );
		add_shortcode( 'nordicsearch', array( __CLASS__, 'shortcode' ) );
		add_filter( 'render_block_core/search', array( __CLASS__, 'filter_core_search_block' ), 20, 2 );

		if ( self::setting( 'replace_search_forms', false ) ) {
			add_filter( 'get_product_search_form', array( __CLASS__, 'filter_product_form' ), 20 );
			add_filter( 'get_search_form', array( __CLASS__, 'filter_search_form' ), 20 );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
			Themes::register();
		}
	}

	/**
	 * Read a setting with a safe default.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function setting( $key, $default ) {
		static $all = null;
		if ( null === $all ) {
			$all = array();
			if ( class_exists( '\NordicSearch\Settings' ) && method_exists( '\NordicSearch\Settings', 'get' ) ) {
				try {
					$got = \NordicSearch\Settings::get();
					if ( is_array( $got ) ) {
						$all = $got;
					}
				} catch ( \Throwable $e ) {
					$all = array();
				}
			}
		}
		if ( array_key_exists( $key, $all ) ) {
			return $all[ $key ];
		}
		if ( empty( $all ) && class_exists( '\NordicSearch\Settings' ) && method_exists( '\NordicSearch\Settings', 'get' ) ) {
			try {
				$one = \NordicSearch\Settings::get( $key );
				if ( null !== $one && ! is_array( $one ) ) {
					return $one;
				}
			} catch ( \Throwable $e ) {
				// Fall through to default.
			}
		}
		return $default;
	}

	private static function plugin_file() {
		return dirname( __DIR__ ) . '/nordicsearch.php';
	}

	private static function version( $relative ) {
		if ( defined( 'NORDICSEARCH_VERSION' ) ) {
			return NORDICSEARCH_VERSION;
		}
		$file  = dirname( __DIR__ ) . '/' . $relative;
		$mtime = is_readable( $file ) ? filemtime( $file ) : false;
		return $mtime ? (string) $mtime : '1';
	}

	/**
	 * Register assets and the block.
	 */
	public static function register() {
		wp_register_style(
			self::STYLE,
			plugins_url( 'assets/css/nordicsearch.css', self::plugin_file() ),
			array(),
			self::version( 'assets/css/nordicsearch.css' )
		);
		wp_register_script(
			self::SCRIPT,
			plugins_url( 'assets/js/nordicsearch.js', self::plugin_file() ),
			array(),
			self::version( 'assets/js/nordicsearch.js' ),
			true
		);
		wp_register_script(
			'nordicsearch-block-editor',
			plugins_url( 'blocks/search-form/editor.js', self::plugin_file() ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-i18n', 'wp-server-side-render' ),
			self::version( 'blocks/search-form/editor.js' ),
			true
		);
		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'nordicsearch-block-editor', 'nordicsearch' );
		}

		$block_dir = dirname( __DIR__ ) . '/blocks/search-form';
		if ( function_exists( 'register_block_type' ) && file_exists( $block_dir . '/block.json' ) ) {
			register_block_type(
				$block_dir,
				array(
					'render_callback'       => array( __CLASS__, 'render_block' ),
					'editor_script_handles' => array( 'nordicsearch-block-editor' ),
					'style_handles'         => array( self::STYLE ),
				)
			);
		}
	}

	/** REST URL of the search. In a multi-language store it carries the language of the page (?lang=<slug>, D5). */
	private static function restUrl() {
		$url               = rest_url( 'nordicsearch/v1/search' );
		list( $ml, $slug ) = Search::scope();
		if ( ! $ml ) {
			return $url;
		}
		if ( '' === $slug ) {
			// D5.11: hold (the adapter does not answer). The URL carries the language of the page as the adapter names it, so that the REST
			// call is not answered in the default language once the adapter is READY again; without a known language it carries an empty
			// `lang`, which REST refuses (400): nothing is searched in a guessed language.
			$cur = Languages::adapter()->current();
			$slug = ( is_string( $cur ) && preg_match( '/^[a-z0-9_-]{2,10}$/D', $cur ) ) ? $cur : '';
		}
		return add_query_arg( 'lang', $slug, $url );
	}

	/**
	 * Enqueue style and script, with data. Frontend only.
	 */
	public static function enqueue() {
		if ( is_admin() ) {
			return;
		}
		wp_enqueue_style( self::STYLE );
		wp_enqueue_script( self::SCRIPT );

		if ( ! self::$localized ) {
			self::$localized = true;
			$limit           = (int) self::setting( 'suggestions', 8 );
			$limit           = max( 1, min( 20, $limit ? $limit : 8 ) );
			wp_localize_script(
				self::SCRIPT,
				'nordicsearchData',
				array(
					'restUrl'   => esc_url_raw( self::restUrl() ),
					'limit'     => $limit,
					'minChars'  => max( 2, min( 3, (int) self::setting( 'min_chars', 2 ) ) ),
					'showExcerpt' => (bool) self::setting( 'show_excerpt', false ),
					'debounce'  => 180,
					'maxChars'  => 128,
					'colorMode' => in_array( self::setting( 'color_mode', 'auto' ), array( 'auto', 'light', 'dark' ), true ) ? self::setting( 'color_mode', 'auto' ) : 'auto',
					'announceDelay' => 600,
					'showSku'   => (bool) self::setting( 'show_sku', false ),
					'showPrice' => (bool) self::setting( 'show_price', true ),
					'showImage' => (bool) self::setting( 'show_image', true ),
					'attach'    => self::setting( 'replace_search_forms', false ) ? Themes::attachSelectors() : array(),
					'i18n'      => array(
						'noResults'  => __( 'No products found', 'nordicsearch' ),
						/* translators: %d: number of matching products */
						'seeAll'     => __( 'See all results (%d)', 'nordicsearch' ),
						'seeAllPlain' => __( 'See all results', 'nordicsearch' ),
						'outOfStock' => __( 'Out of stock', 'nordicsearch' ),
						'loading'    => __( 'Searching…', 'nordicsearch' ),
						/* translators: %d: number of suggestions */
						'resultsN'   => __( '%d suggestions available. Use up and down arrows to browse.', 'nordicsearch' ),
						'error'      => __( 'Search is temporarily unavailable', 'nordicsearch' ),
						'sku'        => __( 'SKU', 'nordicsearch' ),
						'close'      => __( 'Close', 'nordicsearch' ),
						'categories' => __( 'Categories', 'nordicsearch' ),
						'brands'     => __( 'Brands', 'nordicsearch' ),
						'products'   => __( 'Products', 'nordicsearch' ),
						/* translators: %s: title of the page the search leads to */
						'goTo'       => __( 'Go to: %s', 'nordicsearch' ),
						'overlayLabel' => __( 'Search products', 'nordicsearch' ),
						'overlayHint'  => __( 'Type to open the search', 'nordicsearch' ),
					),
				)
			);
		}
	}

	/**
	 * Build the search form HTML.
	 *
	 * @param array $args placeholder, class, label.
	 * @return string
	 */
	public static function render_form( $args = array() ) {
		ob_start();
		self::output_form( $args );
		return (string) ob_get_clean();
	}

	/**
	 * Print the search form. All values are escaped where they are printed.
	 *
	 * @param array $args placeholder, class, label.
	 * @return void
	 */
	public static function output_form( $args = array() ) {
		$args = wp_parse_args(
			is_array( $args ) ? $args : array(),
			array(
				'placeholder' => '',
				'class'       => '',
				'label'       => '',
				'theme_form'  => false, // true when this form replaces the theme's own search form (see Themes).
			)
		);

		$setting_ph  = (string) self::setting( 'placeholder', '' );
		$placeholder = '' !== (string) $args['placeholder'] ? (string) $args['placeholder'] : ( '' !== $setting_ph ? $setting_ph : __( 'Search products…', 'nordicsearch' ) );
		$accent      = function_exists( 'sanitize_hex_color' ) ? sanitize_hex_color( (string) self::setting( 'accent_color', '' ) ) : '';
		$style       = '';
		if ( $accent ) {
			$style = '--nordicsearch-accent:' . $accent . ';--nordicsearch-accent-fg:' . self::contrast_color( $accent );
		}
		$label       = '' !== (string) $args['label'] ? (string) $args['label'] : __( 'Search products', 'nordicsearch' );
		$classes     = 'nordicsearch-form';
		if ( '' !== (string) $args['class'] ) {
			$classes .= ' ' . implode( ' ', array_map( 'sanitize_html_class', preg_split( '/\s+/', trim( (string) $args['class'] ) ) ) );
		}

		// The theme's own script looks up its search field by class (see Themes), in every form it prints (separate desktop and mobile forms, any order).
		// All forms replaced through the theme's filters get it; the shortcode, the block and nordicsearch_form() do not.
		$input_class = $args['theme_form'] ? Themes::inputClass() : '';
		$input_extra = '' !== $input_class ? ' ' . $input_class : '';

		++self::$counter;
		$id      = 'nordicsearch-' . self::$counter;
		$value   = isset( $_GET['s'] ) && isset( $_GET['post_type'] ) && 'product' === sanitize_key( wp_unslash( $_GET['post_type'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			? sanitize_text_field( wp_unslash( $_GET['s'] ) ) // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			: '';
		$action  = home_url( '/' );
		$hidden  = array();
		// 1.3 (D5): in a multi-language store the form belongs to the language of the page: its URL, and the hidden field of a query string URL format.
		list( $ml, $slug ) = Search::scope();
		if ( $ml ) {
			$t = '' !== $slug ? Languages::adapter()->formTarget( $slug ) : null;
			if ( $t && $t->isKnown() ) {
				$v      = $t->value();
				$action = (string) $v['action'];
				$hidden = (array) $v['hidden'];
			} else {
				// D5.11: no verified target (hold, a failed lookup): never home_url() plus a guessed language. The form is sent to the page it is
				// on (no action attribute: its own URL keeps the language of a directory or domain URL format) with the language as a field.
				$action = '';
				if ( '' !== $slug ) {
					$hidden = array( 'lang' => $slug );
				} else {
					// D5.11.1: hold: the language the adapter names for the page (as in the REST address), else an explicit invalid marker, which Search
					// refuses (nothing is searched in a guessed language).
					$cur    = Languages::adapter()->current();
					$hidden = ( is_string( $cur ) && preg_match( '/^[a-z0-9_-]{2,10}$/D', $cur ) ) ? array( 'lang' => $cur ) : array( 'nslang' => '0' );
				}
			}
		}

		self::enqueue();
		?>
<form role="search" method="get" class="<?php echo esc_attr( $classes ); ?>"<?php if ( '' !== $action ) : ?> action="<?php echo esc_url( $action ); ?>"<?php endif; ?><?php if ( '' !== $style ) : ?> style="<?php echo esc_attr( $style ); ?>"<?php endif; ?> data-nordicsearch>
	<label class="nordicsearch-sr" for="<?php echo esc_attr( $id ); ?>-input"><?php echo esc_html( $label ); ?></label>
	<div class="nordicsearch-field">
		<input type="search" id="<?php echo esc_attr( $id ); ?>-input" class="nordicsearch-input<?php echo esc_attr( $input_extra ); ?>" name="s" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $placeholder ); ?>" maxlength="128" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" />
		<button type="submit" class="nordicsearch-submit"><span class="nordicsearch-sr"><?php esc_html_e( 'Search', 'nordicsearch' ); ?></span><svg aria-hidden="true" focusable="false" viewBox="0 0 24 24" width="20" height="20"><path fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" d="M10.5 18a7.5 7.5 0 1 1 5.3-2.2L21 21"/></svg></button>
		<div class="nordicsearch-dropdown" id="<?php echo esc_attr( $id ); ?>-dropdown" tabindex="0" hidden>
			<ul class="nordicsearch-list" id="<?php echo esc_attr( $id ); ?>-list" role="listbox" aria-label="<?php echo esc_attr( $label ); ?>"></ul>
		</div>
	</div>
	<input type="hidden" name="post_type" value="product" /><?php foreach ( $hidden as $hname => $hvalue ) { echo '<input type="hidden" name="' . esc_attr( (string) $hname ) . '" value="' . esc_attr( (string) $hvalue ) . '" />'; } ?>
	<div class="nordicsearch-sr" role="status" aria-live="polite" data-nordicsearch-status></div>
</form>
		<?php
	}

	/**
	 * Shortcode [nordicsearch placeholder=""].
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'placeholder' => '',
				'class'       => '',
				'label'       => '',
			),
			is_array( $atts ) ? $atts : array(),
			'nordicsearch'
		);
		return self::render_form( $atts );
	}

	/**
	 * Server-side render for the block.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();
		return self::render_form(
			array(
				'placeholder' => isset( $attributes['placeholder'] ) ? (string) $attributes['placeholder'] : '',
			)
		);
	}

	/**
	 * Readable text colour (black or white) on a #rgb/#rrggbb background.
	 *
	 * @param string $hex Colour.
	 * @return string
	 */
	private static function contrast_color( $hex ) {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$lin = array();
		foreach ( array( 0, 2, 4 ) as $i ) {
			$c     = hexdec( substr( $hex, $i, 2 ) ) / 255;
			$lin[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		$l = 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
		return $l > 0.179 ? '#000000' : '#ffffff';
	}

	/**
	 * Replace the core Search block, but only for product search or when the owner opted in.
	 * Blog search is never taken over unintentionally.
	 *
	 * @param string $content Rendered block.
	 * @param array  $block   Parsed block.
	 * @return string
	 */
	public static function filter_core_search_block( $content, $block ) {
		$attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
		$is_product = isset( $attrs['query']['post_type'] ) && 'product' === $attrs['query']['post_type'];
		if ( ! $is_product && isset( $attrs['postType'] ) && 'product' === $attrs['postType'] ) {
			$is_product = true;
		}
		if ( ! $is_product && ! self::setting( 'replace_search_forms', false ) ) {
			return $content;
		}
		return self::render_form(
			array(
				'placeholder' => isset( $attrs['placeholder'] ) ? (string) $attrs['placeholder'] : '',
				'label'       => isset( $attrs['label'] ) ? wp_strip_all_tags( (string) $attrs['label'] ) : '',
				'theme_form'  => true,
			)
		);
	}

	/**
	 * Replace the WooCommerce product search form.
	 *
	 * @return string
	 */
	public static function filter_product_form() {
		return self::render_form( array( 'theme_form' => true ) );
	}

	/**
	 * Replace the WordPress search form (product search only).
	 *
	 * @return string
	 */
	public static function filter_search_form() {
		return self::render_form( array( 'theme_form' => true ) );
	}
}

}

namespace {

if ( ! function_exists( 'nordicsearch_form' ) ) {
	/**
	 * Template function: output or return the NordicSearch form.
	 *
	 * @param array $args placeholder, class, label, echo (bool, default true).
	 * @return string|void
	 */
	function nordicsearch_form( $args = array() ) {
		$args = is_array( $args ) ? $args : array();
		$echo = ! isset( $args['echo'] ) || $args['echo'];
		if ( $echo ) {
			\NordicSearch\Frontend::output_form( $args );
			return;
		}
		return \NordicSearch\Frontend::render_form( $args );
	}
}

}
