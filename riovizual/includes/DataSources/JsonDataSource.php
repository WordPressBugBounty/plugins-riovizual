<?php

namespace RioVizual\DataSources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal JSON-URL data source for the Free plugin.
 *
 * Handles the `json` source type only — a plain HTTP GET to a public
 * JSON endpoint, decoding the response and returning a list of rows.
 * No custom headers, no POST body, no auth.
 *
 * Auto-unwraps common wrapped shapes — if the response is an object
 * with a `data`, `rows`, `results`, `items`, or `records` key whose
 * value is a list, that list is returned. Otherwise a single object
 * is wrapped into a one-row list so simple single-record endpoints
 * still render as a one-row table.
 */
class JsonDataSource extends DataSourceAbstract {

	protected $cache_key  = null;
	protected $cache_body = null;

	public function get_data( array $args ): array {
		$args = $this->normalize_args( $args );

		$endpoint = isset( $this->config['url'] ) ? esc_url_raw( (string) $this->config['url'] ) : '';
		if ( $endpoint === '' ) {
			return [];
		}


		// Forward page / per_page / search / sort to the endpoint as
		// query args — server-side endpoints that honor them get
		// proper pagination; the ones that don't still return their
		// full payload and the front-end paginates locally.
		$query_vars = [
			'page'     => $args['page'],
			'per_page' => $args['per_page'],
		];
		if ( ! empty( $args['search'] ) ) {
			$query_vars['search'] = $args['search'];
		}
		if ( ! empty( $args['sort']['column'] ) ) {
			$query_vars['sort']      = $args['sort']['column'];
			$query_vars['direction'] = $args['sort']['direction'];
		}

		// Visitors: the page itself always asks for page 1 of up to 20000
		// rows and searches in the browser. Ask the remote API for exactly
		// that, so visitors can't make the site fetch and cache a new copy
		// of the feed for every made-up page, size or search.
		$no_cache = false;
		if ( ! current_user_can( 'edit_posts' ) ) {
			$query_vars['page']     = 1;
			$query_vars['per_page'] = 20000;
			unset( $query_vars['search'] );
			// Server sorting stays, but isn't stored: each sort order
			// would otherwise be its own cached copy.
			$no_cache = isset( $query_vars['sort'] );
		}

		// Never override a parameter the table's author put in the URL
		// (visitors could otherwise change what the signed URL asks the
		// remote API for), and keep visitor search short.
		$existing = [];
		wp_parse_str( (string) wp_parse_url( $endpoint, PHP_URL_QUERY ), $existing );
		$query_vars = array_diff_key( $query_vars, $existing );
		if ( isset( $query_vars['search'] ) ) {
			$query_vars['search'] = mb_substr( (string) $query_vars['search'], 0, 100 );
		}

		$url = add_query_arg( $query_vars, $endpoint );

		// Cache the decoded body keyed by URL so the follow-up
		// get_total / get_columns calls in the same request don't
		// re-fetch.
		$cache_key = md5( $url );
		if ( $this->cache_key === $cache_key && is_array( $this->cache_body ) ) {
			return $this->cache_body;
		}

		// SSRF guard — validates the host on every redirect hop for
		// unauthenticated callers; editors fetch normally.
		// Size cap — protects against a misconfigured endpoint returning a
		// multi-GB payload that would OOM PHP during json_decode (decoder
		// typically uses 2–4× the source string size in memory).
		// Applied while downloading; filterable, default 25 MB matches
		// every other source's cap.
		$cap = (int) apply_filters( 'rvh_dt_json_max_size', 25 * 1024 * 1024 );

		$response = $this->guarded_remote_get( $url, [
			'timeout'             => 15,
			'redirection'         => 3,
			'headers'             => [ 'Accept' => 'application/json' ],
			'limit_response_size' => $cap > 0 ? $cap + 1 : null,
			'rv_no_cache'         => $no_cache,
		] );

		if ( is_wp_error( $response ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s — error message from WP HTTP */
					__( 'JSON request failed: %s', 'riovizual' ),
					$response->get_error_message()
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status < 200 || $status >= 300 ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %d — HTTP status code */
					__( 'JSON endpoint returned HTTP %d.', 'riovizual' ),
					$status
				)
			);
		}

		$body = (string) wp_remote_retrieve_body( $response );

		if ( $cap > 0 && strlen( $body ) > $cap ) {
			throw new \RuntimeException( sprintf(
				/* translators: %s: cap in MB. */
				__( 'JSON response is larger than the %s MB safety cap. Adjust the endpoint to paginate, or raise the rvh_dt_json_max_size filter.', 'riovizual' ),
				number_format( $cap / 1048576, 1 )
			) );
		}

		$decoded = json_decode( $body, true );

