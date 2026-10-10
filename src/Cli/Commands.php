<?php
/**
 * WP-CLI commands.
 *
 * @package Anchormender
 */

namespace Anchormender\Cli;

use Anchormender\Jobs\IndexManager;
use Anchormender\Plugin;
use Anchormender\Services\LinkGraph;
use Anchormender\Services\SentenceMatcher;
use Anchormender\Services\Suggester;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the wp anchormender commands.
 */
class Commands {

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Register.
	 */
	public function register(): void {
		\WP_CLI::add_command(
			'anchormender index',
			array( $this, 'index' ),
			array(
				'shortdesc' => 'Build or inspect the content index.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'action',
						'optional' => true,
						'options'  => array( 'rebuild', 'status', 'update' ),
					),
				),
			)
		);
		\WP_CLI::add_command(
			'anchormender report',
			array( $this, 'report' ),
			array(
				'shortdesc' => 'Link report.',
				'synopsis'  => array(
					array(
						'type'     => 'positional',
						'name'     => 'filter',
						'optional' => true,
						'options'  => array( 'all', 'orphans', 'low' ),
					),
					array(
						'type'     => 'assoc',
						'name'     => 'format',
						'optional' => true,
					),
				),
			)
		);
		\WP_CLI::add_command(
			'anchormender suggest',
			array( $this, 'suggest' ),
			array(
				'shortdesc' => 'Suggest link targets for a post.',
				'synopsis'  => array(
					array(
						'type' => 'positional',
						'name' => 'post_id',
					),
					array(
						'type'     => 'assoc',
						'name'     => 'limit',
						'optional' => true,
					),
				),
			)
		);
	}

	/**
	 * Index.
	 *
	 * @param array $args Args.
	 */
	public function index( array $args ): void {
		$action  = $args[0] ?? 'status';
		$manager = $this->plugin->get( IndexManager::class );
		if ( ! in_array( $action, array( 'status', 'update', 'rebuild' ), true ) ) {
			\WP_CLI::error( 'Unknown action. Use status, update or rebuild.' );
		}
		if ( 'status' === $action ) {
			$s = $manager->status();
			\WP_CLI::log( sprintf( 'Index: %s — %d posts indexed, %d need (re)indexing%s', $s['status'], $s['indexed'], $s['dirty'], $s['finished'] ? ', last build ' . gmdate( 'Y-m-d H:i', $s['finished'] ) : '' ) );
			return;
		}
		if ( 'update' === $action ) {
			$indexer = $this->plugin->get( \Anchormender\Services\Indexer::class );
			$n       = 0;
			foreach ( $indexer->dirty_ids() as $id ) {
				$indexer->index( $id, true );
				++$n;
			}
			\WP_CLI::success( sprintf( 'Indexed %d changed posts.', $n ) );
			return;
		}
		if ( $manager->is_running() ) {
			\WP_CLI::warning( 'An index build is already running; continuing it.' );
		} else {
			$r = $manager->rebuild( false );
			if ( is_wp_error( $r ) ) {
				\WP_CLI::error( $r->get_error_message() );
			}
			\WP_CLI::log( sprintf( 'Indexing %d posts…', $r ) );
		}
		$total    = max( 1, (int) $manager->status()['total'] );
		$progress = \WP_CLI\Utils\make_progress_bar( 'Indexing', $total );
		$last     = 0;
		$manager->run_sync(
			static function ( $done ) use ( $progress, &$last ) {
				$progress->tick( max( 0, $done - $last ) );
				$last = $done;
			}
		);
		$progress->finish();
		\WP_CLI::success( sprintf( 'Index built: %d posts.', $manager->status()['indexed'] ) );
	}

	/**
	 * Report.
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function report( array $args, array $assoc ): void {
		$filter = $args[0] ?? 'all';
		$r      = $this->plugin->get( LinkGraph::class )->report(
			array(
				'filter'   => $filter,
				'per_page' => 500,
			)
		);
		$rows   = array_map(
			static function ( $i ) {
				return array(
					'post_id'  => $i['post_id'],
					'title'    => $i['title'],
					'type'     => $i['post_type'],
					'inbound'  => $i['inbound'],
					'outbound' => $i['outbound'],
					'orphan'   => $i['orphan'] ? 'yes' : 'no',
				);
			},
			$r['items']
		);
		\WP_CLI\Utils\format_items( $assoc['format'] ?? 'table', $rows, array( 'post_id', 'title', 'type', 'inbound', 'outbound', 'orphan' ) );
		\WP_CLI::log( sprintf( '%d posts, %d orphans, %d with fewer than 2 inbound links.', $r['summary']['total'], $r['summary']['orphans'], $r['summary']['low'] ) );
	}

	/**
	 * Suggest.
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function suggest( array $args, array $assoc ): void {
		$post = get_post( (int) $args[0] );
		if ( ! $post ) {
			\WP_CLI::error( 'Post not found.' );
		}
		$limit = isset( $assoc['limit'] ) ? (int) $assoc['limit'] : 15;
		$items = $this->plugin->get( Suggester::class )->suggest( $post, array( 'limit' => $limit ) );
		$lang  = \Anchormender\Services\Language::of_post( $post->ID );
		$rows  = array();
		foreach ( $items as $s ) {
			$m      = $this->plugin->get( SentenceMatcher::class )->match( (string) $post->post_content, $s['title_terms'], $s['title'], $lang, $s['shared_terms'] );
			$rows[] = array(
				'target_id' => $s['target_id'],
				'score'     => $s['score'],
				'title'     => $s['title'],
				'anchor'    => $m ? $m['anchor'] : '',
				'sentence'  => $m ? mb_substr( $m['sentence'], 0, 80 ) : '',
			);
		}
		if ( ! $rows ) {
			\WP_CLI::log( 'No suggestions (is the index built?).' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'target_id', 'score', 'title', 'anchor', 'sentence' ) );
	}
}
