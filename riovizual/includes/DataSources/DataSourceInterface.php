<?php

namespace RioVizual\DataSources;

interface DataSourceInterface {
	public function get_data( array $args ): array;
	public function get_total( array $args ): int;
	public function get_columns(): array;
}
