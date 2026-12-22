<?php
/**
 * Settings endpoints.
 *
 * @package Anchormender
 */

namespace Anchormender\Rest;

use Anchormender\Db\AiUsageRepository;
use Anchormender\Services\Crypto;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * GET/POST /settings.
 */
class SettingsController extends BaseController {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Permission: manage_options.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission( $request ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return new \WP_Error( 'anchormender_forbidden', __( 'You are not allowed to do that.', 'anchormender' ), array( 'status' => rest_authorization_required_code() ) );
		}
		return true;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/settings',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
	}

	/**
	 * View.
	 */
	private function view(): array {
		$all                = Settings::get_all();
		$all['ai_key_hint'] = Crypto::ai_key_hint();
		$all['ai_usage']    = ( new AiUsageRepository() )->totals( 30 );
		// Lets the AI tab offer the providers connected under Settings → Connectors (WordPress 7.0+).
		$all['ai_core_supported'] = \Anchormender\Ai\Client::core_supported();
		$all['connectors_url']    = admin_url( 'options-connectors.php' );
		$types                    = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $t ) {
			if ( 'attachment' === $t->name ) {
				continue;
			}
			$types[] = array(
				'slug'  => $t->name,
				'label' => $t->labels->name,
			);
		}
		$all['available_post_types'] = $types;
		$taxes                       = array();
		foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $t ) {
			$taxes[] = array(
				'slug'  => $t->name,
				'label' => $t->labels->name,
			);
		}
		$all['available_taxonomies'] = $taxes;
		// Target keywords: past the scan limit only the newest posts' phrases are used; the screen says so.
		$most            = ( new \Anchormender\Db\KeywordRepository() )->max_per_lang();
		$limit           = \Anchormender\Services\KeywordMatcher::scan_limit();
		$all['keywords'] = array(
			'max_phrases' => $most,
			'scan_limit'  => $limit,
			'over_limit'  => $most > $limit,
		);
		return $all;
	}

	/**
	 * GET.
	 */
	public function get(): \WP_REST_Response {
		return new \WP_REST_Response( $this->view() );
	}

	/**
	 * POST.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save( \WP_REST_Request $request ): \WP_REST_Response {
		$params = (array) $request->get_json_params();
		if ( ! $params ) {
			$params = (array) $request->get_body_params();
		}
		if ( array_key_exists( 'ai_key', $params ) ) {
			$key = is_scalar( $params['ai_key'] ) ? sanitize_text_field( (string) $params['ai_key'] ) : '';
			if ( '' !== $key ) {
				Crypto::store_ai_key( $key );
			}
			unset( $params['ai_key'] );
		}
		if ( array_key_exists( 'ai_key_clear', $params ) ) {
			if ( rest_sanitize_boolean( $params['ai_key_clear'] ) ) {
				Crypto::store_ai_key( '' );
			}
			unset( $params['ai_key_clear'] );
		}
		// Settings::sanitize() keeps only known keys and sanitizes each value by the type of its default.
		$this->settings->save( $params );
		return new \WP_REST_Response( $this->view() );
	}
}
