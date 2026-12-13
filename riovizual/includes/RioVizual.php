<?php

namespace RioVizual;

final class RioVizual {

	private static $instance = null;

	public function __construct() {
		// plugins_loaded fires once for every activation mode — the old
		// plugin_loaded hook never fires for a network-activated plugin.
		add_action( 'plugins_loaded', [ $this, 'init_plugin' ] );
	}

	public static function get_instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	public function init_plugin() {
		add_action( 'init', [ $this, 'load_dependencies' ], 2 );
	}

	public function load_dependencies() {
		new Assets\Assets();
		new Blocks\Blocks();
		new Blocks\BlockPatterns();
		new Admin\Admin();
		new APIs\Rest\Routes\AdminDataSourcesRoutes();
		new APIs\Rest\Routes\DataTableRoutes();
		new PostTypes\Table();
		new PostTypes\TablesList();
		new PostTypes\Shortcode();
		new StyleProcessor\StyleProcessor();
		new Notices\Init();
		new Extensions\Extensions();
	}
}
