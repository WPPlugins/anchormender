<?php
/**
 * Classic editor meta box.
 *
 * @package Anchormender
 */

namespace Anchormender\Editor;

use Anchormender\Db\KeywordRepository;
use Anchormender\Services\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Suggestions box for the classic editor (assets/js/classic.js; links are placed by POST /link-content).
 */
class MetaBox {

	/**
	 * Settings.
	 *
	 * @var Settings
	 */
	private $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Hooks.
	 */
	public function register_hooks(): void {
		add_action( 'add_meta_boxes', array( $this, 'add' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Only for classic editor screens.
	 *
	 * @param string $post_type Post type.
	 * @param mixed  $post Post.
	 */
	public function add( $post_type, $post ): void {
		if ( ! in_array( $post_type, $this->settings->post_types(), true ) || ! $post instanceof \WP_Post ) {
			return;
		}
		if ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) {
			return;
		}
		add_meta_box( 'anchormender-metabox', __( 'Anchormender – internal links', 'anchormender' ), array( $this, 'render' ), $post_type, 'side', 'default' );
	}

	/**
	 * Render.
	 *
	 * @param \WP_Post $post Post.
	 */
	public function render( \WP_Post $post ): void {
		$keywords = ( new KeywordRepository() )->for_post( (int) $post->ID );
		echo '<div id="anchormender-classic" data-post="' . (int) $post->ID . '"><p class="description">' . esc_html__( 'Suggestions use the text currently in the editor, including unsaved changes. They load when the screen opens; click Refresh to update them after editing.', 'anchormender' ) . '</p><p><button type="button" class="button" id="anchormender-classic-refresh">' . esc_html__( 'Refresh', 'anchormender' ) . '</button></p><ul id="anchormender-classic-list"></ul>';
		echo '<div class="anchormender-classic-keywords"><p><label for="anchormender-classic-keywords"><strong>' . esc_html__( 'Target keywords', 'anchormender' ) . '</strong></label> <span class="anchormender-muted" id="anchormender-classic-keywords-count">'
			/* translators: 1: number of keywords, 2: maximum. */
			. esc_html( sprintf( __( '%1$d of %2$d', 'anchormender' ), count( $keywords ), KeywordRepository::MAX_PHRASES ) ) . '</span></p>'
			. '<textarea id="anchormender-classic-keywords" class="widefat" rows="3" aria-describedby="anchormender-classic-keywords-help">' . esc_textarea( implode( "\n", $keywords ) ) . '</textarea>'
			. '<p class="description" id="anchormender-classic-keywords-help">' . esc_html__( 'One phrase per line, up to 10. When another post contains one of these exact phrases, Anchormender suggests linking it here with that phrase. “hosting cost” does not match “hosting costs”; add both if you want both.', 'anchormender' ) . '</p>'
			. '<p><button type="button" class="button" id="anchormender-classic-keywords-save">' . esc_html__( 'Save keywords', 'anchormender' ) . '</button> <span id="anchormender-classic-keywords-msg" role="status"></span></p></div></div>';
	}

	/**
	 * Enqueue classic script on post screens using the classic editor.
	 *
	 * @param string $hook Hook.
	 */
	public function enqueue( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( function_exists( 'use_block_editor_for_post_type' ) && use_block_editor_for_post_type( $screen->post_type ) && ! isset( $_GET['classic-editor'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		wp_enqueue_script( 'anchormender-classic', ANCHORMENDER_URL . 'assets/js/classic.js', array( 'jquery' ), ANCHORMENDER_VERSION, true );
		wp_localize_script(
			'anchormender-classic',
			'anchormenderData',
			array(
				'restUrl' => esc_url_raw( rest_url( 'anchormender/v1' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'insert'   => __( 'Insert', 'anchormender' ),
					'skip'     => __( 'Skip', 'anchormender' ),
					'anchor'   => __( 'Anchor text', 'anchormender' ),
					'none'     => __( 'No suggestions for this post. Write a bit more and click Refresh.', 'anchormender' ),
					'empty'    => __( 'The content index is empty. Build it in Anchormender → Report.', 'anchormender' ),
					'inserted' => __( 'Link inserted. Save the post to keep it.', 'anchormender' ),
					'changed'  => __( 'The text changed while the link was being added. Nothing was changed; try again.', 'anchormender' ),
					'error'    => __( 'The link could not be added.', 'anchormender' ),
					'builder'  => __( 'This post is built with a page builder, so Anchormender will not insert links into it.', 'anchormender' ),
					'keyword'  => __( 'Target keyword', 'anchormender' ),
					/* translators: 1: number of keywords, 2: maximum. */
					'count'    => __( '%1$d of %2$d', 'anchormender' ),
					'saved'    => __( 'Keywords saved.', 'anchormender' ),
					'tooMany'  => __( 'A post can have at most 10 target keywords.', 'anchormender' ),
				),
			)
		);
	}
}
