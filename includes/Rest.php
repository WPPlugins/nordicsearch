<?php
/**
 * Public REST endpoint for autocomplete: GET /wp-json/nordicsearch/v1/search?q=...&limit=8
 *
 * @package NordicSearch
 */

namespace NordicSearch;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public static function hooks() {
		add_action( 'rest_api_init', array( __CLASS__, 'register' ) );
	}

	public static function register() {
		register_rest_route(
			'nordicsearch/v1',
			'/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true', // Public data only: product name, URL, image, price, SKU, stock.
				'args'                => array(
					'q'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => array( __CLASS__, 'cleanQuery' ),
					),
					'limit' => array(
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					// 1.3: the language (the language plugin's slug), multi-language stores only. A slug that is not a language of the store
					// is refused with 400 nordicsearch_bad_lang, never silently replaced by the default language.
					'lang' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					// Admin search check: never counted, never rate limited. Ignored for everybody but a logged in shop manager.
					'preview' => array(
						'type'              => 'boolean',
						'default'           => false,
					),
				),
			)
		);
	}

	public static function cleanQuery( $v ) {
		$v = sanitize_text_field( wp_unslash( (string) $v ) );
		return mb_substr( $v, 0, Search::MAX_QUERY_CHARS );
	}

	/** Is this request an admin preview (search check)? Needs preview=1 and a logged in user who manages the shop. */
	public static function isPreview( \WP_REST_Request $req ) {
		return (bool) $req->get_param( 'preview' ) && current_user_can( Admin::CAP );
	}

	public static function handle( \WP_REST_Request $req ) {
		$preview = self::isPreview( $req );
		if ( $preview ) {
			Stats::$suppress = true;
			if ( Check::pii( (string) $req->get_param( 'q' ) ) ) {
				// Personal data is never replayed, even if the browser sent it.
				Stats::$suppress = false;
				return new \WP_REST_Response( array( 'q' => '', 'status' => 'skipped', 'results' => array(), 'total' => 0 ) );
			}
		}
		if ( ! $preview && RateLimit::limited( 'rest' ) ) {
			return new \WP_REST_Response( array( 'code' => 'nordicsearch_rate_limited' ), 429 );
		}
		// Language (D5): in multi-language mode a given slug must exist; without one the current language, else the default language.
		$slug = null;
		list( $ml ) = Search::scope();
		if ( $ml && $req->has_param( 'lang' ) ) {
			$reg  = Languages::liveRegistry();
			$want = (string) $req->get_param( 'lang' );
			if ( $reg->isReady() && ( '' === $want || ! $reg->has( $want ) ) ) {
				Stats::$suppress = false;
				return new \WP_REST_Response( array( 'code' => 'nordicsearch_bad_lang' ), 400 );
			}
			$slug = $want;
		}
		$limit = (int) $req->get_param( 'limit' );
		$s     = Settings::get();
		if ( $limit < 1 || $limit > 20 ) {
			$limit = (int) $s['suggestions'];
		}
		$res = new \WP_REST_Response( Search::results( (string) $req->get_param( 'q' ), $limit, $slug ) );
		$res->header( 'Cache-Control', 'no-store' );
		Stats::$suppress = false;
		return $res;
	}
}
