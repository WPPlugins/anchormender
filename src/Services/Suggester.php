<?php
/**
 * Link target suggestions.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\DocRepository;
use Anchormender\Db\KeywordRepository;
use Anchormender\Db\LinkRepository;
use Anchormender\Db\SkipRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Candidate retrieval via postings, cosine over tf-idf, boosts, exclusions.
 */
class Suggester {

	/**
	 * Docs.
	 *
	 * @var DocRepository
	 */
	private $docs;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private $links;

	/**
	 * Skips.
	 *
	 * @var SkipRepository
	 */
	private $skips;

	/**
	 * Indexer.
	 *
	 * @var Indexer
	 */
	private $indexer;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Target keyword matching (null: keywords off).
	 *
	 * @var KeywordMatcher|null
	 */
	private $keyword_matcher;

	/**
	 * Target keywords.
	 *
	 * @var KeywordRepository|null
	 */
	private $keywords;

	/**
	 * Constructor.
	 *
	 * @param DocRepository          $docs Docs.
	 * @param LinkRepository         $links Links.
	 * @param SkipRepository         $skips Skips.
	 * @param Indexer                $indexer Indexer.
	 * @param Settings               $settings Settings.
	 * @param KeywordMatcher|null    $keyword_matcher Target keyword matching.
	 * @param KeywordRepository|null $keywords Target keywords.
	 */
	public function __construct( DocRepository $docs, LinkRepository $links, SkipRepository $skips, Indexer $indexer, Settings $settings, ?KeywordMatcher $keyword_matcher = null, ?KeywordRepository $keywords = null ) {
		$this->docs            = $docs;
		$this->links           = $links;
		$this->skips           = $skips;
		$this->indexer         = $indexer;
		$this->settings        = $settings;
		$this->keyword_matcher = $keyword_matcher;
		$this->keywords        = $keywords;
	}

	/**
	 * Build a query vector for arbitrary content (live editor snapshot) or the stored post.
	 *
	 * @param \WP_Post $post Post (may carry unsaved content).
	 * @param string   $lang Language.
	 * @return array{vector:array<string,float>, title_terms:string[]}
	 */
	public function query_vector( \WP_Post $post, string $lang ): array {
		$a      = $this->indexer->analyze( $post, $lang );
		$counts = $a['counts'];
		arsort( $counts );
		$counts = array_slice( $counts, 0, Indexer::MAX_TERMS, true );
		$vector = array();
		foreach ( $counts as $term => $c ) {
			$vector[ $term ] = 1 + log( $c );
		}
		return array(
			'vector'      => $vector,
			'title_terms' => $a['title_terms'],
		);
	}

	/**
	 * Suggest targets for a source post.
	 *
	 * Target-keyword suggestions (other posts' phrases found in the source's linkable text) come first,
	 * longest phrase first, and carry keyword => true, the phrase and a ready placement whose anchor is the
	 * phrase as written in the source. Similarity suggestions follow; a target suggested by keyword is not
	 * repeated among them. Both obey the same exclusions.
	 *
	 * @param \WP_Post $post Source (content may be a live snapshot).
	 * @param array    $opts limit, min_score (0-100, similarity only), exclude (ids), include_linked, keywords (bool, default true).
	 * @return array[] target_id, score (0-100), title, permalink, shared_terms, reasons, keyword; keyword suggestions add phrase and placement.
	 */
	public function suggest( \WP_Post $post, array $opts = array() ): array {
		$limit   = (int) ( $opts['limit'] ?? $this->settings->get( 'max_suggestions', 15 ) );
		$lang    = Language::of_post( $post->ID > 0 ? $post->ID : 0 );
		$lang    = $post->ID > 0 ? $lang : substr( get_locale(), 0, 2 );
		$exclude = array_map( 'intval', (array) ( $opts['exclude'] ?? array() ) );
		$exclude = array_merge( $exclude, array( (int) $post->ID ), $this->skips->for_post( (int) $post->ID ), array_map( 'intval', (array) $this->settings->get( 'excluded_ids', array() ) ) );
		$never   = array_map( 'intval', (array) get_post_meta( (int) $post->ID, '_anchormender_no_link_to', true ) );
		$exclude = array_merge( $exclude, $never );
		if ( empty( $opts['include_linked'] ) && $post->ID > 0 ) {
			$exclude = array_merge( $exclude, $this->links->targets_of( (int) $post->ID ) );
		}
		$keyword = ( $opts['keywords'] ?? true ) ? $this->keyword_suggestions( $post, $lang, $exclude ) : array();
		$taken   = array_column( $keyword, 'target_id' );
		$scored  = array();
		foreach ( $this->similar( $post, $lang, $exclude, $opts ) as $s ) {
			if ( ! in_array( (int) $s['target_id'], $taken, true ) ) {
				$s['keyword'] = false;
				$scored[]     = $s;
			}
		}
		$out = array();
		foreach ( array_slice( array_merge( $keyword, $scored ), 0, max( 1, $limit ) ) as $s ) {
			$s['title']     = get_the_title( $s['target_id'] );
			$s['permalink'] = get_permalink( $s['target_id'] );
			$s['post_type'] = get_post_type( $s['target_id'] );
			$out[]          = $s;
		}
		return $out;
	}

