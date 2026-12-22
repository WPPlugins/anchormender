<?php
/**
 * Target keywords.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * The anchormender_keywords table: phrases an editor wants a post linked with.
 *
 * @since 1.1.0
 */
class KeywordRepository {

	const MAX_PHRASES = 10;
	const MIN_LENGTH  = 2;
	const MAX_LENGTH  = 80;
	const CACHE_GROUP = 'anchormender_keywords';

	/**
	 * Collapse whitespace (including non-breaking spaces) and trim.
	 *
	 * @param string $phrase Phrase.
	 */
	public static function tidy( string $phrase ): string {
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', wp_strip_all_tags( $phrase ) ) );
	}

	/**
	 * Normalised form used for de-duplication and the table key: tidied and lower-cased.
	 *
	 * @param string $phrase Phrase.
	 */
	public static function normalize( string $phrase ): string {
		return mb_strtolower( self::tidy( $phrase ), 'UTF-8' );
	}

	/**
	 * Whether a tidied phrase has an allowed length.
	 *
	 * @param string $phrase Tidied phrase.
	 */
	public static function valid_length( string $phrase ): bool {
		$len = mb_strlen( $phrase, 'UTF-8' );
		return $len >= self::MIN_LENGTH && $len <= self::MAX_LENGTH;
	}

