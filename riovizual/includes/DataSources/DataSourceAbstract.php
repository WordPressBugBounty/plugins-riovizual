<?php

namespace RioVizual\DataSources;

abstract class DataSourceAbstract implements DataSourceInterface {
	protected $config = [];

	public function __construct( array $config = [] ) {
		$this->config = $config;
	}

	protected function normalize_args( array $args ): array {
		return [
			'page'      => isset( $args['page'] ) ? absint( $args['page'] ) : 1,
			'per_page'  => isset( $args['per_page'] ) ? absint( $args['per_page'] ) : 10,
			'search'    => isset( $args['search'] ) ? sanitize_text_field( $args['search'] ) : '',
			'filters'   => isset( $args['filters'] ) && is_array( $args['filters'] ) ? $args['filters'] : [],
			'sort'      => isset( $args['sort'] ) && is_array( $args['sort'] ) ? $args['sort'] : [],
			'columns'   => isset( $args['columns'] ) && is_array( $args['columns'] ) ? $args['columns'] : [],
		];
	}

	protected function normalize_sort( array $sort ): array {
		$direction = isset( $sort['direction'] ) && in_array( strtoupper( $sort['direction'] ), [ 'ASC', 'DESC' ], true ) ? strtoupper( $sort['direction'] ) : 'ASC';

		return [
			'column'    => isset( $sort['column'] ) ? sanitize_text_field( $sort['column'] ) : '',
			'direction' => $direction,
		];
	}

	/**
	 * Whether private / internal URLs (loopback, RFC1918, link-local,
	 * cloud metadata…) may be fetched. Off for everyone by default.
	 *
	 * This used to follow the *viewer* (admins allowed). The URL comes
	 * from block content, which any Contributor can write, so an admin
	 * previewing a pending post (or opening it in the editor) made the
	 * server fetch the Contributor's internal URL unguarded — a stored
	 * SSRF. Who wrote the URL can't be told reliably (synced patterns,
	 * revisions, other users editing), so the only safe default is "no".
	 *
	 * Sites that really read from an internal API can opt in:
	 *   add_filter( 'rvh_dt_allow_private_remote_urls', '__return_true' );
	 */
	protected static function can_fetch_private_urls(): bool {
		return (bool) apply_filters( 'rvh_dt_allow_private_remote_urls', false );
	}

	/**
	 * SSRF guard for any server-side URL fetch performed on behalf of a
	 * request. Throws when the URL targets a private / reserved /
	 * non-http(s) destination, unless the user may fetch private URLs.
	 *
	 * @param string $url URL about to be fetched.
	 * @return void
	 */
	protected function guard_remote_url( string $url ): void {
		if ( self::can_fetch_private_urls() ) {
			return;
		}
		if ( ! self::is_public_url( $url ) ) {
			throw new \RuntimeException(
				__( 'Remote URL must be a public http(s) URL on a public host.', 'riovizual' )
			);
		}
	}

	/**
	 * True only for http(s) URLs whose host resolves exclusively to
	 * public IPs. Blocks loopback, link-local (cloud metadata), RFC1918,
	 * CGNAT and reserved ranges (IPv4 and IPv6), plus .localhost /
	 * .local / .internal hostnames.
	 *
	 * @param string $url
	 * @return bool
	 */
	protected static function is_public_url( string $url ): bool {
		return ! empty( self::resolve_public_ips( $url ) );
	}

