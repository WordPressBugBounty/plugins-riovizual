<?php
namespace RioVizual\Notices;

/**
 * One-time "what's new" notice for the 3.1.0 release.
 *
 * Shown to admins until they dismiss it; the dismissal is stored per user
 * (see Init::handle_dismiss_actions) so it doesn't come back on reload.
 */
class ChangelogNotice {
	const META_KEY = '_rio_vizual_changelog_310_dismissed';

	public function handle( $user_id ) {
		if ( get_user_meta( $user_id, self::META_KEY, true ) ) return;

		$dismiss_url = wp_nonce_url(
			add_query_arg( [ 'rv_notice_action' => 'dismiss', 'notice_type' => 'changelog' ] ),
			'rv_notice_dismiss',
			'_rv_nonce'
		);
		?>
		<div class="notice notice-info riovizual-notice-310">
			<h3><?php esc_html_e( '🎉 RioVizual 3.1.0 is here!', 'riovizual' ); ?></h3>

			<p><?php esc_html_e( 'Introducing the brand-new DataTable block — built to display structured data with speed, flexibility, and full editor control.', 'riovizual' ); ?></p>

			<ul style="margin-left: 1.2em;">
				<li><?php esc_html_e( '✔ Create sortable and searchable tables', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Enable pagination for large datasets', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Customize styles without writing CSS', 'riovizual' ); ?></li>
				<li><?php esc_html_e( '✔ Manage columns with ease inside the editor', 'riovizual' ); ?></li>
			</ul>

			<p>
				<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=page' ) ); ?>" class="button button-primary"><?php esc_html_e( 'Try the new DataTable block', 'riovizual' ); ?></a>
				<a href="<?php echo esc_url( $dismiss_url ); ?>" style="margin-left: 8px;"><?php esc_html_e( 'Dismiss', 'riovizual' ); ?></a>
			</p>
		</div>
		<?php
	}
}
