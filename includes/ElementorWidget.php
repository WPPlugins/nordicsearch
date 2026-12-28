<?php
/**
 * The Elementor widget class. Only loaded from ElementorSupport::register(), when Elementor's base class exists.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

class ElementorWidget extends \Elementor\Widget_Base {

	public function get_name() {
		return 'nordicsearch';
	}

	public function get_title() {
		return __( 'NordicSearch', 'nordicsearch' );
	}

	public function get_icon() {
		return 'eicon-search';
	}

	public function get_categories() {
		return array( 'general' );
	}

	public function get_keywords() {
		return array( 'search', 'product', 'woocommerce', 'nordicsearch' );
	}

	protected function register_controls() {
		$this->start_controls_section(
			'section_content',
			array( 'label' => __( 'Search field', 'nordicsearch' ) )
		);
		$this->add_control(
			'placeholder',
			array(
				'label'   => __( 'Placeholder text', 'nordicsearch' ),
				'type'    => \Elementor\Controls_Manager::TEXT,
				'default' => '',
			)
		);
		$this->end_controls_section();
	}

	protected function render() {
		$s = $this->get_settings_for_display();
		// The form escapes all values where it prints them.
		echo Frontend::render_form( array( 'placeholder' => isset( $s['placeholder'] ) ? (string) $s['placeholder'] : '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
	}
}
