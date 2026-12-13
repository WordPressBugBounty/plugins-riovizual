<?php

namespace RioVizual\Blocks;

use RioVizual\Helpers\Utils;

class Blocks {

	public function __construct() {
        add_action( 'init', [ $this, 'rio_viz_create_block_riovizual_block_init' ] );
        add_filter( 'block_categories_all', [ $this, 'rio_viz_crate_block_categories' ] );
    }

    /**
     * Register every block this plugin owns.
     *
     * - Free blocks (datatable + 3 layout blocks) are always registered.
     * - postTable / productTable are registered as Pro-locked placeholders
     *   ONLY when the Pro plugin isn't active. When Pro is active, those
     *   block names are registered by Pro via the
     *   `riovizual.blocks.list` filter (see Pro's Blocks\Blocks class).
     */
    public function rio_viz_create_block_riovizual_block_init() {
        $stored_data    = get_option( '_rio_vizual_dashboard' );
        $inactive_slugs = isset( $stored_data['inActiveBlocks'] ) && is_array( $stored_data['inActiveBlocks'] )
            ? $stored_data['inActiveBlocks']
            : [];

        // Always-on free blocks.
        $free_blocks = [
            'tableBuilder',
            'pricingTable',
            'prosAndCons',
            'datatable',
        ];

        // Pro-locked placeholder blocks — only register here when Pro is OFF.
        if ( ! Utils::is_pro_plugin_active() ) {
            $free_blocks[] = 'postTable';
            $free_blocks[] = 'productTable';
        }

        foreach ( $free_blocks as $block_name ) {
            if ( in_array( $block_name, $inactive_slugs, true ) ) {
                continue;
            }
            $this->rio_viz_block_register( $block_name );
        }

        // Pro / extension blocks plug into this filter.
        // $extension_blocks = apply_filters( 'riovizual.blocks.list', [] );

        // if ( is_array( $extension_blocks ) ) {
        //     foreach ( $extension_blocks as $entry ) {
        //         if ( ! is_array( $entry ) || empty( $entry['path'] ) ) {
        //             continue;
        //         }
        //         $args = isset( $entry['args'] ) && is_array( $entry['args'] ) ? $entry['args'] : [];
        //         register_block_type( $entry['path'], $args );
        //     }
        // }
    }

    /**
     * Registers a free block from this plugin's build directory.
     *
     * @param string $blockName Block source folder name.
     */
    public function rio_viz_block_register( $blockName ) {
        $args = [
            'editor_script' => 'riovizual-block-scripts',
            'editor_style'  => 'riovizual-block-editor-style',
            'style'         => 'riovizual-block-style',
        ];

        register_block_type(
            RIO_VIZUAL_BUILD_DIR . '/blocks/' . $blockName . '/block.json',
            $args
        );
    }

    public function rio_viz_crate_block_categories( $categories ) {
        $category_slugs = wp_list_pluck( $categories, 'slug' );

        return in_array( 'riovizual', $category_slugs, true ) ? $categories : array_merge(
            array(
                array(
                    'slug'  => 'riovizual',
                    'title' => __( 'Riovizual', 'riovizual' ),
                ),
            ),
            $categories
        );
    }

}
