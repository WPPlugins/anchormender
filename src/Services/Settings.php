<?php
/**
 * Settings.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Option anchormender_settings.
 */
class Settings {

	const OPTION = 'anchormender_settings';

	/**
	 * Defaults.
	 */
	public static function defaults(): array {
		return array(
			'post_types'         => array( 'post', 'page' ),
			'excluded_ids'       => array(),
			'excluded_terms'     => array(),
			'min_score'          => 12,
			'max_suggestions'    => 15,
			'max_per_paragraph'  => 1,
			'max_links_per_post' => 10,
			'auto_refresh'       => true,
			'extra_stopwords'    => '',
			'index_batch'        => 100,
			'ai_enabled'         => false,
			'ai_provider'        => \Anchormender\Ai\Client::core_supported() ? \Anchormender\Ai\Client::CORE : 'openai',
			'ai_model'           => '',
			'ai_base_url'        => '',
			'keep_data'          => false,
		);
	}

	/**
	 * Ensure the option exists.
	 */
	public static function ensure_defaults(): void {
		if ( false === get_option( self::OPTION ) ) {
			add_option( self::OPTION, self::defaults(), '', true );
		}
	}

	/**
	 * All.
	 */
	public static function get_all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $stored ) ? $stored : array() );
	}

	/**
	 * One.
	 *
	 * @param string $key Key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public function get( string $key, $fallback = null ) {
		$all = self::get_all();
		return array_key_exists( $key, $all ) ? $all[ $key ] : $fallback;
	}

	/**
	 * Save.
	 *
	 * @param array $input Input.
	 */
	public function save( array $input ): array {
		$all = array_merge( self::get_all(), $this->sanitize( $input ) );
		update_option( self::OPTION, $all, false );
		return $all;
	}

	/**
	 * Sanitise.
	 *
	 * @param array $input Input.
	 */
	public function sanitize( array $input ): array {
		$defaults = self::defaults();
		$out      = array();
		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}
			$default = $defaults[ $key ];
			if ( is_bool( $default ) ) {
				$out[ $key ] = (bool) $value;
			} elseif ( is_int( $default ) ) {
				$out[ $key ] = max( 0, (int) $value );
			} elseif ( is_array( $default ) ) {
				$list = is_array( $value ) ? $value : preg_split( '/[\r\n,]+/', (string) $value );
				$list = array_values(
					array_filter(
						array_map( 'trim', array_map( 'sanitize_text_field', array_map( 'strval', (array) $list ) ) ),
						static function ( $v ) {
							return '' !== $v;
						}
					)
				);
				if ( in_array( $key, array( 'excluded_ids', 'excluded_terms' ), true ) ) {
					$list = array_values( array_filter( array_map( 'intval', $list ) ) );
				} elseif ( 'post_types' === $key ) {
					$list = array_values( array_filter( $list, 'post_type_exists' ) );
				}
				$out[ $key ] = $list;
			} else {
				$out[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		if ( isset( $out['min_score'] ) ) {
			$out['min_score'] = max( 1, min( 90, $out['min_score'] ) );
		}
		if ( isset( $out['max_suggestions'] ) ) {
			$out['max_suggestions'] = max( 1, min( 50, $out['max_suggestions'] ) );
		}
		if ( isset( $out['max_per_paragraph'] ) ) {
			$out['max_per_paragraph'] = max( 1, min( 5, $out['max_per_paragraph'] ) );
		}
		if ( isset( $out['max_links_per_post'] ) ) {
			$out['max_links_per_post'] = max( 1, min( 100, $out['max_links_per_post'] ) );
		}
		if ( isset( $out['index_batch'] ) ) {
			$out['index_batch'] = max( 10, min( 500, $out['index_batch'] ) );
		}
		if ( isset( $out['ai_provider'] ) && ! in_array( $out['ai_provider'], array( \Anchormender\Ai\Client::CORE, 'openai', 'anthropic', 'gemini', 'compatible' ), true ) ) {
			$out['ai_provider'] = $defaults['ai_provider'];
		}
		if ( isset( $out['ai_base_url'] ) ) {
			$out['ai_base_url'] = esc_url_raw( $out['ai_base_url'] );
		}
		if ( isset( $out['extra_stopwords'] ) ) {
			$out['extra_stopwords'] = strtolower( preg_replace( '/[^\p{L}\p{N}\s,]/u', '', $out['extra_stopwords'] ) );
		}
		return $out;
	}

	/**
	 * Capability.
	 *
	 * @param string $context Context.
	 */
	public static function capability( string $context = 'default' ): string {
		return (string) apply_filters( 'anchormender_capability', 'edit_others_posts', $context );
	}

	/**
	 * Post types to index.
	 *
	 * @return string[]
	 */
	public function post_types(): array {
		$types    = (array) $this->get( 'post_types', array( 'post', 'page' ) );
		$excluded = (array) apply_filters( 'anchormender_excluded_post_types', array( 'attachment' ) );
		return array_values( array_filter( array_diff( array_map( 'strval', $types ), $excluded ), 'post_type_exists' ) );
	}
}
