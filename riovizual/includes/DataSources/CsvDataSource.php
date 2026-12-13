<?php

namespace RioVizual\DataSources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CsvDataSource extends DataSourceAbstract {

	/**
	 * Human-readable label used in error messages so the right source
	 * name surfaces to authors — "CSV" by default, but subclasses that
	 * delegate to this parser (Google Sheets, GitHub raw) override this
	 * so authors see messages phrased for their actual source rather
	 * than internal implementation details.
	 *
	 * Used in every user-facing RuntimeException message below.
	 *
	 * @var string
	 */
	protected $source_label = 'CSV';

	public function get_data( array $args ): array {
		$args = $this->normalize_args( $args );
		$rows = $this->load_csv();

		if ( empty( $rows ) ) {
			return [];
		}

		// Optional global search (defensive — frontend may also filter client-side).
		if ( ! empty( $args['search'] ) ) {
			$needle = strtolower( (string) $args['search'] );
			$rows   = array_values( array_filter( $rows, function ( $row ) use ( $needle ) {
				foreach ( $row as $value ) {
					if ( false !== strpos( strtolower( (string) $value ), $needle ) ) {
						return true;
					}
				}
				return false;
			} ) );
		}

		// Optional server-side sorting.
		if ( ! empty( $args['sort'] ) && is_array( $args['sort'] ) ) {
			$sort = $this->normalize_sort( $args['sort'] );
			if ( ! empty( $sort['column'] ) ) {
				$rows = $this->sort_rows( $rows, $sort['column'], $sort['direction'] );
			}
		}

		$offset = ( $args['page'] - 1 ) * $args['per_page'];
		return array_slice( $rows, $offset, $args['per_page'] );
	}

	/**
	 * Stable sort that picks numeric vs. string comparison automatically.
	 */
	protected function sort_rows( array $rows, string $column, string $direction ): array {
		$is_numeric = true;
		foreach ( $rows as $row ) {
			if ( isset( $row[ $column ] ) && $row[ $column ] !== '' && ! is_numeric( $row[ $column ] ) ) {
				$is_numeric = false;
				break;
			}
		}

		usort( $rows, function ( $a, $b ) use ( $column, $direction, $is_numeric ) {
			$av = $a[ $column ] ?? '';
			$bv = $b[ $column ] ?? '';

			$cmp = $is_numeric
				? ( (float) $av <=> (float) $bv )
				: strcasecmp( (string) $av, (string) $bv );

			return 'DESC' === $direction ? -$cmp : $cmp;
		} );

		return $rows;
	}

	public function get_total( array $args ): int {
		$args = $this->normalize_args( $args );
		$rows = $this->load_csv();

		// Match get_data(): the total reflects the search.
		if ( ! empty( $args['search'] ) && ! empty( $rows ) ) {
			$needle = strtolower( (string) $args['search'] );
			$rows   = array_filter( $rows, function ( $row ) use ( $needle ) {
				foreach ( $row as $value ) {
					if ( false !== strpos( strtolower( (string) $value ), $needle ) ) {
						return true;
					}
				}
				return false;
			} );
		}
		return count( $rows );
	}

	public function get_columns(): array {
		$rows = $this->load_csv();
		return isset( $rows[0] ) && is_array( $rows[0] ) ? array_keys( $rows[0] ) : [];
	}

	/**
	 * Hard cap on remote CSV body size — refuses anything bigger so a
	 * mistakenly-pasted .zip / image / huge dataset can't OOM the PHP
	 * process. 25 MB is generous for tabular CSV and still well under
	 * the typical PHP memory_limit. Filterable for power users.
	 */
	protected function remote_size_cap(): int {
		return (int) apply_filters( 'rvh_dt_csv_max_size', 25 * 1024 * 1024 );
	}

