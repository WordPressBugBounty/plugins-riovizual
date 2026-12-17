<?php
namespace RioVizual\Notices;

/**
 * One-time "what's new" notice for the 3.1.1 release.
 *
 * Shown to admins until they dismiss it; the dismissal is stored per user
 * (see Init::handle_dismiss_actions) so it doesn't come back on reload.
 */
class ChangelogNotice {
	const META_KEY = '_rio_vizual_changelog_311_dismissed';

	public function handle( $user_id ) {
		if ( get_user_meta( $user_id, self::META_KEY, true ) ) return;

		$dismiss_url = wp_nonce_url(
			add_query_arg( [ 'rv_notice_action' => 'dismiss', 'notice_type' => 'changelog' ] ),
			'rv_notice_dismiss',
			'_rv_nonce'
		);
		?>
		<div class="notice notice-info riovizual-notice-311">
			<h3><?php esc_html_e( '🎉 RioVizual 3.1.1 is here!', 'riovizual' ); ?></h3>

			<p><?php esc_html_e( 'Building tables is now faster, and this update includes important security fixes.', 'riovizual' ); ?></p>

			<ul style="margin-left: 1.2em;">
				<li><?php esc_html_e( '✔ Paste cells from Excel, Google Sheets or Docs straight into Table Builder', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Phone preview: see any table at phone or tablet size while you edit', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Pros & Cons: paste a whole list at once, and make both boxes the same height', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Security fixes for Data Table sources and custom CSS', 'riovizual' ); ?></li>
			</ul>

			<p>
				<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=page' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Create a table', 'riovizual' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left: 8px;"><?php esc_html_e( 'Dismiss', 'riovizual' ); ?></a>
			</p>
		</div>
		<?php
	}
}
