<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

/**
 * Códigos de tarjeta: generación, normalización, hash y cifrado.
 *
 * Formato visible: NK-XXXX-XXXX-XXXX. El alfabeto es base32 sin caracteres
 * ambiguos (sin 0, O, 1 ni I): 32 símbolos, 12 posiciones = 60 bits.
 * Forma canónica (la que se hashea): "NK" + 12 caracteres, sin guiones.
 */
class Nakama_GC_Codes {
	const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
	const PREFIX   = 'NK';
	const BODY_LENGTH = 12;
	const MIN_LENGTH  = 8;  // códigos físicos de terceros
	const MAX_LENGTH  = 32;
	const CIPHER      = 'aes-256-gcm';

	/** Genera un código nuevo en formato visible. */
	public static function generate() {
		$alphabet = self::ALPHABET; // 32 símbolos: 5 bits exactos por byte, sin sesgo.
		$bytes    = random_bytes( self::BODY_LENGTH );
		$body     = '';
		for ( $i = 0; $i < self::BODY_LENGTH; $i++ ) {
			$body .= $alphabet[ ord( $bytes[ $i ] ) & 31 ];
		}
		return self::format( self::PREFIX . $body );
	}

	/**
	 * Normaliza lo que escribe el cliente: mayúsculas y solo letras/números.
	 * Si escribe los 12 caracteres sin el prefijo NK, se agrega.
	 * Devuelve '' si el resultado no puede ser un código.
	 */
	public static function normalize( $raw ) {
		$code = strtoupper( (string) $raw );
		$code = preg_replace( '/[^A-Z0-9]/', '', $code );
		if ( null === $code ) {
			return '';
		}
		if (
			strlen( $code ) === self::BODY_LENGTH
			&& self::is_body( $code )
		) {
			$code = self::PREFIX . $code;
		}
		$length = strlen( $code );
		if ( $length < self::MIN_LENGTH || $length > self::MAX_LENGTH ) {
			return '';
		}
		return $code;
	}

	private static function is_body( $body ) {
		return '' !== $body && strspn( $body, self::ALPHABET ) === strlen( $body );
	}

	/** ¿El código canónico tiene el formato propio NK + 12? */
	public static function is_native( $canonical ) {
		return strlen( $canonical ) === strlen( self::PREFIX ) + self::BODY_LENGTH
			&& 0 === strpos( $canonical, self::PREFIX )
			&& self::is_body( substr( $canonical, strlen( self::PREFIX ) ) );
	}

	/** Forma visible: NK-XXXX-XXXX-XXXX para códigos propios; grupos de 4 para el resto. */
	public static function format( $canonical ) {
		$canonical = self::normalize( $canonical );
		if ( '' === $canonical ) {
			return '';
		}
		if ( self::is_native( $canonical ) ) {
			$body = substr( $canonical, strlen( self::PREFIX ) );
			return self::PREFIX . '-' . implode( '-', str_split( $body, 4 ) );
		}
		return implode( '-', str_split( $canonical, 4 ) );
	}

	public static function last4( $canonical ) {
		return substr( self::normalize( $canonical ), -4 );
	}

	/** Hash de búsqueda: HMAC-SHA256 con la sal de WordPress. */
	public static function hash( $canonical ) {
		return hash_hmac( 'sha256', self::normalize( $canonical ), self::salt() );
	}

	private static function salt() {
		if ( function_exists( 'wp_salt' ) ) {
			return wp_salt( 'auth' );
		}
		return defined( 'AUTH_SALT' ) ? AUTH_SALT : 'nakama-gift-cards';
	}

	private static function key() {
		$secret = defined( 'AUTH_KEY' ) ? AUTH_KEY : self::salt();
		return hash( 'sha256', 'nakama-gc|' . $secret, true );
	}

	/** Cifra el código para poder reenviarlo. '' si OpenSSL no está disponible. */
	public static function encrypt( $canonical ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$enc = openssl_encrypt( self::normalize( $canonical ), self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $enc ) {
			return '';
		}
		return 'v1:' . base64_encode( $iv . $tag . $enc );
	}

	public static function decrypt( $payload ) {
		if ( ! function_exists( 'openssl_decrypt' ) || 0 !== strpos( (string) $payload, 'v1:' ) ) {
			return '';
		}
		$raw = base64_decode( substr( $payload, 3 ), true );
		if ( false === $raw || strlen( $raw ) <= 28 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	/** Enmascarado para pantallas y etiquetas: ••••1234. */
	public static function mask( $last4 ) {
		return '••••' . $last4;
	}
}
