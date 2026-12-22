<?php
/**
 * WP-CLI commands.
 *
 * @package Anchormender
 */

namespace Anchormender\Cli;

use Anchormender\Db\KeywordRepository;
use Anchormender\Jobs\IndexManager;
use Anchormender\Plugin;
use Anchormender\Rest\SuggestController;
use Anchormender\Services\Language;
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
		$post_arg = array(
			'type'        => 'positional',
			'name'        => 'post_id',
			'description' => 'Post ID.',
		);
		\WP_CLI::add_command(
			'anchormender keywords list',
			array( $this, 'keywords_list' ),
			array(
				'shortdesc' => 'List a post\'s target keywords.',
				'synopsis'  => array( $post_arg ),
			)
		);
		\WP_CLI::add_command(
			'anchormender keywords set',
			array( $this, 'keywords_set' ),
			array(
				'shortdesc' => 'Replace a post\'s target keywords (up to 10 phrases, 2-80 characters each).',
				'synopsis'  => array(
					$post_arg,
					array(
						'type'      => 'positional',
						'name'      => 'phrase',
						'repeating' => true,
					),
				),
			)
		);
		\WP_CLI::add_command(
			'anchormender keywords clear',
			array( $this, 'keywords_clear' ),
			array(
				'shortdesc' => 'Remove a post\'s target keywords.',
				'synopsis'  => array( $post_arg ),
			)
		);
		\WP_CLI::add_command(
			'anchormender keywords import-seo',
			array( $this, 'keywords_import_seo' ),
			array(
				'shortdesc' => 'Copy Yoast SEO or Rank Math focus keyphrases into posts that have no target keywords yet.',
				'synopsis'  => array(
					array(
						'type'     => 'flag',
						'name'     => 'dry-run',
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
		$lang  = Language::of_post( $post->ID );
		$rows  = array();
		foreach ( $items as $s ) {
			$m      = ! empty( $s['keyword'] ) ? $s['placement'] : $this->plugin->get( SentenceMatcher::class )->match( (string) $post->post_content, $s['title_terms'], $s['title'], $lang, $s['shared_terms'] );
			$rows[] = array(
				'target_id' => $s['target_id'],
				'score'     => $s['score'],
				'keyword'   => empty( $s['keyword'] ) ? 'no' : 'yes',
				'title'     => $s['title'],
				'anchor'    => $m ? $m['anchor'] : '',
				'sentence'  => $m ? mb_substr( $m['sentence'], 0, 80 ) : '',
			);
		}
		if ( ! $rows ) {
			\WP_CLI::log( 'No suggestions (is the index built?).' );
			return;
		}
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'target_id', 'score', 'keyword', 'title', 'anchor', 'sentence' ) );
	}

	/**
	 * Keyword repository.
	 */
	private function keyword_repo(): KeywordRepository {
		$repo = $this->plugin->get( KeywordRepository::class );
		return $repo instanceof KeywordRepository ? $repo : new KeywordRepository();
	}

	/**
	 * The post named by the first argument, or an error.
	 *
	 * @param array $args Args.
	 */
	private function cli_post( array $args ): \WP_Post {
		$post = get_post( (int) ( $args[0] ?? 0 ) );
		if ( ! $post ) {
			\WP_CLI::error( 'Post not found.' );
		}
		return $post;
	}

	/**
	 * Keywords list <post_id>.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args Args.
	 */
	public function keywords_list( array $args ): void {
		$post    = $this->cli_post( $args );
		$phrases = $this->keyword_repo()->for_post( (int) $post->ID );
		if ( ! $phrases ) {
			\WP_CLI::log( sprintf( 'No keywords for post %d.', $post->ID ) );
			return;
		}
		$rows = array_map(
			static function ( $phrase ) {
				return array( 'phrase' => $phrase );
			},
			$phrases
		);
		\WP_CLI\Utils\format_items( 'table', $rows, array( 'phrase' ) );
	}

	/**
	 * Keywords set <post_id> <phrase>...
	 *
	 * @since 1.1.0
	 *
	 * @param array $args Args.
	 */
	public function keywords_set( array $args ): void {
		$post    = $this->cli_post( $args );
		$phrases = array_slice( $args, 1 );
		$error   = SuggestController::keyword_error( $phrases );
		if ( $error ) {
			\WP_CLI::error( $error->get_error_message() );
		}
		$saved = $this->keyword_repo()->set( (int) $post->ID, $phrases, Language::of_post( (int) $post->ID ) );
		\WP_CLI::success( sprintf( 'Saved %d keywords for post %d.', count( $saved ), $post->ID ) );
	}

	/**
	 * Keywords clear <post_id>.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args Args.
	 */
	public function keywords_clear( array $args ): void {
		$post = $this->cli_post( $args );
		$this->keyword_repo()->delete( (int) $post->ID );
		\WP_CLI::success( sprintf( 'Cleared the keywords of post %d.', $post->ID ) );
	}

	/**
	 * Keywords import-seo [--dry-run].
	 *
	 * Reads Yoast SEO's _yoast_wpseo_focuskw and Rank Math's rank_math_focus_keyword (comma separated) on
	 * posts of the post types Anchormender links, and copies them into posts that have no keywords yet.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args Args.
	 * @param array $assoc Assoc.
	 */
	public function keywords_import_seo( array $args, array $assoc = array() ): void {
		unset( $args );
		global $wpdb;
		$dry   = ! empty( $assoc['dry-run'] );
		$types = $this->plugin->get( \Anchormender\Services\Settings::class )->post_types();
		if ( ! $types ) {
			\WP_CLI::warning( 'No post types are set up for linking.' );
			return;
		}
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT m.post_id, m.meta_key, m.meta_value FROM %i m INNER JOIN %i p ON p.ID = m.post_id WHERE m.meta_key IN (%s, %s) AND m.meta_value <> %s AND p.post_status NOT IN (%s, %s) AND p.post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY m.post_id ASC', array_merge( array( $wpdb->postmeta, $wpdb->posts, '_yoast_wpseo_focuskw', 'rank_math_focus_keyword', '', 'trash', 'auto-draft' ), $types ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only.
		$found = array();
		foreach ( (array) $rows as $r ) {
			$parts = '_yoast_wpseo_focuskw' === $r['meta_key'] ? array( (string) $r['meta_value'] ) : explode( ',', (string) $r['meta_value'] );
			foreach ( $parts as $part ) {
				$found[ (int) $r['post_id'] ][] = $part;
			}
		}
		$repo  = $this->keyword_repo();
		$items = array();
		foreach ( $found as $post_id => $phrases ) {
			if ( $repo->for_post( $post_id ) ) {
				continue; // Never overwrite keywords someone already chose.
			}
			$clean = KeywordRepository::clean( $phrases );
			if ( ! $clean ) {
				continue;
			}
			if ( ! $dry ) {
				$repo->set( $post_id, $clean, Language::of_post( $post_id ) );
			}
			$items[] = array(
				'post_id'  => $post_id,
				'title'    => get_the_title( $post_id ),
				'keywords' => implode( ', ', $clean ),
			);
		}
		if ( $items ) {
			\WP_CLI\Utils\format_items( 'table', $items, array( 'post_id', 'title', 'keywords' ) );
		}
		if ( $dry ) {
			\WP_CLI::log( sprintf( 'Dry run: would import keywords for %d posts. Nothing was saved.', count( $items ) ) );
			return;
		}
		\WP_CLI::success( sprintf( 'Imported keywords for %d posts.', count( $items ) ) );
	}
}
