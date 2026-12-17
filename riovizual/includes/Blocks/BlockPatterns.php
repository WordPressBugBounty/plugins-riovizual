<?php

namespace RioVizual\Blocks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pre-built block patterns — drops time-to-first-value from "blank
 * block" to "looks pro in 30 seconds". Each pattern wraps the
 * `riovizual/datatable` block with a different combination of source,
 * columns, and styling presets so users see the breadth of the plugin
 * without configuring anything.
 *
 * Patterns register on `init` after blocks; we also register a
 * "RioVizual" pattern category so they're easy to discover in the
 * block inserter's Patterns tab.
 */
class BlockPatterns {

	const CATEGORY_SLUG = 'riovizual';

	public function __construct() {
		add_action( 'init', [ $this, 'register_category' ], 11 );
		add_action( 'init', [ $this, 'register_patterns' ], 12 );
	}

	public function register_category() {
		if ( ! function_exists( 'register_block_pattern_category' ) ) {
			return;
		}
		register_block_pattern_category(
			self::CATEGORY_SLUG,
			[ 'label' => __( 'RioVizual', 'riovizual' ) ]
		);
	}

	public function register_patterns() {
		if ( ! function_exists( 'register_block_pattern' ) ) {
			return;
		}

		foreach ( $this->get_patterns() as $slug => $pattern ) {
			register_block_pattern( 'riovizual/' . $slug, $pattern );
		}

		$this->register_template_patterns();
	}

	/**
	 * Table Builder templates as patterns,
	 * so they show in the inserter's Patterns tab and in pattern search.
	 *
	 * The markup lives in includes/Blocks/patterns/ — one file per pattern,
	 * generated from each block's free templates. From WordPress 6.5 the
	 * file is only read when the pattern is actually needed.
	 */
	protected function register_template_patterns() {
		$dir   = __DIR__ . '/patterns/';
		$index = $dir . 'index.json';
		if ( ! is_readable( $index ) ) {
			return;
		}

		$list = json_decode( (string) file_get_contents( $index ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( ! is_array( $list ) ) {
			return;
		}

		$registry  = \WP_Block_Patterns_Registry::get_instance();
		$lazy_load = version_compare( get_bloginfo( 'version' ), '6.5', '>=' );

		foreach ( $list as $item ) {
			if ( empty( $item['slug'] ) || empty( $item['file'] ) || empty( $item['block'] ) ) {
				continue;
			}
			$name = 'riovizual/' . sanitize_key( $item['slug'] );
			$file = $dir . basename( $item['file'] );
			if ( $registry->is_registered( $name ) || ! is_readable( $file ) ) {
				continue;
			}

			$args = [
				'title'         => $item['title'],
				'categories'    => [ self::CATEGORY_SLUG ],
				'keywords'      => isset( $item['keywords'] ) ? (array) $item['keywords'] : [],
				'blockTypes'    => [ $item['block'] ],
				'viewportWidth' => 1100,
			];

			if ( $lazy_load ) {
				$args['filePath'] = $file;
			} else {
				ob_start();
				include $file;
				$args['content'] = (string) ob_get_clean();
			}

			register_block_pattern( $name, $args );
		}
	}

	/**
	 * The pattern catalog. Each entry returns the block markup as a
	 * Gutenberg comment string — keep them small and styled enough that
	 * "drop in, looks great" is true on a vanilla theme.
	 */
	protected function get_patterns(): array {
		return [
			'kpi-dashboard'      => $this->kpi_dashboard(),
			'leaderboard'        => $this->leaderboard(),
			'pricing-comparison' => $this->pricing_comparison(),
			'contact-list'       => $this->contact_list(),
			'inventory'          => $this->inventory(),
			'sales-report'       => $this->sales_report(),
		];
	}

	/* ============================================================
	 *  Pattern factories — each returns a register_block_pattern arg array.
	 *  The `content` is the Gutenberg block markup we want to drop in.
	 *  We seed the datatable with sourceType=json and a small inline JSON
	 *  data URL (data:application/json;base64,…) so the pattern works
	 *  out-of-the-box even with no external feed configured.
	 * ============================================================ */

	protected function build_pattern( array $args ): array {
		return array_merge( [
			'categories'  => [ self::CATEGORY_SLUG ],
			'description' => '',
		], $args );
	}

	protected function inline_json_url( array $rows ): string {
		return 'data:application/json;base64,' . base64_encode( wp_json_encode( $rows ) );
	}

	/* ----- KPI Dashboard ----- */
	protected function kpi_dashboard(): array {
		$rows = [
			[ 'metric' => 'MRR',         'value' => 48750, 'change' => 12.4, 'status' => 'on track' ],
			[ 'metric' => 'Active users', 'value' => 1248,  'change' => 8.1,  'status' => 'on track' ],
			[ 'metric' => 'Churn rate',   'value' => 3.2,   'change' => -1.5, 'status' => 'attention' ],
			[ 'metric' => 'NPS',          'value' => 62,    'change' => 5.0,  'status' => 'on track' ],
			[ 'metric' => 'Pipeline',     'value' => 132400, 'change' => 22.0, 'status' => 'on track' ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'KPI Dashboard', 'riovizual' ),
			'description' => __( 'Numbered KPI table with trend % and status badges.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"tableSettings":{"enableSearch":false,"enableSorting":true,"pagination":{"mode":"none"}}} /-->',
				esc_url_raw( $url )
			),
		] );
	}

	/* ----- Leaderboard ----- */
	protected function leaderboard(): array {
		$rows = [
			[ 'rank' => 1, 'player' => 'Aria',    'wins' => 42, 'rating' => 9.2 ],
			[ 'rank' => 2, 'player' => 'Marcus',  'wins' => 38, 'rating' => 8.9 ],
			[ 'rank' => 3, 'player' => 'Sofia',   'wins' => 35, 'rating' => 8.7 ],
			[ 'rank' => 4, 'player' => 'Kenji',   'wins' => 30, 'rating' => 8.4 ],
			[ 'rank' => 5, 'player' => 'Priya',   'wins' => 28, 'rating' => 8.1 ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'Leaderboard', 'riovizual' ),
			'description' => __( 'Top-N ranking with star-rating column.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"styleSettings":{"density":"comfortable","stripedRows":true},"tableSettings":{"enableSearch":false,"pagination":{"mode":"none"}}} /-->',
				esc_url_raw( $url )
			),
		] );
	}

