<?php

namespace RioVizual\DataSources;

class DataSourceManager {

	/**
	 * Default free-tier providers — Free supports only CSV + JSON.
	 *
	 * Note: `json` resolves to the minimal `JsonDataSource` (GET only,
	 * no headers, no body).
	 *
	 * @var array<string, string>
	 */
	protected $defaults = [
		'csv'  => CsvDataSource::class,
		'json' => JsonDataSource::class,
	];

	public function get_providers(): array {
		$providers = apply_filters( 'riovizual.datasources.providers', $this->defaults );
		return is_array( $providers ) ? $providers : $this->defaults;
	}

	public function resolve( string $source_type, array $config = [] ): DataSourceInterface {
		$providers = $this->get_providers();

		if ( ! isset( $providers[ $source_type ] ) ) {
			return new EmptyDataSource();
		}

		$provider = $providers[ $source_type ];

		// Array form: [ 'class' => Foo::class ]
		if ( is_array( $provider ) && isset( $provider['class'] ) ) {
			$provider = $provider['class'];
		}

		// Callable form: function ( $config ) { return new Foo( $config ); }
		if ( is_callable( $provider ) ) {
			$instance = call_user_func( $provider, $config );
			return $instance instanceof DataSourceInterface ? $instance : new EmptyDataSource();
		}

		// Class name form
		if ( is_string( $provider ) && class_exists( $provider ) ) {
			$instance = new $provider( $config );
			return $instance instanceof DataSourceInterface ? $instance : new EmptyDataSource();
		}

		return new EmptyDataSource();
	}
}
