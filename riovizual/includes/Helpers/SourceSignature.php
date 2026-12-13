<?php

namespace RioVizual\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Signs a table's data-source settings when the block is rendered, so
 * the public data-table REST endpoint can tell a source configuration
 * this site actually published apart from one a visitor made up.
 *
 * render.php adds `sourceSig` to the frontend payload; the React app
 * sends it back as `source_sig`. For callers who can't edit posts the
 * endpoint only runs a source_type + source_config pair whose signature
 * verifies — so a visitor can no longer point the endpoint at arbitrary
 * URLs, files or queries.
 *
 * The signature is an HMAC keyed by the site's auth salt. Rotating the
 * salts invalidates signatures in full-page caches until they refresh.
 */
class SourceSignature {

	/**
	 * @param string $source_type
	 * @param array  $source_config
	 * @return string
	 */
	public static function sign( string $source_type, array $source_config ): string {
		return hash_hmac( 'sha256', self::canonical( $source_type, $source_config ), wp_salt( 'auth' ) );
	}

	/**
	 * @param string $source_type
	 * @param array  $source_config
	 * @param string $signature
	 * @return bool
	 */
	public static function verify( string $source_type, array $source_config, string $signature ): bool {
		if ( $signature === '' ) {
			return false;
		}
		return hash_equals( self::sign( $source_type, $source_config ), $signature );
	}

	/**
	 * Stable string form of the source settings. The config travels
	 * PHP → JSON in HTML → JS → JSON query string → PHP, so key order
	 * and integral floats (1.0 → 1) are normalised before hashing.
	 *
	 * @param string $source_type
	 * @param array  $source_config
	 * @return string
	 */
	protected static function canonical( string $source_type, array $source_config ): string {
		return (string) wp_json_encode( [ $source_type, self::normalize( $source_config ) ] );
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	protected static function normalize( $value ) {
		if ( is_array( $value ) ) {
			ksort( $value );
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::normalize( $v );
			}
			return $value;
		}
		if ( is_float( $value ) && floor( $value ) === $value && abs( $value ) < PHP_INT_MAX ) {
			return (int) $value;
		}
		return $value;
	}
}
