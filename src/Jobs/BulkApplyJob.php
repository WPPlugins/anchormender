<?php
/**
 * Bulk link application.
 *
 * @package Anchormender
 */

namespace Anchormender\Jobs;

use Anchormender\Db\BulkJobRepository;
use Anchormender\Services\Inserter;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Applies proposals 20 posts per run as the user who created the job; records each added link for undo.
 */
class BulkApplyJob {

	const HOOK = 'anchormender_bulk_apply';

	/**
	 * Jobs.
	 *
	 * @var BulkJobRepository
	 */
	private $jobs;

	/**
	 * Inserter.
	 *
	 * @var Inserter
	 */
	private $inserter;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param BulkJobRepository $jobs Jobs.
	 * @param Inserter          $inserter Inserter.
	 * @param Settings          $settings Settings.
	 */
	public function __construct( BulkJobRepository $jobs, Inserter $inserter, Settings $settings ) {
		$this->jobs     = $jobs;
		$this->inserter = $inserter;
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action(
			self::HOOK,
			function ( $job_id ) {
				$this->run( (int) $job_id );
			}
		);
	}

	/**
	 * Create and queue a job.
	 *
	 * @param array $items [source_id, target_id, anchor, paragraph_hash].
	 * @param bool  $async Queue.
	 */
	public function start( array $items, bool $async = true ): int {
		$clean = array();
		foreach ( $items as $it ) {
			$source = (int) ( $it['source_id'] ?? 0 );
			$target = (int) ( $it['target_id'] ?? 0 );
			$anchor = sanitize_text_field( (string) ( $it['anchor'] ?? '' ) );
			if ( $source && $target && '' !== $anchor && current_user_can( 'edit_post', $source ) ) {
				$hash    = strtolower( sanitize_text_field( (string) ( $it['paragraph_hash'] ?? '' ) ) );
				$clean[] = array(
					'source_id'      => $source,
					'target_id'      => $target,
					'anchor'         => $anchor,
					'paragraph_hash' => preg_match( '/^[a-f0-9]{32}$/', $hash ) ? $hash : '',
				);
			}
		}
		$id = $this->jobs->create( $clean );
		if ( $async ) {
			Queue::enqueue( self::HOOK, array( $id ) );
		}
		return $id;
	}

