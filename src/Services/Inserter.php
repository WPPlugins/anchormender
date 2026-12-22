<?php
/**
 * Inserts links into stored content.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\LinkRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Block-aware (parse/serialize) and classic (per paragraph) insertion; saved posts get a revision when their post type supports revisions.
 */
class Inserter {

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private $links;


	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Links.
	 */
	public function __construct( LinkRepository $links ) {
		$this->links = $links;
	}

	/**
	 * Insert a link in content. Returns new content or WP_Error.
	 *
	 * Links the first occurrence of the anchor outside links, code, buttons and headings, in the first
	 * paragraph (the one matching $paragraph_hash when given) that holds fewer than $max_per_paragraph links.
	 * Never appends a link when the anchor cannot be placed.
	 *
	 * @param string $content Content.
	 * @param string $anchor Anchor text (must exist in the paragraph text).
	 * @param string $url URL.
	 * @param string $paragraph_hash Paragraph hash from SentenceMatcher (optional; first match otherwise).
	 * @param int    $max_per_paragraph Limit.
	 * @return string|\WP_Error
	 */
	public function insert_in_content( string $content, string $anchor, string $url, string $paragraph_hash = '', int $max_per_paragraph = 1 ) {
		$anchor = trim( $anchor );
		if ( '' === $anchor ) {
			return new \WP_Error( 'anchormender_empty_anchor', __( 'Anchor text is empty.', 'anchormender' ) );
		}
		if ( has_blocks( $content ) ) {
			$blocks = parse_blocks( $content );
			$done   = false;
			$this->walk_insert( $blocks, $anchor, $url, $paragraph_hash, $max_per_paragraph, $done );
			if ( ! $done ) {
				return new \WP_Error( 'anchormender_anchor_not_found', __( 'The anchor text was not found in a linkable paragraph.', 'anchormender' ) );
			}
			return serialize_blocks( $blocks );
		}
		$segments = self::classic_segments( $content );
		$new      = self::link_in_segments( $segments, $anchor, $url, $paragraph_hash, $max_per_paragraph );
		if ( null === $new && '' !== $paragraph_hash ) {
			// The paragraph changed since the suggestion was made: fall back to the first linkable occurrence.
			$new = self::link_in_segments( $segments, $anchor, $url, '', $max_per_paragraph );
		}
		if ( null === $new ) {
			return new \WP_Error( 'anchormender_anchor_not_found', __( 'The anchor text was not found in a linkable paragraph.', 'anchormender' ) );
		}
		return $new;
	}

	/**
	 * Split classic (non-block) content into paragraphs, in document order.
	 *
	 * Each <p>, <li> and <blockquote> element is one paragraph. Text outside those elements (content saved
	 * without <p> tags) is split on blank lines, the way wpautop() would form paragraphs; the blank lines are
	 * kept as separator segments so joining every segment's html gives back the original content.
	 *
	 * @param string $content Content.
	 * @return array[] type (element|text|separator), html, and open/inner/close for elements.
	 */
	private static function classic_segments( string $content ): array {
		$segments = array();
		$offset   = 0;
		if ( preg_match_all( '/(<(p|li|blockquote)\b[^>]*>)(.*?)(<\/\2>)/is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $m ) {
				$start = (int) $m[0][1];
				if ( $start > $offset ) {
					self::add_text_segments( $segments, substr( $content, $offset, $start - $offset ) );
				}
				$segments[] = array(
					'type'  => 'element',
					'html'  => $m[0][0],
					'open'  => $m[1][0],
					'inner' => $m[3][0],
					'close' => $m[4][0],
				);
				$offset     = $start + strlen( $m[0][0] );
			}
		}
		if ( $offset < strlen( $content ) ) {
			self::add_text_segments( $segments, substr( $content, $offset ) );
		}
		return $segments;
	}

