<?php
/**
 * Bulk apply jobs.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * The anchormender_bulk_jobs table.
 */
class BulkJobRepository {

	/**
	 * Create.
	 *
	 * @param array $items Items: [source_id, target_id, anchor, sentence].
	 */
	public function create( array $items ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'bulk_jobs' ),
			array(
				'user_id'    => get_current_user_id(),
				'status'     => 'pending',
				'total'      => count( $items ),
				'done'       => 0,
				'items'      => wp_json_encode( array_values( $items ) ),
				'results'    => wp_json_encode( array() ),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Find.
	 *
	 * @param int $id Job.
	 */
	public function find( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Schema::table( 'bulk_jobs' ), $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		$row['id']      = (int) $row['id'];
		$row['user_id'] = (int) $row['user_id'];
		$row['total']   = (int) $row['total'];
		$row['done']    = (int) $row['done'];
		$row['items']   = (array) json_decode( (string) $row['items'], true );
		$row['results'] = (array) json_decode( (string) $row['results'], true );
		return $row;
	}

	/**
	 * Update.
	 *
	 * @param int   $id Job.
	 * @param array $data Data.
	 */
	public function update( int $id, array $data ): void {
		global $wpdb;
		foreach ( array( 'items', 'results' ) as $k ) {
			if ( isset( $data[ $k ] ) && is_array( $data[ $k ] ) ) {
				$data[ $k ] = wp_json_encode( array_values( $data[ $k ] ) );
			}
		}
		$wpdb->update( Schema::table( 'bulk_jobs' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Recent jobs.
	 *
	 * @param int $limit Limit.
	 */
	public function recent( int $limit = 10 ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, user_id, status, total, done, created_at, finished_at FROM %i ORDER BY id DESC LIMIT %d', Schema::table( 'bulk_jobs' ), $limit ), ARRAY_A );
		return array_map(
			static function ( $r ) {
				foreach ( array( 'id', 'user_id', 'total', 'done' ) as $k ) {
					$r[ $k ] = (int) $r[ $k ];
				}
				return $r;
			},
			(array) $rows
		);
	}

	/**
	 * Prune old jobs.
	 *
	 * @param int $days Days.
	 */
	public function prune( int $days = 30 ): int {
		global $wpdb;
		return (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', Schema::table( 'bulk_jobs' ), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ) );
	}
}
