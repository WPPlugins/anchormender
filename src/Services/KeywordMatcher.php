<?php
/**
 * Finds target keywords in post text.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\KeywordRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Scans a source's linkable paragraphs for other posts' target keywords.
 *
 * Matching is literal (no stemming), case-insensitive, Unicode aware, on word boundaries and tolerant of
 * any run of whitespace between words. Text inside links, code, keyboard input, buttons, preformatted
 * text and headings is never matched, the same text Inserter never links.
 *
 * @since 1.1.0
 */
class KeywordMatcher {

	const DEFAULT_SCAN_LIMIT = 5000;

	/**
	 * Keywords.
	 *
	 * @var KeywordRepository
	 */
	private $keywords;

	/**
	 * Paragraph extraction.
	 *
	 * @var SentenceMatcher
	 */
	private $sentences;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param KeywordRepository $keywords Keywords.
	 * @param SentenceMatcher   $sentences Paragraph extraction.
	 * @param Settings          $settings Settings.
	 */
	public function __construct( KeywordRepository $keywords, SentenceMatcher $sentences, Settings $settings ) {
		$this->keywords  = $keywords;
		$this->sentences = $sentences;
		$this->settings  = $settings;
	}

	/**
	 * How many phrases per language are scanned (those of the most recently modified posts).
	 */
	public static function scan_limit(): int {
		/**
		 * Filters how many target-keyword phrases are scanned per language. Past this number only the
		 * phrases of the most recently modified posts are used.
		 *
		 * @since 1.1.0
		 *
		 * @param int $limit Phrases scanned per language. Default 5000.
		 */
		return max( 0, (int) apply_filters( 'anchormender_keyword_scan_limit', self::DEFAULT_SCAN_LIMIT ) );
	}

	/**
	 * Apply the anchormender_target_keywords filter to one post's phrases.
	 *
	 * @param string[] $phrases Phrases.
	 * @param int      $post_id Post.
	 * @return string[]
	 */
	public static function filter_phrases( array $phrases, int $post_id ): array {
		/**
		 * Filters a post's target keywords before they are matched in other posts' text.
		 *
		 * @since 1.1.0
		 *
		 * @param string[] $phrases Phrases as stored.
		 * @param int      $post_id Post the phrases point to.
		 */
		return KeywordRepository::clean( (array) apply_filters( 'anchormender_target_keywords', $phrases, $post_id ) );
	}

	/**
	 * Target keywords of other posts found in the source's text.
	 *
	 * @param \WP_Post $source Source (its ID is never a target).
	 * @param string   $content Content to scan (stored or a live editor snapshot).
	 * @param string   $lang Source language.
	 * @return array[] target_id, phrase (as stored), anchor (as found in the source), paragraph (index),
	 *                 paragraph_hash, sentence. Longer phrases first; for one phrase, later-modified targets first.
	 */
	public function find( \WP_Post $source, string $content, string $lang ): array {
		$rows    = $this->keywords->all_for_lang( Language::multilingual() ? $lang : '', self::scan_limit() );
		$by_post = array();
		foreach ( $rows as $row ) {
			if ( (int) $row['post_id'] === (int) $source->ID ) {
				continue;
			}
			$by_post[ (int) $row['post_id'] ][] = (string) $row['phrase'];
		}
		$entries = array();
		foreach ( $by_post as $post_id => $phrases ) {
			foreach ( self::filter_phrases( $phrases, $post_id ) as $phrase ) {
				$entries[] = array(
					'target_id' => $post_id,
					'phrase'    => $phrase,
				);
			}
		}
		return $this->scan( $content, $entries );
	}

	/**
	 * Find phrases in content.
	 *
	 * @param string $content Content (blocks or classic HTML).
	 * @param array  $entries List of target_id, phrase, in priority order.
	 * @return array[] Hits; see find().
	 */
	public function scan( string $content, array $entries ): array {
		if ( ! $entries ) {
			return array();
		}
		$max   = (int) $this->settings->get( 'max_per_paragraph', 1 );
		$paras = array();
		$hay   = '';
		foreach ( $this->sentences->paragraphs( $content ) as $p ) {
			if ( $p['links'] >= $max ) {
				continue;
			}
			$nodes = self::text_nodes( (string) $p['html'] );
			if ( ! $nodes ) {
				continue;
			}
			$p['nodes'] = $nodes;
			$paras[]    = $p;
			$hay       .= ' ' . self::fold( implode( ' ', $nodes ) );
		}
		if ( ! $paras ) {
			return array();
		}
		$hits = array();
		foreach ( array_values( $entries ) as $order => $entry ) {
			$phrase = (string) $entry['phrase'];
			$norm   = KeywordRepository::normalize( $phrase );
			// Cheap substring test first; only phrases that occur somewhere get the regex.
			if ( '' === $norm || false === mb_strpos( $hay, $norm, 0, 'UTF-8' ) ) {
				continue;
			}
			$hit = $this->first_occurrence( $paras, $phrase );
			if ( null === $hit ) {
				continue;
			}
			$hits[] = array_merge(
				array(
					'target_id' => (int) $entry['target_id'],
					'phrase'    => $phrase,
				),
				$hit,
				array( '_order' => $order )
			);
		}
		usort(
			$hits,
			static function ( $a, $b ) {
				return mb_strlen( $b['phrase'], 'UTF-8' ) <=> mb_strlen( $a['phrase'], 'UTF-8' ) ?: $a['_order'] <=> $b['_order'];
			}
		);
		foreach ( $hits as &$h ) {
			unset( $h['_order'] );
		}
		unset( $h );
		return $hits;
	}