	/**
	 * Similarity candidates (cosine over tf-idf plus boosts), best first, after the anchormender_candidates filter.
	 *
	 * @param \WP_Post $post Source.
	 * @param string   $lang Language.
	 * @param int[]    $exclude Ids to leave out.
	 * @param array    $opts Options (min_score).
	 * @return array[]
	 */
	private function similar( \WP_Post $post, string $lang, array $exclude, array $opts ): array {
		$min = (float) ( $opts['min_score'] ?? $this->settings->get( 'min_score', 12 ) ) / 100;
		$q   = $this->query_vector( $post, $lang );
		if ( ! $q['vector'] ) {
			return array();
		}
		$n  = max( 1, $this->docs->count( Language::multilingual() ? $lang : '' ) );
		$df = $this->docs->df( array_keys( $q['vector'] ) );
		// IDF-weight the query vector.
		$qv = array();
		foreach ( $q['vector'] as $term => $tf ) {
			$d           = max( 1, (int) ( $df[ $term ] ?? 0 ) );
			$qv[ $term ] = $tf * log( 1 + $n / $d );
		}
		arsort( $qv );
		$top   = array_slice( array_keys( $qv ), 0, 40 );
		$qnorm = sqrt(
			array_sum(
				array_map(
					static function ( $v ) {
						return $v * $v;
					},
					$qv
				)
			)
		);
		$cands = $this->docs->candidates( $top, 2, 500, Language::multilingual() ? $lang : '' );
		$cands = array_diff_key( $cands, array_flip( $exclude ) );
		if ( ! $cands ) {
			return array();
		}
		$docs   = $this->docs->find_many( array_keys( $cands ) );
		$src_tx = $post->ID > 0 ? $this->taxonomy_terms( (int) $post->ID ) : array();
		$scored = array();
		foreach ( $docs as $id => $doc ) {
			if ( '1' === (string) get_post_meta( $id, '_anchormender_never_suggest', true ) ) {
				continue;
			}
			// Cosine over shared terms with idf weighting on both sides.
			$dot = 0.0;
			$dn  = 0.0;
			foreach ( $doc['vector'] as $term => $tf ) {
				$d   = max( 1, (int) ( $df[ $term ] ?? 1 ) );
				$w   = $tf * log( 1 + $n / $d );
				$dn += $w * $w;
				if ( isset( $qv[ $term ] ) ) {
					$dot += $qv[ $term ] * $w;
				}
			}
			$cos = ( $qnorm > 0 && $dn > 0 ) ? $dot / ( $qnorm * sqrt( $dn ) ) : 0.0;
			if ( $cos <= 0 ) {
				continue;
			}
			$shared_title = array_values( array_intersect( $doc['title_terms'], array_keys( $qv ) ) );
			$boost        = 0.0;
			$reasons      = array();
			if ( $shared_title ) {
				$boost    += min( 0.15, 0.05 * count( $shared_title ) );
				$reasons[] = 'title';
			}
			if ( $src_tx && array_intersect( $src_tx, $this->taxonomy_terms( $id ) ) ) {
				$boost    += 0.10;
				$reasons[] = 'taxonomy';
			}
			$age_days = max( 0, ( time() - (int) strtotime( (string) get_post_field( 'post_modified_gmt', $id ) . ' UTC' ) ) / DAY_IN_SECONDS );
			$boost   += max( 0.0, 0.03 - $age_days / 36500 );
			// Cosine over short TF-IDF vectors rarely exceeds 0.4; stretch it so the 0-100 scale is readable.
			$score = min( 1.0, 2.5 * $cos + $boost );
			if ( $score < $min ) {
				continue;
			}
			$scored[] = array(
				'target_id'    => $id,
				'score'        => (int) round( $score * 100 ),
				'cosine'       => round( $cos, 3 ),
				'shared_terms' => array_slice( array_keys( array_intersect_key( $doc['vector'], $qv ) ), 0, 8 ),
				'title_terms'  => $doc['title_terms'],
				'reasons'      => $reasons,
			);
		}
		usort(
			$scored,
			static function ( $a, $b ) {
				return $b['score'] <=> $a['score'] ?: $a['target_id'] <=> $b['target_id'];
			}
		);
		return (array) apply_filters( 'anchormender_candidates', $scored, $post );
	}

