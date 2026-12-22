<?php
/**
 * TF-IDF indexer.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\DocRepository;
use Anchormender\Db\KeywordRepository;
use Anchormender\Db\LinkRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Builds document vectors (top 150 terms, field-weighted tf), updates df/postings and the link graph.
 */
class Indexer {

	const MAX_TERMS = 150;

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
	 * Link resolver.
	 *
	 * @var LinkResolver
	 */
	private $resolver;

	/**
	 * Target keywords (removed with the post's index entry).
	 *
	 * @var KeywordRepository|null
	 */
	private $keywords;

	/**
	 * Constructor.
	 *
	 * @param DocRepository          $docs Docs.
	 * @param LinkRepository         $links Links.
	 * @param Tokenizer              $tokenizer Tokenizer.
	 * @param Settings               $settings Settings.
	 * @param LinkResolver           $resolver Resolver.
	 * @param KeywordRepository|null $keywords Target keywords.
	 */
	public function __construct( DocRepository $docs, LinkRepository $links, Tokenizer $tokenizer, Settings $settings, LinkResolver $resolver, ?KeywordRepository $keywords = null ) {
		$this->docs      = $docs;
		$this->links     = $links;
		$this->tokenizer = $tokenizer;
		$this->settings  = $settings;
		$this->resolver  = $resolver;
		$this->keywords  = $keywords;
	}

