<?php
/**
 * Text extraction for indexing and matching.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Title, headings, first N words, taxonomy names; plain text; sentences.
 */
class TextExtractor {

	/**
	 * Text fields used for indexing.
	 *
	 * @param \WP_Post $post Post.
	 * @return array{title:string, headings:string, body:string, terms:string, words:int}
	 */
	public static function index_text( \WP_Post $post ): array {
		$html     = (string) $post->post_content;
		$headings = array();
		if ( preg_match_all( '/<h[1-6][^>]*>(.*?)<\/h[1-6]>/is', $html, $m ) ) {
			$headings = array_map( 'wp_strip_all_tags', $m[1] );
		}
		$plain = self::plain_text( $html );
		$words = preg_split( '/\s+/u', $plain, -1, PREG_SPLIT_NO_EMPTY );
		$body  = implode( ' ', array_slice( (array) $words, 0, 300 ) );
		$terms = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $tax ) {
			$tax_obj = get_taxonomy( $tax );
			if ( ! $tax_obj || ! $tax_obj->public ) {
				continue;
			}
			$objects = wp_get_object_terms( $post->ID, $tax );
			if ( ! is_array( $objects ) ) {
				continue;
			}
			foreach ( $objects as $term ) {
				if ( ! self::is_default_term( $term ) ) {
					$terms[] = $term->name;
				}
			}
		}
		$out = array(
			'title'    => (string) $post->post_title,
			'headings' => implode( ' ', $headings ),
			'body'     => $body,
			'terms'    => implode( ' ', $terms ),
			'words'    => count( (array) $words ),
		);
		return (array) apply_filters( 'anchormender_index_text', $out, $post );
	}

	/**
	 * Whether a term is the site's default category (carries no topical signal).
	 *
	 * @param \WP_Term $term Term.
	 */
	public static function is_default_term( \WP_Term $term ): bool {
		return 'category' === $term->taxonomy && (int) get_option( 'default_category' ) === (int) $term->term_id;
	}

	/**
	 * Plain text from HTML/blocks/shortcodes.
	 *
	 * @param string $html HTML.
	 */
	public static function plain_text( string $html ): string {
		$text = preg_replace( '/<!--\s*\/?wp:[^>]*-->/', ' ', $html );
		$text = preg_replace( '/<(script|style|noscript|svg|code|pre)\b[^>]*>.*?<\/\1>/is', ' ', (string) $text );
		$text = preg_replace( '/\[\/?[a-zA-Z0-9_-]+(?:\s[^\]]*)?\]/', ' ', (string) $text );
		$text = preg_replace( '/<\/(p|div|h[1-6]|li|br|tr|td|th|blockquote|figcaption)>/i', "$0\n", (string) $text );
		$text = wp_strip_all_tags( (string) $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/[ \t\x{00A0}]+/u', ' ', $text );
		return trim( (string) preg_replace( '/\n\s*\n+/', "\n", (string) $text ) );
	}

	/**
	 * Split loose text (content saved without <p> tags) into paragraphs on blank lines.
	 *
	 * Even indexes hold paragraphs and odd indexes the blank-line separators, so implode( '', ... ) gives back
	 * the input unchanged.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function split_blank_lines( string $text ): array {
		return (array) preg_split( '/((?:\r?\n[ \t]*){2,})/', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
	}

	/**
	 * Split text into sentences (Unicode aware, abbreviation tolerant).
	 *
	 * @param string $text Plain text.
	 * @return string[]
	 */
	public static function sentences( string $text ): array {
		$text  = (string) preg_replace( '/\b(e\.g|i\.e|etc|vs|dr|mr|mrs|ms|prof|inc|ltd|no|st|jr|sr|approx|fig|vol)\./i', '$1<abbr>', $text );
		$text  = (string) preg_replace( '/(\d)\.(\d)/', '$1<dec>$2', $text );
		$parts = preg_split( '/(?<=[.!?])["”’)]?\s+(?=[\p{Lu}\p{N}"“(])|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$out   = array();
		foreach ( (array) $parts as $p ) {
			$p = trim( str_replace( array( '<abbr>', '<dec>' ), array( '.', '.' ), $p ) );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}
}
