<?php
/**
 * Indexed documents, term df and postings.
 *
 * @package Anchormender
 */

namespace Anchormender\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Documents, terms and postings tables.
 */
class DocRepository {

	/**
	 * Find a doc.
	 *
	 * @param int $post_id Post.
	 */
	public function find( int $post_id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id = %d', Schema::table( 'docs' ), $post_id ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Docs by ids.
	 *
	 * @param int[] $ids Ids.
	 * @return array<int,array>
	 */
	public function find_many( array $ids ): array {
		global $wpdb;
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Schema::table( 'docs' ) ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['post_id'] ] = $this->hydrate( $r );
		}
		return $out;
	}

	/**
	 * Store a document: replaces vector + postings and adjusts df counts.
	 *
	 * @param int    $post_id Post.
	 * @param string $lang Language.
	 * @param array  $title_terms Title stems.
	 * @param array  $vector term => weight (already tf-idf, normalised later by caller or here).
	 * @param float  $norm Norm.
	 * @param int    $word_count Words.
	 * @param string $hash Content hash.
	 */
	public function store( int $post_id, string $lang, array $title_terms, array $vector, float $norm, int $word_count, string $hash ): void {
		global $wpdb;
		$old = $this->find( $post_id );
		if ( $old ) {
			$this->adjust_df( array_keys( $old['vector'] ), -1 );
			$wpdb->delete( Schema::table( 'postings' ), array( 'post_id' => $post_id ) );
		}
		$data = array(
			'post_id'      => $post_id,
			'lang'         => substr( $lang, 0, 10 ),
			'title_terms'  => implode( ' ', $title_terms ),
			'doc_vector'   => wp_json_encode( $vector ),
			'norm'         => $norm,
			'word_count'   => $word_count,
			'content_hash' => $hash,
			'indexed_at'   => current_time( 'mysql', true ),
		);
		if ( $old ) {
			$wpdb->update( Schema::table( 'docs' ), $data, array( 'post_id' => $post_id ) );
		} else {
			$wpdb->insert( Schema::table( 'docs' ), $data );
		}
		$this->adjust_df( array_keys( $vector ), 1 );
		foreach ( $vector as $term => $weight ) {
			$wpdb->insert(
				Schema::table( 'postings' ),
				array(
					'term'    => $term,
					'post_id' => $post_id,
					'weight'  => (float) $weight,
				)
			);
		}
	}

	/**
	 * Remove a doc.
	 *
	 * @param int $post_id Post.
	 */
	public function delete( int $post_id ): void {
		global $wpdb;
		$old = $this->find( $post_id );
		if ( ! $old ) {
			return;
		}
		$this->adjust_df( array_keys( $old['vector'] ), -1 );
		$wpdb->delete( Schema::table( 'postings' ), array( 'post_id' => $post_id ) );
		$wpdb->delete( Schema::table( 'docs' ), array( 'post_id' => $post_id ) );
	}

	/**
	 * Adjust df for terms.
	 *
	 * @param string[] $terms Terms.
	 * @param int      $delta +1 / -1.
	 */
	private function adjust_df( array $terms, int $delta ): void {
		global $wpdb;
		foreach ( $terms as $term ) {
			if ( $delta > 0 ) {
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (term, df) VALUES (%s, 1) ON DUPLICATE KEY UPDATE df = df + 1', Schema::table( 'terms' ), $term ) );
			} else {
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET df = GREATEST(df, 1) - 1 WHERE term = %s', Schema::table( 'terms' ), $term ) );
			}
		}
		if ( $delta < 0 ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE df = 0', Schema::table( 'terms' ) ) );
		}
	}

	/**
	 * Document frequency for terms.
	 *
	 * @param string[] $terms Terms.
	 * @return array<string,int>
	 */
	public function df( array $terms ): array {
		global $wpdb;
		$terms = array_values( array_unique( array_filter( array_map( 'strval', $terms ) ) ) );
		if ( ! $terms ) {
			return array();
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT term, df FROM %i WHERE term IN (' . implode( ',', array_fill( 0, count( $terms ), '%s' ) ) . ')', array_merge( array( Schema::table( 'terms' ) ), $terms ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only.
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ $r['term'] ] = (int) $r['df'];
		}
		return $out;
	}

	/**
	 * Candidate posts sharing at least $min terms with the query terms.
	 *
	 * @param string[] $terms Terms.
	 * @param int      $min Minimum shared terms.
	 * @param int      $limit Limit.
	 * @param string   $lang Language filter ('' = any).
	 * @return array<int,float> post_id => summed weight.
	 */
	public function candidates( array $terms, int $min = 2, int $limit = 500, string $lang = '' ): array {
		global $wpdb;
		$terms = array_values( array_unique( array_filter( array_map( 'strval', $terms ) ) ) );
		if ( ! $terms ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $terms ), '%s' ) );
		$params       = array_merge( array( Schema::table( 'postings' ), Schema::table( 'docs' ) ), $terms );
		// An empty language matches every document; a literal clause keeps the query fully prepared.
		$params[] = $lang;
		$params[] = $lang;
		$params[] = $min;
		$params[] = $limit;
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT p.post_id, COUNT(*) AS shared, SUM(p.weight) AS w FROM %i p INNER JOIN %i d ON d.post_id = p.post_id WHERE p.term IN ({$placeholders}) AND ( %s = '' OR d.lang = %s ) GROUP BY p.post_id HAVING shared >= %d ORDER BY w DESC LIMIT %d", $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders only.
		$out      = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['post_id'] ] = (float) $r['w'];
		}
		return $out;
	}

	/**
	 * Count docs.
	 *
	 * @param string $lang Language ('' = all).
	 */
	public function count( string $lang = '' ): int {
		global $wpdb;
		if ( '' !== $lang ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE lang = %s', Schema::table( 'docs' ), $lang ) );
		}
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'docs' ) ) );
	}

	/**
	 * All indexed ids with hashes.
	 *
	 * @return array<int,string>
	 */
	public function hashes(): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, content_hash FROM %i', Schema::table( 'docs' ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['post_id'] ] = (string) $r['content_hash'];
		}
		return $out;
	}

	/**
	 * Truncate everything.
	 */
	public function clear(): void {
		global $wpdb;
		foreach ( array( 'docs', 'terms', 'postings' ) as $t ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( $t ) ) ); // DELETE (not TRUNCATE) so it stays inside any open transaction.
		}
	}

	/**
	 * Cast.
	 *
	 * @param array $row Row.
	 */
	private function hydrate( array $row ): array {
		$row['post_id']     = (int) $row['post_id'];
		$row['norm']        = (float) $row['norm'];
		$row['word_count']  = (int) $row['word_count'];
		$row['title_terms'] = '' === $row['title_terms'] ? array() : explode( ' ', $row['title_terms'] );
		$vector             = json_decode( (string) ( $row['doc_vector'] ?? '' ), true );
		$row['vector']      = is_array( $vector ) ? array_map( 'floatval', $vector ) : array();
		unset( $row['doc_vector'] );
		return $row;
	}
}
