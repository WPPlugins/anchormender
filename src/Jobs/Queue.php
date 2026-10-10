<?php
/**
 * Background queue abstraction.
 *
 * @package Anchormender
 */

namespace Anchormender\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Action Scheduler when available, WP-Cron single events otherwise.
 */
final class Queue {

	const GROUP = 'anchormender';

	/**
	 * Enqueue an async action.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 * @param int    $delay Seconds.
	 */
	public static function enqueue( string $hook, array $args = array(), int $delay = 0 ): void {
		if ( self::has_pending( $hook, $args ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) && function_exists( 'as_schedule_single_action' ) ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
			} else {
				as_enqueue_async_action( $hook, $args, self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + max( 0, $delay ), $hook, $args );
	}

	/**
	 * Pending?
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	public static function has_pending( string $hook, array $args = array() ): bool {
		if ( function_exists( 'as_has_scheduled_action' ) ) {
			return (bool) as_has_scheduled_action( $hook, $args, self::GROUP );
		}
		if ( function_exists( 'as_next_scheduled_action' ) ) {
			return false !== as_next_scheduled_action( $hook, $args, self::GROUP );
		}
		return (bool) wp_next_scheduled( $hook, $args );
	}

	/**
	 * Cancel actions with specific args.
	 *
	 * @param string $hook Hook.
	 * @param array  $args Args.
	 */
	public static function cancel_args( string $hook, array $args ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook, $args, self::GROUP );
		}
		wp_clear_scheduled_hook( $hook, $args );
	}

	/**
	 * Cancel all.
	 *
	 * @param string $hook Hook.
	 */
	public static function cancel( string $hook ): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( $hook );
		}
		// wp_clear_scheduled_hook() only matches events with no args; the fallback events carry post/job ids.
		wp_unschedule_hook( $hook );
	}

	/**
	 * Run pending Action Scheduler actions for a hook synchronously (CLI / tests).
	 *
	 * @param string $hook Hook.
	 * @param int    $max Max runs.
	 */
	public static function drain( string $hook, int $max = 1000 ): int {
		$ran = 0;
		if ( ! class_exists( '\ActionScheduler' ) || ! class_exists( '\ActionScheduler_Store' ) ) {
			return 0;
		}
		$store  = \ActionScheduler_Store::instance();
		$runner = \ActionScheduler::runner();
		while ( $ran < $max ) {
			$ids = $store->query_actions(
				array(
					'hook'     => $hook,
					'status'   => \ActionScheduler_Store::STATUS_PENDING,
					'per_page' => 1,
					'orderby'  => 'action_id',
					'order'    => 'ASC',
				)
			);
			if ( ! $ids ) {
				break;
			}
			$runner->process_action( (int) $ids[0], 'Anchormender drain' );
			++$ran;
		}
		return $ran;
	}
}
