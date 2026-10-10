<?php
/**
 * Suggested privacy policy text.
 *
 * @package Anchormender
 */

namespace Anchormender\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a paragraph to Settings → Privacy → Policy Guide covering the optional AI transfer.
 */
class PrivacyPolicy {

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'admin_init', array( $this, 'add_content' ) );
	}

	/**
	 * Register the suggested text.
	 */
	public function add_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$content = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text for sites that use Anchormender with AI rerank enabled.', 'anchormender' ) . '</p>'
			. '<p>' . esc_html__( 'This site uses an internal-linking tool that indexes keywords from published posts on the site\'s own server. It records nothing about visitors and sets no cookies. If the site administrator has enabled the optional AI rerank feature, the title, headings and an excerpt of a post being edited, together with titles and excerpts of other published posts, may be sent to the AI provider the administrator selected when an editor requests a reranked list of link suggestions.', 'anchormender' ) . '</p>';

		wp_add_privacy_policy_content( 'Anchormender', $content );
	}
}
