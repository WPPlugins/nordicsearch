<?php
/**
 * Elementor integration: the "NordicSearch" widget. Loaded only when Elementor is active (the hook never fires otherwise).
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class ElementorSupport {

	public static function hooks() {
		add_action( 'elementor/widgets/register', array( __CLASS__, 'register' ) );
		add_action( 'elementor/frontend/after_enqueue_scripts', array( __CLASS__, 'scripts' ) );
	}

	/** @param object $manager Elementor widgets manager. */
	public static function register( $manager ) {
		if ( ! class_exists( '\Elementor\Widget_Base' ) || ! is_object( $manager ) ) {
			return;
		}
		require_once NORDICSEARCH_DIR . 'includes/ElementorWidget.php';
		$manager->register( new ElementorWidget() );
	}

	/** Start the field when Elementor draws the widget (editor preview and live). */
	public static function scripts() {
		Frontend::enqueue();
		wp_add_inline_script(
			Frontend::SCRIPT,
			'window.addEventListener("elementor/frontend/init",function(){if(window.elementorFrontend&&elementorFrontend.hooks){elementorFrontend.hooks.addAction("frontend/element_ready/nordicsearch.default",function(el){var n=el&&el[0]?el[0]:el;if(window.NordicSearch&&n){window.NordicSearch.init(n);}});}});'
		);
	}
}