	/**
	 * Keyword suggestions for a source: one per target (its longest matching phrase), exclusions applied.
	 *
	 * @param \WP_Post $post Source.
	 * @param string   $lang Language.
	 * @param int[]    $exclude Ids to leave out.
	 * @return array[]
	 */
	private function keyword_suggestions( \WP_Post $post, string $lang, array $exclude ): array {
		if ( ! $this->keyword_matcher ) {
			return array();
		}
		$out = array();
		foreach ( $this->keyword_matcher->find( $post, (string) $post->post_content, $lang ) as $hit ) {
			$id = (int) $hit['target_id'];
			if ( isset( $out[ $id ] ) || in_array( $id, $exclude, true ) || '1' === (string) get_post_meta( $id, '_anchormender_never_suggest', true ) ) {
				continue;
			}
			$out[ $id ] = self::keyword_item( $id, $hit );
		}
		return array_values( $out );
	}

	/**
	 * Suggestion entry for a keyword hit.
	 *
	 * @param int   $id Target id (or source id for link-from entries).
	 * @param array $hit KeywordMatcher hit.
	 */
	private static function keyword_item( int $id, array $hit ): array {
		return array(
			'target_id'    => $id,
			'score'        => 100,
			'cosine'       => 0.0,
			'shared_terms' => array(),
			'title_terms'  => array(),
			'reasons'      => array( 'keyword' ),
			'keyword'      => true,
			'phrase'       => (string) $hit['phrase'],
			'placement'    => array(
				'paragraph_index' => (int) $hit['paragraph'],
				'paragraph_hash'  => (string) $hit['paragraph_hash'],
				'sentence'        => (string) $hit['sentence'],
				'anchor'          => (string) $hit['anchor'],
				'score'           => 1.0,
			),
		);
	}

