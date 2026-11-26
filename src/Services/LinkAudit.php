<?php
/**
 * Existing-link audit.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

use Anchormender\Db\LinkRepository;

defined( 'ABSPATH' ) || exit;

/**
 * Internal links whose target is no longer published (evaluated when the audit runs) or is noindex,
 * plus anchor problems.
 */
class LinkAudit {

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private $links;

	/**
	 * Graph.
	 *
	 * @var LinkGraph
	 */
	private $graph;

	/**
	 * Constructor.
	 *
	 * @param LinkRepository $links Links.
	 * @param LinkGraph      $graph Graph.
	 */
	public function __construct( LinkRepository $links, LinkGraph $graph ) {
		$this->links = $links;
		$this->graph = $graph;
	}

	/**
	 * Is a post marked noindex by an SEO plugin?
	 *
	 * @param int $post_id Post.
	 */
	public static function is_noindex( int $post_id ): bool {
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			return true;
		}
		$rm = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $rm ) && in_array( 'noindex', $rm, true ) ) {
			return true;
		}
		// SEOPress saves its "noindex" checkbox as 'yes'.
		if ( in_array( (string) get_post_meta( $post_id, '_seopress_robots_index', true ), array( 'yes', '1' ), true ) ) {
			return true;
		}
		return (bool) apply_filters( 'anchormender_is_noindex', false, $post_id );
	}

	/**
	 * Run the audit.
	 */
	public function run(): array {
		$broken = array();
		foreach ( $this->links->broken() as $row ) {
			$status   = (string) ( $row['target_status'] ?? '' );
			$broken[] = array(
				'source_id'    => (int) $row['source_id'],
				'source_title' => (string) $row['source_title'],
				'target_id'    => (int) $row['target_id'],
				'target_title' => (string) ( $row['target_title'] ?? '' ),
				'anchor'       => (string) $row['anchor'],
				'problem'      => '' === $status ? 'missing' : $status,
				'edit_link'    => get_edit_post_link( (int) $row['source_id'], 'raw' ),
			);
		}
		$noindex = array();
		foreach ( $this->links->inbound_counts() as $target_id => $count ) {
			if ( self::is_noindex( (int) $target_id ) ) {
				$noindex[] = array(
					'target_id' => (int) $target_id,
					'title'     => get_the_title( (int) $target_id ),
					'inbound'   => $count,
				);
			}
		}
		$generic = array();
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.source_id, l.target_id, l.anchor, p.post_title FROM %i l INNER JOIN {$wpdb->posts} p ON p.ID = l.source_id AND p.post_status = 'publish' LIMIT 5000", \Anchormender\Db\Schema::table( 'links' ) ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			if ( AnchorQuality::is_generic( (string) $r['anchor'] ) ) {
				$generic[] = array(
					'source_id'    => (int) $r['source_id'],
					'source_title' => (string) $r['post_title'],
					'target_id'    => (int) $r['target_id'],
					'anchor'       => (string) $r['anchor'],
					'suggestion'   => AnchorQuality::suggest_from_title( get_the_title( (int) $r['target_id'] ) ),
					'edit_link'    => get_edit_post_link( (int) $r['source_id'], 'raw' ),
				);
			}
			if ( count( $generic ) >= 200 ) {
				break;
			}
		}
		$result = array(
			'broken'         => $broken,
			'noindex'        => $noindex,
			'generic'        => $generic,
			'over_optimised' => $this->graph->over_optimised(),
			'ran_at'         => time(),
		);
		update_option( 'anchormender_audit_results', $result, false );
		return $result;
	}

	/**
	 * Last results.
	 */
	public function last(): ?array {
		$r = get_option( 'anchormender_audit_results' );
		return is_array( $r ) ? $r : null;
	}
}
