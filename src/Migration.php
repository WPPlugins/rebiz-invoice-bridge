<?php

namespace RebizInvoiceBridge;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * One-time move of data stored by the plugin's previous release, which was
 * published as "Invoice Bridge for WooCommerce" with the prefix "wib".
 * Runs once per site; afterwards only a single option is read.
 */
final class Migration {

    const VERSION_OPTION = 'rebiz_ib_db_version';
    const VERSION        = '1';

    public static function maybe_run(): void {
        if ( get_option( self::VERSION_OPTION ) === self::VERSION ) {
            return;
        }
        self::run();
        update_option( self::VERSION_OPTION, self::VERSION, true );
    }

    /**
     * True while the previous release (same plugin, old folder and prefix)
     * is still active. It defines WIB_VERSION when loaded. The plugin never
     * deactivates it: the administrator does that, then data is taken over.
     */
    public static function legacy_active(): bool {
        return defined( 'WIB_VERSION' );
    }

    /** Shown on the Plugins screen only, while the previous release is active. */
    public static function legacy_notice(): void {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen || ! in_array( $screen->id, [ 'plugins', 'plugins-network' ], true ) || ! current_user_can( 'activate_plugins' ) ) {
            return;
        }
        echo '<div class="notice notice-warning"><p>'
            . esc_html__( 'Rebiz Invoice Bridge: the previous version of this plugin, "Invoice Bridge for WooCommerce", is still active. Please deactivate it. Rebiz Invoice Bridge then takes over its settings and invoice data; until then it stays inactive so that both versions do not run at the same time.', 'rebiz-invoice-bridge' )
            . '</p></div>';
    }

    private static function run(): void {
        global $wpdb;

        foreach ( [ 'wib_settings' => 'rebiz_ib_settings', 'wib_einvoice_checklist' => 'rebiz_ib_einvoice_checklist' ] as $old => $new ) {
            $value = get_option( $old, null );
            if ( $value !== null && get_option( $new, null ) === null ) {
                update_option( $new, $value, $new === 'rebiz_ib_settings' );
            }
            delete_option( $old );
        }

        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time rename of meta keys; WordPress has no API to rename a meta key.
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$wpdb->usermeta} SET meta_key = %s WHERE meta_key = %s",
                'rebiz_ib_einvoice_notice_dismissed',
                'wib_einvoice_notice_dismissed'
            )
        );

        // Order meta (_wib_invoice_code → _rebiz_ib_invoice_code, …) in the
        // classic post meta table and in the HPOS order meta table.
        $like = $wpdb->esc_like( '_wib_' ) . '%';
        $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = CONCAT( %s, SUBSTRING( meta_key, 6 ) ) WHERE meta_key LIKE %s", '_rebiz_ib_', $like ) );
        $hpos = $wpdb->prefix . 'wc_orders_meta';
        if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $hpos ) ) ) === $hpos ) {
            $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}wc_orders_meta SET meta_key = CONCAT( %s, SUBSTRING( meta_key, 6 ) ) WHERE meta_key LIKE %s", '_rebiz_ib_', $like ) );
        }
        // phpcs:enable

        wp_cache_flush();
    }
}