	/**
	 * Guard a local file path against the size cap before we read it.
	 * Throws a friendly RuntimeException when the file is too large so
	 * the REST route's `Throwable` catch surfaces it as an inline
	 * error message — without this, `file_get_contents()` would pull
	 * the whole payload into memory and PHP would fatal with "Allowed
	 * memory size … exhausted", which lands as a WSOD / critical-error
	 * overlay instead of a recoverable message.
	 *
	 * The message includes the server's PHP `memory_limit` so site
	 * owners can see why the cap matters — uploading a 70 MB CSV on a
	 * 128 MB memory_limit would always fail; bumping the cap without
	 * bumping memory_limit just moves the failure point.
	 */
	protected function guard_local_file_size( string $path ): void {
		if ( ! is_file( $path ) ) {
			return;
		}
		$bytes = (int) @filesize( $path );
		$cap   = $this->remote_size_cap();
		if ( $cap > 0 && $bytes > $cap ) {
			$memory_hint = ini_get( 'memory_limit' );
			throw new \RuntimeException( sprintf(
				/* translators: 1: source label (CSV / Google Sheet / etc), 2: file size, 3: cap size, 4: memory_limit. */
				__(
					'%1$s file is %2$s — exceeds the %3$s safety cap. Trim the file, split it into smaller chunks, or raise the rvh_dt_csv_max_size filter. (Server PHP memory_limit is %4$s — caps prevent the process from running out of memory.)',
					'riovizual'
				),
				$this->source_label,
				size_format( $bytes ),
				size_format( $cap ),
				$memory_hint ?: 'unknown'
			) );
		}
	}

	protected function load_csv(): array {
		$file = isset( $this->config['file_path'] ) ? $this->config['file_path'] : '';

		if ( empty( $file ) ) {
			return [];
		}

		$csv_content = '';

		if ( filter_var( $file, FILTER_VALIDATE_URL ) ) {
			// SSRF guard — validates the host on every redirect hop for
			// unauthenticated callers; editors fetch normally.
			// Cap the body while downloading (one byte over the limit is
			// enough to trip the size check below) so a huge file can't
			// exhaust PHP memory.
			$download_cap = $this->remote_size_cap();
			$response = $this->guarded_remote_get( esc_url_raw( $file ), [
				'timeout'             => 15,
				'redirection'         => 3,
				'headers'             => [ 'Accept' => 'text/csv,text/plain,*/*' ],
				'limit_response_size' => $download_cap > 0 ? $download_cap + 1 : null,
			] );
			if ( is_wp_error( $response ) ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: 1: source label (CSV / Google Sheet / etc), 2: error message returned by WP HTTP. */
						__( 'Could not reach the %1$s URL: %2$s', 'riovizual' ),
						$this->source_label,
						$response->get_error_message()
					)
				);
			}

