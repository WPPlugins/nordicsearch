<?php
/**
 * Plugin Name:       NordicSearch
 * Plugin URI:        https://wordpress.org/plugins/nordicsearch/
 * Description:       Fast, typo-tolerant product search for Danish, German, Swedish, Dutch, French, Norwegian, Spanish and Italian WooCommerce stores. Understands compound words, plurals and misspellings.
 * Version:           1.3.4
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 9.0
 * WC tested up to:   11.3
 * Author:            NordicSearch
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       nordicsearch
 * Domain Path:       /languages
 *
 * @package NordicSearch
 */

defined( 'ABSPATH' ) || exit;

define( 'NORDICSEARCH_VERSION', '1.3.4' );
define( 'NORDICSEARCH_FILE', __FILE__ );
define( 'NORDICSEARCH_DIR', plugin_dir_path( __FILE__ ) );

/** Class map (no Composer): class => file below includes/. */
spl_autoload_register(
	function ( $class ) {
		if ( 0 !== strpos( $class, 'NordicSearch\\' ) ) {
			return;
		}
		$name = substr( $class, strlen( 'NordicSearch\\' ) );
		$map  = array(
			'Index'          => 'engine/Index.php',
			'Text'           => 'engine/Text.php',
			'Fuzz'           => 'engine/Fuzz.php',
			'LanguagePacks'  => 'engine/LanguagePacks.php',
			'Stemmers'       => 'engine/Stemmers.php',
			'PySet'          => 'engine/PySet.php',
			'VocabCache'     => 'DbIndex.php',
			'VocabView'      => 'DbIndex.php',
			'LazyPost'       => 'DbIndex.php',
			'LazyHoved'      => 'DbIndex.php',
			'LazySku'        => 'DbIndex.php',
			'LazyIds'        => 'DbIndex.php',
			'ItemSource'     => 'Builder.php',
			'ArrayItemSource' => 'Builder.php',
			'LangLookupFailed' => 'LangItemSource.php',
			'TickAborted'    => 'Scheduler.php',
			'PointerReadFailed' => 'Scheduler.php',
			'Budget'         => 'Policy.php',
			'ElementorSupport' => 'Elementor.php',
		);
		$file = isset( $map[ $name ] ) ? $map[ $name ] : $name . '.php';
		$path = NORDICSEARCH_DIR . 'includes/' . $file;
		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
);

register_activation_hook( __FILE__, 'nordicsearch_activate' );
register_deactivation_hook( __FILE__, 'nordicsearch_deactivate' );

/** Activation creates tables and schedules the first build. It never indexes synchronously. */
function nordicsearch_activate() {
	NordicSearch\Schema::install();
	if ( ! get_option( NordicSearch\Settings::OPTION ) ) {
		add_option( NordicSearch\Settings::OPTION, NordicSearch\Settings::defaults(), '', false );
	}
	if ( function_exists( 'as_schedule_single_action' ) ) {
		NordicSearch\Scheduler::schedule( 5 );
		NordicSearch\Scheduler::ensureWatchdog();
	}
}

/** Deactivation removes the jobs; WooCommerce search takes over again (our hooks are simply gone). */
function nordicsearch_deactivate() {
	NordicSearch\Scheduler::unscheduleAll();
	NordicSearch\Stats::unschedule();
}

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', 'nordicsearch_boot', 20 );

function nordicsearch_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	NordicSearch\Schema::maybeInstall();
	NordicSearch\Changes::hooks();
	NordicSearch\Scheduler::hooks();
	NordicSearch\Search::hooks();
	NordicSearch\Stats::hooks();
	NordicSearch\Addons::hooks();
	NordicSearch\Rest::hooks();
	NordicSearch\Check::hooks();
	NordicSearch\Migration::hooks();
	NordicSearch\Suggest::hooks();
	NordicSearch\ElementorSupport::hooks();
	NordicSearch\ShopperTexts::init();
	if ( is_admin() ) {
		NordicSearch\Admin::hooks();
	}
	if ( defined( 'WP_CLI' ) && WP_CLI ) {
		\WP_CLI::add_command( 'nordicsearch', 'NordicSearch\\Cli' );
	}
	// Frontend (autocomplete, block, shortcode, search form replacement) is provided separately.
	$frontend = NORDICSEARCH_DIR . 'includes/Frontend.php';
	if ( is_readable( $frontend ) ) {
		require_once $frontend;
		if ( class_exists( 'NordicSearch\\Frontend' ) ) {
			NordicSearch\Frontend::init();
		}
	}
}
