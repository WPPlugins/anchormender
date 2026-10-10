<?php
/**
 * Page builder detection.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Tells whether a post is edited with a page builder. Anchormender never inserts links into such posts.
 */
final class Builders {

	/**
	 * Shortcode prefixes that mark builder markup in post content (Divi, WPBakery).
	 *
	 * @var string[]
	 */
	const SHORTCODE_MARKERS = array( '[et_pb_', '[vc_row' );

	/**
	 * Whether a post is built with Elementor, Divi, Beaver Builder, WPBakery, Bricks or Oxygen.
	 *
	 * @param int $post_id Post.
	 */
	public static function is_builder_post( int $post_id ): bool {
		$is_builder = $post_id > 0 && self::detect( $post_id );
		/**
		 * Filters whether Anchormender treats a post as page-builder content (never used as a link source).
		 *
		 * @param bool $is_builder Detected value.
		 * @param int  $post_id    Post ID.
		 */
		return (bool) apply_filters( 'anchormender_is_builder_post', $is_builder, $post_id );
	}

	/**
	 * Whether content carries builder shortcodes (Divi, WPBakery).
	 *
	 * @param string $content Content.
	 */
	public static function has_builder_markup( string $content ): bool {
		foreach ( self::SHORTCODE_MARKERS as $marker ) {
			if ( false !== strpos( $content, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Built-in detection.
	 *
	 * @param int $post_id Post.
	 */
	private static function detect( int $post_id ): bool {
		// Elementor.
		if ( 'builder' === (string) get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return true;
		}
		// Divi.
		if ( 'on' === (string) get_post_meta( $post_id, '_et_pb_use_builder', true ) ) {
			return true;
		}
		// Beaver Builder.
		if ( (bool) get_post_meta( $post_id, '_fl_builder_enabled', true ) ) {
			return true;
		}
		// Bricks.
		if ( 'bricks' === (string) get_post_meta( $post_id, '_bricks_editor_mode', true ) || ! empty( get_post_meta( $post_id, '_bricks_page_content_2', true ) ) ) {
			return true;
		}
		// Oxygen.
		if ( ! empty( get_post_meta( $post_id, 'ct_builder_shortcodes', true ) ) ) {
			return true;
		}
		// Divi and WPBakery shortcodes in the content.
		return self::has_builder_markup( (string) get_post_field( 'post_content', $post_id, 'raw' ) );
	}
}
