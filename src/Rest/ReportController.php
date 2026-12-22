<?php
/**
 * Report endpoints.
 *
 * @package Anchormender
 */

namespace Anchormender\Rest;

use Anchormender\Db\DocRepository;
use Anchormender\Services\AnchorQuality;
use Anchormender\Services\Language;
use Anchormender\Services\LinkAudit;
use Anchormender\Services\LinkGraph;
use Anchormender\Services\SentenceMatcher;
use Anchormender\Services\Settings;
use Anchormender\Services\Suggester;

defined( 'ABSPATH' ) || exit;

/**
 * GET /report, /report/{id}, /report/{id}/sources, /audit, POST /audit, GET /report.csv.
 */
class ReportController extends BaseController {

	/**
	 * Graph.
	 *
	 * @var LinkGraph
	 */
	private $graph;

	/**
	 * Audit.
	 *
	 * @var LinkAudit
	 */
	private $audit;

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
	 * Docs.
	 *
	 * @var DocRepository
	 */
	private $docs;

	/**
	 * Constructor.
	 *
	 * @param LinkGraph       $graph Graph.
	 * @param LinkAudit       $audit Audit.
	 * @param Suggester       $suggester Suggester.
	 * @param SentenceMatcher $matcher Matcher.
	 * @param DocRepository   $docs Docs.
	 */
	public function __construct( LinkGraph $graph, LinkAudit $audit, Suggester $suggester, SentenceMatcher $matcher, DocRepository $docs ) {
		$this->graph     = $graph;
		$this->audit     = $audit;
		$this->suggester = $suggester;
		$this->matcher   = $matcher;
		$this->docs      = $docs;
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$args = array(
			'post_type' => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_key',
			),
			'filter'    => array(
				'type'    => 'string',
				'default' => 'all',
				'enum'    => array( 'all', 'orphans', 'low' ),
			),
			'search'    => array(
				'type'              => 'string',
				'default'           => '',
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'orderby'   => array(
				'type'    => 'string',
				'default' => 'inbound',
				'enum'    => LinkGraph::ORDERBY,
			),
			'order'     => array(
				'type'    => 'string',
				'default' => 'ASC',
				'enum'    => array( 'ASC', 'DESC', 'asc', 'desc' ),
			),
			'page'      => array(
				'type'    => 'integer',
				'default' => 1,
				'minimum' => 1,
			),
			'per_page'  => array(
				'type'    => 'integer',
				'default' => 50,
				'minimum' => 1,
				'maximum' => 500,
			),
		);
		$this->route(
			'/report',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'report' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $args,
			)
		);
		$this->route(
			'/report.csv',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'csv' ),
				'permission_callback' => array( $this, 'permission' ),
				'args'                => $args,
			)
		);
		$this->route(
			'/report/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'detail' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/report/(?P<id>\d+)/sources',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'sources' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
		$this->route(
			'/audit',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_audit' ),
					'permission_callback' => array( $this, 'permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'run_audit' ),
					'permission_callback' => array( $this, 'permission' ),
				),
			)
		);
		$this->route(
			'/meta',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'meta' ),
				'permission_callback' => array( $this, 'permission' ),
			)
		);
	}

	/**
	 * Query args from request.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	private function args( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array( 'post_type', 'filter', 'search', 'orderby', 'order', 'page', 'per_page' ) as $k ) {
			$out[ $k ] = $request->get_param( $k );
		}
		return $out;
	}

	/**
	 * GET /report.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function report( \WP_REST_Request $request ): \WP_REST_Response {
		$r = $this->graph->report( $this->args( $request ) );
		return $this->paged( $r['items'], $r['total'], array( 'summary' => $r['summary'] ) );
	}

	/**
	 * GET /report.csv.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function csv( \WP_REST_Request $request ) {
		$args             = $this->args( $request );
		$args['per_page'] = 500;
		$args['page']     = 1;
		$handle           = fopen( 'php://temp', 'w+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fputcsv( $handle, array( 'post_id', 'title', 'url', 'post_type', 'inbound', 'outbound', 'orphan', 'modified' ), ',', '"', '\\' );
		do {
			$r = $this->graph->report( $args );
			foreach ( $r['items'] as $row ) {
				$title = $row['title'];
				if ( '' !== $title && in_array( $title[0], array( '=', '+', '-', '@' ), true ) ) {
					$title = "'" . $title;
				}
				fputcsv( $handle, array( $row['post_id'], $title, $row['permalink'], $row['post_type'], $row['inbound'], $row['outbound'], $row['orphan'] ? 'yes' : 'no', $row['modified'] ), ',', '"', '\\' );
			}
			++$args['page'];
			$got = count( $r['items'] );
		} while ( 500 === $got );
		rewind( $handle );
		$csv = (string) stream_get_contents( $handle );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( defined( 'ANCHORMENDER_TESTS' ) && ANCHORMENDER_TESTS ) {
			$response = new \WP_REST_Response( $csv );
			$response->header( 'Content-Type', 'text/csv; charset=utf-8' );
			return $response;
		}
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="anchormender-links-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download.
		exit;
	}

	/**
	 * GET /report/{id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function detail( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		$d              = $this->graph->detail( $id );
		$d['post_id']   = $id;
		$d['title']     = $post->post_title;
		$d['permalink'] = get_permalink( $post );
		$d['edit_link'] = get_edit_post_link( $id, 'raw' );
		$d['indexed']   = null !== $this->docs->find( $id );
		return new \WP_REST_Response( $d );
	}

	/**
	 * GET /report/{id}/sources — posts that could link to this one with proposed sentences.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function sources( \WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$post = get_post( $id );
		if ( ! $post ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		$doc         = $this->docs->find( $id );
		$title_terms = $doc ? $doc['title_terms'] : array();
		$lang        = Language::of_post( $id );
		$items       = array();
		foreach ( $this->suggester->link_from( $post, 10 ) as $c ) {
			$source = get_post( (int) $c['source_id'] );
			if ( ! $source ) {
				continue;
			}
			$keyword = ! empty( $c['keyword'] );
			$match   = $keyword ? $c['placement'] : $this->matcher->match( (string) $source->post_content, $title_terms, (string) $post->post_title, $lang, (array) $c['shared_terms'] );
			$items[] = array(
				'source_id' => $source->ID,
				'title'     => $source->post_title,
				'score'     => $c['score'],
				'keyword'   => $keyword,
				'can_edit'  => current_user_can( 'edit_post', $source->ID ),
				'edit_link' => get_edit_post_link( $source->ID, 'raw' ),
				'placement' => $match ? $match : array(
					'paragraph_hash' => '',
					'sentence'       => '',
					'anchor'         => AnchorQuality::suggest_from_title( (string) $post->post_title ),
					'score'          => 0,
				),
			);
		}
		return new \WP_REST_Response( array( 'items' => $items ) );
	}

	/**
	 * GET /audit.
	 */
	public function get_audit(): \WP_REST_Response {
		$last = $this->audit->last();
		return new \WP_REST_Response(
			$last ? $last : array(
				'broken'         => array(),
				'noindex'        => array(),
				'generic'        => array(),
				'over_optimised' => array(),
				'ran_at'         => null,
			)
		);
	}

	/**
	 * POST /audit.
	 */
	public function run_audit(): \WP_REST_Response {
		return new \WP_REST_Response( $this->audit->run() );
	}

	/**
	 * GET /meta.
	 */
	public function meta(): \WP_REST_Response {
		$settings = new Settings();
		$types    = array();
		foreach ( $settings->post_types() as $t ) {
			$obj     = get_post_type_object( $t );
			$types[] = array(
				'slug'  => $t,
				'label' => $obj ? $obj->labels->singular_name : $t,
			);
		}
		return new \WP_REST_Response(
			array(
				'post_types' => $types,
				'indexed'    => $this->docs->count(),
				'ai_enabled' => ( new \Anchormender\Ai\Client( $settings ) )->ready(),
			)
		);
	}
}