			// HTTP status guard — any non-2xx is a clear "URL didn't work"
			// signal. Surface the code so users see "404 Not Found" instead
			// of an empty table.
			$status = (int) wp_remote_retrieve_response_code( $response );
			if ( $status < 200 || $status >= 300 ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: 1: source label, 2: HTTP status code. */
						__( '%1$s URL returned HTTP %2$d. Check the URL is publicly accessible.', 'riovizual' ),
						$this->source_label,
						$status
					)
				);
			}

			// Content-Type sanity check. text/* and application/csv are
			// fine; anything binary (zip, image, octet-stream) is almost
			// certainly the wrong file type. We don't fail strictly on a
			// missing Content-Type — some hosts ship CSV as default.
			//
			// IMPORTANT exception: WordPress media uploads + many shared
			// hosts serve `.csv` files as `application/octet-stream`
			// because there's no explicit MIME rule for the extension.
			// So when the URL path ends with `.csv` / `.tsv` we trust
			// the extension and allow octet-stream through. The author
			// uploaded a `.csv` to /wp-content/uploads/ and expects it
			// to work — rejecting on a server-config quirk that the
			// author can't fix would be hostile.
			$ctype = strtolower( (string) wp_remote_retrieve_header( $response, 'content-type' ) );
			$path  = (string) wp_parse_url( $file, PHP_URL_PATH );
			$ext   = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
			$ext_is_csv = ( $ext === 'csv' || $ext === 'tsv' || $ext === 'txt' );

			if ( $ctype !== '' && (
				strpos( $ctype, 'application/zip' ) !== false ||
				strpos( $ctype, 'application/x-zip' ) !== false ||
				strpos( $ctype, 'application/pdf' ) !== false ||
				strpos( $ctype, 'image/' ) !== false ||
				strpos( $ctype, 'audio/' ) !== false ||
				strpos( $ctype, 'video/' ) !== false ||
				( strpos( $ctype, 'application/octet-stream' ) !== false && ! $ext_is_csv )
			) ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: 1: source label, 2: content type returned. */
						__( 'URL did not return %1$s data — got %2$s. Make sure the URL points to a valid file.', 'riovizual' ),
						$this->source_label,
						$ctype
					)
				);
			}

			$csv_content = (string) wp_remote_retrieve_body( $response );

			// Body size guard — protects against a wrong-URL pulling a
			// gigantic payload into memory.
			$cap = $this->remote_size_cap();
			if ( $cap > 0 && strlen( $csv_content ) > $cap ) {
				throw new \RuntimeException(
					sprintf(
						/* translators: 1: source label, 2: cap in MB. */
						__( 'Remote %1$s is larger than the %2$s MB safety cap. Trim the file or raise the rvh_dt_csv_max_size filter.', 'riovizual' ),
						$this->source_label,
						number_format( $cap / 1048576, 1 )
					)
				);
			}
		} else {
			// Local file — only permit files inside the WP uploads directory.
			// Prevents arbitrary file disclosure (wp-config.php, /etc/passwd, …)
			// via an attacker-supplied file_path.
			$safe_path = self::resolve_safe_local_path( $file );
			if ( $safe_path === '' ) {
				throw new \RuntimeException(
					__( 'Local file path is not permitted. Use a file inside the WordPress uploads directory.', 'riovizual' )
				);
			}
			$this->guard_local_file_size( $safe_path );
			$csv_content = (string) file_get_contents( $safe_path );
		}

		if ( $csv_content === '' ) {
			return [];
		}

		return $this->parse_csv_content( $csv_content );
	}

	/**
	 * Parse raw CSV text into an array of associative rows.
	 *
	 * Lifted out of `load_csv()` so subclasses that fetch their body
	 * a different way — GitHub does its own URL fetch with content-type
	 * dispatch, for example — can still get every smart feature the
	 * shared parser provides: BOM strip, HTML auth-wall detection,
	 * smart header-row walk, title-row peek, empty-cell `column_N`
	 * placeholders, duplicate-header rejection, row pad/truncate.
	 *
	 * Without this seam, subclasses would have to duplicate the entire
	 * parsing pipeline and inevitably drift — which is exactly what
	 * GitHub did pre-refactor (it had a 15-line "simple" parser that
	 * silently lost every CSV improvement we shipped).
	 *
	 * @param string $csv_content Raw CSV text (BOM may still be present).
	 * @return array<int, array<string, mixed>> Parsed rows keyed by header.
	 */
	/**
	 * Resolve a caller-supplied local path to a real file, but only if it
	 * lives inside the WordPress uploads directory. Returns '' for anything
	 * outside that directory (or non-existent), which the caller treats as
	 * "not permitted". Blocks path traversal / arbitrary file read.
	 *
	 * @param string $file Caller-supplied path (absolute or ABSPATH-relative).
	 * @return string Resolved absolute path inside uploads, or '' if disallowed.
	 */
	protected static function resolve_safe_local_path( string $file ): string {
		$uploads = wp_get_upload_dir();
		$basedir = isset( $uploads['basedir'] ) ? $uploads['basedir'] : '';
		if ( $basedir === '' ) {
			return '';
		}
		$base_real = realpath( $basedir );
		if ( $base_real === false ) {
			return '';
		}

		$candidates = [ $file, ABSPATH . ltrim( $file, '/' ) ];
		foreach ( $candidates as $candidate ) {
			$real = realpath( $candidate );
			if ( $real === false || ! is_file( $real ) ) {
				continue;
			}
			if ( strpos( $real, $base_real . DIRECTORY_SEPARATOR ) === 0 ) {
				return $real;
			}
		}
		return '';
	}

	/**
	 * Split CSV text into records on line breaks that are OUTSIDE quoted
	 * fields. A plain newline split broke a quoted multi-line value into
	 * two malformed rows.
	 *
	 * @param string $content
	 * @return string[]
	 */
	protected static function split_csv_records( string $content ): array {
		$content = str_replace( [ "\r\n", "\r" ], "\n", $content );
		if ( strpos( $content, '"' ) === false ) {
			return explode( "\n", $content );
		}

		$records  = [];
		$current  = '';
		$in_quote = false;
		$len      = strlen( $content );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $content[ $i ];
			if ( $ch === '"' ) {
				$in_quote = ! $in_quote; // "" escapes toggle twice — net no change.
			} elseif ( $ch === "\n" && ! $in_quote ) {
				$records[] = $current;
				$current   = '';
				continue;
			}
			$current .= $ch;
		}
		$records[] = $current;
		return $records;
	}

	/**
	 * Pick the field delimiter. Comma unless the first record has no
	 * comma (outside quotes) but does have semicolons / tabs / pipes —
	 * e.g. Excel exports in locales that use a decimal comma write `;`.
	 * An explicit `delimiter` config value wins.
	 *
	 * @param string[] $lines
	 * @return string
	 */
	protected function detect_delimiter( array $lines ): string {
		$allowed = [ ',', ';', "\t", '|' ];
		if ( ! empty( $this->config['delimiter'] ) ) {
			$d = $this->config['delimiter'] === '\t' ? "\t" : (string) $this->config['delimiter'];
			if ( in_array( $d, $allowed, true ) ) {
				return $d;
			}
		}
		if ( empty( $lines ) ) {
			return ',';
		}
		$first  = preg_replace( '/"[^"]*"/', '', (string) $lines[0] );
		if ( substr_count( $first, ',' ) > 0 ) {
			return ',';
		}
		$best = ',';
		$max  = 0;
		foreach ( [ ';', "\t", '|' ] as $d ) {
			$n = substr_count( $first, $d );
			if ( $n > $max ) {
				$max  = $n;
				$best = $d;
			}
		}
		return $best;
	}

	protected function parse_csv_content( string $csv_content ): array {
		if ( $csv_content === '' ) {
			return [];
		}

		// Strip UTF-8 BOM (\xEF\xBB\xBF) — Excel saves CSVs with this by
		// default, which would otherwise corrupt the first column header
		// (e.g. "ID" becomes "﻿ID" and never matches).
		if ( substr( $csv_content, 0, 3 ) === "\xEF\xBB\xBF" ) {
			$csv_content = substr( $csv_content, 3 );
		}

		// HTML auth-wall detection. When a Google Sheet / GitHub URL
		// isn't actually public the response is an HTML login page —
		// blindly parsing that as CSV produces rows like
		// "<html lang=en>: <head>" which is the "garbage data" symptom
		// users have asked about. Trim leading whitespace and check for
		// a tag-shaped opener.
		$head = ltrim( $csv_content );
		if ( $head !== '' && $head[0] === '<' &&
			preg_match( '~^<(?:!doctype|html|head|body)\b~i', $head )
		) {
			// Source-specific guidance. The auth-wall pattern shows up
			// most often on private Google Sheets, but the parent CSV
			// flow also sees it for GitHub Pages 404s and the like, so
			// we keep two phrasings rather than one generic message.
			$msg = ( 'Google Sheet' === $this->source_label )
				? __( 'This Google Sheet is private. Open it in Google Sheets and choose File → Share → Anyone with the link can view, or File → Share → Publish to web.', 'riovizual' )
				: __( 'URL returned an HTML page instead of CSV. If this is a Google Sheet, set "Anyone with the link can view"; for GitHub, use the raw.githubusercontent.com URL.', 'riovizual' );
			throw new \RuntimeException( $msg );
		}

		// Split into records (quote-aware, so a quoted value containing a
		// line break stays one record) and drop entirely-empty lines.
		$lines = array_values( array_filter( self::split_csv_records( $csv_content ), static function ( $line ) {
			return $line !== '' && $line !== null;
		} ) );
		$delimiter = $this->detect_delimiter( $lines );

		if ( empty( $lines ) ) {
			return [];
		}

		// Pre-parse every line into cells. We used to take line 1 as the
		// header blindly via array_shift, but that misreads CSVs that
		// lead with a banner / title row — extremely common in Google
		// Sheets exports where authors put "Q3 Sales Report" in A1 with
		// the real headers a couple rows down. The smart-walk below
		// detects that pattern.
		$parsed = [];
		foreach ( $lines as $line ) {
			/*
			 * Pass an explicit empty-string `$escape` argument.
			 *
			 * PHP 8.4 deprecates calling `str_getcsv()` without this
			 * argument because the default is changing in PHP 9.0:
			 * the historical `"\\"` (backslash-as-escape) is being
			 * dropped in favour of `""` (no escape character) to
			 * match RFC 4180 / spreadsheet conventions.
			 *
			 * `""` is the safer pick — every spreadsheet app on the
			 * planet (Excel, Google Sheets, LibreOffice, Numbers)
			 * uses double-double-quote (`""`) for inner quotes, NOT
			 * backslash-quote (`\"`). Real-world CSV data round-trips
			 * identically under either setting; only contrived data
			 * with literal backslashes inside quoted fields would
			 * differ. Locking in `""` here means the parser behaves
			 * the same on PHP 8.3, 8.4, 8.5 and 9.0 without surprise
			 * shifts when the default eventually flips.
			 */
			$parsed[] = str_getcsv( $line, $delimiter, '"', '' );
		}

		// Resolve the header row, honoring explicit author intent first.
		//   - When `header_row` config is present, that row is the floor.
		//     Use it as-is and skip the title-row peek heuristic (authors
		//     who explicitly picked a row are presumed to know what they
		//     want — single-column tables included).
		//   - When `header_row` is not set, default to row 1 and apply
		//     both the empty-row walk + title-row peek so messy real-
		//     world sheets render correctly out of the box.
		// Mirrors Excel's behaviour for parity, so authors get the same
		// "Header row" affordance across both spreadsheet sources.
		$header_row_was_default = ! isset( $this->config['header_row'] );
		$header_row             = isset( $this->config['header_row'] ) ? max( 1, absint( $this->config['header_row'] ) ) : 1;
		$header_idx             = $header_row - 1;
		$parsed_count           = count( $parsed );

		// Smart-walk past entirely-empty rows even when an explicit
		// header_row was set. Empty rows are never valid headers, so
		// nudging forward through them never overrides author intent.
		while ( $header_idx < $parsed_count ) {
			$probe = isset( $parsed[ $header_idx ] ) ? $parsed[ $header_idx ] : null;
			if ( ! is_array( $probe ) ) {
				$header_idx++;
				continue;
			}
			$probe_has_value = false;
			foreach ( $probe as $pv ) {
				if ( trim( (string) $pv ) !== '' ) {
					$probe_has_value = true;
					break;
				}
			}
			if ( $probe_has_value ) {
				break;
			}
			$header_idx++;
		}

		// Title-row peek — only when the author left `header_row` at
		// its default. If the landed row has 0 or 1 non-empty cells AND
		// a later row has 2+, treat the first row as a banner/title and
		// advance to the better candidate. Single-column CSVs are
		// preserved because their data rows also have 1 non-empty cell,
		// so the peek loop never finds a "better" row to advance to.
		if ( $header_row_was_default && $header_idx < $parsed_count ) {
			$first_row_cells = 0;
			foreach ( $parsed[ $header_idx ] as $cell ) {
				if ( trim( (string) $cell ) !== '' ) {
					$first_row_cells++;
					if ( $first_row_cells >= 2 ) {
						break;
					}
				}
			}
			if ( $first_row_cells <= 1 ) {
				for ( $peek = $header_idx + 1; $peek < $parsed_count; $peek++ ) {
					$peek_cells = 0;
					foreach ( $parsed[ $peek ] as $cell ) {
						if ( trim( (string) $cell ) !== '' ) {
							$peek_cells++;
							if ( $peek_cells >= 2 ) {
								break;
							}
						}
					}
					if ( $peek_cells >= 2 ) {
						$header_idx = $peek;
						break;
					}
				}
			}
		}

		if ( ! isset( $parsed[ $header_idx ] ) ) {
			// Header row pointed past the end of the file (e.g. author
			// set header_row=15 on a 3-row file). Throw rather than
			// silently returning [] — a specific message beats the
			// generic "No data available" placeholder.
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: source label, 2: row number the author requested. */
					__( 'Header row %2$d is past the end of the %1$s. Lower the "Header row" value to point at an existing row.', 'riovizual' ),
					$this->source_label,
					$header_row
				)
			);
		}

		$header = $parsed[ $header_idx ];

		// Replace empty header cells with `column_N` placeholders BEFORE
		// the duplicate check. Sheets in the wild often have blank cells
		// in the header row (Google Sheets exports `,Name,,Free,Pro` for
		// a row where A and C are blank). Without this fallback, two
		// empties become duplicate keys → array_combine silently drops a
		// column → TanStack receives two columns with the same empty id
		// and crashes during getAllLeafColumns. Excel already does this
		// — bringing CSV up to parity also fixes Google Sheets transitively
		// since it delegates here.
		foreach ( $header as $i => $h ) {
			$trimmed = is_string( $h ) ? trim( $h ) : (string) $h;
			if ( '' === $trimmed ) {
				$header[ $i ] = 'column_' . ( $i + 1 );
			} else {
				$header[ $i ] = $trimmed;
			}
		}

		// Reject duplicate non-empty headers — array_combine would silently
		// last-wins-overwrite, dropping data from earlier columns. After
		// the placeholder fill above, this only catches truly duplicated
		// names (like two "Total" columns), which is a real source issue
		// worth surfacing.
		$seen_headers = [];
		$dupes = [];
		foreach ( $header as $h ) {
			$key = (string) $h;
			if ( isset( $seen_headers[ $key ] ) ) {
				$dupes[] = $key;
			} else {
				$seen_headers[ $key ] = true;
			}
		}
		if ( ! empty( $dupes ) ) {
			throw new \RuntimeException(
				sprintf(
					/* translators: 1: source label, 2: comma-separated list of duplicate column names. */
					__( '%1$s has duplicate column name(s): %2$s. Each header must be unique.', 'riovizual' ),
					$this->source_label,
					implode( ', ', array_unique( $dupes ) )
				)
			);
		}

		$header_count = count( $header );
		$rows         = [];
		$skipped      = 0;

		// Iterate over data rows only — slice the pre-parsed matrix past
		// the header row. (Was iterating over $lines + str_getcsv each;
		// pre-parsing once is also marginally faster.)
		$data_rows = array_slice( $parsed, $header_idx + 1 );

		foreach ( $data_rows as $values ) {
			$count = count( $values );

			// Pad short / truncate long instead of silently dropping —
			// users seeing 45 of 50 rows with no warning is confusing,
			// and CSVs in the wild often have a stray trailing comma.
			if ( $count < $header_count ) {
				$values = array_pad( $values, $header_count, '' );
				$skipped++;
			} elseif ( $count > $header_count ) {
				$values = array_slice( $values, 0, $header_count );
				$skipped++;
			}

			$combined = array_combine( $header, $values );
			if ( $combined === false ) {
				// Defensive — shouldn't happen after the pad/truncate
				// above, but keep the parser from crashing if it does.
				continue;
			}

			$rows[] = $combined;
		}

		// Surface the count of normalised rows in WP_DEBUG so support
		// can diagnose silently-malformed CSVs without changing the
		// public response shape.
		if ( $skipped > 0 && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( sprintf(
				'[RioVizual] CSV: %d row(s) had a column-count mismatch and were padded/truncated.',
				$skipped
			) );
		}

		return $rows;
	}
}
