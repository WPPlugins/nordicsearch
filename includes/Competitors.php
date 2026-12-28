<?php
/**
 * Detects other search plugins (read only): used by the search check, the migration and the support information.
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Competitors {

	/** Known search plugins: key => array( name, plugin file prefixes (folder/), role ). */
	public static function known() {
		return array(
			'fibosearch' => array( 'FiboSearch', array( 'ajax-search-for-woocommerce/', 'ajax-search-for-woocommerce-premium/' ), 'engine' ),
			'aws'        => array( 'Advanced Woo Search', array( 'advanced-woo-search/', 'advanced-woo-search-pro/' ), 'engine' ),
			'searchwp'   => array( 'SearchWP', array( 'searchwp/' ), 'other' ),
			'relevanssi' => array( 'Relevanssi', array( 'relevanssi/', 'relevanssi-premium/' ), 'other' ),
			'elastic'    => array( 'ElasticPress', array( 'elasticpress/' ), 'other' ),
		);
	}

	/** Plugin files (folder/file.php) that are active, including network-active ones. */
	public static function activeFiles() {
		$files = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$files = array_merge( $files, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		return array_values( array_filter( array_map( 'strval', $files ) ) );
	}

	/**
	 * Active search plugins.
	 *
	 * @return array key => array( name, version, pro (bool), file )
	 */
	public static function active() {
		$out   = array();
		$files = self::activeFiles();
		foreach ( self::known() as $key => $def ) {
			foreach ( $files as $f ) {
				foreach ( $def[1] as $prefix ) {
					if ( 0 === strpos( $f, $prefix ) ) {
						$out[ $key ] = array(
							'name'    => $def[0],
							'version' => self::version( $f ),
							'pro'     => false !== strpos( $f, 'premium' ) || false !== strpos( $f, '-pro/' ),
							'file'    => $f,
						);
						break 2;
					}
				}
			}
		}
		return $out;
	}

	/** Version from the plugin header (read only). */
	public static function version( $file ) {
		$path = WP_PLUGIN_DIR . '/' . $file;
		if ( ! is_readable( $path ) ) {
			return '';
		}
		$head = get_file_data( $path, array( 'v' => 'Version' ) );
		return isset( $head['v'] ) ? (string) $head['v'] : '';
	}

	/**
	 * The engine that answers the store's search today.
	 *
	 * @return array key (fibosearch|aws|woo), name, version, pro
	 */
	public static function engine() {
		$a = self::active();
		foreach ( array( 'fibosearch', 'aws' ) as $k ) {
			if ( isset( $a[ $k ] ) ) {
				return array(
					'key'     => $k,
					'name'    => $a[ $k ]['name'],
					'version' => $a[ $k ]['version'],
					'pro'     => $a[ $k ]['pro'],
				);
			}
		}
		return array(
			'key'     => 'woo',
			'name'    => __( 'WooCommerce standard search', 'nordicsearch' ),
			'version' => defined( 'WC_VERSION' ) ? WC_VERSION : '',
			'pro'     => false,
		);
	}

	/** True while FiboSearch is active (Free or Pro). */
	public static function fiboActive() {
		$a = self::active();
		return isset( $a['fibosearch'] );
	}

	/**
	 * The competitor's public endpoint, called from the admin's browser (never from the server).
	 *
	 * @param string $key Engine key.
	 * @return array|null url (with {q}), kind
	 */
	public static function endpoint( $key ) {
		if ( 'fibosearch' === $key ) {
			return array(
				'url'  => add_query_arg( 'wc-ajax', 'dgwt_wcas_ajax_search', home_url( '/' ) ) . '&s={q}',
				'kind' => 'fibo',
			);
		}
		if ( 'woo' === $key ) {
			return array(
				'url'  => rest_url( 'wc/store/v1/products' ) . '?search={q}&per_page=5',
				'kind' => 'store',
			);
		}
		if ( 'aws' === $key ) {
			return array(
				'url'  => admin_url( 'admin-ajax.php' ) . '?action=aws_action&keyword={q}&aws_page=&aws_tax=&typedata=json',
				'kind' => 'aws',
			);
		}
		return null;
	}
}
