<?php

namespace RioVizual\Render;

use RioVizual\DataSources\DataSourceManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Server-side renderer for the DataTable block.
 *
 * The React frontend handles all the interactive bits (sort, filter,
 * pagination, transforms with chrome). But search engines, AI crawlers,
 * and social-card scrapers don't run JS — so they see an empty wrapper
 * and our table content never enters their index.
 *
 * This class fixes that. On every page load that contains a DataTable
 * block, render.php asks SsrRenderer for the first page of data as a
 * plain HTML `<table>`. That HTML lives inside the React mount target,
 * so:
 *
 *   1. Crawlers see real rows in the initial HTML response.
 *   2. Visitors see the same rows on first paint (LCP win).
 *   3. When React mounts, createRoot replaces the SSR DOM with the
 *      interactive React tree — visitors get sorting, filtering,
 *      pagination, fancy transform chrome (badges, progress bars,
 *      stars). The visual change is minor because the SSR markup uses
 *      the same .rv-data-table / .rv-th / .rv-td classes and emits
 *      values that read identically to the rendered ones.
 *
 * Trade-offs we accept for the SEO win:
 *
 *   • Excel uploads (which need a session-bound file path) fall back to JS-only rendering — they're rarely the
 *     primary content of a public page anyway.
 *
 *   • Complex transforms (badge / progress / star / formStrip / etc.)
 *     emit raw text in SSR. JS replaces them with the styled chrome
 *     on hydration. The text content is what matters for indexing;
 *     the visual polish is for visitors.
 *
 *   • Per-page only. We fetch `rowsPerPage` rows from page 1. Authors
 *     who need every row indexed should ship a sitemap of filtered
 *     URLs — out of scope for this phase.
 */
class SsrRenderer {

