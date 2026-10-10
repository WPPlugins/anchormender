<?php
/**
 * Secret storage.
 *
 * @package Anchormender
 */

namespace Anchormender\Services;

defined( 'ABSPATH' ) || exit;

/**
 * Encrypts API keys with a key derived from the salts.
 */
class Crypto {

	/**
	 * Derived key.
	 */
	private static function key(): string {
		$auth   = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'anchormender';
		$secure = defined( 'SECURE_AUTH_KEY' ) ? SECURE_AUTH_KEY : 'anchormender-secure';
		return hash( 'sha256', $auth . $secure, true );
	}

	/**
	 * Encrypt.
	 *
	 * @param string $plain Plain text.
	 */
	public static function encrypt( string $plain ): string {
		if ( '' === $plain ) {
			return '';
		}
		if ( function_exists( 'sodium_crypto_secretbox' ) ) {
			$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			return 's:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}
		$iv = random_bytes( 16 );
		return 'o:' . base64_encode( $iv . openssl_encrypt( $plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt.
	 *
	 * @param string $cipher Cipher text.
	 */
	public static function decrypt( string $cipher ): string {
		if ( '' === $cipher ) {
			return '';
		}
		$mode = substr( $cipher, 0, 2 );
		$raw  = base64_decode( substr( $cipher, 2 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw ) {
			return '';
		}
		if ( 's:' === $mode && function_exists( 'sodium_crypto_secretbox_open' ) ) {
			$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
			$out   = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), $nonce, self::key() );
			return false === $out ? '' : $out;
		}
		if ( 'o:' === $mode ) {
			$out = openssl_decrypt( substr( $raw, 16 ), 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
			return false === $out ? '' : $out;
		}
		return '';
	}

	/**
	 * Store the AI key.
	 *
	 * @param string $plain Key.
	 */
	public static function store_ai_key( string $plain ): void {
		if ( '' === $plain ) {
			delete_option( 'anchormender_ai_key' );
			return;
		}
		update_option( 'anchormender_ai_key', self::encrypt( $plain ), false );
	}

	/**
	 * Read the AI key.
	 */
	public static function ai_key(): string {
		return self::decrypt( (string) get_option( 'anchormender_ai_key', '' ) );
	}

	/**
	 * Masked key for display.
	 */
	public static function ai_key_hint(): string {
		$key = self::ai_key();
		return $key ? str_repeat( '•', 8 ) . substr( $key, -4 ) : '';
	}
}
