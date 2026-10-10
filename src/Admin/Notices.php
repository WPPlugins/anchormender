<?php
/**
 * Admin notices.
 *
 * @package Anchormender
 */

namespace Anchormender\Admin;

use Anchormender\Db\DocRepository;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * First-index prompt.
 */
class Notices {

	/**
	 * Docs.
	 *
	 * @var DocRepository
	 */
	private $docs;

	/**
	 * Constructor.
	 *
	 * @param DocRepository $docs Docs.
	 */
	public function __construct( DocRepository $docs ) {
		$this->docs = $docs;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'admin_post_anchormender_dismiss_notice', array( $this, 'dismiss' ) );
	}

	/**
	 * Render.
	 */
	public function render(): void {
		if ( ! current_user_can( Settings::capability( 'notices' ) ) ) {
			return;
		}
		$screen    = get_current_screen();
		$page      = Menu::current_page();
		$dismissed = (array) get_user_meta( get_current_user_id(), 'anchormender_dismissed_notices', true );
		if ( '' === $page && in_array( $screen->id ?? '', array( 'dashboard', 'plugins' ), true ) && ! in_array( 'first_index', $dismissed, true ) && 0 === $this->docs->count() ) {
			printf(
				'<div class="notice notice-info is-dismissible anchormender-notice"><p><strong>%s</strong> %s <a class="button button-primary" href="%s">%s</a> <a href="%s">%s</a></p></div>',
				esc_html__( 'Anchormender is ready.', 'anchormender' ),
				esc_html__( 'Build the content index once to start getting internal link suggestions.', 'anchormender' ),
				esc_url( admin_url( 'admin.php?page=anchormender' ) ),
				esc_html__( 'Open Anchormender', 'anchormender' ),
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=anchormender_dismiss_notice&notice=first_index' ), 'anchormender_dismiss_first_index' ) ),
				esc_html__( 'Dismiss', 'anchormender' )
			);
		}
	}

	/**
	 * Dismiss handler.
	 */
	public function dismiss(): void {
		if ( ! current_user_can( Settings::capability( 'notices' ) ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'anchormender' ) );
		}
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		check_admin_referer( 'anchormender_dismiss_' . $notice );
		$dismissed   = (array) get_user_meta( get_current_user_id(), 'anchormender_dismissed_notices', true );
		$dismissed[] = $notice;
		update_user_meta( get_current_user_id(), 'anchormender_dismissed_notices', array_values( array_unique( array_filter( $dismissed ) ) ) );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
