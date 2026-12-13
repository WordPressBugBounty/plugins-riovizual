<?php
namespace RioVizual\Notices;
use RioVizual\Helpers\Utils;

class Init {
	public function __construct() {
		add_action('admin_init', [$this, 'handle_dismiss_actions']);
		add_action('admin_notices', [$this, 'handle_main_notices']);
		add_action('admin_notices', [$this, 'outdated_pro_notice']);

		(new PluginLinks())->register();
		(new TablePageNotice())->register();
	}
 
	public function handle_main_notices() {
		global $pagenow;
		if ( $pagenow === 'plugins.php' || ( isset($_GET['page']) && $_GET['page'] === 'riovizualTables' ) || ! current_user_can('manage_options') ) return;

		$user_id = get_current_user_id();
		$installed = get_option('_rio_vizual_plugin_installed_on') ?: time();
		update_option('_rio_vizual_plugin_installed_on', $installed);

		(new ReviewNotice())->handle($user_id, $installed);

		if ( ! Utils::is_pro_plugin_active() ) {
			(new UpgradeNotice())->handle($user_id, $installed);
		}

		(new ChangelogNotice())->handle($user_id);
	}
 
	/**
	 * Pro releases before 2.1.0 don't sign their post / product table
	 * source settings, so the public data-table endpoint can't verify
	 * them and visitors see an error instead of the table.
	 *
	 * Only pre-release Pro builds have those tables; the released 2.0.x
	 * line doesn't, so its users get no notice for a problem they can't have.
	 */
	public function outdated_pro_notice() {
		if ( ! defined('RIO_VIZUAL_PRO_VERSION') || ! current_user_can('update_plugins') ) return;
		if ( version_compare( RIO_VIZUAL_PRO_VERSION, '2.1.0', '>=' ) ) return;
		$pro_dir = defined('RIO_VIZUAL_PRO_PATH') ? trailingslashit( RIO_VIZUAL_PRO_PATH ) : '';
		if ( ! $pro_dir || ( ! is_dir( $pro_dir . 'build/blocks/postTable' ) && ! is_dir( $pro_dir . 'build/blocks/productTable' ) ) ) return;

		printf(
			'<div class="notice notice-error"><p><strong>%1$s</strong> %2$s</p></div>',
			esc_html__( 'RioVizual:', 'riovizual' ),
			esc_html__( 'Please update RioVizual Pro to version 2.1.0 or later. Post and product tables from older Pro versions can\'t load for visitors with this version of RioVizual.', 'riovizual' )
		);
	}

	public function handle_dismiss_actions() {
		if ( ! current_user_can('manage_options') || ! isset($_GET['rv_notice_action'], $_GET['notice_type']) ) return;

		// CSRF protection for the dismiss/remind action.
		if ( ! isset($_GET['_rv_nonce']) || ! wp_verify_nonce( sanitize_text_field( wp_unslash($_GET['_rv_nonce']) ), 'rv_notice_dismiss' ) ) return;

		$action = sanitize_text_field($_GET['rv_notice_action']);
		$type   = sanitize_text_field($_GET['notice_type']);
		$user_id = get_current_user_id();
		if ( $type === 'changelog' ) {
			update_user_meta($user_id, ChangelogNotice::META_KEY, 'forever');
		} else {
			$meta_key = $type === 'review' ? '_rio_vizual_review_dismissed' : '_rio_vizual_upgrade_dismissed';
			$time_val = $type === 'review' ? time() + 7 * DAY_IN_SECONDS : time() + 15 * DAY_IN_SECONDS;

			update_user_meta($user_id, $meta_key, $action === 'dismiss' ? 'forever' : $time_val);
		}

		wp_redirect(remove_query_arg(['rv_notice_action', 'notice_type']));
		exit;
	}
}
