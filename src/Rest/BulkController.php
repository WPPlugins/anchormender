<?php
/**
 * Bulk endpoints.
 *
 * @package Anchormender
 */

namespace Anchormender\Rest;

use Anchormender\Db\BulkJobRepository;
use Anchormender\Db\LinkRepository;
use Anchormender\Jobs\BulkApplyJob;
use Anchormender\Services\AnchorQuality;
use Anchormender\Services\Builders;
use Anchormender\Services\Language;
use Anchormender\Services\SentenceMatcher;
use Anchormender\Services\Suggester;

defined( 'ABSPATH' ) || exit;

/**
 * POST /bulk/propose, POST /bulk/apply, GET /bulk/{id}, POST /bulk/{id}/undo, GET /bulk.
 */
class BulkController extends BaseController {

	/**
	 * Suggester.
	 *
	 * @var Suggester
	 */
	private $suggester;

	/**
	 * Matcher.
	 *
	 * @var SentenceMatcher
	 */
	private $matcher;

	/**
	 * Job.
	 *
	 * @var BulkApplyJob
	 */
	private $job;

	/**
	 * Jobs.
	 *
	 * @var BulkJobRepository
	 */
	private $jobs;

	/**
	 * Links.
	 *
	 * @var LinkRepository
	 */
	private $links;


