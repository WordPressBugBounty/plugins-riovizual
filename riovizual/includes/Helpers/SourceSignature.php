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
	public static function sign( string $source_type, array $source_config, ?int $post_id = null ): string {
		// Bound to the post the table is shown in, so a signature made
		// while previewing a draft (or for a post later unpublished)
		// can't be replayed by visitors. Format: "<post id>.<hmac>".
		if ( $post_id === null ) {
			$post_id = (int) get_the_ID();
		}
		$post_id = max( 0, $post_id );
		// No post (0) is fine on a real page (widgets, theme templates),
		// but in a REST or admin-ajax render (block previews, page-builder
		// previews) it would let an editor mint a signature not tied to
		// any post and hand it to visitors. Editors don't need one.
		if ( $post_id === 0 && ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || wp_doing_ajax() ) ) {
			return '';
		}
		return $post_id . '.' . self::hmac( $source_type, $source_config, $post_id );
	}

	/**
	 * @param int|null $post_id null = the old, unbound format.
	 */
	protected static function hmac( string $source_type, array $source_config, ?int $post_id ): string {
		$payload = self::canonical( $source_type, $source_config );
		if ( $post_id !== null ) {
			$payload .= '|post:' . $post_id;
		}
		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * The post a signature is bound to: an id, 0 (shown outside any
	 * post), or null (old format / malformed).
	 */
	public static function post_id( string $signature ): ?int {
		return preg_match( '/^(\d+)\.[a-f0-9]{64}$/', $signature, $m ) ? (int) $m[1] : null;
	}

	/**
	 * Signatures from before they were bound to a post are still
	 * accepted for 14 days after updating, so pages in a full-page
	 * cache keep working until they refresh.
	 */
	protected static function accept_legacy(): bool {
		$until = (int) get_option( 'rvh_dt_sig_legacy_until', 0 );
		if ( $until === 0 ) {
			$until = time() + 14 * DAY_IN_SECONDS;
			update_option( 'rvh_dt_sig_legacy_until', $until, false );
		}
		return (bool) apply_filters( 'rvh_dt_accept_legacy_signatures', time() < $until );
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

		$post_id = self::post_id( $signature );
		if ( $post_id === null ) {
			return preg_match( '/^[a-f0-9]{64}$/', $signature )
				&& self::accept_legacy()
				&& hash_equals( self::hmac( $source_type, $source_config, null ), $signature );
		}

		$expected = $post_id . '.' . self::hmac( $source_type, $source_config, $post_id );
		if ( ! hash_equals( $expected, $signature ) ) {
			return false;
		}
		if ( $post_id === 0 ) {
			return true;
		}

		// The post must still be one this caller may see.
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		if ( $post->post_status !== 'publish' && ! current_user_can( 'read_post', $post_id ) ) {
			return false;
		}
		if ( ! is_post_publicly_viewable( $post ) && ! current_user_can( 'read_post', $post_id ) ) {
			return false;
		}
		return ! post_password_required( $post );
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
