<?php
/**
 * Suggest / insert / skip endpoints.
 *
 * @package Anchormender
 */

namespace Anchormender\Rest;

use Anchormender\Ai\Client;
use Anchormender\Ai\Prompts\Rerank;
use Anchormender\Db\DocRepository;
use Anchormender\Db\KeywordRepository;
use Anchormender\Db\SkipRepository;
use Anchormender\Services\AnchorQuality;
use Anchormender\Services\Builders;
use Anchormender\Services\Inserter;
use Anchormender\Services\Language;
use Anchormender\Services\SentenceMatcher;
use Anchormender\Services\Settings;
use Anchormender\Services\Suggester;

defined( 'ABSPATH' ) || exit;

/**
 * POST /suggest, /suggest/rerank, /insert, /link-content, /skip, /unskip, /link-from, /anchor-check;
 * GET/POST /rules/{post_id} and /keywords/{post_id}.
 */
class SuggestController extends BaseController {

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
	 * Inserter.
	 *
	 * @var Inserter
	 */
	private $inserter;

	/**
	 * Skips.
	 *
	 * @var SkipRepository
	 */
	private $skips;

	/**
	 * Docs.
	 *
	 * @var DocRepository
	 */
	private $docs;

	/**
	 * AI.
	 *
	 * @var Client
	 */
	private $ai;

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Suggester       $suggester Suggester.
	 * @param SentenceMatcher $matcher Matcher.
	 * @param Inserter        $inserter Inserter.
	 * @param SkipRepository  $skips Skips.
	 * @param DocRepository   $docs Docs.
	 * @param Client          $ai AI.
	 * @param Settings        $settings Settings.
	 */
	public function __construct( Suggester $suggester, SentenceMatcher $matcher, Inserter $inserter, SkipRepository $skips, DocRepository $docs, Client $ai, Settings $settings ) {
		$this->suggester = $suggester;
		$this->matcher   = $matcher;
		$this->inserter  = $inserter;
		$this->skips     = $skips;
		$this->docs      = $docs;
		$this->ai        = $ai;
		$this->settings  = $settings;
	}

	/**
	 * Permission for read-only routes about the post being edited (post_id): the user can edit that post, or
	 * the post is not saved yet (post_id 0) or missing and the user can edit posts. These routes never change
	 * a post; the handlers return 404 for missing posts.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission_edit( $request ) {
		$id = absint( $request->get_param( 'post_id' ) );
		if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		if ( ( 0 === $id || ! get_post( $id ) ) && current_user_can( 'edit_posts' ) ) {
			return true;
		}
		return new \WP_Error( 'anchormender_forbidden', __( 'You cannot edit this post.', 'anchormender' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Permission for POST /insert: the current user can edit the post that gets the link (source_id).
	 *
	 * Only source_id is checked, because that is the post that is changed and saved; any post_id sent along
	 * is ignored.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission_edit_source( $request ) {
		$id = absint( $request->get_param( 'source_id' ) );
		if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		return new \WP_Error( 'anchormender_forbidden', __( 'You cannot edit this post.', 'anchormender' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Sanitize editor content sent to POST /link-content.
	 *
	 * The content goes back to the same user's editor, so it is filtered the way WordPress filters post
	 * content on save: with wp_kses_post() unless the user has the unfiltered_html capability, whose content
	 * WordPress saves unfiltered (filtering it here would strip their embeds when they click Insert).
	 *
	 * @param mixed $value Value.
	 */
	public static function sanitize_editor_content( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		return current_user_can( 'unfiltered_html' ) ? $value : wp_kses_post( $value );
	}

