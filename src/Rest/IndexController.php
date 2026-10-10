<?php
/**
 * Index endpoints.
 *
 * @package Anchormender
 */

namespace Anchormender\Rest;

use Anchormender\Jobs\IndexManager;

defined( 'ABSPATH' ) || exit;

/**
 * GET /index/status, POST /index/rebuild, POST /index/run-batch, DELETE /index.
 */
class IndexController extends BaseController {

	/**
	 * Manager.
	 *
	 * @var IndexManager
	 */
	private $manager;

	/**
	 * Constructor.
	 *
	 * @param IndexManager $manager Manager.
	 */
	public function __construct( IndexManager $manager ) {
		$this->manager = $manager;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/index/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'status' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/index/rebuild',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rebuild' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/index/run-batch',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run_batch' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/index',
			array(
				'methods'             => 'DELETE',
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * GET /index/status.
	 */
	public function status(): \WP_REST_Response {
		return new \WP_REST_Response( $this->manager->status() );
	}

	/**
	 * POST /index/rebuild.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rebuild() {
		$r = $this->manager->rebuild( true );
		if ( is_wp_error( $r ) ) {
			$r->add_data( array( 'status' => 409 ) );
			return $r;
		}
		return new \WP_REST_Response( array_merge( array( 'queued' => $r ), $this->manager->status() ), 202 );
	}

	/**
	 * POST /index/run-batch.
	 */
	public function run_batch(): \WP_REST_Response {
		$n = $this->manager->run_batch();
		return new \WP_REST_Response( array_merge( array( 'processed' => $n ), $this->manager->status() ) );
	}

	/**
	 * DELETE /index.
	 */
	public function cancel(): \WP_REST_Response {
		return new \WP_REST_Response( array_merge( array( 'cancelled' => $this->manager->cancel() ), $this->manager->status() ) );
	}
}
