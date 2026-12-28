<?php
/**
 * Stand-in for FiboSearch's classic widget (id base dgwt_wcas_ajax_search). Registered only while FiboSearch is not active,
 * so a widget that was placed with FiboSearch keeps showing a search field. It reads no settings of FiboSearch.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class AliasWidget extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			'dgwt_wcas_ajax_search',
			__( 'FiboSearch bar (shown by NordicSearch)', 'nordicsearch' ),
			array(
				'classname'                   => 'nordicsearch-alias-widget',
				'description'                 => __( 'Placed with FiboSearch. NordicSearch shows its own search field here.', 'nordicsearch' ),
				'show_instance_in_rest'       => false,
				'customize_selective_refresh' => false,
			)
		);
	}

	/**
	 * @param array $args     Widget area arguments.
	 * @param array $instance Saved settings.
	 */
	public function widget( $args, $instance ) {
		$instance = is_array( $instance ) ? $instance : array();
		echo wp_kses_post( isset( $args['before_widget'] ) ? $args['before_widget'] : '' );
		if ( ! empty( $instance['title'] ) ) {
			echo wp_kses_post( ( isset( $args['before_title'] ) ? $args['before_title'] : '' ) . esc_html( (string) $instance['title'] ) . ( isset( $args['after_title'] ) ? $args['after_title'] : '' ) );
		}
		echo Migration::aliasRender(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- our own escaped markup.
		echo wp_kses_post( isset( $args['after_widget'] ) ? $args['after_widget'] : '' );
	}

	public function form( $instance ) {
		echo '<p>' . esc_html__( 'This widget was placed with FiboSearch. NordicSearch shows its search field here. Replace it with the NordicSearch widget or block when convenient.', 'nordicsearch' ) . '</p>';
	}

	/** Keep what was saved (the title); nothing new is accepted. */
	public function update( $new_instance, $old_instance ) {
		return is_array( $old_instance ) ? $old_instance : array();
	}

	/**
	 * Read only. The inherited WP_Widget::get_settings() converts an old-style option (no _multiwidget key) and writes the
	 * result back with update_option(): that would rewrite FiboSearch's data (M3). This version only reads and checks
	 * the structure (instance number => array); it never converts and never writes.
	 *
	 * @return array Instance number => settings array.
	 */
	public function get_settings() {
		$all = get_option( $this->option_name );
		if ( ! is_array( $all ) ) {
			return array();
		}
		$out = array();
		foreach ( $all as $k => $v ) {
			if ( is_int( $k ) && $k > 0 && is_array( $v ) ) {
				$out[ $k ] = $v;
			}
		}
		return $out;
	}

	/**
	 * Never write anything: the option widget_dgwt_wcas_ajax_search belongs to FiboSearch (M3, read only). The widget only
	 * renders instances that already exist; it is hidden from the widget lists (see Migration::hideAliasWidget()).
	 *
	 * @param array $settings Ignored.
	 */
	public function save_settings( $settings ) {
		unset( $settings );
	}
}