	/**
	 * Permission: the post exists and the current user can edit it.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public function permission_edit_post( $request ) {
		$id = absint( $request->get_param( 'post_id' ) );
		if ( $id > 0 && current_user_can( 'edit_post', $id ) ) {
			return true;
		}
		return new \WP_Error( 'anchormender_forbidden', __( 'You cannot edit this post.', 'anchormender' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Routes.
	 */
	public function register_routes(): void {
		$this->route(
			'/suggest',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'suggest' ),
				'permission_callback' => array( $this, 'permission_edit' ),
				'args'                => array(
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'title'   => self::text_arg(),
					'content' => self::html_arg(),
					'limit'   => array( 'type' => 'integer' ),
				),
			)
		);
		$this->route(
			'/suggest/rerank',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'rerank' ),
				'permission_callback' => array( $this, 'permission_edit' ),
				'args'                => array(
					'post_id'  => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 0,
					),
					'content'  => self::html_arg(),
					'title'    => self::text_arg(),
					'estimate' => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		$this->route(
			'/link-from',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'link_from' ),
				'permission_callback' => array( $this, 'permission_edit' ),
				'args'                => array(
					'post_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
				),
			)
		);
		$this->route(
			'/insert',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'insert' ),
				'permission_callback' => array( $this, 'permission_edit_source' ),
				'args'                => array(
					'source_id'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'target_id'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'anchor'         => self::text_arg( array( 'required' => true ) ),
					'paragraph_hash' => array(
						'type'    => 'string',
						'default' => '',
						'pattern' => '^([a-f0-9]{32})?$',
					),
				),
			)
		);
		$this->route(
			'/link-content',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'link_content' ),
				'permission_callback' => array( $this, 'permission_edit_post' ),
				'args'                => array(
					'post_id'        => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'target_id'      => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'content'        => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => array( self::class, 'sanitize_editor_content' ),
					),
					'anchor'         => self::text_arg( array( 'required' => true ) ),
					'paragraph_hash' => array(
						'type'    => 'string',
						'default' => '',
						'pattern' => '^([a-f0-9]{32})?$',
					),
				),
			)
		);
		$this->route(
			'/skip',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'skip' ),
				'permission_callback' => array( $this, 'permission_edit_post' ),
				'args'                => array(
					'post_id'   => array(
						'type'     => 'integer',
						'required' => true,
					),
					'target_id' => array(
						'type'     => 'integer',
						'required' => true,
					),
					'undo'      => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);
		$this->route(
			'/anchor-check',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'anchor_check' ),
				'permission_callback' => array( $this, 'permission_edit' ),
				'args'                => array(
					'anchor'    => self::text_arg( array( 'required' => true ) ),
					'target_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		$this->route(
			'/rules/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_rules' ),
					'permission_callback' => array( $this, 'permission_edit_post' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_rules' ),
					'permission_callback' => array( $this, 'permission_edit_post' ),
					'args'                => array(
						'no_link_to'    => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'never_suggest' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
		$this->register_keyword_routes();
	}

	/**
	 * Register GET/POST /keywords/{post_id}.
	 */
	private function register_keyword_routes(): void {
		$this->route(
			'/keywords/(?P<post_id>\d+)',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_keywords' ),
					'permission_callback' => array( $this, 'permission_edit_post' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_keywords' ),
					'permission_callback' => array( $this, 'permission_edit_post' ),
					'args'                => array(
						'keywords' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * GET /keywords/{post_id}: the post's target keywords.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_keywords( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response(
			array(
				'keywords' => $this->keyword_repo()->for_post( (int) $request['post_id'] ),
				'max'      => KeywordRepository::MAX_PHRASES,
			)
		);
	}

	/**
	 * POST /keywords/{post_id}: replace the post's target keywords.
	 *
	 * A phrase outside 2-80 characters, or more than 10 different phrases, is refused with a message
	 * naming the problem and nothing is saved. Case-insensitive duplicates are dropped silently.
	 *
	 * @since 1.1.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_keywords( \WP_REST_Request $request ) {
		$id    = (int) $request['post_id'];
		$error = self::keyword_error( (array) $request->get_param( 'keywords' ) );
		if ( $error ) {
			return $error;
		}
		$this->keyword_repo()->set( $id, (array) $request->get_param( 'keywords' ), Language::of_post( $id ) );
		return $this->get_keywords( $request );
	}

	/**
	 * Why a keyword list cannot be saved, or null when it can.
	 *
	 * @since 1.1.0
	 *
	 * @param array $phrases Phrases as entered.
	 */
	public static function keyword_error( array $phrases ): ?\WP_Error {
		$seen = array();
		foreach ( $phrases as $phrase ) {
			$tidy = KeywordRepository::tidy( is_scalar( $phrase ) ? (string) $phrase : '' );
			if ( '' === $tidy ) {
				continue;
			}
			if ( ! KeywordRepository::valid_length( $tidy ) ) {
				return new \WP_Error(
					'anchormender_keyword_length',
					/* translators: 1: the rejected phrase, 2: minimum characters, 3: maximum characters. */
					sprintf( __( '“%1$s” cannot be used as a target keyword: a keyword must be %2$d to %3$d characters long.', 'anchormender' ), mb_strimwidth( $tidy, 0, 40, '…', 'UTF-8' ), KeywordRepository::MIN_LENGTH, KeywordRepository::MAX_LENGTH ),
					array( 'status' => 400 )
				);
			}
			$seen[ KeywordRepository::normalize( $tidy ) ] = true;
		}
		if ( count( $seen ) > KeywordRepository::MAX_PHRASES ) {
			return new \WP_Error(
				'anchormender_keyword_count',
				/* translators: %d: maximum number of keywords. */
				sprintf( __( 'A post can have at most %d target keywords. Remove some and save again.', 'anchormender' ), KeywordRepository::MAX_PHRASES ),
				array( 'status' => 400 )
			);
		}
		return null;
	}

	/**
	 * Keyword repository.
	 */
	private function keyword_repo(): KeywordRepository {
		$repo = \Anchormender\Plugin::instance()->get( KeywordRepository::class );
		return $repo instanceof KeywordRepository ? $repo : new KeywordRepository();
	}

	/**
	 * Build a WP_Post from request (live snapshot or stored).
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_Post|\WP_Error
	 */
	private function source_post( \WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'post_id' );
		$post = $id ? get_post( $id ) : null;
		if ( $id && ! $post ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		$data = $post ? get_object_vars( $post ) : array(
			'ID'                => 0,
			'post_type'         => 'post',
			'post_status'       => 'draft',
			'post_content'      => '',
			'post_title'        => '',
			'post_modified_gmt' => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( null !== $request->get_param( 'content' ) ) {
			$data['post_content'] = (string) $request->get_param( 'content' );
		}
		if ( null !== $request->get_param( 'title' ) ) {
			$data['post_title'] = (string) $request->get_param( 'title' );
		}
		return new \WP_Post( (object) $data );
	}

	/**
	 * Decorate suggestions with sentence/anchor proposals.
	 *
	 * @param \WP_Post $post Source.
	 * @param array    $suggestions Suggestions.
	 */
	private function with_placements( \WP_Post $post, array $suggestions ): array {
		$lang    = $post->ID ? Language::of_post( $post->ID ) : substr( get_locale(), 0, 2 );
		$content = (string) $post->post_content;
		$out     = array();
		foreach ( $suggestions as $s ) {
			if ( ! empty( $s['keyword'] ) && ! empty( $s['placement'] ) ) {
				// Target keyword: the placement is the phrase as it stands in the source.
				unset( $s['title_terms'] );
				$out[] = $s;
				continue;
			}
			$match = $this->matcher->match( $content, (array) $s['title_terms'], (string) $s['title'], $lang, (array) $s['shared_terms'] );
			if ( ! $match ) {
				$match = array(
					'paragraph_index' => null,
					'paragraph_hash'  => '',
					'sentence'        => '',
					'anchor'          => AnchorQuality::suggest_from_title( (string) $s['title'] ),
					'score'           => 0,
				);
			}
			$s['placement'] = $match;
			unset( $s['title_terms'] );
			$out[] = $s;
		}
		return $out;
	}

	/**
	 * POST /suggest.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function suggest( \WP_REST_Request $request ) {
		$post = $this->source_post( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		$opts = array();
		if ( $request->get_param( 'limit' ) ) {
			$opts['limit'] = max( 1, min( 50, (int) $request->get_param( 'limit' ) ) );
		}
		$suggestions = $this->suggester->suggest( $post, $opts );
		return new \WP_REST_Response(
			array(
				'items'   => $this->with_placements( $post, $suggestions ),
				'skipped' => $post->ID ? array_map(
					static function ( $id ) {
						return array(
							'target_id' => $id,
							'title'     => get_the_title( $id ),
						);
					},
					$this->skips->for_post( (int) $post->ID )
				) : array(),
				'indexed' => $this->docs->count(),
				'builder' => Builders::is_builder_post( (int) $post->ID ) || Builders::has_builder_markup( (string) $post->post_content ),
			)
		);
	}

	/**
	 * POST /link-from.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function link_from( \WP_REST_Request $request ) {
		$post = get_post( (int) $request->get_param( 'post_id' ) );
		if ( ! $post ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		$items       = array();
		$lang        = Language::of_post( $post->ID );
		$doc         = $this->docs->find( $post->ID );
		$title_terms = $doc ? $doc['title_terms'] : array();
		foreach ( $this->suggester->link_from( $post, 10 ) as $c ) {
			$source = get_post( (int) $c['source_id'] );
			if ( ! $source || ! current_user_can( 'edit_post', $source->ID ) ) {
				continue;
			}
			$keyword = ! empty( $c['keyword'] );
			$match   = $keyword ? $c['placement'] : $this->matcher->match( (string) $source->post_content, $title_terms, (string) $post->post_title, $lang, (array) $c['shared_terms'] );
			$items[] = array(
				'source_id' => $source->ID,
				'title'     => $source->post_title,
				'edit_link' => get_edit_post_link( $source->ID, 'raw' ),
				'score'     => $c['score'],
				'keyword'   => $keyword,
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
	 * POST /suggest/rerank.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function rerank( \WP_REST_Request $request ) {
		$post = $this->source_post( $request );
		if ( is_wp_error( $post ) ) {
			return $post;
		}
		if ( ! $this->ai->ready() ) {
			return new \WP_Error( 'anchormender_ai_disabled', __( 'AI assist is off or not set up. Turn it on and choose a provider under Anchormender → Settings → AI assist.', 'anchormender' ), array( 'status' => 400 ) );
		}
		$provider = $this->ai->provider();
		if ( Client::CORE === $provider && $request->get_param( 'estimate' ) && ! $this->ai->connector_ready() ) {
			return new \WP_Error( 'anchormender_ai_no_connector', __( 'No AI provider that can generate text is connected. Set one up under Settings → Connectors, or choose another provider under Anchormender → Settings → AI assist.', 'anchormender' ), array( 'status' => 400 ) );
		}
		$cands  = $this->suggester->suggest(
			$post,
			array(
				'limit'     => 20,
				'min_score' => 5,
			)
		);
		$system = Rerank::system();
		$user   = Rerank::user( $post, $cands );
		$tokens = Client::estimate_tokens( $system . $user );
		if ( $request->get_param( 'estimate' ) ) {
			return new \WP_REST_Response(
				array(
					'tokens'     => $tokens,
					// The connected provider and model are chosen by WordPress, so there is no price to estimate.
					'cost'       => Client::CORE === $provider ? null : Client::estimate_cost( $tokens, $provider ),
					'provider'   => $provider,
					'candidates' => count( $cands ),
				)
			);
		}
		if ( ! $cands ) {
			return new \WP_REST_Response( array( 'items' => array() ) );
		}
		$result = $this->ai->complete( $system, $user, array( 'max_tokens' => 600 ) );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 'anchormender_ai_no_connector' === $result->get_error_code() ? 400 : 502 ) );
			return $result;
		}
		Client::log_usage( 'rerank', $result );
		$by_id = array();
		foreach ( $cands as $c ) {
			$by_id[ $c['target_id'] ] = $c;
		}
		$items = array();
		foreach ( Rerank::parse( $result->text, array_keys( $by_id ) ) as $r ) {
			$c              = $by_id[ $r['id'] ];
			$c['ai_anchor'] = $r['anchor'];
			$c['ai_why']    = $r['why'];
			$items[]        = $c;
		}
		$items = $this->with_placements( $post, $items );
		foreach ( $items as &$it ) {
			if ( empty( $it['keyword'] ) && '' !== $it['ai_anchor'] && false !== mb_stripos( (string) $post->post_content, $it['ai_anchor'] ) ) {
				$it['placement']['anchor'] = $it['ai_anchor'];
			}
		}
		unset( $it );
		return new \WP_REST_Response(
			array(
				'items'      => $items,
				'tokens_in'  => $result->tokens_in,
				'tokens_out' => $result->tokens_out,
			)
		);
	}

	/**
	 * POST /insert.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function insert( \WP_REST_Request $request ) {
		$res = $this->inserter->insert( absint( $request->get_param( 'source_id' ) ), absint( $request->get_param( 'target_id' ) ), sanitize_text_field( (string) $request->get_param( 'anchor' ) ), (string) $request->get_param( 'paragraph_hash' ), (int) $this->settings->get( 'max_per_paragraph', 1 ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		return new \WP_REST_Response( $res, 201 );
	}

	/**
	 * POST /link-content: link an anchor in the classic editor's current (unsaved) content.
	 *
	 * Applies the same rules as the server-side inserts (Inserter::insert_in_content) and returns the new
	 * content for the editor. Nothing is saved; the caller puts the content back into the editor.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function link_content( \WP_REST_Request $request ) {
		$post_id   = absint( $request->get_param( 'post_id' ) );
		$target_id = absint( $request->get_param( 'target_id' ) );
		$anchor    = sanitize_text_field( (string) $request->get_param( 'anchor' ) );
		$hash      = (string) preg_replace( '/[^a-f0-9]/', '', strtolower( (string) $request->get_param( 'paragraph_hash' ) ) );
		// The editor's own content, returned only to this user; filtered by sanitize_editor_content().
		$content = (string) $request->get_param( 'content' );
		$source  = get_post( $post_id );
		$target  = get_post( $target_id );
		if ( ! $source || ! $target || 'publish' !== $target->post_status ) {
			return new \WP_Error( 'anchormender_not_found', __( 'Source or target post not found.', 'anchormender' ), array( 'status' => 404 ) );
		}
		if ( Builders::is_builder_post( $post_id ) || Builders::has_builder_markup( $content ) ) {
			return Inserter::builder_error();
		}
		if ( in_array( $target_id, array_map( 'intval', (array) get_post_meta( $post_id, '_anchormender_no_link_to', true ) ), true ) ) {
			return new \WP_Error( 'anchormender_blocked', __( 'This post is set to never link to that target.', 'anchormender' ), array( 'status' => 400 ) );
		}
		$pre = apply_filters( 'anchormender_before_insert', null, $source, $target, $anchor );
		if ( is_wp_error( $pre ) ) {
			return $pre;
		}
		$url = (string) get_permalink( $target );
		$new = $this->inserter->insert_in_content( $content, $anchor, $url, $hash, (int) $this->settings->get( 'max_per_paragraph', 1 ) );
		if ( is_wp_error( $new ) ) {
			$new->add_data( array( 'status' => 400 ) );
			return $new;
		}
		return new \WP_REST_Response(
			array(
				'content' => $new,
				'url'     => $url,
			)
		);
	}

	/**
	 * POST /skip.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function skip( \WP_REST_Request $request ): \WP_REST_Response {
		$post_id   = (int) $request->get_param( 'post_id' );
		$target_id = (int) $request->get_param( 'target_id' );
		// Skips echo the target title back; only published targets can be suggested, so only those can be skipped.
		if ( 'publish' !== get_post_status( $target_id ) ) {
			return new \WP_REST_Response( array( 'skipped' => $this->skips->for_post( $post_id ) ) );
		}
		if ( $request->get_param( 'undo' ) ) {
			$this->skips->remove( $post_id, $target_id );
		} else {
			$this->skips->add( $post_id, $target_id );
		}
		return new \WP_REST_Response( array( 'skipped' => $this->skips->for_post( $post_id ) ) );
	}

	/**
	 * POST /anchor-check.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function anchor_check( \WP_REST_Request $request ): \WP_REST_Response {
		$anchor  = sanitize_text_field( (string) $request->get_param( 'anchor' ) );
		$generic = AnchorQuality::is_generic( $anchor );
		$target  = (int) $request->get_param( 'target_id' );
		if ( $target && 'publish' !== get_post_status( $target ) ) {
			$target = 0; // Never derive anything from a post the caller may not be able to read.
		}
		return new \WP_REST_Response(
			array(
				'generic'    => $generic,
				'suggestion' => $generic && $target ? AnchorQuality::suggest_from_title( get_the_title( $target ) ) : '',
			)
		);
	}

	/**
	 * GET /rules/{post_id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_rules( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (int) $request['post_id'];
		return new \WP_REST_Response(
			array(
				'no_link_to'    => array_values( array_filter( array_map( 'intval', (array) get_post_meta( $id, '_anchormender_no_link_to', true ) ) ) ),
				'never_suggest' => '1' === (string) get_post_meta( $id, '_anchormender_never_suggest', true ),
			)
		);
	}

	/**
	 * POST /rules/{post_id}.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function save_rules( \WP_REST_Request $request ): \WP_REST_Response {
		$id = (int) $request['post_id'];
		if ( $request->has_param( 'no_link_to' ) ) {
			update_post_meta( $id, '_anchormender_no_link_to', array_values( array_unique( array_filter( array_map( 'intval', (array) $request->get_param( 'no_link_to' ) ) ) ) ) );
		}
		if ( $request->has_param( 'never_suggest' ) ) {
			if ( $request->get_param( 'never_suggest' ) ) {
				update_post_meta( $id, '_anchormender_never_suggest', '1' );
			} else {
				delete_post_meta( $id, '_anchormender_never_suggest' );
			}
		}
		return $this->get_rules( $request );
	}
}
