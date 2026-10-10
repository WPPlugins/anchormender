<?php
/**
 * Link graph reports.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\LinkRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Inbound/outbound counts, orphans, anchor distribution.
 */
class LinkGraph {

	/**
	 * Columns the report can be sorted by.
	 */
	const ORDERBY = array( 'title', 'inbound', 'outbound', 'modified', 'post_type' );

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private $links;

	/**
	 * Indexer.
	 *
	 * @var Indexer
	 */
	private $indexer;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Links.
	 * @param Indexer        $indexer Indexer.
	 */
	public function __construct( LinkRepository $links, Indexer $indexer ) {
		$this->links   = $links;
		$this->indexer = $indexer;
	}

	/**
	 * Report rows.
	 *
	 * @param array $args post_type, filter (orphans|low|all), search, orderby (see ORDERBY), order (ASC|DESC), page, per_page.
	 * @return array{items:array, total:int, summary:array}
	 */
	public function report( array $args = array() ): array {
		$args     = wp_parse_args(
			$args,
			array(
				'post_type' => '',
				'filter'    => 'all',
				'search'    => '',
				'orderby'   => 'inbound',
				'order'     => 'ASC',
				'page'      => 1,
				'per_page'  => 50,
			)
		);
		$ids      = $this->indexer->eligible_ids();
		$inbound  = $this->links->inbound_counts();
		$outbound = $this->links->outbound_counts();
		$rows     = array();
		$summary  = array(
			'total'   => 0,
			'orphans' => 0,
			'low'     => 0,
		);
		$posts    = $ids ? get_posts(
			array(
				'post__in'               => $ids,
				'post_type'              => 'any',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'orderby'                => 'post__in',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		) : array();
		foreach ( $posts as $post ) {
			$in  = (int) ( $inbound[ $post->ID ] ?? 0 );
			$out = (int) ( $outbound[ $post->ID ] ?? 0 );
			++$summary['total'];
			if ( 0 === $in ) {
				++$summary['orphans'];
			}
			if ( $in < 2 ) {
				++$summary['low'];
			}
			if ( '' !== $args['post_type'] && $post->post_type !== $args['post_type'] ) {
				continue;
			}
			if ( 'orphans' === $args['filter'] && $in > 0 ) {
				continue;
			}
			if ( 'low' === $args['filter'] && $in >= 2 ) {
				continue;
			}
			if ( '' !== $args['search'] && false === mb_stripos( $post->post_title, $args['search'] ) ) {
				continue;
			}
			$rows[] = array(
				'post_id'   => $post->ID,
				'title'     => $post->post_title,
				'post_type' => $post->post_type,
				'inbound'   => $in,
				'outbound'  => $out,
				'orphan'    => 0 === $in,
				'modified'  => $post->post_modified_gmt,
				'permalink' => get_permalink( $post ),
				'edit_link' => get_edit_post_link( $post->ID, 'raw' ),
			);
		}
		$key  = in_array( $args['orderby'], self::ORDERBY, true ) ? $args['orderby'] : 'inbound';
		$desc = 'DESC' === strtoupper( (string) $args['order'] );
		usort(
			$rows,
			static function ( $a, $b ) use ( $key, $desc ) {
				$c = is_string( $a[ $key ] ) ? strcasecmp( $a[ $key ], $b[ $key ] ) : $a[ $key ] <=> $b[ $key ];
				if ( 0 === $c ) {
					$c = $a['post_id'] <=> $b['post_id'];
				}
				return $desc ? -$c : $c;
			}
		);
		$total    = count( $rows );
		$per_page = max( 1, min( 500, (int) $args['per_page'] ) );
		$offset   = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;
		return array(
			'items'   => array_slice( $rows, $offset, $per_page ),
			'total'   => $total,
			'summary' => $summary,
		);
	}

	/**
	 * Anchor distribution warnings: targets where one anchor > 60% of ≥5 inbound.
	 *
	 * @param int $limit Limit.
	 */
	public function over_optimised( int $limit = 100 ): array {
		$out = array();
		foreach ( $this->links->inbound_counts() as $target_id => $count ) {
			if ( $count < 5 ) {
				continue;
			}
			$anchors = $this->links->anchors_for( (int) $target_id );
			if ( ! $anchors ) {
				continue;
			}
			$top   = array_key_first( $anchors );
			$total = array_sum( $anchors );
			if ( $total > 0 && $anchors[ $top ] / $total > 0.6 ) {
				$out[] = array(
					'target_id' => (int) $target_id,
					'title'     => get_the_title( (int) $target_id ),
					'anchor'    => $top,
					'share'     => round( $anchors[ $top ] / $total * 100 ),
					'inbound'   => $count,
				);
			}
			if ( count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Detail for one post.
	 *
	 * @param int $post_id Post.
	 */
	public function detail( int $post_id ): array {
		$inbound = $this->links->inbound( $post_id );
		foreach ( $inbound as &$row ) {
			$row['source_id'] = (int) $row['source_id'];
			$row['edit_link'] = get_edit_post_link( $row['source_id'], 'raw' );
		}
		unset( $row );
		$outbound = $this->links->outbound( $post_id );
		foreach ( $outbound as &$row ) {
			$row['target_id'] = (int) $row['target_id'];
			$row['broken']    = 'publish' !== (string) $row['post_status'];
		}
		unset( $row );
		return array(
			'inbound'  => $inbound,
			'outbound' => $outbound,
			'anchors'  => $this->links->anchors_for( $post_id ),
			'indexed'  => $this->indexer->is_indexed( $post_id ),
		);
	}
}