		if ( json_last_error() !== JSON_ERROR_NONE ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: %s — JSON error message */
					__( 'JSON endpoint returned invalid JSON: %s', 'riovizual' ),
					json_last_error_msg()
				)
			);
		}

		$rows = $this->extract_rows( $decoded );

		$this->cache_key  = $cache_key;
		$this->cache_body = $rows;

		return $rows;
	}

	public function get_total( array $args ): int {
		$data = $this->get_data( $args );
		return is_array( $data ) ? count( $data ) : 0;
	}

	public function get_columns(): array {
		// Union of keys across the first rows, in first-seen order — APIs
		// often omit null / optional fields, so the first row alone can
		// miss columns that later rows have.
		$data    = $this->get_data( [ 'page' => 1, 'per_page' => 50 ] );
		$columns = [];
		foreach ( array_slice( (array) $data, 0, 50 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			foreach ( array_keys( $row ) as $key ) {
				$columns[ $key ] = true;
			}
		}
		return array_keys( $columns );
	}

	/**
	 * Pull the row list out of whatever shape the endpoint returned.
	 *  - List → as-is
	 *  - Object with `data` / `rows` / `results` / `items` / `records` list → that list
	 *  - Single object → one-row list
	 *  - Anything else → []
	 *
	 * Post-processing: every row is run through `flatten_row` so nested
	 * objects (e.g. fakestoreapi's `rating: { rate, count }`) become
	 * dot-path top-level keys (`rating.rate`, `rating.count`). Without
	 * this, React throws error #31 ("Objects are not valid as a React
	 * child") the moment a secondary render path (visitor filter
	 * dropdown, group-by header, column-cardinality detector) touches
	 * the raw object — visible as a minified production error.
	 */
	protected function extract_rows( $decoded ): array {
		$rows = [];
		if ( is_array( $decoded ) ) {
			if ( $this->is_list( $decoded ) ) {
				$rows = $decoded;
			} else {
				// Explicit author-provided dot-path takes precedence over
				// the common-wrapper sniff below. Lets authors target
				// nested responses like `response.data.users` that the
				// auto-unwrap can't see.
				$path = isset( $this->config['data_path'] ) ? trim( (string) $this->config['data_path'] ) : '';
				if ( $path !== '' ) {
					$cursor = $decoded;
					foreach ( explode( '.', $path ) as $segment ) {
						$segment = trim( $segment );
						if ( $segment === '' || ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
							$cursor = null;
							break;
						}
						$cursor = $cursor[ $segment ];
					}
					if ( is_array( $cursor ) ) {
						$rows = $this->is_list( $cursor ) ? $cursor : [ $cursor ];
					}
				} else {
					foreach ( [ 'data', 'rows', 'results', 'items', 'records' ] as $key ) {
						if ( isset( $decoded[ $key ] ) && is_array( $decoded[ $key ] ) && $this->is_list( $decoded[ $key ] ) ) {
							$rows = $decoded[ $key ];
							break;
						}
					}
					if ( empty( $rows ) && $this->is_assoc( $decoded ) ) {
						$rows = [ $decoded ];
					}
				}
			}
		}

		foreach ( $rows as $i => $row ) {
			if ( is_array( $row ) && $this->is_assoc( $row ) ) {
				$rows[ $i ] = $this->flatten_row( $row );
			} elseif ( ! is_array( $row ) ) {
				// A list of plain values ([1, 2, 3] / ["a", "b"]) — give each
				// one a `value` column so the table has something to show.
				$rows[ $i ] = [ 'value' => $row ];
			}
		}

		return $rows;
	}

	/**
	 * Recursively flatten an associative array's nested object values
	 * into dot-path keys at the top level.
	 *
	 * Scalar leaves and indexed arrays are kept as-is. Nested objects
	 * recurse up to a depth cap (default 3) past which the value is
	 * JSON-stringified to keep React safe. Original top-level keys win
	 * on collision.
	 */
	protected function flatten_row( array $row, string $prefix = '', int $depth = 0, int $max_depth = 3 ): array {
		$out = [];
		foreach ( $row as $k => $v ) {
			$key = $prefix === '' ? (string) $k : $prefix . '.' . $k;
			$at_limit = $depth >= $max_depth;

			if ( is_array( $v ) ) {
				if ( $this->is_assoc( $v ) && ! $at_limit ) {
					$nested = $this->flatten_row( $v, $key, $depth + 1, $max_depth );
					foreach ( $nested as $nk => $nv ) {
						if ( ! array_key_exists( $nk, $out ) ) {
							$out[ $nk ] = $nv;
						}
					}
				} elseif ( $this->is_assoc( $v ) && $at_limit ) {
					$out[ $key ] = wp_json_encode( $v );
				} else {
					// Indexed array — leave intact. coerceForDisplay in
					// the JS cell pipeline turns scalar arrays into
					// ", "-joined strings and object arrays into JSON;
					// neither crashes React.
					$out[ $key ] = $v;
				}
			} else {
				$out[ $key ] = $v;
			}
		}
		return $out;
	}

	protected function is_list( array $arr ): bool {
		if ( $arr === [] ) return true;
		return array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}

	protected function is_assoc( array $arr ): bool {
		if ( $arr === [] ) return false;
		return array_keys( $arr ) !== range( 0, count( $arr ) - 1 );
	}
}