	/**
	 * Resolve a URL's host to every A / AAAA address and return them —
	 * or [] when the URL is not http(s), the host is internal, does not
	 * resolve, or ANY resolved address is non-public. Checking every
	 * record (not just the first IPv4 one) stops a host with a public A
	 * record and a loopback AAAA record from slipping through.
	 *
	 * @param string $url
	 * @return string[]
	 */
	protected static function resolve_public_ips( string $url ): array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return [];
		}

		$scheme = strtolower( $parts['scheme'] ?? '' );
		if ( $scheme !== 'http' && $scheme !== 'https' ) {
			return [];
		}

		$host = strtolower( trim( $parts['host'] ?? '', '[]' ) );
		if ( $host === '' ) {
			return [];
		}

		foreach ( [ '.localhost', '.local', '.internal' ] as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix || $host === ltrim( $suffix, '.' ) ) {
				return [];
			}
		}

		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = [ $host ];
		} else {
			$ips = [];
			$v4  = gethostbynamel( $host );
			if ( is_array( $v4 ) ) {
				$ips = $v4;
			}
			if ( function_exists( 'dns_get_record' ) ) {
				$v6 = @dns_get_record( $host, DNS_AAAA ); // phpcs:ignore
				if ( is_array( $v6 ) ) {
					foreach ( $v6 as $record ) {
						if ( ! empty( $record['ipv6'] ) ) {
							$ips[] = $record['ipv6'];
						}
					}
				}
			}
		}

		if ( empty( $ips ) ) {
			return [];
		}
		foreach ( $ips as $ip ) {
			if ( ! self::is_public_ip( $ip ) ) {
				return [];
			}
		}
		return array_values( array_unique( $ips ) );
	}

	/**
	 * @param string $ip
	 * @return bool
	 */
	protected static function is_public_ip( string $ip ): bool {
		// Normalise first: the same address has many spellings
		// (::ffff:7f00:1, 0:0:0:0:0:ffff:127.0.0.1, 64:ff9b::7f00:1 …),
		// and PHP's range flags only understand some of them.
		$bin = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $bin === false ) {
			return false;
		}

		if ( strlen( $bin ) === 16 ) {
			$zero10 = str_repeat( "\0", 10 );
			$embedded = null;
			if ( substr( $bin, 0, 12 ) === $zero10 . "\xff\xff" || substr( $bin, 0, 12 ) === $zero10 . "\0\0" ) {
				$embedded = substr( $bin, 12, 4 ); // IPv4-mapped / IPv4-compatible (also :: and ::1)
			} elseif ( substr( $bin, 0, 12 ) === "\x00\x64\xff\x9b" . str_repeat( "\0", 8 ) ) {
				$embedded = substr( $bin, 12, 4 ); // NAT64 64:ff9b::/96
			} elseif ( substr( $bin, 0, 2 ) === "\x20\x02" ) {
				$embedded = substr( $bin, 2, 4 );  // 6to4 2002::/16
			}
			if ( $embedded !== null ) {
				return self::is_public_ip( (string) inet_ntop( $embedded ) );
			}

			$b0 = ord( $bin[0] );
			$b1 = ord( $bin[1] );
			if ( $b0 === 0xff                                   // multicast ff00::/8
				|| ( $b0 === 0xfe && ( $b1 & 0xc0 ) === 0x80 )  // link-local fe80::/10
				|| ( $b0 === 0xfe && ( $b1 & 0xc0 ) === 0xc0 )  // site-local fec0::/10
				|| ( $b0 & 0xfe ) === 0xfc                       // unique local fc00::/7
				|| substr( $bin, 0, 4 ) === "\x20\x01\x00\x00"  // Teredo 2001::/32 (hides an IPv4)
				|| substr( $bin, 0, 4 ) === "\x20\x01\x0d\xb8"  // documentation 2001:db8::/32
				|| substr( $bin, 0, 6 ) === "\x00\x64\xff\x9b\x00\x01" // local NAT64 64:ff9b:1::/48
			) {
				return false;
			}
		}

		$ip = (string) inet_ntop( $bin ); // canonical form

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		// IPv4 ranges PHP's filter does not cover.
		if ( strlen( $bin ) === 4 ) {
			$long   = ip2long( $ip );
			$ranges = [
				[ '0.0.0.0', 8 ], [ '100.64.0.0', 10 ], [ '192.0.0.0', 24 ], [ '192.0.2.0', 24 ],
				[ '192.88.99.0', 24 ], [ '198.18.0.0', 15 ], [ '198.51.100.0', 24 ], [ '203.0.113.0', 24 ],
				[ '224.0.0.0', 4 ], [ '240.0.0.0', 4 ],
			];
			foreach ( $ranges as $range ) {
				$mask = -1 << ( 32 - $range[1] );
				if ( ( $long & $mask ) === ( ip2long( $range[0] ) & $mask ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Map a URL that points into this site's uploads directory to the
	 * real file on disk, or '' when it doesn't (or escapes uploads).
	 *
	 * @param string $url
	 * @return string
	 */
	protected static function is_uploads_url( string $url ): bool {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) ) {
			return false;
		}
		$base = trailingslashit( set_url_scheme( $uploads['baseurl'], 'http' ) );
		return strpos( set_url_scheme( $url, 'http' ), $base ) === 0;
	}

	/**
	 * Whether a file already resolved inside the uploads folder may be
	 * read as table data. Only data file types, and never from a folder
	 * another plugin has locked down (WooCommerce paid downloads and
	 * logs, form uploads, backups …) — reading from disk skips the web
	 * server's deny rules, so a Contributor could otherwise read them.
	 *
	 * @param string $real      realpath() of the file.
	 * @param string $base_real realpath() of the uploads folder.
	 */
	public static function is_readable_data_file( string $real, string $base_real ): bool {
		if ( strpos( $real, $base_real . DIRECTORY_SEPARATOR ) !== 0 || ! is_file( $real ) ) {
			return false;
		}

		$allowed = (array) apply_filters(
			'rvh_dt_allowed_file_extensions',
			[ 'csv', 'tsv', 'txt', 'json', 'xlsx', 'xlsm', 'xls', 'ods' ]
		);
		$ext = strtolower( pathinfo( $real, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, $allowed, true ) ) {
			return false;
		}

		$denied = (array) apply_filters(
			'rvh_dt_denied_upload_dirs',
			[ 'woocommerce_uploads', 'wc-logs', 'edd', 'gravity_forms', 'wpforms', 'backups', 'backup' ]
		);
		// Every folder between uploads/ and the file (uploads/ itself may
		// legitimately hold an .htaccess from a security plugin).
		$dir = dirname( $real );
		while ( strlen( $dir ) > strlen( $base_real ) && strpos( $dir, $base_real . DIRECTORY_SEPARATOR ) === 0 ) {
			if ( in_array( strtolower( basename( $dir ) ), $denied, true ) || file_exists( $dir . DIRECTORY_SEPARATOR . '.htaccess' ) ) {
				return false;
			}
			$dir = dirname( $dir );
		}
		return true;
	}

	protected static function uploads_path_for_url( string $url ): string {
		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		$base = trailingslashit( set_url_scheme( $uploads['baseurl'], 'http' ) );
		$norm = set_url_scheme( $url, 'http' );
		if ( strpos( $norm, $base ) !== 0 ) {
			return '';
		}

		$relative  = rawurldecode( (string) wp_parse_url( substr( $norm, strlen( $base ) ), PHP_URL_PATH ) );
		$base_real = realpath( $uploads['basedir'] );
		$real      = realpath( trailingslashit( $uploads['basedir'] ) . ltrim( $relative, '/' ) );
		if ( $base_real === false || $real === false || ! is_file( $real ) ) {
			return '';
		}
		return self::is_readable_data_file( $real, $base_real ) ? $real : '';
	}

	/**
	 * SSRF-safe GET.
	 *
	 *   • URLs inside this site's uploads directory are read from disk —
	 *     no HTTP round-trip, and Media Library files keep working where
	 *     the site's own hostname resolves to a private IP.
	 *   • Users allowed to fetch private URLs (admins) fetch normally.
	 *   • Everyone else: redirects are followed manually; on every hop
	 *     the host's A + AAAA records must all be public, and cURL is
	 *     pinned to the validated address (CURLOPT_RESOLVE) so a DNS
	 *     rebind between the check and the connect can't redirect the
	 *     request to an internal address.
	 *
	 * @param string $url
	 * @param array  $args wp_remote_get args. `redirection` caps the hops.
	 * @return array|\WP_Error
	 */
	protected function guarded_remote_get( string $url, array $args = [] ) {
		$local = self::uploads_path_for_url( $url );
		if ( $local === '' && self::is_uploads_url( $url ) ) {
			// Points into this site's uploads folder but the file isn't
			// there (deleted / renamed in the Media Library). Say so,
			// instead of fetching our own 404 page over HTTP and reporting
			// "invalid JSON" / "not a public host".
			return new \WP_Error(
				'rvh_file_not_found',
				__( 'File not found in the Media Library uploads folder. It may have been deleted or renamed — pick the file again.', 'riovizual' )
			);
		}
		if ( $local !== '' ) {
			$limit = ! empty( $args['limit_response_size'] ) ? (int) $args['limit_response_size'] : null;
			// file_get_contents() reserves the full length up front, so
			// a 25 MB cap cost 25 MB of memory even for a 1 KB file.
			if ( $limit ) {
				$size  = (int) @filesize( $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
				$limit = $size > 0 ? min( $limit, $size + 1 ) : $limit;
			}
			$body  = $limit
				? (string) file_get_contents( $local, false, null, 0, $limit ) // phpcs:ignore
				: (string) file_get_contents( $local ); // phpcs:ignore
			$type  = wp_check_filetype( $local );
			return [
				'headers'  => [ 'content-type' => $type['type'] ? $type['type'] : 'application/octet-stream' ],
				'body'     => $body,
				'response' => [ 'code' => 200, 'message' => 'OK' ],
				'cookies'  => [],
				'filename' => null,
			];
		}

		// Remote sources are cached briefly so every visitor page view doesn't
		// re-download the file (a Google Sheet takes ~5 s). Editors always
		// fetch fresh data, and refill the cache for visitors as they do.
		$private   = self::can_fetch_private_urls();
		$no_cache  = ! empty( $args['rv_no_cache'] );
		unset( $args['rv_no_cache'] );
		$ttl       = $no_cache ? 0 : (int) apply_filters( 'riovizual_remote_source_cache_ttl', 5 * MINUTE_IN_SECONDS, $url );
		$cache_key = 'rv_src_' . md5( $url . '|' . ( $args['limit_response_size'] ?? '' ) . '|' . ( $private ? 'p' : 'g' ) );
		if ( $ttl > 0 && ! current_user_can( 'edit_posts' ) ) {
			$cached = get_transient( $cache_key );
			if ( is_array( $cached ) && isset( $cached['body'] ) ) {
				return $cached;
			}
		}

		$response = $private ? wp_remote_get( $url, $args ) : $this->guarded_remote_fetch( $url, $args );

		if ( $ttl > 0 && ! is_wp_error( $response ) ) {
			$code = (int) wp_remote_retrieve_response_code( $response );
			$body = (string) wp_remote_retrieve_body( $response );
			if ( $code >= 200 && $code < 300 && $body !== '' && strlen( $body ) <= 3 * MB_IN_BYTES ) {
				set_transient( $cache_key, [
					'headers'  => [ 'content-type' => (string) wp_remote_retrieve_header( $response, 'content-type' ) ],
					'body'     => $body,
					'response' => [ 'code' => $code, 'message' => 'OK' ],
					'cookies'  => [],
					'filename' => null,
				], $ttl );
			}
		}

		return $response;
	}

	/**
	 * The SSRF-guarded fetch behind guarded_remote_get(): validates the
	 * host and follows redirects one hop at a time.
	 *
	 * @param string $url
	 * @param array  $args
	 * @return array|\WP_Error
	 */
	private function guarded_remote_fetch( string $url, array $args ) {
		$max_hops           = isset( $args['redirection'] ) ? (int) $args['redirection'] : 3;
		$args['redirection'] = 0; // We follow redirects ourselves.
		$current             = $url;

		for ( $hop = 0; $hop <= $max_hops; $hop++ ) {
			$ips = self::resolve_public_ips( $current );
			if ( empty( $ips ) ) {
				return new \WP_Error(
					'rvh_blocked_url',
					__( 'Remote URL must be a public http(s) URL on a public host.', 'riovizual' )
				);
			}

			$response = $this->pinned_remote_get( $current, $ips[0], $args );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( $code >= 300 && $code < 400 ) {
				$location = wp_remote_retrieve_header( $response, 'location' );
				if ( ! $location ) {
					return $response; // Redirect with no target — hand back as-is.
				}
				$current = self::resolve_redirect_url( $current, (string) $location );
				continue;
			}

			return $response;
		}

		return new \WP_Error( 'rvh_too_many_redirects', __( 'Too many redirects.', 'riovizual' ) );
	}

	/**
	 * wp_remote_get() with the host pinned to an already-validated IP.
	 *
	 * @param string $url
	 * @param string $ip   Validated public IP for the URL's host.
	 * @param array  $args
	 * @return array|\WP_Error
	 */
	protected function pinned_remote_get( string $url, string $ip, array $args ) {
		$parts = wp_parse_url( $url );
		$host  = strtolower( trim( $parts['host'] ?? '', '[]' ) );

		// Literal IP host — nothing to resolve, nothing to rebind.
		if ( filter_var( $host, FILTER_VALIDATE_IP ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return wp_remote_get( $url, $args );
		}

		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : ( strtolower( $parts['scheme'] ) === 'https' ? 443 : 80 );
		$target = strpos( $ip, ':' ) !== false ? '[' . $ip . ']' : $ip;
		$pin    = static function ( $handle ) use ( $host, $port, $target ) {
			curl_setopt( $handle, CURLOPT_RESOLVE, [ $host . ':' . $port . ':' . $target ] ); // phpcs:ignore
		};

		add_action( 'http_api_curl', $pin );
		$response = wp_remote_get( $url, $args );
		remove_action( 'http_api_curl', $pin );

		return $response;
	}

	/**
	 * Resolve a (possibly relative) redirect Location against the URL it
	 * came from, so the next hop can be host-validated.
	 *
	 * @param string $base     The URL that issued the redirect.
	 * @param string $location The Location header value.
	 * @return string Absolute URL.
	 */
	protected static function resolve_redirect_url( string $base, string $location ): string {
		// Already absolute.
		if ( wp_parse_url( $location, PHP_URL_SCHEME ) ) {
			return $location;
		}

		$b = wp_parse_url( $base );
		if ( ! is_array( $b ) || empty( $b['scheme'] ) || empty( $b['host'] ) ) {
			return $location;
		}

		$origin = $b['scheme'] . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );

		// Root-relative.
		if ( strpos( $location, '/' ) === 0 ) {
			return $origin . $location;
		}

		// Path-relative.
		$dir = isset( $b['path'] ) ? preg_replace( '#/[^/]*$#', '/', $b['path'] ) : '/';
		return $origin . $dir . $location;
	}
}