	/**
	 * Render the SSR HTML for a DataTable block. Returns an empty
	 * string when SSR isn't possible / appropriate (unconfigured
	 * source, fetch error, no rows, auth-only source) — render.php
	 * then falls back to the JS-only empty wrapper.
	 *
	 * @param array $attrs Block attributes.
	 * @return string HTML — already-escaped, safe for direct echo.
	 */
	public static function render( array $attrs ): string {
		$source_type   = isset( $attrs['sourceType'] ) ? (string) $attrs['sourceType'] : '';
		$source_config = isset( $attrs['sourceConfig'] ) && is_array( $attrs['sourceConfig'] )
			? $attrs['sourceConfig']
			: [];

		// Allow sites to opt sources out of SSR — useful for installs
		// where a particular endpoint is too slow to block render on.
		// Default skip list covers sources that need auth headers we
		// don't have at render-time, and Excel which needs a session-
		// bound file path.
		$skip = apply_filters(
			'rvh_dt_ssr_skip_sources',
			[ 'excel' ]
		);
		if ( ! $source_type || in_array( $source_type, $skip, true ) ) {
			return '';
		}

		$columns = self::filter_visible_columns(
			isset( $attrs['tableColumns'] ) && is_array( $attrs['tableColumns'] )
				? $attrs['tableColumns']
				: []
		);
		if ( empty( $columns ) ) {
			return '';
		}

		// Pull the per-page count from the block's pagination settings
		// — same default the JS uses (10). Caps at 50 for SSR so a
		// chatty author who set rowsPerPage=1000 doesn't dump a
		// kilobyte-table into every page response. The remaining
		// rows still come down via the JS REST call.
		$per_page = 10;
		if ( isset( $attrs['tableSettings']['pagination']['rowsPerPage'] ) ) {
			$per_page = (int) $attrs['tableSettings']['pagination']['rowsPerPage'];
		}
		$per_page = max( 1, min( 50, $per_page ) );
		$per_page = (int) apply_filters( 'rvh_dt_ssr_per_page_cap', $per_page, $attrs );

		// Fetch — graceful degrade on any error.
		try {
			$manager = new DataSourceManager();
			$source  = $manager->resolve( $source_type, $source_config );
			$rows    = $source->get_data( [
				'page'     => 1,
				'per_page' => $per_page,
			] );
		} catch ( \Throwable $e ) {
			// JS will retry on mount; logging is the site owner's job
			// via the standard WP error log when WP_DEBUG is on.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
				error_log( 'RioVizual SSR fetch failed: ' . $e->getMessage() );
			}
			return '';
		}

		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return '';
		}

		return self::render_table( $columns, $rows );
	}

	/**
	 * Visible columns only — drops filter-only (forceFilter) and any
	 * column with an empty `visibleOn` array (hidden across every
	 * breakpoint). Mirrors the same visibility rules the JS side uses
	 * when computing exportColumns / rendered columns.
	 */
	protected static function filter_visible_columns( array $columns ): array {
		$out = [];
		foreach ( $columns as $col ) {
			if ( ! is_array( $col ) ) {
				continue;
			}
			if ( ! empty( $col['forceFilter'] ) ) {
				continue;
			}
			if ( ! isset( $col['visibleOn'] ) || ! is_array( $col['visibleOn'] ) || empty( $col['visibleOn'] ) ) {
				continue;
			}
			$out[] = $col;
		}
		return $out;
	}

	/**
	 * Assemble the `<table>` HTML. Class names match what the React
	 * renderer outputs so the styleGenerator's CSS (header bg,
	 * borders, density padding, etc.) applies identically before and
	 * after hydration — no visual flash on JS takeover.
	 */
	protected static function render_table( array $columns, array $rows ): string {
		$html = '<table class="rv-data-table rv-data-table--ssr" data-ssr="1">';

		// thead
		$html .= '<thead><tr>';
		foreach ( $columns as $col ) {
			$label = isset( $col['text'] ) ? (string) $col['text'] : '';
			$html .= '<th class="rv-th">' . esc_html( $label ) . '</th>';
		}
		$html .= '</tr></thead>';

		// tbody
		$html .= '<tbody>';
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$html .= '<tr class="rv-tr">';
			foreach ( $columns as $col ) {
				$html .= '<td class="rv-td">' . self::render_cell( $row, $col ) . '</td>';
			}
			$html .= '</tr>';
		}
		$html .= '</tbody>';

		$html .= '</table>';
		return $html;
	}

	/**
	 * Render a single cell. The simple transforms (image, link, mailto,
	 * button, html) get proper HTML output so search engines see real
	 * `<img>` / `<a>` tags. Complex transforms (badge, progress, star,
	 * etc.) fall through to escaped text — the value is still indexable,
	 * JS replaces it with the styled chrome on hydration.
	 */
	protected static function render_cell( array $row, array $col ): string {
		$key = isset( $col['originalText'] ) ? (string) $col['originalText'] : '';
		if ( $key === '' ) {
			return '';
		}

		$value = self::get_nested( $row, $key );

		// Stringify everything else so the cell always emits a string.
		if ( is_array( $value ) || is_object( $value ) ) {
			$encoded = wp_json_encode( $value );
			$value   = $encoded === false ? '' : (string) $encoded;
		}
		$value = (string) ( $value ?? '' );

		if ( $value === '' ) {
			return '';
		}

		$transform = isset( $col['transformTo']['transform'] )
			? (string) $col['transformTo']['transform']
			: '';
		$options = isset( $col['transformTo']['options'] ) && is_array( $col['transformTo']['options'] )
			? $col['transformTo']['options']
			: [];

		switch ( $transform ) {
			case 'image':
				$width  = (int) ( $options['width']  ?? 60 );
				$height = (int) ( $options['height'] ?? 60 );
				$radius = (int) ( $options['radius'] ?? 0 );
				$style  = $radius > 0 ? sprintf( 'border-radius:%dpx', $radius ) : '';
				return sprintf(
					'<img src="%s" alt="" width="%d" height="%d"%s loading="lazy" />',
					esc_url( $value ),
					$width,
					$height,
					$style ? ' style="' . esc_attr( $style ) . '"' : ''
				);

			case 'link':
				$label  = isset( $options['label'] ) && $options['label'] !== ''
					? (string) $options['label']
					: $value;
				$target = ( isset( $options['target'] ) && $options['target'] === '_blank' )
					? '_blank'
					: '_self';
				$rel    = $target === '_blank' ? ' rel="noopener noreferrer"' : '';
				return sprintf(
					'<a href="%s" target="%s"%s>%s</a>',
					esc_url( $value ),
					esc_attr( $target ),
					$rel,
					esc_html( $label )
				);

			case 'mailto':
				return sprintf(
					'<a href="mailto:%s">%s</a>',
					esc_attr( $value ),
					esc_html( $value )
				);

			case 'button':
				$label = isset( $options['label'] ) && $options['label'] !== ''
					? (string) $options['label']
					: $value;
				return sprintf(
					'<a href="%s" class="rv-cell-button">%s</a>',
					esc_url( $value ),
					esc_html( $label )
				);

			case 'html':
				// `wp_kses_post` mirrors the post-content allowed-tags
				// list — same sanitisation the JS html renderer applies
				// via DOMPurify on hydration. Crawlers see the rich
				// content, visitors see the same rich content but
				// rebuilt by React.
				return wp_kses_post( $value );

			// Complex transforms — emit raw text so the cell still has
			// indexable content. JS replaces the cell on hydration.
			case 'badge':
			case 'progress':
			case 'star':
			case 'tickcross':
			case 'stack':
			case 'formStrip':
			case 'delta':
			case 'video':
			case 'audio':
			default:
				return esc_html( $value );
		}
	}

	/**
	 * Dot-path lookup so column originalText like `user.profile.name`
	 * works the same way in SSR as it does in the JS accessorFn.
	 */
	protected static function get_nested( array $row, string $path ) {
		if ( strpos( $path, '.' ) === false ) {
			return $row[ $path ] ?? '';
		}

		$cursor = $row;
		foreach ( explode( '.', $path ) as $segment ) {
			if ( ! is_array( $cursor ) || ! array_key_exists( $segment, $cursor ) ) {
				return '';
			}
			$cursor = $cursor[ $segment ];
		}
		return $cursor;
	}
}
