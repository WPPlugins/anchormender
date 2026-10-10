<?php
/**
 * Anchor text helpers.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Generic-anchor detection and title-based suggestions.
 */
final class AnchorQuality {

	/**
	 * Generic phrases.
	 */
	public static function generic_phrases(): array {
		return (array) apply_filters( 'anchormender_generic_anchors', array( 'click here', 'here', 'this', 'this post', 'this article', 'this page', 'read more', 'more', 'link', 'this link', 'learn more', 'see here', 'read this', 'source', 'website', 'page', 'post', 'article', 'go', 'continue reading', 'hier', 'ici', 'aquí', 'qui', 'mehr', 'plus' ) );
	}

	/**
	 * Is the anchor generic?
	 *
	 * @param string $anchor Anchor.
	 */
	public static function is_generic( string $anchor ): bool {
		$a = mb_strtolower( trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $anchor ) ) ) );
		$a = trim( $a, " .,:;!?\"'()" );
		if ( '' === $a || mb_strlen( $a ) < 3 || preg_match( '#^https?://#', $a ) ) {
			return true;
		}
		return in_array( $a, self::generic_phrases(), true );
	}

	/**
	 * Suggest a phrase from a title (first 2-6 meaningful words).
	 *
	 * @param string $title Title.
	 */
	public static function suggest_from_title( string $title ): string {
		$title = wp_strip_all_tags( html_entity_decode( $title, ENT_QUOTES ) );
		$title = (string) preg_replace( '/\s*[:\-–|].*$/u', '', $title );
		$words = preg_split( '/\s+/u', trim( $title ), -1, PREG_SPLIT_NO_EMPTY );
		$words = array_slice( (array) $words, 0, 6 );
		$lower = array_map( 'mb_strtolower', $words );
		$stops = Tokenizer::stopwords( substr( get_locale(), 0, 2 ) );
		while ( $lower && isset( $stops[ $lower[0] ] ) ) {
			array_shift( $lower );
			array_shift( $words );
		}
		return implode( ' ', $words );
	}
}
