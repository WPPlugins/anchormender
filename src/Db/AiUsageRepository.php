<?php
/**
 * AI usage log.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Table anchormender_ai_usage.
 */
class AiUsageRepository {

	/**
	 * Log.
	 *
	 * @param string $feature Feature.
	 * @param int    $tokens_in In.
	 * @param int    $tokens_out Out.
	 */
	public function log( string $feature, int $tokens_in, int $tokens_out ): void {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'ai_usage' ),
			array(
				'feature'    => substr( $feature, 0, 40 ),
				'tokens_in'  => $tokens_in,
				'tokens_out' => $tokens_out,
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Totals for the last N days.
	 *
	 * @param int $days Days.
	 * @return array{calls:int, tokens_in:int, tokens_out:int}
	 */
	public function totals( int $days = 30 ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS calls, COALESCE(SUM(tokens_in),0) AS tokens_in, COALESCE(SUM(tokens_out),0) AS tokens_out FROM %i WHERE created_at >= %s', Schema::table( 'ai_usage' ), gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ) ), ARRAY_A );
		return array(
			'calls'      => (int) ( $row['calls'] ?? 0 ),
			'tokens_in'  => (int) ( $row['tokens_in'] ?? 0 ),
			'tokens_out' => (int) ( $row['tokens_out'] ?? 0 ),
		);
	}
}