	/**
	 * Clean a list: tidy each phrase, drop ones outside 2-80 characters, remove case-insensitive
	 * duplicates (first one wins) and keep at most 10.
	 *
	 * @param array $phrases Phrases.
	 * @return string[]
	 */
	public static function clean( array $phrases ): array {
		$out  = array();
		$seen = array();
		foreach ( $phrases as $phrase ) {
			if ( ! is_scalar( $phrase ) ) {
				continue;
			}
			$phrase = self::tidy( (string) $phrase );
			$norm   = mb_strtolower( $phrase, 'UTF-8' );
			if ( ! self::valid_length( $phrase ) || isset( $seen[ $norm ] ) ) {
				continue;
			}
			$seen[ $norm ] = true;
			$out[]         = $phrase;
			if ( count( $out ) >= self::MAX_PHRASES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Phrases stored for a post, in the order they were saved.
	 *
	 * @param int $post_id Post.
	 * @return string[]
	 */
	public function for_post( int $post_id ): array {
		global $wpdb;
		return array_map( 'strval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT phrase FROM %i WHERE post_id = %d ORDER BY position ASC', Schema::table( 'keywords' ), $post_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Replace a post's phrases. Returns the cleaned list that was stored.
	 *
	 * @param int    $post_id Post.
	 * @param array  $phrases Phrases.
	 * @param string $lang Language of the post.
	 * @return string[]
	 */
	public function set( int $post_id, array $phrases, string $lang ): array {
		global $wpdb;
		$clean = self::clean( $phrases );
		$wpdb->delete( Schema::table( 'keywords' ), array( 'post_id' => $post_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $clean as $i => $phrase ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				Schema::table( 'keywords' ),
				array(
					'post_id'     => $post_id,
					'phrase'      => $phrase,
					'phrase_norm' => mb_strtolower( $phrase, 'UTF-8' ),
					'lang'        => substr( $lang, 0, 10 ),
					'position'    => $i,
				),
				array( '%d', '%s', '%s', '%s', '%d' )
			);
		}
		self::flush();
		return $clean;
	}

	/**
	 * Remove a post's phrases.
	 *
	 * @param int $post_id Post.
	 */
	public function delete( int $post_id ): void {
		global $wpdb;
		if ( $wpdb->delete( Schema::table( 'keywords' ), array( 'post_id' => $post_id ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::flush();
		}
	}

	/**
	 * Keep the stored language in step with the post's language (called when the post is indexed).
	 *
	 * @param int    $post_id Post.
	 * @param string $lang Language.
	 */
	public function set_lang( int $post_id, string $lang ): void {
		global $wpdb;
		$lang = substr( $lang, 0, 10 );
		if ( $wpdb->query( $wpdb->prepare( 'UPDATE %i SET lang = %s WHERE post_id = %d AND lang <> %s', Schema::table( 'keywords' ), $lang, $post_id, $lang ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::flush();
		}
	}

	/**
	 * Phrases of indexed posts in a language ('' = every language), newest-modified posts first.
	 *
	 * Cached in the object cache until any phrase changes.
	 *
	 * @param string $lang Language ('' for all).
	 * @param int    $limit Maximum rows.
	 * @return array[] post_id, phrase, phrase_norm
	 */
	public function all_for_lang( string $lang, int $limit ): array {
		global $wpdb;
		$limit = max( 0, $limit );
		$key   = 'all:' . md5( $lang . '|' . $limit ) . ':' . wp_cache_get_last_changed( self::CACHE_GROUP );
		$rows  = wp_cache_get( $key, self::CACHE_GROUP );
		if ( is_array( $rows ) ) {
			return $rows;
		}
		if ( 0 === $limit ) {
			return array();
		}
		$table = Schema::table( 'keywords' );
		$docs  = Schema::table( 'docs' );
		if ( '' === $lang ) {
			$sql = $wpdb->prepare( 'SELECT k.post_id, k.phrase, k.phrase_norm FROM %i k INNER JOIN %i d ON d.post_id = k.post_id INNER JOIN %i p ON p.ID = k.post_id ORDER BY p.post_modified_gmt DESC, k.post_id DESC, k.position ASC LIMIT %d', $table, $docs, $wpdb->posts, $limit );
		} else {
			$sql = $wpdb->prepare( 'SELECT k.post_id, k.phrase, k.phrase_norm FROM %i k INNER JOIN %i d ON d.post_id = k.post_id INNER JOIN %i p ON p.ID = k.post_id WHERE k.lang = %s ORDER BY p.post_modified_gmt DESC, k.post_id DESC, k.position ASC LIMIT %d', $table, $docs, $wpdb->posts, $lang, $limit );
		}
		$rows = array();
		foreach ( (array) $wpdb->get_results( $sql, ARRAY_A ) as $r ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- prepared above.
			$rows[] = array(
				'post_id'     => (int) $r['post_id'],
				'phrase'      => (string) $r['phrase'],
				'phrase_norm' => (string) $r['phrase_norm'],
			);
		}
		wp_cache_set( $key, $rows, self::CACHE_GROUP );
		return $rows;
	}

	/**
	 * Number of phrases of indexed posts in a language ('' = every language).
	 *
	 * @param string $lang Language ('' for all).
	 */
	public function count_for_lang( string $lang ): int {
		global $wpdb;
		$table = Schema::table( 'keywords' );
		$docs  = Schema::table( 'docs' );
		if ( '' === $lang ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i k INNER JOIN %i d ON d.post_id = k.post_id', $table, $docs ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i k INNER JOIN %i d ON d.post_id = k.post_id WHERE k.lang = %s', $table, $docs, $lang ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Largest number of phrases any one language has (for the settings screen's scan-limit note).
	 */
	public function max_per_lang(): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) AS n FROM %i k INNER JOIN %i d ON d.post_id = k.post_id GROUP BY k.lang ORDER BY n DESC LIMIT 1', Schema::table( 'keywords' ), Schema::table( 'docs' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Indexed posts whose stored content may contain any of the phrases (a case-insensitive LIKE on the
	 * phrase's words in order); callers confirm each hit with KeywordMatcher. Newest-modified first.
	 *
	 * @param string[] $phrases Phrases.
	 * @param int      $exclude Post to leave out.
	 * @param string   $lang Language ('' for all).
	 * @param int      $limit Maximum posts.
	 * @return int[]
	 */
	public function posts_containing( array $phrases, int $exclude, string $lang, int $limit ): array {
		global $wpdb;
		$likes = array();
		foreach ( $phrases as $phrase ) {
			$words = preg_split( '/[\s\x{00A0}]+/u', self::tidy( (string) $phrase ), -1, PREG_SPLIT_NO_EMPTY );
			if ( $words ) {
				$likes[] = '%' . implode( '%', array_map( array( $wpdb, 'esc_like' ), $words ) ) . '%';
			}
		}
		if ( ! $likes || $limit < 1 ) {
			return array();
		}
		// One query per phrase (at most 10), merged newest first.
		$found = array();
		foreach ( $likes as $like ) {
			if ( '' === $lang ) {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_modified_gmt FROM %i p INNER JOIN %i d ON d.post_id = p.ID WHERE p.ID <> %d AND p.post_content LIKE %s ORDER BY p.post_modified_gmt DESC, p.ID DESC LIMIT %d', $wpdb->posts, Schema::table( 'docs' ), $exclude, $like, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.ID, p.post_modified_gmt FROM %i p INNER JOIN %i d ON d.post_id = p.ID WHERE p.ID <> %d AND p.post_content LIKE %s AND d.lang = %s ORDER BY p.post_modified_gmt DESC, p.ID DESC LIMIT %d', $wpdb->posts, Schema::table( 'docs' ), $exclude, $like, $lang, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
			foreach ( (array) $rows as $r ) {
				$found[ (int) $r['ID'] ] = (string) $r['post_modified_gmt'];
			}
		}
		uksort(
			$found,
			static function ( $a, $b ) use ( $found ) {
				return strcmp( $found[ $b ], $found[ $a ] ) ?: $b <=> $a;
			}
		);
		return array_slice( array_keys( $found ), 0, $limit );
	}

	/**
	 * Invalidate cached phrase lists.
	 */
	public static function flush(): void {
		wp_cache_set_last_changed( self::CACHE_GROUP );
	}
}