	/* ----- Pricing Comparison ----- */
	protected function pricing_comparison(): array {
		$rows = [
			[ 'feature' => 'Up to 1,000 rows',   'starter' => true, 'pro' => true,  'business' => true ],
			[ 'feature' => 'Up to 100,000 rows', 'starter' => false,'pro' => true,  'business' => true ],
			[ 'feature' => 'CSV / JSON sources', 'starter' => true, 'pro' => true,  'business' => true ],
			[ 'feature' => 'Excel / GitHub / API','starter'=> false,'pro' => true,  'business' => true ],
			[ 'feature' => 'Conditional formatting','starter'=> false,'pro'=> true, 'business' => true ],
			[ 'feature' => 'Priority support',   'starter' => false,'pro' => false, 'business' => true ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'Pricing comparison', 'riovizual' ),
			'description' => __( 'Plan-vs-plan feature checklist.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"styleSettings":{"density":"comfortable"},"tableSettings":{"pagination":{"mode":"none"}}} /-->',
				esc_url_raw( $url )
			),
		] );
	}

	/* ----- Contact list ----- */
	protected function contact_list(): array {
		$rows = [
			[ 'name' => 'Avery Chen',  'email' => 'avery@example.com', 'role' => 'Designer',  'city' => 'Singapore' ],
			[ 'name' => 'Bilal Khan',  'email' => 'bilal@example.com', 'role' => 'Engineer',  'city' => 'Toronto'  ],
			[ 'name' => 'Cara Davis',  'email' => 'cara@example.com',  'role' => 'PM',        'city' => 'Berlin'   ],
			[ 'name' => 'Diego Souza', 'email' => 'diego@example.com', 'role' => 'Sales',     'city' => 'São Paulo' ],
			[ 'name' => 'Emi Tanaka',  'email' => 'emi@example.com',   'role' => 'Designer',  'city' => 'Tokyo'    ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'Contact list', 'riovizual' ),
			'description' => __( 'Searchable contacts with mailto links.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"tableSettings":{"enableSearch":true}} /-->',
				esc_url_raw( $url )
			),
		] );
	}

	/* ----- Inventory ----- */
	protected function inventory(): array {
		$rows = [
			[ 'sku' => 'A-1001', 'item' => 'Notebook',  'qty' => 142, 'price' => 4.99,  'status' => 'in stock' ],
			[ 'sku' => 'A-1002', 'item' => 'Pen',       'qty' => 0,   'price' => 1.50,  'status' => 'sold out' ],
			[ 'sku' => 'A-1003', 'item' => 'Backpack',  'qty' => 18,  'price' => 39.00, 'status' => 'low'      ],
			[ 'sku' => 'A-1004', 'item' => 'Stapler',   'qty' => 64,  'price' => 8.25,  'status' => 'in stock' ],
			[ 'sku' => 'A-1005', 'item' => 'Paper ream','qty' => 5,   'price' => 12.40, 'status' => 'low'      ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'Inventory', 'riovizual' ),
			'description' => __( 'SKU/qty/status with footer totals.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"tableSettings":{"enableSearch":true}} /-->',
				esc_url_raw( $url )
			),
		] );
	}

	/* ----- Sales report ----- */
	protected function sales_report(): array {
		$rows = [
			[ 'date' => '2025-01-01', 'rep' => 'Alex', 'product' => 'Pro plan',   'amount' => 2400 ],
			[ 'date' => '2025-01-04', 'rep' => 'Sam',  'product' => 'Starter',    'amount' => 600  ],
			[ 'date' => '2025-01-09', 'rep' => 'Alex', 'product' => 'Business',   'amount' => 5400 ],
			[ 'date' => '2025-01-12', 'rep' => 'Mia',  'product' => 'Pro plan',   'amount' => 2400 ],
			[ 'date' => '2025-01-18', 'rep' => 'Sam',  'product' => 'Pro plan',   'amount' => 2400 ],
			[ 'date' => '2025-01-25', 'rep' => 'Mia',  'product' => 'Business',   'amount' => 5400 ],
		];
		$url = $this->inline_json_url( $rows );

		return $this->build_pattern( [
			'title'       => __( 'Sales report', 'riovizual' ),
			'description' => __( 'Date / rep / amount with sortable columns.', 'riovizual' ),
			'content'     => sprintf(
				'<!-- wp:riovizual/datatable {"_templateChosen":true,"sourceType":"json","sourceConfig":{"url":"%s"},"styleSettings":{"density":"compact"},"tableSettings":{"enableSearch":true,"enableSorting":true}} /-->',
				esc_url_raw( $url )
			),
		] );
	}
}