	/**
	 * Constructor.
	 *
	 * @param Suggester         $suggester Suggester.
	 * @param SentenceMatcher   $matcher Matcher.
	 * @param BulkApplyJob      $job Job.
	 * @param BulkJobRepository $jobs Jobs.
	 * @param LinkRepository    $links Links.
	 */
	public function __construct( Suggester $suggester, SentenceMatcher $matcher, BulkApplyJob $job, BulkJobRepository $jobs, LinkRepository $links ) {
		$this->suggester = $suggester;
		$this->matcher   = $matcher;
		$this->job       = $job;
		$this->jobs      = $jobs;
		$this->links     = $links;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/bulk/propose',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'propose' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'source_ids' => array(
						'type'    => 'array',
						'items'   => array( 'type' => 'integer' ),
						'default' => array(),
					),
					'filter'     => array(
						'type'    => 'string',
						'default' => '',
						'enum'    => array( '', 'all', 'orphans', 'low' ),
					),
					'mode'       => array(
						'type'    => 'string',
						'default' => 'from',
						'enum'    => array( 'from', 'to' ),
					),
					'per_source' => array(
						'type'    => 'integer',
						'default' => 10,
						'minimum' => 1,
						'maximum' => 20,
					),
					'limit'      => array(
						'type'    => 'integer',
						'default' => 50,
						'minimum' => 1,
						'maximum' => 200,
					),
				),
			)
		);
		$this->route(
			'/bulk/apply',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'apply' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => array(
					'items' => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'source_id'      => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'target_id'      => array(
									'type'    => 'integer',
									'minimum' => 1,
								),
								'anchor'         => array( 'type' => 'string' ),
								'paragraph_hash' => array(
									'type'    => 'string',
									'pattern' => '^([a-f0-9]{32})?$',
								),
							),
						),
					),
				),
			)
		);
		$this->route(
			'/bulk',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'recent' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/bulk/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_job' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/bulk/(?P<id>\d+)/run',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'run_job' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/bulk/(?P<id>\d+)/undo',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'undo' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * POST /bulk/propose.
	 *
	 * Posts come from source_ids, or when that is empty from the report filter: "all" (every indexable
	 * post, fewest inbound links first), "orphans" or "low", capped at `limit`. An empty filter with no
	 * source_ids selects nothing.
	 *
	 * Mode "from": for each selected source post propose outbound links.
	 * Mode "to": for each selected (orphan) post propose sources that would link to it.
	 * Posts built with a page builder are never used as link sources.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function propose( \WP_REST_Request $request ): \WP_REST_Response {
		$ids    = array_filter( array_map( 'intval', (array) $request->get_param( 'source_ids' ) ) );
		$filter = (string) $request->get_param( 'filter' );
		$mode   = (string) $request->get_param( 'mode' );
		$per    = (int) $request->get_param( 'per_source' );
		$limit  = (int) $request->get_param( 'limit' );
		if ( ! $ids && '' !== $filter ) {
			$graph = new \Anchormender\Services\LinkGraph( $this->links, \Anchormender\Plugin::instance()->get( \Anchormender\Services\Indexer::class ) );
			$ids   = array_column(
				$graph->report(
					array(
						'filter'   => $filter,
						'per_page' => $limit,
					)
				)['items'],
				'post_id'
			);
		}
		$ids       = array_slice( $ids, 0, $limit );
		$proposals = array();
		$max_para  = (int) \Anchormender\Plugin::instance()->get( \Anchormender\Services\Settings::class )->get( 'max_per_paragraph', 1 );
		$used      = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post ) {
				continue;
			}
			$lang = Language::of_post( $id );
			if ( 'to' === $mode ) {
				$doc         = \Anchormender\Plugin::instance()->get( \Anchormender\Db\DocRepository::class )->find( $id );
				$title_terms = $doc ? $doc['title_terms'] : array();
				foreach ( $this->suggester->link_from( $post, $per ) as $c ) {
					$source = get_post( (int) $c['source_id'] );
					if ( ! $source || ! current_user_can( 'edit_post', $source->ID ) ) {
						continue;
					}
					$keyword = ! empty( $c['keyword'] );
					$match   = $keyword ? $c['placement'] : $this->matcher->match( (string) $source->post_content, $title_terms, (string) $post->post_title, $lang, (array) $c['shared_terms'] );
					if ( ! $match || ! $this->reserve( $used, $source->ID, (string) $match['paragraph_hash'], $max_para ) ) {
						continue;
					}
					$proposals[] = array(
						'source_id'      => $source->ID,
						'source_title'   => $source->post_title,
						'target_id'      => $id,
						'target_title'   => $post->post_title,
						'score'          => $c['score'],
						'sentence'       => $match['sentence'],
						'anchor'         => $match['anchor'],
						'paragraph_hash' => $match['paragraph_hash'],
						'generic'        => AnchorQuality::is_generic( $match['anchor'] ),
						'keyword'        => $keyword,
					);
				}
				continue;
			}
			if ( ! current_user_can( 'edit_post', $id ) || Builders::is_builder_post( $id ) ) {
				continue;
			}
			foreach ( $this->suggester->suggest( $post, array( 'limit' => $per ) ) as $s ) {
				$keyword = ! empty( $s['keyword'] );
				$match   = $keyword ? $s['placement'] : $this->matcher->match( (string) $post->post_content, (array) $s['title_terms'], (string) $s['title'], $lang, (array) $s['shared_terms'] );
				if ( ! $match || ! $this->reserve( $used, $id, (string) $match['paragraph_hash'], $max_para ) ) {
					continue;
				}
				$proposals[] = array(
					'source_id'      => $id,
					'source_title'   => $post->post_title,
					'target_id'      => $s['target_id'],
					'target_title'   => $s['title'],
					'score'          => $s['score'],
					'sentence'       => $match['sentence'],
					'anchor'         => $match['anchor'],
					'paragraph_hash' => $match['paragraph_hash'],
					'generic'        => AnchorQuality::is_generic( $match['anchor'] ),
					'keyword'        => $keyword,
				);
			}
		}
		return new \WP_REST_Response(
			array(
				'items'   => $proposals,
				'sources' => count( $ids ),
			)
		);
	}

	/**
	 * Reserve a paragraph slot for a source so proposals do not exceed max links per paragraph.
	 *
	 * @param array  $used Reservations (by reference).
	 * @param int    $source_id Source.
	 * @param string $hash Paragraph hash.
	 * @param int    $max Max per paragraph.
	 */
	private function reserve( array &$used, int $source_id, string $hash, int $max ): bool {
		$n = (int) ( $used[ $source_id ][ $hash ] ?? 0 );
		if ( $n >= max( 1, $max ) ) {
			return false;
		}
		$used[ $source_id ][ $hash ] = $n + 1;
		return true;
	}

	/**
	 * POST /bulk/apply.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function apply( \WP_REST_Request $request ) {
		$items = (array) $request->get_param( 'items' );
		if ( ! $items ) {
			return new \WP_Error( 'anchormender_empty', __( 'Nothing selected.', 'anchormender' ), array( 'status' => 400 ) );
		}
		$id = $this->job->start( $items, true );
		return new \WP_REST_Response( $this->jobs->find( $id ), 202 );
	}

	/**
	 * GET /bulk.
	 */
	public function recent(): \WP_REST_Response {
		return new \WP_REST_Response( $this->jobs->recent( 10 ) );
	}

	/**
	 * GET /bulk/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_job( \WP_REST_Request $request ) {
		$job = $this->jobs->find( (int) $request['id'] );
		if ( ! $job ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Job not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		foreach ( $job['results'] as &$r ) {
			$r['source_title'] = get_the_title( (int) $r['source_id'] );
			$r['target_title'] = get_the_title( (int) $r['target_id'] );
		}
		unset( $r );
		return new \WP_REST_Response( $job );
	}

	/**
	 * POST /bulk/{id}/run (browser-driven batch).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function run_job( \WP_REST_Request $request ) {
		$this->job->run( (int) $request['id'] );
		return $this->get_job( $request );
	}

	/**
	 * POST /bulk/{id}/undo.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function undo( \WP_REST_Request $request ) {
		$job = $this->jobs->find( (int) $request['id'] );
		if ( ! $job ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Job not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		$n = $this->job->undo( (int) $request['id'] );
		return new \WP_REST_Response( array_merge( array( 'undone' => $n ), (array) $this->jobs->find( (int) $request['id'] ) ) );
	}
}