	/**
	 * Append blank-line paragraphs of loose text (and their separators) to the segment list.
	 *
	 * @param array  $segments Segments (by reference).
	 * @param string $text Text outside <p>/<li>/<blockquote>.
	 */
	private static function add_text_segments( array &$segments, string $text ): void {
		foreach ( TextExtractor::split_blank_lines( $text ) as $i => $chunk ) {
			$segments[] = array(
				'type' => 0 === $i % 2 ? 'text' : 'separator',
				'html' => $chunk,
			);
		}
	}

	/**
	 * Link the first occurrence of the anchor in the first paragraph that can take it. Null when none can.
	 *
	 * @param array  $segments Segments from classic_segments().
	 * @param string $anchor Anchor.
	 * @param string $url URL.
	 * @param string $hash Paragraph hash ('' = any paragraph).
	 * @param int    $max Max links per paragraph.
	 */
	private static function link_in_segments( array $segments, string $anchor, string $url, string $hash, int $max ): ?string {
		foreach ( $segments as $k => $segment ) {
			if ( 'separator' === $segment['type'] || '' === trim( $segment['html'] ) ) {
				continue;
			}
			if ( '' !== $hash && md5( TextExtractor::plain_text( $segment['html'] ) ) !== $hash ) {
				continue;
			}
			if ( 'element' === $segment['type'] ) {
				$inner = self::link_in_html( $segment['inner'], $anchor, $url, $max );
				$html  = null === $inner ? null : $segment['open'] . $inner . $segment['close'];
			} else {
				$html = self::link_in_html( $segment['html'], $anchor, $url, $max );
			}
			if ( null === $html ) {
				continue;
			}
			$segments[ $k ]['html'] = $html;
			return implode( '', array_column( $segments, 'html' ) );
		}
		return null;
	}

