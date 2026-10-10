<?php
/**
 * Language detection per post.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang / WPML aware, falls back to site locale.
 */
final class Language {

	/**
	 * 2-letter language for a post.
	 *
	 * @param int $post_id Post.
	 */
	public static function of_post( int $post_id ): string {
		$lang = '';
		if ( function_exists( 'pll_get_post_language' ) ) {
			$lang = (string) pll_get_post_language( $post_id, 'slug' );
		} elseif ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			$details = apply_filters( 'wpml_post_language_details', null, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- third-party hook.
			if ( is_array( $details ) && ! empty( $details['language_code'] ) ) {
				$lang = (string) $details['language_code'];
			}
		}
		if ( '' === $lang ) {
			$lang = substr( get_locale(), 0, 2 );
		}
		$lang = strtolower( substr( $lang, 0, 2 ) );
		return (string) apply_filters( 'anchormender_post_language', $lang ? $lang : 'en', $post_id );
	}

	/**
	 * Whether the site is multilingual.
	 */
	public static function multilingual(): bool {
		return function_exists( 'pll_get_post_language' ) || defined( 'ICL_SITEPRESS_VERSION' );
	}
}