	/**
	 * Regex (delimiter /, u flag) for a phrase: literal words, any whitespace run between them, and no
	 * letter, digit or combining mark directly before or after.
	 *
	 * @param string $phrase Phrase.
	 */
	public static function pattern( string $phrase ): string {
		$words = preg_split( '/[\s\x{00A0}]+/u', KeywordRepository::tidy( $phrase ), -1, PREG_SPLIT_NO_EMPTY );
		$words = array_map(
			static function ( $w ) {
				return preg_quote( (string) $w, '/' );
			},
			(array) $words
		);
		return '/(?<![\p{L}\p{N}\p{M}])(' . implode( '(?:\s|&nbsp;|&#160;|\x{00A0})+', $words ) . ')(?![\p{L}\p{N}\p{M}])/iu';
	}

	/**
	 * First occurrence of a phrase across the paragraphs.
	 *
	 * @param array  $paras Paragraphs with text nodes.
	 * @param string $phrase Phrase.
	 * @return array|null anchor, paragraph, paragraph_hash, sentence
	 */
	private function first_occurrence( array $paras, string $phrase ): ?array {
		$pattern = self::pattern( $phrase );
		foreach ( $paras as $p ) {
			foreach ( $p['nodes'] as $node ) {
				if ( ! preg_match( $pattern, $node, $m ) ) {
					continue;
				}
				$anchor = trim( (string) preg_replace( '/(?:\s|&nbsp;|&#160;|\x{00A0})+/u', ' ', $m[1] ) );
				return array(
					'anchor'         => $anchor,
					'paragraph'      => (int) $p['index'],
					'paragraph_hash' => (string) $p['hash'],
					'sentence'       => self::sentence_for( (string) $p['text'], $anchor ),
				);
			}
		}
		return null;
	}

	/**
	 * The sentence of a paragraph that holds the anchor (whitespace collapsed); the paragraph otherwise.
	 *
	 * @param string $text Paragraph plain text.
	 * @param string $anchor Anchor.
	 */
	private static function sentence_for( string $text, string $anchor ): string {
		$text = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
		foreach ( TextExtractor::sentences( $text ) as $sentence ) {
			if ( false !== mb_stripos( $sentence, $anchor, 0, 'UTF-8' ) ) {
				return $sentence;
			}
		}
		return $text;
	}

	/**
	 * Text nodes of paragraph HTML that may take a link: outside a, code, kbd, button, pre and headings.
	 *
	 * @param string $html Paragraph HTML.
	 * @return string[] Raw (still HTML-encoded) text nodes.
	 */
	public static function text_nodes( string $html ): array {
		$parts = preg_split( '/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
		$depth = 0;
		$out   = array();
		foreach ( (array) $parts as $part ) {
			$part = (string) $part;
			if ( '<' === $part[0] ) {
				if ( preg_match( '/^<(a|code|kbd|button|pre|h[1-6])\b/i', $part ) ) {
					++$depth;
				} elseif ( preg_match( '/^<\/(a|code|kbd|button|pre|h[1-6])\s*>/i', $part ) ) {
					$depth = max( 0, $depth - 1 );
				}
				continue;
			}
			if ( 0 === $depth && '' !== trim( $part ) ) {
				$out[] = $part;
			}
		}
		return $out;
	}

	/**
	 * Lower-cased, whitespace-collapsed text for the substring pre-check.
	 *
	 * @param string $text Raw text.
	 */
	private static function fold( string $text ): string {
		return mb_strtolower( (string) preg_replace( '/(?:\s|&nbsp;|&#160;|\x{00A0})+/u', ' ', $text ), 'UTF-8' );
	}
}
