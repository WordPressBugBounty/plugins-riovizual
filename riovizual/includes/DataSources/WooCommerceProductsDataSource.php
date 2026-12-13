<?php

namespace RioVizual\DataSources;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WooCommerceProductsDataSource extends DataSourceAbstract {
	public function get_data( array $args ): array {
		return [];
	}

	public function get_total( array $args ): int {
		return 0;
	}

	public function get_columns(): array {
		return [];
	}
}
