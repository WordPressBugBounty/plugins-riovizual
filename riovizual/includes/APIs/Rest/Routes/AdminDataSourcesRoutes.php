<?php

namespace RioVizual\APIs\Rest\Routes;

use WP_REST_Server;
use WP_Error;

class AdminDataSourcesRoutes {

    public function __construct( ) {
        add_action( 'rest_api_init', [ $this, 'register_admin_data_sources_routes' ] );
    }

    /**
     * Register REST API routes.
     *
     * @return void
     */
    public function register_admin_data_sources_routes() {

        // Notification data sources
        register_rest_route(
            'rio-vizual/v2',
            '/notification-data-sources',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'handle_notification_data_sources' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );

        // Notification data sources
        register_rest_route(
            'rio-vizual/v2',
            '/whats-new-data-sources',
            [
                'methods'             => 'GET',
                'callback'            => [ $this, 'handle_whats_new_data_sources' ],
                'permission_callback' => [ $this, 'can_manage' ],
            ]
        );
    }

    /**
     * The notification feeds are only shown in the RioVizual dashboard
     * (manage_options). Gating them also stops anonymous traffic from
     * triggering outbound requests to the feed host.
     *
     * @return bool
     */
    public function can_manage() {
        return current_user_can('manage_options');
    }

    /**
     * Fetch a remote notification feed (banner / changelog), sanitise
     * every string in it, and cache the result — failures included, so
     * an unreachable feed doesn't cost a blocking request on every
     * dashboard load.
     *
     * The feed's HTML is rendered in wp-admin with dangerouslySetInnerHTML,
     * so it is passed through wp_kses with the post allowlist plus the
     * inline SVG the banners use (no scripts, event handlers or links
     * inside SVG).
     *
     * @param string $cache_key
     * @param string $url
     * @return array
     */
    private function get_remote_feed($cache_key, $url) {
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            return is_array($cached) ? $cached : [];
        }

        $data     = [];
        $response = wp_safe_remote_get($url, [
            'timeout' => 10,
            'headers' => [
                'User-Agent' => 'RioVizual Plugin', // GitHub requires a User-Agent
            ],
        ]);

        if (!is_wp_error($response) && (int) wp_remote_retrieve_response_code($response) === 200) {
            $decoded = json_decode(wp_remote_retrieve_body($response), true);
            if (is_array($decoded)) {
                $data = $this->kses_feed($decoded);
            }
        }

        // 15 minutes on success; 5 minutes after a failure.
        set_transient($cache_key, $data, ($data ? 15 : 5) * MINUTE_IN_SECONDS);

        return $data;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function kses_feed($value) {
        if (is_array($value)) {
            $clean = [];
            foreach ($value as $key => $item) {
                $clean[ sanitize_text_field((string) $key) ] = $this->kses_feed($item);
            }
            return $clean;
        }
        if (is_string($value)) {
            return wp_kses($value, $this->feed_allowed_html());
        }
        return is_scalar($value) || $value === null ? $value : '';
    }

    /**
     * @return array
     */
    private function feed_allowed_html() {
        $svg_attrs = [
            'class' => true, 'style' => true, 'width' => true, 'height' => true,
            'viewbox' => true, 'fill' => true, 'fill-rule' => true, 'clip-rule' => true,
            'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true,
            'stroke-linejoin' => true, 'opacity' => true, 'transform' => true,
            'xmlns' => true, 'aria-hidden' => true, 'role' => true, 'focusable' => true,
            'd' => true, 'cx' => true, 'cy' => true, 'r' => true, 'rx' => true, 'ry' => true,
            'x' => true, 'y' => true, 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true,
            'points' => true, 'id' => true, 'offset' => true, 'stop-color' => true,
        ];
        $allowed = wp_kses_allowed_html('post');
        foreach (['svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon', 'defs', 'lineargradient', 'stop', 'clippath'] as $tag) {
            $allowed[ $tag ] = $svg_attrs;
        }
        return $allowed;
    }

    /**
     * Handle Notification Data Sources
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function handle_notification_data_sources($request = null) {
        // Filterable URL — lets self-hosted / white‑label / forked
        // deployments point at their own announcement feed without
        // patching the plugin source.
        $url = apply_filters(
            'rvh_notification_banner_url',
            'https://raw.githubusercontent.com/echoasoftltd/riovizual-changelog/main/banner.json'
        );

        return rest_ensure_response($this->get_remote_feed('rv_banner_feed_v2', $url));
    }

    /**
     * Handle Whats New Data Sources
     *
     * @param WP_REST_Request $request Full details about the request.
     * @return WP_REST_Response|WP_Error Response object on success, or WP_Error object on failure.
     */
    public function handle_whats_new_data_sources($request = null) {
        // Filterable changelog URL — same rationale as the banner.
        $url = apply_filters(
            'rvh_notification_changelog_url',
            'https://raw.githubusercontent.com/echoasoftltd/riovizual-changelog/main/changelog-notification.json'
        );

        return rest_ensure_response($this->get_remote_feed('rv_whats_new_feed_v2', $url));
    }
}
