<?php
/**
 * Finds where a link fits.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Picks the best paragraph/sentence in a source for a target and proposes an anchor span.
 */
class SentenceMatcher {

	/**
	 * Tokenizer.
	 *
	 * @var Tokenizer
	 */
	private $tokenizer;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Tokenizer $tokenizer Tokenizer.
	 * @param Settings  $settings Settings.
	 */
	public function __construct( Tokenizer $tokenizer, Settings $settings ) {
		$this->tokenizer = $tokenizer;
		$this->settings  = $settings;
	}

	/**
	 * Linkable paragraphs from post content: index, plain text, existing link count.
	 *
	 * @param string $content Content (blocks or classic HTML).
	 * @return array[] index, text, html, links, block (name)
	 */
	public function paragraphs( string $content ): array {
		$out = array();
		if ( has_blocks( $content ) ) {
			$i = 0;
			$this->walk_blocks( parse_blocks( $content ), $out, $i );
			return $out;
		}
		// Classic: split by block-level elements.
		$content = (string) preg_replace( '/<(h[1-6]|pre|table|figure)\b[^>]*>.*?<\/\1>/is', '', $content );
		$parts   = preg_split( '/(<(?:p|li|blockquote)\b[^>]*>.*?<\/(?:p|li|blockquote)>)/is', $content, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$i       = 0;
		foreach ( (array) $parts as $part ) {
			if ( preg_match( '/^<(p|li|blockquote)\b/i', $part ) ) {
				$out[] = $this->paragraph( $i, $part, 'classic' );
				++$i;
				continue;
			}
			// Text outside <p>/<li>/<blockquote> (content saved without <p> tags): one paragraph per blank line,
			// the same split Inserter uses, so paragraph hashes and per-paragraph link counts line up.
			foreach ( TextExtractor::split_blank_lines( $part ) as $k => $chunk ) {
				if ( 1 === $k % 2 ) {
					continue;
				}
				if ( '' !== trim( wp_strip_all_tags( $chunk ) ) && ! preg_match( '/^<(h[1-6]|pre|code|table|ul|ol|figure|div)\b/i', trim( $chunk ) ) ) {
					$out[] = $this->paragraph( $i, $chunk, 'classic-text' );
				}
				++$i;
			}
		}
		return $out;
	}

	/**
	 * Walk blocks collecting paragraph-like blocks.
	 *
	 * @param array $blocks Blocks.
	 * @param array $out Output.
	 * @param int   $i Running index (top-level position order).
	 */
	private function walk_blocks( array $blocks, array &$out, int &$i ): void {
		foreach ( $blocks as $block ) {
			$name = (string) ( $block['blockName'] ?? '' );
			if ( in_array( $name, array( 'core/paragraph', 'core/quote', 'core/list-item' ), true ) ) {
				$out[] = $this->paragraph( $i, (string) $block['innerHTML'], $name, $block['attrs'] ?? array() );
			} elseif ( 'core/list' === $name && empty( $block['innerBlocks'] ) ) {
				// Legacy list markup: treat as one paragraph.
				$out[] = $this->paragraph( $i, (string) $block['innerHTML'], $name, $block['attrs'] ?? array() );
			}
			++$i;
			if ( ! empty( $block['innerBlocks'] ) ) {
				$this->walk_blocks( $block['innerBlocks'], $out, $i );
			}
		}
	}

	/**
	 * Build a paragraph entry.
	 *
	 * @param int    $i Index.
	 * @param string $html HTML.
	 * @param string $kind Kind.
	 * @param array  $attrs Attrs.
	 */
	private function paragraph( int $i, string $html, string $kind, array $attrs = array() ): array {
		unset( $attrs ); // Reserved for block attribute checks.
		return array(
			'index' => $i,
			'kind'  => $kind,
			'html'  => $html,
			'text'  => TextExtractor::plain_text( $html ),
			'links' => (int) preg_match_all( '/<a\b/i', $html ),
			'hash'  => md5( TextExtractor::plain_text( $html ) ),
		);
	}

	/**
	 * Find the best sentence + anchor for a target in the source content.
	 *
	 * @param string   $content Source content.
	 * @param string[] $target_title_terms Target title stems.
	 * @param string   $target_title Target title.
	 * @param string   $lang Language.
	 * @param string[] $candidate_terms Shared candidate stems (secondary signal).
	 * @return array|null paragraph_index, paragraph_hash, sentence, anchor, score
	 */
	public function match( string $content, array $target_title_terms, string $target_title, string $lang, array $candidate_terms = array() ): ?array {
		$max_links = (int) $this->settings->get( 'max_per_paragraph', 1 );
		$best      = null;
		foreach ( $this->paragraphs( $content ) as $p ) {
			if ( $p['links'] >= $max_links || '' === $p['text'] ) {
				continue;
			}
			$sentences = TextExtractor::sentences( $p['text'] );
			foreach ( $sentences as $sentence ) {
				if ( mb_strlen( $sentence ) < 20 ) {
					continue;
				}
				$score = $this->sentence_score( $sentence, $target_title_terms, $candidate_terms, $lang );
				if ( $score <= 0 ) {
					continue;
				}
				$anchor = $this->anchor_span( $sentence, $target_title_terms, $target_title, $lang, $p['html'] );
				if ( null === $anchor ) {
					continue;
				}
				// A one-stem anchor from a barely related sentence ("choose", "flour") makes a poor link; require
				// either two title stems in the anchor or a clearly related sentence.
				$coverage = count( array_intersect( array_unique( $this->tokenizer->tokenize( $anchor, $lang ) ), $target_title_terms ) );
				if ( count( $target_title_terms ) >= 2 && $coverage < 2 && $score < 0.15 ) {
					continue;
				}
				if ( null === $best || $score > $best['score'] ) {
					$best = array(
						'paragraph_index' => $p['index'],
						'paragraph_hash'  => $p['hash'],
						'sentence'        => $sentence,
						'anchor'          => $anchor,
						'score'           => round( $score, 3 ),
					);
				}
			}
		}
		return $best;
	}

	/**
	 * Jaccard overlap with target title stems + small bonus for candidate stems.
	 *
	 * @param string   $sentence Sentence.
	 * @param string[] $title_terms Target title stems.
	 * @param string[] $candidate_terms Candidate stems.
	 * @param string   $lang Language.
	 */
	public function sentence_score( string $sentence, array $title_terms, array $candidate_terms, string $lang ): float {
		$stems = array_unique( $this->tokenizer->tokenize( $sentence, $lang ) );
		if ( ! $stems || ! $title_terms ) {
			return 0.0;
		}
		$inter = count( array_intersect( $stems, $title_terms ) );
		if ( 0 === $inter ) {
			return 0.0;
		}
		$union = count( array_unique( array_merge( $stems, $title_terms ) ) );
		$j     = $inter / max( 1, $union );
		$bonus = $candidate_terms ? 0.05 * count( array_intersect( $stems, $candidate_terms ) ) / count( $candidate_terms ) : 0;
		return $j + $bonus;
	}

	/**
	 * Longest contiguous 2-6 word span containing ≥1 target title stem, not inside an existing link/code.
	 *
	 * @param string   $sentence Sentence.
	 * @param string[] $title_terms Title stems.
	 * @param string   $target_title Title.
	 * @param string   $lang Language.
	 * @param string   $html Paragraph HTML (to check existing anchors).
	 */
	public function anchor_span( string $sentence, array $title_terms, string $target_title, string $lang, string $html = '' ): ?string {
		$words = (array) preg_split( '/\s+/u', trim( $sentence ), -1, PREG_SPLIT_NO_EMPTY );
		$n     = count( $words );
		$stems = array();
		foreach ( $words as $i => $w ) {
			$t           = $this->tokenizer->tokenize( $w, $lang );
			$stems[ $i ] = $t ? $t[0] : '';
		}
		$hits = array();
		foreach ( $stems as $i => $s ) {
			if ( '' !== $s && in_array( $s, $title_terms, true ) ) {
				$hits[] = $i;
			}
		}
		if ( ! $hits ) {
			return null;
		}
		// Prefer the span that covers the most title stems, bounded 2-6 words, trimmed of stop-words at the edges.
		$best     = null;
		$best_cov = 0;
		foreach ( $hits as $start ) {
			for ( $len = 6; $len >= 2; $len-- ) {
				for ( $s = max( 0, $start - $len + 1 ); $s <= $start && $s + $len <= $n; $s++ ) {
					$slice = array_slice( $words, $s, $len );
					$cov   = 0;
					for ( $k = $s; $k < $s + $len; $k++ ) {
						if ( in_array( $k, $hits, true ) ) {
							++$cov;
						}
					}
					if ( $cov > $best_cov || ( $cov === $best_cov && null !== $best && $len < count( preg_split( '/\s+/', $best ) ) ) ) {
						$candidate = self::trim_span( $slice, $stems, $s );
						if ( null !== $candidate ) {
							$best     = $candidate;
							$best_cov = $cov;
						}
					}
				}
			}
		}
		if ( null === $best ) {
			return null;
		}
		$best = trim( $best, " \t\n\r\0\x0B.,;:!?\"'()[]“”‘’" );
		if ( mb_strlen( $best ) < 3 ) {
			return null;
		}
		if ( '' !== $html && $this->inside_existing_link( $html, $best ) ) {
			return null;
		}
		return $best;
	}

	/**
	 * Trim leading/trailing stop-words (empty stems) from a span; keep ≥1 word.
	 *
	 * @param string[] $slice Words.
	 * @param array    $stems Stems by index.
	 * @param int      $offset Offset.
	 */
	private static function trim_span( array $slice, array $stems, int $offset ): ?string {
		$start = 0;
		$end   = count( $slice ) - 1;
		while ( $start < $end && '' === $stems[ $offset + $start ] ) {
			++$start;
		}
		while ( $end > $start && '' === $stems[ $offset + $end ] ) {
			--$end;
		}
		$words = array_slice( $slice, $start, $end - $start + 1 );
		if ( ! $words ) {
			return null;
		}
		return implode( ' ', $words );
	}

	/**
	 * Whether the anchor text (first occurrence) already sits inside <a>, <code>, <kbd> or a heading.
	 *
	 * @param string $html HTML.
	 * @param string $anchor Anchor.
	 */
	public function inside_existing_link( string $html, string $anchor ): bool {
		$pos = mb_stripos( $html, $anchor );
		if ( false === $pos ) {
			return false;
		}
		$before = mb_substr( $html, 0, $pos );
		foreach ( array( 'a', 'code', 'kbd', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'button' ) as $tag ) {
			$open  = preg_match_all( '/<' . $tag . '\b[^>]*>/i', $before );
			$close = preg_match_all( '/<\/' . $tag . '>/i', $before );
			if ( $open > $close ) {
				return true;
			}
		}
		return false;
	}
}
