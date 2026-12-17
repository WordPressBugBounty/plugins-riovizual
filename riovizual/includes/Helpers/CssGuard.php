<?php

namespace RioVizual\Helpers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cleans CSS that comes from block settings before it is printed.
 *
 * Block settings are saved by anyone who can edit the post, including
 * Contributors and Authors, who are not allowed to add raw HTML or
 * scripts. Their CSS can't run scripts, but it could load files from
 * another site (to track who views the page, or to read values from
 * the page with attribute selectors). For authors without the
 * `unfiltered_html` right this removes anything that loads an outside
 * file: @import, image-set() and url() pointing to another site.
 * Links to this site (uploads, theme files) and data: images still
 * work. CSS from admins and editors is printed as before.
 */
class CssGuard {

	/**
	 * @param string   $css
	 * @param int|null $author_id Who wrote it; null = author of the current post.
	 * @return string
	 */
	public static function clean( string $css, ?int $author_id = null ): string {
		// Never valid in CSS; stops a `</style>` breakout.
		$css = str_replace( '<', '', $css );
		if ( $css === '' ) {
			return $css;
		}

		if ( $author_id === null ) {
			$author_id = (int) get_post_field( 'post_author', get_the_ID() ?: 0 );
		}
		$trusted = $author_id > 0 && user_can( $author_id, 'unfiltered_html' );
		if ( (bool) apply_filters( 'rvh_css_author_trusted', $trusted, $author_id ) ) {
			return $css;
		}

		// Undo escapes (u\72l, \40import) and drop comments so the checks
		// below see the CSS the browser sees.
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		$css = (string) preg_replace_callback(
			'/\\\\([0-9a-fA-F]{1,6})\s?/',
			static function ( $m ) {
				$code = hexdec( $m[1] );
				return ( $code > 0 && $code < 0x110000 ) ? mb_chr( $code, 'UTF-8' ) : '';
			},
			$css
		);
		$css = (string) preg_replace( '/\\\\([a-zA-Z@(])/', '$1', $css );
		$css = str_replace( '<', '', $css );

		$css = (string) preg_replace( '/@import\b[^;{}]*;?/i', '', $css );
		$css = (string) preg_replace( '/(?:-webkit-)?image-set\s*\([^)]*\)/i', 'none', $css );
		$css = (string) preg_replace( '/\b(?:expression|-moz-binding|behavior)\b/i', '', $css );

		// Browsers also accept a url( that is never closed at the end of
		// the CSS, which the check below can't see. Drop it.
		$css = (string) preg_replace( '/url\s*\([^)]*$/is', 'none', $css );

		return (string) preg_replace_callback(
			'/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/is',
			static function ( $m ) {
				return self::is_allowed_url( trim( $m[2] ) ) ? $m[0] : 'none';
			},
			$css
		);
	}

	protected static function is_allowed_url( string $url ): bool {
		if ( $url === '' || $url[0] === '#' ) {
			return true;
		}
		if ( preg_match( '#^data:image/(png|jpe?g|gif|webp|svg\+xml)[;,]#i', $url ) ) {
			return true;
		}
		// Relative to this site (but not protocol-relative //host).
		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*:#i', $url ) && strpos( $url, '//' ) !== 0 && strpos( $url, '\\' ) === false ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( ( strpos( $url, '//' ) === 0 ? 'https:' : '' ) . $url, PHP_URL_HOST ) );
		$scheme = strtolower( (string) wp_parse_url( ( strpos( $url, '//' ) === 0 ? 'https:' : '' ) . $url, PHP_URL_SCHEME ) );
		if ( $host === '' || ! in_array( $scheme, [ 'http', 'https' ], true ) ) {
			return false;
		}
		$uploads = wp_get_upload_dir();
		$allowed = array_filter( [
			wp_parse_url( home_url(), PHP_URL_HOST ),
			wp_parse_url( site_url(), PHP_URL_HOST ),
			wp_parse_url( (string) ( $uploads['baseurl'] ?? '' ), PHP_URL_HOST ),
			wp_parse_url( content_url(), PHP_URL_HOST ),
			'fonts.gstatic.com',
		] );
		$allowed = array_map( 'strtolower', (array) apply_filters( 'rvh_css_allowed_hosts', $allowed ) );
		return in_array( $host, $allowed, true );
	}
}
