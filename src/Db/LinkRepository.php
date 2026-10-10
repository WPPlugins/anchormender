<?php
/**
 * Internal link graph.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * The anchormender_links table.
 */
class LinkRepository {

	/**
	 * Replace all outgoing links of a source.
	 *
	 * @param int   $source_id Source.
	 * @param array $links List of [target_id, anchor].
	 */
	public function replace( int $source_id, array $links ): void {
		global $wpdb;
		$existing = $wpdb->get_results( $wpdb->prepare( 'SELECT target_id, anchor, added_by FROM %i WHERE source_id = %d', Schema::table( 'links' ), $source_id ), ARRAY_A );
		$added_by = array();
		foreach ( (array) $existing as $e ) {
			$added_by[ $e['target_id'] . '|' . $e['anchor'] ] = $e['added_by'];
		}
		$wpdb->delete( Schema::table( 'links' ), array( 'source_id' => $source_id ) );
		$seen = array();
		foreach ( $links as $link ) {
			$target = (int) $link[0];
			$anchor = mb_substr( trim( (string) ( $link[1] ?? '' ) ), 0, 255 );
			$key    = $target . '|' . $anchor;
			if ( $target <= 0 || $target === $source_id || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$wpdb->insert(
				Schema::table( 'links' ),
				array(
					'source_id'  => $source_id,
					'target_id'  => $target,
					'anchor'     => $anchor,
					'added_by'   => $added_by[ $key ] ?? 'existing',
					'created_at' => current_time( 'mysql', true ),
				)
			);
		}
	}

	/**
	 * Mark a link as added by Anchormender.
	 *
	 * @param int    $source_id Source.
	 * @param int    $target_id Target.
	 * @param string $anchor Anchor.
	 */
	public function mark_added( int $source_id, int $target_id, string $anchor ): void {
		global $wpdb;
		$anchor = mb_substr( trim( $anchor ), 0, 255 );
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (source_id, target_id, anchor, added_by, created_at) VALUES (%d, %d, %s, %s, %s) ON DUPLICATE KEY UPDATE added_by = VALUES(added_by)', Schema::table( 'links' ), $source_id, $target_id, $anchor, 'anchormender', current_time( 'mysql', true ) ) );
	}

	/**
	 * Targets linked from a source.
	 *
	 * @param int $source_id Source.
	 * @return int[]
	 */
	public function targets_of( int $source_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT target_id FROM %i WHERE source_id = %d', Schema::table( 'links' ), $source_id ) ) );
	}

	/**
	 * Inbound rows for a target.
	 *
	 * @param int $target_id Target.
	 * @param int $limit     Maximum rows.
	 */
	public function inbound( int $target_id, int $limit = 100 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.source_id, l.anchor, l.added_by, p.post_title FROM %i l INNER JOIN {$wpdb->posts} p ON p.ID = l.source_id WHERE l.target_id = %d AND p.post_status = 'publish' ORDER BY l.created_at DESC LIMIT %d", Schema::table( 'links' ), $target_id, $limit ), ARRAY_A );
	}

	/**
	 * Outbound rows for a source.
	 *
	 * @param int $source_id Source.
	 * @param int $limit     Maximum rows.
	 */
	public function outbound( int $source_id, int $limit = 100 ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.target_id, l.anchor, l.added_by, p.post_title, p.post_status FROM %i l LEFT JOIN {$wpdb->posts} p ON p.ID = l.target_id WHERE l.source_id = %d ORDER BY l.created_at DESC LIMIT %d", Schema::table( 'links' ), $source_id, $limit ), ARRAY_A );
	}

	/**
	 * Distinct inbound source count per target for a set of targets.
	 *
	 * @param int[] $ids Ids.
	 * @return array<int,int>
	 */
	public function inbound_counts( array $ids = array() ): array {
		global $wpdb;
		if ( $ids ) {
			$ids  = array_map( 'intval', $ids );
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.target_id, COUNT(DISTINCT l.source_id) AS c FROM %i l INNER JOIN {$wpdb->posts} p ON p.ID = l.source_id AND p.post_status = 'publish' WHERE l.target_id IN (" . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') GROUP BY l.target_id', array_merge( array( Schema::table( 'links' ) ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT l.target_id, COUNT(DISTINCT l.source_id) AS c FROM %i l INNER JOIN {$wpdb->posts} p ON p.ID = l.source_id AND p.post_status = 'publish' GROUP BY l.target_id", Schema::table( 'links' ) ), ARRAY_A );
		}
		$out = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['target_id'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Distinct outbound target count per source.
	 *
	 * @return array<int,int>
	 */
	public function outbound_counts(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source_id, COUNT(DISTINCT target_id) AS c FROM %i GROUP BY source_id', Schema::table( 'links' ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['source_id'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Anchor distribution for a target: anchor => count.
	 *
	 * @param int $target_id Target.
	 * @return array<string,int>
	 */
	public function anchors_for( int $target_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT LOWER(l.anchor) AS a, COUNT(*) AS c FROM %i l INNER JOIN {$wpdb->posts} p ON p.ID = l.source_id AND p.post_status = 'publish' WHERE l.target_id = %d GROUP BY LOWER(l.anchor) ORDER BY c DESC", Schema::table( 'links' ), $target_id ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (string) $r['a'] ] = (int) $r['c'];
		}
		return $out;
	}

	/**
	 * Links whose target post is missing / not published.
	 */
	public function broken(): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT l.source_id, l.target_id, l.anchor, s.post_title AS source_title, t.post_status AS target_status, t.post_title AS target_title FROM %i l INNER JOIN {$wpdb->posts} s ON s.ID = l.source_id AND s.post_status = 'publish' LEFT JOIN {$wpdb->posts} t ON t.ID = l.target_id WHERE t.ID IS NULL OR t.post_status <> 'publish' ORDER BY l.source_id LIMIT 500", Schema::table( 'links' ) ), ARRAY_A );
	}

	/**
	 * Remove a post from both sides.
	 *
	 * @param int $post_id Post.
	 */
	public function remove( int $post_id ): void {
		global $wpdb;
		$wpdb->delete( Schema::table( 'links' ), array( 'source_id' => $post_id ) );
	}

	/**
	 * Count of links added by Anchormender.
	 */
	public function added_count(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE added_by = 'anchormender'", Schema::table( 'links' ) ) );
	}
}
