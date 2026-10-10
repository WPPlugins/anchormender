<?php
/**
 * Admin menu.
 *
 * @package Anchormender
 */

namespace Anchormender\Admin;

use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Report / Bulk / Settings (React mounts).
 */
class Menu {

	const SLUG = 'anchormender';

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_filter( 'plugin_action_links_' . ANCHORMENDER_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Menu.
	 */
	public function register_menu(): void {
		$cap = Settings::capability( 'menu' );
		add_menu_page( __( 'Anchormender', 'anchormender' ), __( 'Anchormender', 'anchormender' ), $cap, self::SLUG, array( $this, 'render' ), self::icon() );
		add_submenu_page( self::SLUG, __( 'Link report', 'anchormender' ), __( 'Report', 'anchormender' ), $cap, self::SLUG, array( $this, 'render' ) );
		add_submenu_page( self::SLUG, __( 'Bulk linking', 'anchormender' ), __( 'Bulk', 'anchormender' ), $cap, self::SLUG . '-bulk', array( $this, 'render' ) );
		add_submenu_page( self::SLUG, __( 'Settings', 'anchormender' ), __( 'Settings', 'anchormender' ), 'manage_options', self::SLUG . '-settings', array( $this, 'render' ) );
	}

	/**
	 * Current plugin page slug ('' when not on one).
	 */
	public static function current_page(): string {
		if ( empty( $_GET['page'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
			return '';
		}
		$page = sanitize_key( wp_unslash( $_GET['page'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
		return 0 === strpos( $page, self::SLUG ) ? $page : '';
	}

	/**
	 * Screen key.
	 */
	public static function screen(): string {
		$page = self::current_page();
		if ( self::SLUG . '-bulk' === $page ) {
			return 'bulk';
		}
		if ( self::SLUG . '-settings' === $page ) {
			return 'settings';
		}
		return 'report';
	}

	/**
	 * Plugin row links.
	 *
	 * @param array $links Links.
	 */
	public function action_links( array $links ): array {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Report', 'anchormender' ) . '</a>', '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '-settings' ) ) . '">' . esc_html__( 'Settings', 'anchormender' ) . '</a>' );
		return $links;
	}

	/**
	 * React mount.
	 */
	public function render(): void {
		echo '<div class="wrap anchormender-wrap"><div id="anchormender-app" data-screen="' . esc_attr( self::screen() ) . '"><p class="anchormender-loading">' . esc_html__( 'Loading Anchormender…', 'anchormender' ) . '</p></div></div>';
	}

	/**
	 * Menu icon (anchor/link).
	 */
	public static function icon(): string {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="#a7aaad" d="M10 2a2.5 2.5 0 0 1 1 4.8V8h3v2h-3v5.9a5 5 0 0 0 3.9-3.9H13l3-3 3 3h-1.9A7 7 0 0 1 10 19a7 7 0 0 1-7.1-7H1l3-3 3 3H5.1A5 5 0 0 0 9 15.9V10H6V8h3V6.8A2.5 2.5 0 0 1 10 2zm0 2a.5.5 0 1 0 0 1 .5.5 0 0 0 0-1z"/></svg>';
		return 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}
}
