<?php
/**
 * Fired when the Free core is uninstalled (deleted via WP admin).
 * Removes core options. Does NOT delete order meta (invoices stay on orders).
 * The PRO add-on has its own uninstall.php for license/courier/queue data.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

$rebiz_ib_options = [
    'rebiz_ib_settings',           // all settings (incl. fields used by the PRO add-on)
    'rebiz_ib_einvoice_checklist',
    'rebiz_ib_db_version',
    // Data of the previous release (prefix "wib"), in case it was never migrated
    'wib_settings',
    'wib_einvoice_checklist',
    // Legacy 1.x options (free quota / trial) — no longer used since 2.0
    'wib_trial_started',
    'wib_trial_cache',
    'wib_trial_secret',
    'wib_monthly_quota',
];
foreach ( $rebiz_ib_options as $rebiz_ib_option ) {
    delete_option( $rebiz_ib_option );
}

delete_transient( 'rebiz_ib_admin_notice' );
delete_metadata( 'user', 0, 'rebiz_ib_einvoice_notice_dismissed', '', true );

// Download rate-limit transients (rebiz_ib_rl_*)
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time cleanup on uninstall; WordPress has no API to delete transients by prefix.
$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
        $wpdb->esc_like( '_transient_rebiz_ib_rl_' ) . '%',
        $wpdb->esc_like( '_transient_timeout_rebiz_ib_rl_' ) . '%'
    )
);