	/**
	 * Eligible post ids.
	 *
	 * @return int[]
	 */
	public function eligible_ids(): array {
		$types = $this->settings->post_types();
		if ( ! $types ) {
			return array();
		}
		$args     = array(
			'post_type'              => $types,
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'orderby'                => 'ID',
			'order'                  => 'ASC',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		$excluded = array_map( 'intval', (array) $this->settings->get( 'excluded_ids', array() ) );
		if ( $excluded ) {
			$args['post__not_in'] = $excluded; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in
		}
		$ids = array_map( 'intval', (array) get_posts( $args ) );
		return array_values( array_filter( $ids, array( $this, 'is_eligible' ) ) );
	}

	/**
	 * Is a post indexable?
	 *
	 * @param int $post_id Post.
	 */
	public function is_eligible( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $this->settings->post_types(), true ) ) {
			return false;
		}
		if ( in_array( $post_id, array_map( 'intval', (array) $this->settings->get( 'excluded_ids', array() ) ), true ) ) {
			return false;
		}
		$terms = array_map( 'intval', (array) $this->settings->get( 'excluded_terms', array() ) );
		if ( $terms ) {
			foreach ( get_object_taxonomies( $post->post_type ) as $tax ) {
				if ( has_term( $terms, $tax, $post ) ) {
					return false;
				}
			}
		}
		// Any password-protected post is left out, whatever cookies the process that indexes it has.
		if ( '' !== (string) $post->post_password ) {
			return false;
		}
		return ! apply_filters( 'anchormender_exclude_post', false, $post_id );
	}

	/**
	 * Raw weighted term counts for a post (title ×4, headings ×2, terms ×2, body ×1).
	 *
	 * @param \WP_Post $post Post.
	 * @param string   $lang Language.
	 * @return array{counts:array<string,float>, title_terms:string[], words:int}
	 */
	public function analyze( \WP_Post $post, string $lang ): array {
		$text        = TextExtractor::index_text( $post );
		$counts      = array();
		$title_terms = array_values( array_unique( $this->tokenizer->tokenize( $text['title'], $lang ) ) );
		foreach ( array(
			'title'    => 4.0,
			'headings' => 2.0,
			'terms'    => 2.0,
			'body'     => 1.0,
		) as $field => $weight ) {
			foreach ( $this->tokenizer->tokenize( (string) $text[ $field ], $lang ) as $t ) {
				$counts[ $t ] = ( $counts[ $t ] ?? 0 ) + $weight;
			}
		}
		return array(
			'counts'      => $counts,
			'title_terms' => $title_terms,
			'words'       => (int) $text['words'],
		);
	}

	/**
	 * Index one post (stores vector, postings, links). Returns false when not eligible (and removes it).
	 *
	 * @param int  $post_id Post.
	 * @param bool $force Re-index even when unchanged.
	 */
	public function index( int $post_id, bool $force = false ): bool {
		$post = get_post( $post_id );
		if ( ! $post || ! $this->is_eligible( $post_id ) ) {
			$this->remove( $post_id );
			return false;
		}
		$lang = Language::of_post( $post_id );
		$hash = md5( $post->post_title . '|' . $post->post_content . '|' . $lang );
		$old  = $this->docs->find( $post_id );
		if ( ! $force && $old && $old['content_hash'] === $hash ) {
			return true;
		}
		$a      = $this->analyze( $post, $lang );
		$counts = $a['counts'];
		arsort( $counts );
		$counts = array_slice( $counts, 0, self::MAX_TERMS, true );
		// Store tf (log-scaled). IDF applied at query time from df so vectors stay valid as the corpus grows.
		$vector = array();
		foreach ( $counts as $term => $c ) {
			$vector[ $term ] = round( 1 + log( $c ), 4 );
		}
		$norm = sqrt(
			array_sum(
				array_map(
					static function ( $v ) {
						return $v * $v;
					},
					$vector
				)
			)
		);
		$this->docs->store( $post_id, $lang, $a['title_terms'], $vector, $norm, $a['words'], $hash );
		if ( $this->keywords ) {
			$this->keywords->set_lang( $post_id, $lang );
		}
		$this->index_links( $post );
		return true;
	}

	/**
	 * Extract internal links from a post into the graph.
	 *
	 * A link recorded while its target was published is kept after the target is unpublished, trashed or
	 * deleted, as long as the post still has an internal link with the same anchor text that no longer
	 * resolves to a post. Its URL stops resolving at that point (trashed posts get a new slug, deleted ones
	 * are gone, drafts only resolve for users who may preview them), and without this the link audit would
	 * lose it the next time the linking post is saved or the index is rebuilt.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function index_links( \WP_Post $post ): void {
		$links      = array();
		$unresolved = array();
		if ( preg_match_all( '/<a\b[^>]*href=(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', (string) $post->post_content, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $a ) {
				$href   = html_entity_decode( $a[2], ENT_QUOTES );
				$anchor = trim( wp_strip_all_tags( $a[3] ) );
				$target = $this->resolver->resolve( $href );
				if ( $target > 0 ) {
					if ( $target !== $post->ID ) {
						$links[] = array( $target, $anchor );
					}
				} elseif ( ! $this->resolver->is_external( $href ) ) {
					$unresolved[ mb_substr( $anchor, 0, 255 ) ] = true;
				}
			}
		}
		if ( $unresolved ) {
			foreach ( $this->links->outbound( (int) $post->ID, 500 ) as $row ) {
				if ( 'publish' !== (string) ( $row['post_status'] ?? '' ) && isset( $unresolved[ (string) $row['anchor'] ] ) ) {
					$links[] = array( (int) $row['target_id'], (string) $row['anchor'] );
				}
			}
		}
		$this->links->replace( $post->ID, $links );
	}

	/**
	 * Remove a post from the index.
	 *
	 * Its target keywords go too when the post no longer exists or was in the index (it stopped being
	 * eligible); a draft that was never indexed keeps the keywords its editor set before publishing.
	 *
	 * @param int $post_id Post.
	 */
	public function remove( int $post_id ): void {
		if ( $this->keywords && ( ! get_post( $post_id ) || null !== $this->docs->find( $post_id ) ) ) {
			$this->keywords->delete( $post_id );
		}
		$this->docs->delete( $post_id );
		$this->links->remove( $post_id );
	}

	/**
	 * Ids whose content changed since indexing (or never indexed).
	 *
	 * @return int[]
	 */
	/**
	 * Whether a post has a document in the index.
	 *
	 * @param int $post_id Post.
	 */
	public function is_indexed( int $post_id ): bool {
		return null !== $this->docs->find( $post_id );
	}

	/**
	 * Eligible posts whose stored hash is missing or stale.
	 *
	 * @return int[]
	 */
	public function dirty_ids(): array {
		$hashes = $this->docs->hashes();
		$dirty  = array();
		foreach ( $this->eligible_ids() as $id ) {
			if ( ! isset( $hashes[ $id ] ) ) {
				$dirty[] = $id;
				continue;
			}
			$post = get_post( $id );
			if ( $post && md5( $post->post_title . '|' . $post->post_content . '|' . Language::of_post( $id ) ) !== $hashes[ $id ] ) {
				$dirty[] = $id;
			}
		}
		return $dirty;
	}
}
