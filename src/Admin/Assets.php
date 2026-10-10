<?php
/**
 * Admin assets.
 *
 * @package Anchormender
 */

namespace Anchormender\Admin;

use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueues the admin bundle on plugin pages and the editor bundle in the block editor.
 */
class Assets {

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
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor' ) );
	}

	/**
	 * JS data.
	 */
	public function data(): array {
		return array(
			'restUrl'     => esc_url_raw( rest_url( 'anchormender/v1' ) ),
			'nonce'       => wp_create_nonce( 'wp_rest' ),
			'adminUrl'    => admin_url(),
			'reportUrl'   => admin_url( 'admin.php?page=anchormender' ),
			'bulkUrl'     => admin_url( 'admin.php?page=anchormender-bulk' ),
			'settingsUrl' => admin_url( 'admin.php?page=anchormender-settings' ),
			'canManage'   => current_user_can( 'manage_options' ),
			'canReport'   => current_user_can( Settings::capability( 'rest' ) ),
			'queueOk'     => function_exists( 'as_enqueue_async_action' ),
			'autoRefresh' => (bool) $this->settings->get( 'auto_refresh', true ),
			'aiEnabled'   => ( new \Anchormender\Ai\Client( $this->settings ) )->ready(),
			'version'     => ANCHORMENDER_VERSION,
			'screen'      => Menu::screen(),
		);
	}

	/**
	 * Enqueue admin.
	 *
	 * @param string $hook Hook suffix.
	 */
	public function enqueue( string $hook ): void {
		wp_register_style( 'anchormender-admin', ANCHORMENDER_URL . 'assets/css/admin.css', array( 'wp-components' ), ANCHORMENDER_VERSION );
		if ( '' !== Menu::current_page() ) {
			$asset = $this->asset( 'admin' );
			wp_enqueue_script( 'anchormender-admin', ANCHORMENDER_URL . 'assets/build/admin.js', $asset['dependencies'], $asset['version'], true );
			wp_set_script_translations( 'anchormender-admin', 'anchormender', ANCHORMENDER_DIR . 'languages' );
			wp_localize_script( 'anchormender-admin', 'anchormenderData', $this->data() );
			wp_enqueue_style( 'anchormender-admin' );
		}
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_style( 'anchormender-admin' );
		}
	}

	/**
	 * Enqueue editor bundle.
	 */
	public function enqueue_editor(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && ! in_array( $screen->post_type, $this->settings->post_types(), true ) ) {
			return;
		}
		$asset = $this->asset( 'editor' );
		wp_enqueue_script( 'anchormender-editor', ANCHORMENDER_URL . 'assets/build/editor.js', $asset['dependencies'], $asset['version'], true );
		wp_set_script_translations( 'anchormender-editor', 'anchormender', ANCHORMENDER_DIR . 'languages' );
		wp_localize_script( 'anchormender-editor', 'anchormenderData', $this->data() );
		wp_enqueue_style( 'anchormender-admin' );
	}

	/**
	 * Read the wp-scripts asset file.
	 *
	 * @param string $name Entry.
	 * @return array{dependencies:string[], version:string}
	 */
	private function asset( string $name ): array {
		$file = ANCHORMENDER_DIR . 'assets/build/' . $name . '.asset.php';
		if ( file_exists( $file ) ) {
			$asset = include $file;
			if ( is_array( $asset ) ) {
				return array(
					'dependencies' => (array) ( $asset['dependencies'] ?? array() ),
					'version'      => (string) ( $asset['version'] ?? ANCHORMENDER_VERSION ),
				);
			}
		}
		return array(
			'dependencies' => array( 'wp-element', 'wp-components', 'wp-api-fetch', 'wp-i18n' ),
			'version'      => ANCHORMENDER_VERSION,
		);
	}
}