	/**
	 * Recursive block insertion.
	 *
	 * @param array  $blocks Blocks (by ref).
	 * @param string $anchor Anchor.
	 * @param string $url URL.
	 * @param string $hash Paragraph hash.
	 * @param int    $max Max links per paragraph.
	 * @param bool   $done Done flag.
	 */
	private function walk_insert( array &$blocks, string $anchor, string $url, string $hash, int $max, bool &$done ): void {
		foreach ( $blocks as &$block ) {
			if ( $done ) {
				return;
			}
			$name = (string) ( $block['blockName'] ?? '' );
			if ( in_array( $name, array( 'core/paragraph', 'core/quote', 'core/list-item', 'core/list' ), true ) && ( 'core/list' !== $name || empty( $block['innerBlocks'] ) ) ) {
				$html = (string) $block['innerHTML'];
				if ( ( '' === $hash || md5( TextExtractor::plain_text( $html ) ) === $hash ) && self::link_in_block( $block, $anchor, $url, $max ) ) {
					$done = true;
					return;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->walk_insert( $block['innerBlocks'], $anchor, $url, $hash, $max, $done );
			}
		}
	}

	/**
	 * Link the anchor in a block's own HTML (not its inner blocks). False when it cannot be placed.
	 *
	 * A block with inner blocks keeps its own HTML in several innerContent chunks around null placeholders
	 * for the inner blocks (for example "<li>Text" and "</li>" around a nested list, or the opening
	 * <blockquote> and the "<cite>…</cite></blockquote>" of a quote). Each string chunk is linked on its own
	 * and only the first one that takes the link changes, so the placeholders keep their place; innerHTML is
	 * rebuilt from the chunks. The max-links limit counts the links in all of the block's own chunks.
	 *
	 * @param array  $block Block (by reference).
	 * @param string $anchor Anchor.
	 * @param string $url URL.
	 * @param int    $max Max links in the block's own HTML.
	 */
	private static function link_in_block( array &$block, string $anchor, string $url, int $max ): bool {
		$html = (string) $block['innerHTML'];
		if ( empty( $block['innerBlocks'] ) ) {
			$new = self::link_in_html( $html, $anchor, $url, $max );
			if ( null === $new ) {
				return false;
			}
			$block['innerHTML'] = $new;
			foreach ( $block['innerContent'] as $k => $chunk ) {
				if ( is_string( $chunk ) ) {
					$block['innerContent'][ $k ] = $new;
					break;
				}
			}
			return true;
		}
		$links = (int) preg_match_all( '/<a\b/i', $html );
		foreach ( (array) $block['innerContent'] as $k => $chunk ) {
			if ( ! is_string( $chunk ) ) {
				continue;
			}
			// Links elsewhere in the block's own HTML count toward the limit too.
			$others = $links - (int) preg_match_all( '/<a\b/i', $chunk );
			$new    = self::link_in_html( $chunk, $anchor, $url, $max - $others );
			if ( null === $new ) {
				continue;
			}
			$block['innerContent'][ $k ] = $new;
			$block['innerHTML']          = implode( '', array_filter( $block['innerContent'], 'is_string' ) );
			return true;
		}
		return false;
	}

	/**
	 * Regex (delimiter /, needs the u flag) for anchor text: each run of spaces in the anchor matches any
	 * run of whitespace or non-breaking spaces in the HTML, so "internal links" also finds "internal
	 * links" split over two lines or joined by &nbsp;.
	 *
	 * @param string $anchor Anchor.
	 */
	private static function anchor_pattern( string $anchor ): string {
		return (string) preg_replace( '/ +/', '(?:\\s|&nbsp;|&#160;|\\x{00A0})+', preg_quote( trim( $anchor ), '/' ) );
	}

	/**
	 * Wrap the first occurrence of anchor in HTML with <a>. Null when not possible.
	 *
	 * Text inside <a>, <code>, <kbd>, <button>, <pre> and <h1>–<h6> is never linked, and nothing is linked
	 * when the HTML already holds $max links.
	 *
	 * @param string $html HTML.
	 * @param string $anchor Anchor.
	 * @param string $url URL.
	 * @param int    $max Max links.
	 * @return string|null
	 */
	public static function link_in_html( string $html, string $anchor, string $url, int $max = 1 ) {
		if ( preg_match_all( '/<a\b/i', $html ) >= $max ) {
			return null;
		}
		// Split into tags and text; find the anchor in a text node outside links, code, buttons and headings.
		$parts  = preg_split( '/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$depth  = 0;
		$done   = false;
		$quoted = self::anchor_pattern( $anchor );
		foreach ( (array) $parts as $i => $part ) {
			if ( ! is_string( $part ) ) {
				continue;
			}
			if ( '<' === $part[0] ) {
				if ( preg_match( '/^<(a|code|kbd|button|pre|h[1-6])\b/i', $part ) ) {
					++$depth;
				} elseif ( preg_match( '/^<\/(a|code|kbd|button|pre|h[1-6])\s*>/i', $part ) ) {
					$depth = max( 0, $depth - 1 );
				}
				continue;
			}
			if ( $depth > 0 || $done ) {
				continue;
			}
			$new = preg_replace_callback(
				'/(?<![\p{L}\p{N}\p{M}])(' . $quoted . ')(?![\p{L}\p{N}\p{M}])/iu',
				static function ( $m ) use ( $url ) {
					return '<a href="' . esc_url( $url ) . '">' . $m[1] . '</a>';
				},
				$part,
				1,
				$count
			);
			if ( $count > 0 ) {
				$parts[ $i ] = $new;
				$done        = true;
			}
		}
		return $done ? implode( '', $parts ) : null;
	}

	/**
	 * Insert into a post and save it. Returns the new content or WP_Error.
	 *
	 * The current user must be able to edit the source post. WordPress saves a revision when the post type
	 * supports revisions; revision_id is 0 otherwise.
	 *
	 * @param int    $source_id Source post.
	 * @param int    $target_id Target post.
	 * @param string $anchor Anchor.
	 * @param string $paragraph_hash Paragraph hash.
	 * @param int    $max_per_paragraph Max.
	 * @return array|\WP_Error content, url, revision_id
	 */
	public function insert( int $source_id, int $target_id, string $anchor, string $paragraph_hash = '', int $max_per_paragraph = 1 ) {
		$source = get_post( $source_id );
		$target = get_post( $target_id );
		if ( ! $source || ! $target || 'publish' !== $target->post_status ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Source or target post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return new \WP_Error( 'anchormender_forbidden', __( 'You cannot edit this post.', 'anchormender' ), array( 'status' => 403 ) );
		}
		if ( Builders::is_builder_post( $source_id ) ) {
			return self::builder_error();
		}
		if ( in_array( $target_id, array_map( 'intval', (array) get_post_meta( $source_id, '_anchormender_no_link_to', true ) ), true ) ) {
			return new \WP_Error( 'anchormender_blocked', __( 'This post is set to never link to that target.', 'anchormender' ), array( 'status' => 400 ) );
		}
		$url = (string) get_permalink( $target );
		$pre = apply_filters( 'anchormender_before_insert', null, $source, $target, $anchor );
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		$content = $this->insert_in_content( (string) $source->post_content, $anchor, $url, $paragraph_hash, $max_per_paragraph );
		if ( is_wp_error( $content ) ) {
			$content->add_data( array( 'status' => 400 ) );
			return $content;
		}
		$result = wp_update_post(
			array(
				'ID'           => $source_id,
				'post_content' => wp_slash( $content ),
			),
			true
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$this->links->mark_added( $source_id, $target_id, $anchor );
		$revisions   = wp_get_post_revisions( $source_id, array( 'numberposts' => 1 ) );
		$revision_id = $revisions ? (int) array_key_first( $revisions ) : 0;
		do_action( 'anchormender_after_insert', $source, $target, $anchor, $revision_id );
		return array(
			'content'     => $content,
			'url'         => $url,
			'revision_id' => $revision_id,
		);
	}

	/**
	 * Error returned for posts built with a page builder.
	 */
	public static function builder_error(): \WP_Error {
		return new \WP_Error( 'anchormender_builder_post', __( 'This post is built with a page builder. Anchormender does not insert links into page builder content.', 'anchormender' ), array( 'status' => 400 ) );
	}

	/**
	 * Remove one link that Anchormender added: the first link to the target whose text is the anchor.
	 *
	 * Only a link whose href is the target URL (the recorded $url, or the target's current permalink) and
	 * whose whole text is $anchor is removed, matched the way insert_in_content() matched it (case-insensitive,
	 * any whitespace between words). The anchor text stays in place. Other links to the same target are left
	 * alone. False when no such link is found or the post could not be saved.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Target.
	 * @param string $anchor Anchor text the link was added with.
	 * @param string $url URL the link was added with ('' = the target's current permalink).
	 */
	public function unlink( int $source_id, int $target_id, string $anchor, string $url = '' ): bool {
		$source = get_post( $source_id );
		$anchor = trim( $anchor );
		if ( ! $source || '' === $anchor ) {
			return false;
		}
		$urls = array();
		foreach ( array( $url, (string) get_permalink( $target_id ) ) as $u ) {
			if ( '' === $u ) {
				continue;
			}
			// The href was written with esc_url(); accept that form, the raw URL and either trailing slash.
			foreach ( array( esc_url( $u ), $u ) as $form ) {
				$urls[] = preg_quote( untrailingslashit( $form ), '/' );
			}
		}
		if ( ! $urls ) {
			return false;
		}
		$text    = self::anchor_pattern( $anchor );
		$pattern = '/<a\b[^>]*?\shref=(["\'])(?:' . implode( '|', array_unique( $urls ) ) . ')\/?\1[^>]*>(' . $text . ')<\/a>/iu';
		$new     = preg_replace_callback(
			$pattern,
			static function ( $m ) {
				return $m[2];
			},
			(string) $source->post_content,
			1,
			$count
		);
		if ( ! $count || null === $new ) {
			return false;
		}
		$result = wp_update_post(
			array(
				'ID'           => $source_id,
				'post_content' => wp_slash( $new ),
			),
			true
		);
		return ! is_wp_error( $result );
	}
}
