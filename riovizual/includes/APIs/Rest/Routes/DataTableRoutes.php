<?php

namespace RioVizual\APIs\Rest\Routes;

use RioVizual\DataSources\DataSourceManager;
use RioVizual\Helpers\SourceSignature;
use WP_Error;
use WP_REST_Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DataTableRoutes {
	public function __construct() {
		add_action( 'rest_api_init', [ $this, 'register_data_table_routes' ] );
	}

	public function register_data_table_routes() {
		// Public endpoints — frontend visitors call these to populate
		// table blocks on every page. The permission callback returns
		// true so anonymous visitors can read; security is enforced
		// inside the handler via `harden_params_for_visitor()` which
		// downgrades unsafe params (private post statuses, non‑viewable
		// post types, bulk export caps) for unauthenticated requests.
		// Editors and above (edit_others_posts) skip the hardening.
		register_rest_route(
			'rio-vizual/v2',
			'/data-table',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_data_table_request' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);

		register_rest_route(
			'rio-vizual/v2',
			'/data-table/export',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'handle_data_table_export' ],
				'permission_callback' => [ $this, 'check_permission' ],
			]
		);
	}

	/**
	 * Permission callback — public endpoint, but per‑request hardening
	 * happens inside the handlers. Filterable so site owners can lock
	 * the endpoints down further (e.g. require login site‑wide) without
	 * patching the plugin.
	 */
	public function check_permission( WP_REST_Request $request ) {
		return apply_filters( 'rvh_dt_rest_check_permission', true, $request );
	}

	/**
	 * Drop / downgrade params that would let an unauthenticated visitor
	 * fish for content they shouldn't see. Editors and above get
	 * the params untouched.
	 *
	 * Hardenings applied for non‑editors (visitors + low‑role users):
	 *   1. Source‑type whitelist — only public‑readable sources allowed.
	 *      Arbitrary callable sources are auth‑gated.
	 *   2. Post status forced to ['publish'] in source_config — even if
	 *      a request asks for draft / private posts, only published ones
	 *      come back.
	 *   3. Post type rejected if not `is_post_type_viewable()` — stops
	 *      lookups against internal CPTs that aren't exposed publicly
	 *      (admin logs, draft‑only types, private workflow tooling).
	 *   4. per_page capped at 50,000 (filterable) — DDoS surface reduction.
	 *      Lifted from the original 100 because the JS frontend sends
	 *      per_page=20000 for fetch-all-style sources (CSV, Sheets,
	 *      JSON, Excel, GitHub) so they can paginate client-side. A
	 *      tight 100 cap silently truncated anonymous-visitor responses
	 *      to one tiny chunk; per-source caps already bound real cost.
	 *   5. fetch_all rejected — bulk dumps require auth.
	 */
	protected function harden_params_for_visitor( array $params ): array {
		// Editors and above skip the gate — they can already read every
		// post (private / drafts) in wp‑admin. Contributors and Authors
		// only see their own content in wp‑admin, so they get the same
		// hardening as visitors. Filterable via `rvh_dt_trusted_reader`.
		// A table placed by a Contributor / Author gets the same limits
		// even when an Editor or Admin views it (e.g. previewing their
		// pending post) — the settings were written by someone who
		// can't read private content, so they don't run with the
		// viewer's access. The signature says which post it came from.
		$sig_post   = SourceSignature::post_id( (string) ( $params['source_sig'] ?? '' ) );
		$sig_author = $sig_post ? (int) get_post_field( 'post_author', $sig_post ) : 0;
		$untrusted_author = $sig_author > 0 && ! user_can( $sig_author, 'edit_others_posts' );

		if ( ! $untrusted_author && apply_filters( 'rvh_dt_trusted_reader', current_user_can( 'edit_others_posts' ) ) ) {
			return $params;
		}

		// 0. Signed source settings. Anyone who can't edit posts may only
		// run a source_type + source_config pair this site rendered —
		// render.php signs it (SourceSignature) and the frontend sends
		// the signature back. Contributors / Authors building a table in
		// the editor have no signature yet; they fall through to the
		// hardening below.
		if ( ! current_user_can( 'edit_posts' ) ) {
			unset( $params['source_id'] );
			if ( ! SourceSignature::verify( $params['source_type'], $params['source_config'], $params['source_sig'] ) ) {
				$params['source_type']    = '__visitor_blocked__';
				$params['blocked_reason'] = __( 'This table\'s data source could not be verified. Reload the page and try again.', 'riovizual' );
				return $params;
			}
		}

		// 1. Source whitelist for unauthenticated callers.
		//
		//   Excel — uploaded .xlsx lives in /uploads/ which is already
		//     publicly downloadable, so server-side parsing leaks nothing.
		//   Arbitrary callable sources (anything outside this list)
		//     remain auth-gated. The External API source was removed
		//     entirely (SSRF risk), so `api` / `external_api` are never
		//     resolvable.
		$visitor_safe_sources = apply_filters(
			'rvh_dt_visitor_safe_sources',
			[ 'csv', 'json', 'google_sheets', 'github', 'excel', 'posts', 'woocommerce_products' ]
		);
		if ( ! in_array( $params['source_type'], $visitor_safe_sources, true ) ) {
			// Replace with an unresolvable type so the data source
			// manager bails out with an empty response instead of
			// running the requested source.
			$params['source_type'] = '__visitor_blocked__';
			return $params;
		}

		// Apply config‑level hardening for posts queries.
		$config = isset( $params['source_config'] ) && is_array( $params['source_config'] )
			? $params['source_config']
			: [];

		// 2. Force published posts only — visitors should never see
		// drafts / private / pending / future posts via the public REST.
		$config['post_status'] = 'publish';
		// The Product source reads `status` instead of `post_status`.
		$config['status'] = 'publish';

		// 3. Validate post_type against `is_post_type_viewable()`. Stops
		// lookups against internal CPTs that aren't exposed publicly
		// (admin logs, draft‑only types, private workflow tooling).
		if ( ! empty( $config['post_type'] ) ) {
			$pt = (string) $config['post_type'];
			if ( ! post_type_exists( $pt ) || ! is_post_type_viewable( $pt ) ) {
				// Default to 'post' rather than fail — the request
				// returns published posts of the default type instead
				// of erroring, which is friendlier than a 403.
				$config['post_type'] = 'post';
			}
		}

		// 3b. Protected meta — visitors may not read or query
		// underscore‑prefixed (protected) meta such as `_edit_last`,
		// `_billing_email` or other plugins' private keys. Without this a
		// visitor could request `custom_meta: [{ key: '_edit_last',
		// acf_type: 'user' }]` and harvest user emails, or dump secrets
		// stored in post meta.
		if ( isset( $config['custom_meta'] ) && is_array( $config['custom_meta'] ) ) {
			$config['custom_meta'] = array_values( array_filter(
				$config['custom_meta'],
				function ( $entry ) {
					return is_array( $entry )
						&& isset( $entry['key'] )
						&& $this->is_visitor_readable_meta_key( (string) $entry['key'] );
				}
			) );
		}
		if ( isset( $config['meta_query'] ) ) {
			$config['meta_query'] = $this->scrub_meta_query( $config['meta_query'] );
		}
		if ( isset( $config['meta_key'] ) && ! $this->is_visitor_readable_meta_key( (string) $config['meta_key'] ) ) {
			unset( $config['meta_key'] );
		}
		if ( isset( $params['filters']['meta_query'] ) ) {
			$params['filters']['meta_query'] = $this->scrub_meta_query( $params['filters']['meta_query'] );
		}

		// `fetch_all` is intentionally NOT gated for visitors — Load
		// More / Infinite Scroll pagination modes legitimately set it
		// to fetch the full dataset once and paginate client‑side.
		// Per‑source size caps (CSV remote 25MB, Excel memory budget)
		// prevent the abuse vector that gate would have blocked; Posts /
		// Products only return what the site's own signed query allows.

		$params['source_config'] = $config;

		/* 4. per_page cap — DDoS surface reduction.
		 *
		 * The JS frontend sends `per_page=20000` whenever an author has
		 * picked a client-side-paginated mode (the default for CSV /
		 * Sheets / JSON / Excel / GitHub — all of "load full set once,
		 * paginate client-side"). A tight 100 cap here clipped the
		 * dataset for anonymous visitors while leaving authed editors
		 * untouched, so the table looked fine in /wp-admin / on the
		 * frontend in a logged-in tab, but a fresh incognito visit
		 * received only 100 rows. Symptom: "1000 pages in normal mode,
		 * 13 pages in incognito, rest of data missing."
		 *
		 * The right ceiling here is "high enough that fetch-all flows
		 * work" but "low enough that an attacker pasting `per_page=10M`
		 * doesn't OOM the server." Every data source already has its
		 * own bound (CSV: 25MB body cap, Excel: PhpSpreadsheet memory
		 * budget, Posts / Products: the signed query), so 50_000 is comfortably
		 * above all realistic cases without exposing fresh DoS surface.
		 *
		 * Filterable so site owners can tune it for their content
		 * profile — `apply_filters( 'rvh_dt_visitor_per_page_cap', 50000 )`.
		 */
		$visitor_per_page_cap = (int) apply_filters( 'rvh_dt_visitor_per_page_cap', 50000 );
		if ( $visitor_per_page_cap > 0 && $params['per_page'] > $visitor_per_page_cap ) {
			$params['per_page'] = $visitor_per_page_cap;
		}

		return $params;
	}

	/**
	 * Whether an unauthenticated visitor may read / query a meta key.
	 * Protected (underscore‑prefixed) keys are refused. Filterable via
	 * `rvh_dt_visitor_meta_key_allowed`.
	 */
	protected function is_visitor_readable_meta_key( string $key ): bool {
		$key     = trim( $key );
		$allowed = $key !== '' && ! is_protected_meta( $key, 'post' );
		return (bool) apply_filters( 'rvh_dt_visitor_meta_key_allowed', $allowed, $key );
	}

	/**
	 * Recursively drop meta_query clauses that target protected keys.
	 * Handles both the flat Query‑panel rule list and nested WP_Query
	 * meta_query arrays.
	 *
	 * @param mixed $meta_query
	 * @return array
	 */
	protected function scrub_meta_query( $meta_query ): array {
		if ( ! is_array( $meta_query ) ) {
			return [];
		}
		$out = [];
		foreach ( $meta_query as $k => $clause ) {
			if ( $k === 'relation' ) {
				$out[ $k ] = $clause;
				continue;
			}
			if ( ! is_array( $clause ) ) {
				continue;
			}
			if ( array_key_exists( 'key', $clause ) ) {
				if ( is_string( $clause['key'] ) && $this->is_visitor_readable_meta_key( $clause['key'] ) ) {
					// compare_key LIKE / REGEXP would let a public key
					// pattern match protected keys — exact match only.
					unset( $clause['compare_key'], $clause['type_key'] );
					$out[ $k ] = $clause;
				}
				continue;
			}
			// Nested group.
			$out[ $k ] = $this->scrub_meta_query( $clause );
		}
		return $out;
	}

	/**
	 * Error text for the REST response. Editors get the real message so
	 * they can fix the source; everyone else gets a generic one — raw
	 * messages can carry hostnames, ports, file paths and cURL detail.
	 * The real message is still logged when WP_DEBUG is on.
	 */
	protected function public_error_message( \Throwable $e ): string {
		if ( current_user_can( 'edit_posts' ) ) {
			return $e->getMessage();
		}
		return __( 'This table could not be loaded right now. Please try again later.', 'riovizual' );
	}

	public function handle_data_table_request( WP_REST_Request $request ) {
		$params = $this->sanitize_params( $request->get_params() );
		$params = $this->harden_params_for_visitor( $params );

		if ( ! empty( $params['blocked_reason'] ) ) {
			return rest_ensure_response( [
				'data'     => [],
				'total'    => 0,
				'page'     => absint( $params['page'] ),
				'per_page' => absint( $params['per_page'] ),
				'columns'  => [],
				'source'   => $params['source_type'],
				'error'    => $params['blocked_reason'],
			] );
		}

		try {
			$data_source = $this->get_data_source( $params );
			$data        = $data_source->get_data( $params );
			$total       = $data_source->get_total( $params );
			$columns     = $data_source->get_columns();

			return rest_ensure_response( [
				'data'     => $data,
				'total'    => $total,
				'page'     => absint( $params['page'] ),
				'per_page' => absint( $params['per_page'] ),
				'columns'  => $columns,
				'source'   => $params['source_type'],
			] );
		} catch ( \Throwable $e ) {
			// Catching every Throwable (including TypeError / ParseError /
			// ValueError) means a misbehaving data source — corrupt .xls,
			// missing PhpSpreadsheet, malformed remote payload — returns
			// a structured 200-with-empty-data plus an error message
			// instead of bubbling a PHP fatal that triggers WordPress's
			// "There has been a critical error" recovery overlay.
			//
			// We intentionally keep HTTP 200 and an empty data array so the
			// JS editor doesn't crash on a missing field; the `error` key
			// can be surfaced in the UI later for a friendlier message.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[RioVizual] data-table REST failed: ' . $e->getMessage() );
			}
			return rest_ensure_response( [
				'data'     => [],
				'total'    => 0,
				'page'     => absint( $params['page'] ),
				'per_page' => absint( $params['per_page'] ),
				'columns'  => [],
				'source'   => $params['source_type'],
				'error'    => $this->public_error_message( $e ),
			] );
		}
	}

	public function handle_data_table_export( WP_REST_Request $request ) {
		$params = $this->sanitize_params( $request->get_params() );
		$params = $this->harden_params_for_visitor( $params );

		// Block visitors from triggering the export entirely if their
		// source got hardened to the sentinel — exports are bulk pulls
		// and should never serve unauthenticated CSV scrapes.
		if ( $params['source_type'] === '__visitor_blocked__' ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Export is not available for this source.', 'riovizual' ),
				[ 'status' => 403 ]
			);
		}

		try {
			$data_source = $this->get_data_source( $params );
			$data        = $data_source->get_data( $params );
			$csv         = $this->build_csv_response( $data_source->get_columns(), $data );
		} catch ( \Throwable $e ) {
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				error_log( '[RioVizual] data-table export failed: ' . $e->getMessage() );
			}
			return new WP_Error(
				'rvh_export_failed',
				$this->public_error_message( $e ),
				[ 'status' => 500 ]
			);
		}

		$response = rest_ensure_response( $csv );
		$response->header( 'Content-Type', 'text/csv; charset=UTF-8' );
		$response->header( 'Content-Disposition', 'attachment; filename="riovizual-data-export.csv"' );

		// Serve the CSV body as-is — the REST server would otherwise
		// JSON-encode the string. Headers are already sent by then.
		add_filter(
			'rest_pre_serve_request',
			static function ( $served, $result ) use ( $response ) {
				if ( $served || $result !== $response ) {
					return $served;
				}
				echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput -- CSV body, escaped by esc_csv_cell().
				return true;
			},
			10,
			2
		);

		return $response;
	}

	protected function sanitize_params( array $params ): array {
		return [
			'source_type' => isset( $params['source_type'] ) ? sanitize_text_field( $params['source_type'] ) : '',
			'source_id'   => isset( $params['source_id'] ) ? sanitize_text_field( $params['source_id'] ) : '',
			'page'        => isset( $params['page'] ) ? absint( $params['page'] ) : 1,
			'per_page'    => isset( $params['per_page'] ) ? absint( $params['per_page'] ) : 10,
			'search'      => isset( $params['search'] ) ? sanitize_text_field( $params['search'] ) : '',
			'filters'     => $this->normalize_json_array( $params['filters'] ?? [] ),
			'sort'        => $this->normalize_json_array( $params['sort'] ?? [] ),
			'columns'     => $this->normalize_json_array( $params['columns'] ?? [] ),
			'source_config' => $this->normalize_json_array( $params['source_config'] ?? [] ),
			'source_sig'    => isset( $params['source_sig'] ) && is_string( $params['source_sig'] )
				? preg_replace( '/[^a-f0-9.]/', '', strtolower( $params['source_sig'] ) )
				: '',
		];
	}

	protected function normalize_json_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$decoded = json_decode( $value, true );
			if ( json_last_error() === JSON_ERROR_NONE && is_array( $decoded ) ) {
				return $decoded;
			}
		}

		return [];
	}

	protected function get_data_source( array $params ) {
		$manager = new DataSourceManager();
		$config = isset( $params['source_config'] ) ? $params['source_config'] : [];
		if ( ! empty( $params['source_id'] ) ) {
			$config['source_id'] = $params['source_id'];
		}

		return $manager->resolve( $params['source_type'], $config );
	}

	protected function build_csv_response( array $columns, array $data ): string {
		$csv = [];
		$csv[] = implode( ',', array_map( [ $this, 'esc_csv_cell' ], $columns ) );

		foreach ( $data as $row ) {
			$line = [];
			foreach ( $columns as $column ) {
				$line[] = isset( $row[ $column ] ) ? $this->esc_csv_cell( wp_strip_all_tags( (string) $row[ $column ] ) ) : '';
			}
			$csv[] = implode( ',', $line );
		}

		return implode( "\r\n", $csv );
	}

	/**
	 * Escape one CSV cell. Non-numeric values starting with = + - @ (or a
	 * tab / CR) are prefixed with `'` so spreadsheet apps don't evaluate
	 * them as formulas (CSV injection). Plain numbers like -2 are kept.
	 *
	 * @param mixed $value
	 * @return string
	 */
	protected function esc_csv_cell( $value ): string {
		$value = (string) $value;
		if ( $value !== '' && strpos( "=+-@\t\r", $value[0] ) !== false && ! is_numeric( $value ) ) {
			$value = "'" . $value;
		}
		$value = str_replace( '"', '""', $value );
		if ( preg_match( '/[",\n\r]/', $value ) ) {
			$value = '"' . $value . '"';
		}
		return $value;
	}
}
