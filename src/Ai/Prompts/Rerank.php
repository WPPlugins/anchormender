<?php
/**
 * Rerank prompt.
 *
 * @package Anchormender
 */

namespace Anchormender\Ai\Prompts;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the model to rerank candidates and propose anchors; expects JSON.
 */
final class Rerank {

	/**
	 * System.
	 */
	public static function system(): string {
		return 'You are an SEO editor choosing internal links. Given a source post (title, headings, excerpt) and candidate target posts, return ONLY a JSON array, ordered best first, of objects {"id": <target id>, "anchor": "<2-6 word natural anchor phrase that appears verbatim in the source excerpt or could be naturally added>", "why": "<max 12 words>"}. Include at most 10 items, only targets that are genuinely relevant to the source text. No prose, no markdown fences.';
	}

	/**
	 * User prompt.
	 *
	 * @param \WP_Post $post Source.
	 * @param array    $candidates Candidates (target_id, title).
	 */
	public static function user( \WP_Post $post, array $candidates ): string {
		$text    = \Anchormender\Services\TextExtractor::index_text( $post );
		$lines   = array();
		$lines[] = 'SOURCE TITLE: ' . $post->post_title;
		$lines[] = 'SOURCE HEADINGS: ' . ( $text['headings'] ? $text['headings'] : '(none)' );
		$lines[] = 'SOURCE EXCERPT: ' . mb_substr( $text['body'], 0, 1500 );
		$lines[] = '';
		$lines[] = 'CANDIDATES:';
		foreach ( array_slice( $candidates, 0, 20 ) as $c ) {
			$excerpt = get_the_excerpt( (int) $c['target_id'] );
			$lines[] = sprintf( '- id=%d | %s | %s', (int) $c['target_id'], $c['title'], mb_substr( wp_strip_all_tags( (string) $excerpt ), 0, 160 ) );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Parse the model output.
	 *
	 * @param string $text Text.
	 * @param int[]  $allowed Allowed ids.
	 * @return array[] id, anchor, why
	 */
	public static function parse( string $text, array $allowed ): array {
		$text = trim( $text );
		$text = (string) preg_replace( '/^```(?:json)?|```$/m', '', $text );
		if ( preg_match( '/\[.*\]/s', $text, $m ) ) {
			$text = $m[0];
		}
		$data = json_decode( $text, true );
		if ( ! is_array( $data ) ) {
			return array();
		}
		$out = array();
		foreach ( $data as $item ) {
			$id = (int) ( $item['id'] ?? 0 );
			if ( ! $id || ! in_array( $id, $allowed, true ) ) {
				continue;
			}
			$out[] = array(
				'id'     => $id,
				'anchor' => sanitize_text_field( (string) ( $item['anchor'] ?? '' ) ),
				'why'    => sanitize_text_field( (string) ( $item['why'] ?? '' ) ),
			);
		}
		return $out;
	}
}
