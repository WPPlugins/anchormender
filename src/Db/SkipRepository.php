<?php
/**
 * Skipped suggestions.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * The anchormender_skips table.
 */
class SkipRepository {

	/**
	 * Skip.
	 *
	 * @param int $post_id Source.
	 * @param int $target_id Target.
	 */
	public function add( int $post_id, int $target_id ): void {
		global $wpdb;
		$wpdb->replace(
			Schema::table( 'skips' ),
			array(
				'post_id'   => $post_id,
				'target_id' => $target_id,
				'user_id'   => get_current_user_id(),
			)
		);
	}

	/**
	 * Unskip.
	 *
	 * @param int $post_id Source.
	 * @param int $target_id Target.
	 */
	public function remove( int $post_id, int $target_id ): bool {
		global $wpdb;
		return (bool) $wpdb->delete(
			Schema::table( 'skips' ),
			array(
				'post_id'   => $post_id,
				'target_id' => $target_id,
			)
		);
	}

	/**
	 * Skipped targets for a post.
	 *
	 * @param int $post_id Source.
	 * @return int[]
	 */
	public function for_post( int $post_id ): array {
		global $wpdb;
		return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT target_id FROM %i WHERE post_id = %d', Schema::table( 'skips' ), $post_id ) ) );
	}
}
