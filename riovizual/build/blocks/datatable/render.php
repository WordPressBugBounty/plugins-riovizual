<?php
/**
 * Server-side render for riovizual/datatable.
 *
 * The block stores all of its configuration in attributes (data source,
 * table feature toggles, style settings, custom CSS, etc.). On the
 * frontend we emit a single wrapper with a JSON payload, and the
 * `frontend-data-table.js` script picks it up and mounts the same
 * React DataTableView the editor uses.
 *
 * Variables provided by WordPress when this file is set as the block's
 * `render` field:
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Saved inner HTML (unused — we render dynamically).
 * @var WP_Block $block      Block instance.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Make sure the frontend script + block styles are loaded for this page.
wp_enqueue_script( 'riovizual-data-table-frontend' );
wp_enqueue_style( 'riovizual-block-style' );

// ---------------------------------------------------------------------
// Normalise attributes
// ---------------------------------------------------------------------
$rv_attrs = is_array( $attributes ) ? $attributes : array();

$rv_block_id      = isset( $rv_attrs['blockId'] ) && $rv_attrs['blockId']
	? sanitize_key( $rv_attrs['blockId'] )
	: substr( md5( wp_json_encode( $rv_attrs ) ), 0, 10 );

$rv_source_type   = isset( $rv_attrs['sourceType'] ) ? sanitize_text_field( $rv_attrs['sourceType'] ) : '';
$rv_source_config = isset( $rv_attrs['sourceConfig'] ) && is_array( $rv_attrs['sourceConfig'] ) ? $rv_attrs['sourceConfig'] : array();
// Blocks saved with the removed External API source may still carry
// request headers / body (auth tokens) — never print those publicly.
unset( $rv_source_config['api'] );
$rv_page          = isset( $rv_attrs['page'] ) ? absint( $rv_attrs['page'] ) : 1;
$rv_per_page      = isset( $rv_attrs['perPage'] ) ? absint( $rv_attrs['perPage'] ) : 10;
$rv_search        = isset( $rv_attrs['search'] ) ? sanitize_text_field( $rv_attrs['search'] ) : '';

$rv_table_settings    = isset( $rv_attrs['tableSettings'] ) && is_array( $rv_attrs['tableSettings'] ) ? $rv_attrs['tableSettings'] : array();
$rv_style_settings    = isset( $rv_attrs['styleSettings'] ) && is_array( $rv_attrs['styleSettings'] ) ? $rv_attrs['styleSettings'] : array();
$rv_advanced_settings = isset( $rv_attrs['advancedSettings'] ) && is_array( $rv_attrs['advancedSettings'] ) ? $rv_attrs['advancedSettings'] : array();
$rv_table_columns     = isset( $rv_attrs['tableColumns'] ) && is_array( $rv_attrs['tableColumns'] ) ? $rv_attrs['tableColumns'] : array();

$rv_custom_class = isset( $rv_advanced_settings['customClass'] ) ? sanitize_text_field( $rv_advanced_settings['customClass'] ) : '';
$rv_custom_css   = isset( $rv_advanced_settings['customCSS'] ) ? (string) $rv_advanced_settings['customCSS'] : '';
// Contributor / Author CSS may not load files from other sites.
$rv_custom_css   = class_exists( '\\RioVizual\\Helpers\\CssGuard' ) ? \RioVizual\Helpers\CssGuard::clean( $rv_custom_css ) : $rv_custom_css;

// ---------------------------------------------------------------------
// Build the JSON payload that the React app reads
// ---------------------------------------------------------------------
$rv_payload = array(
	'blockId'       => $rv_block_id,
	'sourceType'    => $rv_source_type,
	'sourceConfig'  => $rv_source_config,
	// Lets the public data-table endpoint verify these source settings
	// were published by this site (see RioVizual\Helpers\SourceSignature).
	'sourceSig'     => \RioVizual\Helpers\SourceSignature::sign( $rv_source_type, $rv_source_config ),
	'page'          => $rv_page,
	'perPage'       => $rv_per_page,
	'search'        => $rv_search,
	'tableSettings' => $rv_table_settings,
	'styleSettings' => $rv_style_settings,
	'customCSS'     => $rv_custom_css,
	'customClass'   => $rv_custom_class,
	'tableColumns'  => $rv_table_columns,
);

$rv_payload_json = wp_json_encode( $rv_payload );
if ( false === $rv_payload_json ) {
	$rv_payload_json = '{}';
}

// ---------------------------------------------------------------------
// Wrapper attributes (keeps WP's align / className additions intact)
// ---------------------------------------------------------------------
$rv_wrapper_classes = trim( 'rv-data-table-wrapper ' . $rv_custom_class );

$rv_wrapper_attrs = get_block_wrapper_attributes(
	array(
		'class'         => $rv_wrapper_classes,
		'id'            => 'rv-data-table-' . $rv_block_id,
		'data-rv-table' => $rv_payload_json,
	)
);

// ---------------------------------------------------------------------
// Server-side rendering — emits a real <table> with the first page of
// rows so crawlers (Googlebot first pass, AI bots, social scrapers)
// see actual data in the initial HTML. React replaces this DOM on
// mount; visitors get the interactive table. Empty string return =
// SSR couldn't run (unconfigured source, fetch error, auth-only
// source) — JS handles it as before.
// ---------------------------------------------------------------------
$rv_ssr_html = '';
if ( class_exists( '\\RioVizual\\Render\\SsrRenderer' ) ) {
	$rv_ssr_html = \RioVizual\Render\SsrRenderer::render( $rv_payload );
}

// ---------------------------------------------------------------------
// Output
// ---------------------------------------------------------------------
?>
<div <?php echo $rv_wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped by get_block_wrapper_attributes ?>>
	<?php
	/*
	 * <noscript> override — re-shows the SSR table when JavaScript is
	 * disabled. The default SCSS hides .rv-data-table[data-ssr="1"]
	 * with opacity:0 so JS-enabled visitors never see the brief glimpse
	 * before React hydrates. No-JS visitors need the table visible
	 * because they aren't getting React at all — this <noscript> block
	 * only renders for them and bumps the table back to opacity:1.
	 *
	 * Crawlers without JS rendering (most non-Google bots, AI scrapers)
	 * also fall into this path and see the visible table. Googlebot
	 * with JS rendering still indexes the SSR DOM regardless of
	 * opacity, so SEO is preserved in both directions.
	 */
	?>
	<noscript>
		<style>
			.rv-data-table[data-ssr="1"] {
				opacity: 1 !important;
				pointer-events: auto !important;
			}
		</style>
	</noscript>
	<div class="rv-data-table-root">
		<?php if ( $rv_ssr_html !== '' ) : ?>
			<?php echo $rv_ssr_html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- already escaped inside SsrRenderer ?>
		<?php else : ?>
			<noscript>
				<?php esc_html_e( 'This data table requires JavaScript to load.', 'riovizual' ); ?>
			</noscript>
		<?php endif; ?>
	</div>
</div>
