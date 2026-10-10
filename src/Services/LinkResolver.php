<?php
/**
 * URL → post id.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves internal hrefs to post ids with a small cache.
 */
class LinkResolver {

	/**
	 * Cache.
	 *
	 * @var array<string,int>
	 */
	private $cache = array();

	/**
	 * Home host without www.
	 */
	private function home_host(): string {
		return preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
	}

	/**
	 * Is external?
	 *
	 * @param string $href Href.
	 */
	public function is_external( string $href ): bool {
		if ( ! preg_match( '#^(https?:)?//#i', $href ) ) {
			return false;
		}
		$host = preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( 0 === strpos( $href, '//' ) ? 'https:' . $href : $href, PHP_URL_HOST ) ) );
		return '' !== $host && $host !== $this->home_host();
	}

	/**
	 * Resolve.
	 *
	 * @param string $href Href.
	 */
	public function resolve( string $href ): int {
		$href = trim( $href );
		if ( '' === $href || '#' === $href[0] || preg_match( '/^(mailto|tel|javascript):/i', $href ) || $this->is_external( $href ) ) {
			return 0;
		}
		if ( 0 === strpos( $href, '//' ) ) {
			$href = 'https:' . $href;
		}
		if ( '/' === $href[0] ) {
			$href = home_url( $href );
		} elseif ( ! preg_match( '#^https?://#i', $href ) ) {
			return 0;
		}
		$href = strtok( $href, '#' ) ?: $href;
		$key  = md5( $href );
		if ( isset( $this->cache[ $key ] ) ) {
			return $this->cache[ $key ];
		}
		$id = 0;
		$q  = (string) wp_parse_url( $href, PHP_URL_QUERY );
		if ( '' !== $q ) {
			parse_str( $q, $params );
			if ( ! empty( $params['p'] ) ) {
				$id = (int) $params['p'];
			} elseif ( ! empty( $params['page_id'] ) ) {
				$id = (int) $params['page_id'];
			}
		}
		if ( ! $id ) {
			$id = (int) url_to_postid( $href );
			if ( ! $id ) {
				$alt = '/' === substr( $href, -1 ) ? rtrim( $href, '/' ) : $href . '/';
				$id  = (int) url_to_postid( $alt );
			}
		}
		$this->cache[ $key ] = $id;
		if ( count( $this->cache ) > 5000 ) {
			$this->cache = array_slice( $this->cache, -2500, null, true );
		}
		return $id;
	}

	/**
	 * Reset.
	 */
	public function reset(): void {
		$this->cache = array();
	}
}