	/**
	 * Run (up to 20 source posts per invocation).
	 *
	 * @param int $job_id Job.
	 */
	public function run( int $job_id ): int {
		$job = $this->jobs->find( $job_id );
		if ( ! $job || in_array( $job['status'], array( 'done', 'cancelled', 'undone' ), true ) ) {
			return 0;
		}
		// The admin poller and the Action Scheduler worker can both run the same job; add_option() is an INSERT, so only one wins.
		$lock = 'anchormender_bulk_lock_' . $job_id;
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < 120 ) {
				return 0;
			}
			update_option( $lock, time(), false );
		}
		// Apply the links as the user who created the job, whoever or whatever runs it (the Action Scheduler
		// runner has no user; the admin poller may be another user). Inserter::insert() checks that this user
		// can edit each source post, so a job never changes a post its creator could not edit.
		$previous = get_current_user_id();
		wp_set_current_user( (int) $job['user_id'] );
		try {
			return $this->run_locked( $job );
		} finally {
			wp_set_current_user( $previous );
			delete_option( $lock );
		}
	}

	/**
	 * Body of run(), executed while holding the job lock.
	 *
	 * @param array $job Job row.
	 */
	private function run_locked( array $job ): int {
		$job_id = (int) $job['id'];
		$this->jobs->update( $job_id, array( 'status' => 'running' ) );
		$items   = $job['items'];
		$results = $job['results'];
		$done    = $job['done'];
		$sources = array();
		$n       = 0;
		$max     = (int) $this->settings->get( 'max_per_paragraph', 1 );
		$cap     = max( 1, (int) $this->settings->get( 'max_links_per_post', 10 ) );
		$added   = array();
		foreach ( $results as $prev ) {
			if ( ! empty( $prev['ok'] ) ) {
				$added[ (int) $prev['source_id'] ] = ( $added[ (int) $prev['source_id'] ] ?? 0 ) + 1;
			}
		}
		$total = count( $items );
		while ( $done < $total ) {
			$item = $items[ $done ];
			if ( ! isset( $sources[ $item['source_id'] ] ) ) {
				if ( count( $sources ) >= 20 ) {
					break;
				}
				$sources[ $item['source_id'] ] = true;
			}
			$source_id = (int) $item['source_id'];
			if ( ( $added[ $source_id ] ?? 0 ) >= $cap ) {
				$results[] = array(
					'source_id' => $source_id,
					'target_id' => (int) $item['target_id'],
					'ok'        => false,
					/* translators: %d: maximum number of links added to one post by a bulk job. */
					'error'     => sprintf( __( 'Skipped: this job already added %d links to this post (Settings → Max links added per post).', 'anchormender' ), $cap ),
				);
				++$done;
				++$n;
				continue;
			}
			$before = get_post_field( 'post_content', (int) $item['source_id'], 'raw' );
			$res    = $this->inserter->insert( (int) $item['source_id'], (int) $item['target_id'], (string) $item['anchor'], (string) $item['paragraph_hash'], $max );
			if ( is_wp_error( $res ) ) {
				$results[] = array(
					'source_id' => (int) $item['source_id'],
					'target_id' => (int) $item['target_id'],
					'ok'        => false,
					'error'     => $res->get_error_message(),
				);
			} else {
				$added[ $source_id ] = ( $added[ $source_id ] ?? 0 ) + 1;
				$results[]           = array(
					'source_id'   => (int) $item['source_id'],
					'target_id'   => (int) $item['target_id'],
					'ok'          => true,
					'anchor'      => (string) $item['anchor'],
					'url'         => (string) $res['url'],
					'revision_id' => (int) $res['revision_id'],
					'before_hash' => md5( (string) $before ),
				);
			}
			++$done;
			++$n;
		}
		$finished = $done >= $total;
		$this->jobs->update(
			$job_id,
			array(
				'done'        => $done,
				'results'     => $results,
				'status'      => $finished ? 'done' : 'running',
				'finished_at' => $finished ? current_time( 'mysql', true ) : null,
			)
		);
		if ( ! $finished ) {
			Queue::enqueue( self::HOOK, array( $job_id ) );
		}
		return $n;
	}

	/**
	 * Run to completion (CLI/tests).
	 *
	 * @param int $job_id Job.
	 */
	public function run_sync( int $job_id ): array {
		$guard = 0;
		do {
			$n = $this->run( $job_id );
			Queue::cancel( self::HOOK );
		} while ( $n > 0 && $guard++ < 10000 );
		return (array) $this->jobs->find( $job_id );
	}

	/**
	 * Undo: remove the links this job added (keeps text), newest first.
	 *
	 * Each result is marked undone only when its own link (same target URL and anchor text) was found and
	 * removed; results that could not be undone (the link was edited or removed since, or the current user
	 * cannot edit the post) keep their link and get an undo_error instead.
	 *
	 * @param int $job_id Job.
	 */
	public function undo( int $job_id ): int {
		$job = $this->jobs->find( $job_id );
		if ( ! $job ) {
			return 0;
		}
		$n       = 0;
		$results = $job['results'];
		for ( $i = count( $results ) - 1; $i >= 0; $i-- ) {
			$r = $results[ $i ];
			if ( empty( $r['ok'] ) || ! empty( $r['undone'] ) ) {
				continue;
			}
			$source = (int) $r['source_id'];
			// Results written before the anchor was recorded line up with the job's items.
			$anchor = (string) ( $r['anchor'] ?? ( $job['items'][ $i ]['anchor'] ?? '' ) );
			if ( ! current_user_can( 'edit_post', $source ) ) {
				$results[ $i ]['undo_error'] = __( 'Not undone: you cannot edit this post.', 'anchormender' );
				continue;
			}
			if ( ! $this->inserter->unlink( $source, (int) $r['target_id'], $anchor, (string) ( $r['url'] ?? '' ) ) ) {
				$results[ $i ]['undo_error'] = __( 'Not undone: the link was changed or removed after the batch ran.', 'anchormender' );
				continue;
			}
			$results[ $i ]['undone'] = true;
			unset( $results[ $i ]['undo_error'] );
			++$n;
		}
		$this->jobs->update(
			$job_id,
			array(
				'results' => $results,
				'status'  => 'undone',
			)
		);
		return $n;
	}
}
