<?php
/**
 * Index build orchestration.
 *
 * @package Anchormender
 */

namespace Anchormender\Jobs;

use Anchormender\Db\DocRepository;
use Anchormender\Services\Indexer;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Full rebuild in Action Scheduler batches; single-post reindex debounced on save.
 */
class IndexManager {

	const HOOK_BATCH  = 'anchormender_index_batch';
	const HOOK_SINGLE = 'anchormender_index_single';

	/**
	 * Option used as a mutex around run_batch().
	 */
	const LOCK  = 'anchormender_batch_lock';
	const STATE = 'anchormender_index_state';

	/**
	 * Indexer.
	 *
	 * @var Indexer
	 */
	private $indexer;

	/**
	 * Docs.
	 *
	 * @var DocRepository
	 */
	private $docs;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Indexer       $indexer Indexer.
	 * @param DocRepository $docs Docs.
	 * @param Settings      $settings Settings.
	 */
	public function __construct( Indexer $indexer, DocRepository $docs, Settings $settings ) {
		$this->indexer  = $indexer;
		$this->docs     = $docs;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK_BATCH,
			function () {
				$this->run_batch();
			}
		);
		add_action(
			self::HOOK_SINGLE,
			function ( $post_id ) {
				$this->indexer->index( (int) $post_id, true );
			}
		);
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 3 );
		add_action( 'deleted_post', array( $this, 'on_deleted_post' ) );
		add_action( 'transition_post_status', array( $this, 'on_transition' ), 10, 3 );
	}

	/**
	 * State.
	 */
	public function state(): array {
		$s = get_option( self::STATE, array() );
		return is_array( $s ) ? $s : array();
	}

	/**
	 * Save state.
	 *
	 * @param array $state State.
	 */
	private function save_state( array $state ): void {
		update_option( self::STATE, $state, false );
	}

	/**
	 * Running?
	 */
	public function is_running(): bool {
		$s = $this->state();
		return 'running' === ( $s['status'] ?? '' );
	}

	/**
	 * Start a full rebuild.
	 *
	 * @param bool $async Queue batches.
	 * @param bool $clear Clear existing index first.
	 * @return int|\WP_Error Total posts.
	 */
	public function rebuild( bool $async = true, bool $clear = true ) {
		if ( $this->is_running() ) {
			return new \WP_Error( 'anchormender_index_running', __( 'An index build is already running.', 'anchormender' ) );
		}
		$ids = $this->indexer->eligible_ids();
		if ( $clear ) {
			$this->docs->clear();
		}
		$state = array(
			'status'  => 'running',
			'ids'     => $ids,
			'total'   => count( $ids ),
			'done'    => 0,
			'started' => time(),
			'batch'   => (int) $this->settings->get( 'index_batch', 100 ),
		);
		if ( ! $ids ) {
			$this->finish( $state );
			return 0;
		}
		$this->save_state( $state );
		if ( $async ) {
			Queue::enqueue( self::HOOK_BATCH );
		}
		return count( $ids );
	}

	/**
	 * Run one batch.
	 */
	public function run_batch(): int {
		// The admin poller and the Action Scheduler worker can both ask for the same batch.
		// add_option() is an INSERT, so only one of them gets the lock; a lock older than any
		// batch budget is treated as abandoned.
		if ( ! add_option( self::LOCK, time(), '', false ) ) {
			if ( time() - (int) get_option( self::LOCK ) < 120 ) {
				return 0;
			}
			update_option( self::LOCK, time(), false );
		}
		try {
			return $this->run_batch_locked();
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * Body of run_batch(), executed while holding the lock.
	 */
	private function run_batch_locked(): int {
		$state = $this->state();
		if ( 'running' !== ( $state['status'] ?? '' ) ) {
			return 0;
		}
		$size  = max( 10, (int) ( $state['batch'] ?? 100 ) );
		$ids   = array_splice( $state['ids'], 0, $size );
		$start = microtime( true );
		$limit = self::time_budget();
		$done  = 0;
		foreach ( $ids as $i => $id ) {
			$this->indexer->index( (int) $id, true );
			++$done;
			if ( microtime( true ) - $start > $limit ) {
				$state['ids']   = array_merge( array_slice( $ids, $i + 1 ), $state['ids'] );
				$state['batch'] = max( 10, (int) floor( $size / 2 ) );
				break;
			}
		}
		$state['done'] = (int) ( $state['done'] ?? 0 ) + $done;
		if ( $state['ids'] ) {
			$this->save_state( $state );
			Queue::enqueue( self::HOOK_BATCH );
		} else {
			$this->finish( $state );
		}
		return $done;
	}

	/**
	 * Seconds one batch may spend indexing before it stops and requeues the rest.
	 *
	 * 20 s by default; when PHP has a time limit (max_execution_time > 0) half of it, kept between 5 and
	 * 20 s. The anchormender_batch_time_budget filter gets the last word.
	 */
	public static function time_budget(): float {
		return (float) apply_filters( 'anchormender_batch_time_budget', self::default_time_budget( (int) ini_get( 'max_execution_time' ) ) );
	}

	/**
	 * Budget for a given PHP time limit, before the filter.
	 *
	 * @param int $max_execution_time Seconds; 0 or less means no limit.
	 */
	public static function default_time_budget( int $max_execution_time ): float {
		if ( $max_execution_time <= 0 ) {
			return 20.0;
		}
		return min( 20.0, max( 5.0, 0.5 * $max_execution_time ) );
	}

	/**
	 * Run synchronously.
	 *
	 * @param callable|null $progress (done, total).
	 */
	public function run_sync( ?callable $progress = null ): int {
		$total = 0;
		$guard = 0;
		while ( $this->is_running() && $guard++ < 100000 ) {
			$total += $this->run_batch();
			Queue::cancel( self::HOOK_BATCH );
			if ( $progress ) {
				$s = $this->state();
				$progress( (int) ( $s['done'] ?? $total ), (int) ( $s['total'] ?? $total ) );
			}
		}
		return $total;
	}

	/**
	 * Finish.
	 *
	 * @param array $state State.
	 */
	private function finish( array $state ): void {
		$this->save_state(
			array(
				'status'   => 'done',
				'total'    => (int) ( $state['total'] ?? 0 ),
				'done'     => (int) ( $state['done'] ?? 0 ),
				'started'  => (int) ( $state['started'] ?? time() ),
				'finished' => time(),
				'batch'    => (int) ( $state['batch'] ?? 100 ),
			)
		);
		do_action( 'anchormender_after_index', $state );
	}

	/**
	 * Cancel.
	 */
	public function cancel(): bool {
		if ( ! $this->is_running() ) {
			return false;
		}
		$s           = $this->state();
		$s['status'] = 'cancelled';
		unset( $s['ids'] );
		$this->save_state( $s );
		Queue::cancel( self::HOOK_BATCH );
		return true;
	}

	/**
	 * Status for UI.
	 */
	public function status(): array {
		$s = $this->state();
		return array(
			'status'   => (string) ( $s['status'] ?? 'never' ),
			'total'    => (int) ( $s['total'] ?? 0 ),
			'done'     => (int) ( $s['done'] ?? 0 ),
			'indexed'  => $this->docs->count(),
			'finished' => isset( $s['finished'] ) ? (int) $s['finished'] : null,
			'dirty'    => 'running' === ( $s['status'] ?? '' ) ? 0 : count( $this->indexer->dirty_ids() ),
			'running'  => $this->is_running(),
			'pending'  => Queue::has_pending( self::HOOK_BATCH ),
		);
	}

	/**
	 * Save: debounce single reindex (60 s) or index immediately in sync mode.
	 *
	 * @param int   $post_id Post.
	 * @param mixed $post Post.
	 * @param bool  $update Update.
	 */
	public function on_save_post( $post_id, $post, $update ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( ! apply_filters( 'anchormender_index_on_save', true, $post_id ) ) {
			return;
		}
		if ( ! $this->indexer->is_eligible( (int) $post_id ) ) {
			$this->indexer->remove( (int) $post_id );
			return;
		}
		if ( apply_filters( 'anchormender_index_sync', defined( 'ANCHORMENDER_TESTS' ) && ANCHORMENDER_TESTS ) ) {
			$this->indexer->index( (int) $post_id, true );
			return;
		}
		Queue::cancel_args( self::HOOK_SINGLE, array( (int) $post_id ) );
		Queue::enqueue( self::HOOK_SINGLE, array( (int) $post_id ), 60 );
	}

	/**
	 * Unpublish.
	 *
	 * @param string $new_status New.
	 * @param string $old_status Old.
	 * @param mixed  $post Post.
	 */
	public function on_transition( $new_status, $old_status, $post ): void {
		if ( 'publish' === $old_status && 'publish' !== $new_status && $post instanceof \WP_Post ) {
			$this->indexer->remove( (int) $post->ID );
		}
	}

	/**
	 * Delete.
	 *
	 * @param int $post_id Post.
	 */
	public function on_deleted_post( $post_id ): void {
		$this->indexer->remove( (int) $post_id );
	}
}