	/**
	 * Posts that could link *to* the given post ("link from"): candidates whose vector matches, reverse direction.
	 *
	 * Posts built with a page builder are left out: Anchormender does not insert links into them.
	 *
	 * @param \WP_Post $post Target.
	 * @param int      $limit Limit.
	 */
	public function link_from( \WP_Post $post, int $limit = 10 ): array {
		$out   = $this->keyword_sources( $post, $limit );
		$taken = array_column( $out, 'source_id' );
		if ( count( $out ) >= $limit ) {
			return $out;
		}
		$cands = $this->suggest(
			$post,
			array(
				'limit'          => $limit * 3,
				'include_linked' => true,
				'keywords'       => false,
			)
		);
		foreach ( $cands as $c ) {
			$source = (int) $c['target_id'];
			if ( in_array( $source, $taken, true ) ) {
				continue;
			}
			if ( in_array( (int) $post->ID, $this->links->targets_of( $source ), true ) ) {
				continue; // Already links here.
			}
			if ( in_array( (int) $post->ID, array_map( 'intval', (array) get_post_meta( $source, '_anchormender_no_link_to', true ) ), true ) ) {
				continue;
			}
			if ( Builders::is_builder_post( $source ) ) {
				continue; // Links are never inserted into page builder content.
			}
			$c['source_id'] = $source;
			$out[]          = $c;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Posts whose linkable text contains one of this post's target keywords, longest phrase first.
	 *
	 * Sources that already link here, never link here, skipped this post or are built with a page builder
	 * are left out, as are all sources when this post is set to never be suggested.
	 *
	 * @param \WP_Post $post Target.
	 * @param int      $limit Limit.
	 * @return array[] source_id, target_id (the source, for callers of suggest()), score, keyword, phrase, placement.
	 */
	private function keyword_sources( \WP_Post $post, int $limit ): array {
		if ( ! $this->keyword_matcher || ! $this->keywords || $post->ID < 1 || '1' === (string) get_post_meta( (int) $post->ID, '_anchormender_never_suggest', true ) ) {
			return array();
		}
		$phrases = KeywordMatcher::filter_phrases( $this->keywords->for_post( (int) $post->ID ), (int) $post->ID );
		if ( ! $phrases ) {
			return array();
		}
		$entries = array();
		foreach ( $phrases as $phrase ) {
			$entries[] = array(
				'target_id' => (int) $post->ID,
				'phrase'    => $phrase,
			);
		}
		$lang  = Language::multilingual() ? Language::of_post( (int) $post->ID ) : '';
		$found = array();
		foreach ( $this->keywords->posts_containing( $phrases, (int) $post->ID, $lang, max( 50, $limit * 5 ) ) as $order => $source ) {
			if ( in_array( (int) $post->ID, $this->links->targets_of( $source ), true )
				|| in_array( (int) $post->ID, array_map( 'intval', (array) get_post_meta( $source, '_anchormender_no_link_to', true ) ), true )
				|| in_array( (int) $post->ID, $this->skips->for_post( $source ), true )
				|| Builders::is_builder_post( $source ) ) {
				continue;
			}
			$hits = $this->keyword_matcher->scan( (string) get_post_field( 'post_content', $source ), $entries );
			if ( ! $hits ) {
				continue;
			}
			$item              = self::keyword_item( $source, $hits[0] );
			$item['source_id'] = $source;
			$item['_order']    = array( mb_strlen( (string) $hits[0]['phrase'], 'UTF-8' ), $order );
			$found[]           = $item;
		}
		usort(
			$found,
			static function ( $a, $b ) {
				return $b['_order'][0] <=> $a['_order'][0] ?: $a['_order'][1] <=> $b['_order'][1];
			}
		);
		$out = array();
		foreach ( array_slice( $found, 0, max( 1, $limit ) ) as $item ) {
			unset( $item['_order'] );
			$out[] = $item;
		}
		return $out;
	}

	/**
	 * Term ids across public taxonomies.
	 *
	 * @param int $post_id Post.
	 * @return int[]
	 */
	private function taxonomy_terms( int $post_id ): array {
		$ids = array();
		foreach ( get_object_taxonomies( (string) get_post_type( $post_id ) ) as $tax ) {
			$objects = wp_get_object_terms( $post_id, $tax );
			if ( ! is_array( $objects ) ) {
				continue;
			}
			foreach ( $objects as $term ) {
				if ( ! TextExtractor::is_default_term( $term ) ) {
					$ids[] = (int) $term->term_id;
				}
			}
		}
		return $ids;
	}
}
