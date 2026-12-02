<?php
/**
 * Plugin Name:       Rebiz Invoice Bridge for Faktúry online
 * Plugin URI:        https://invoice-bridge.com
 * Description:       Vystavenie faktúr k objednávkam WooCommerce cez API Faktúr online — jedným kliknutím v detaile objednávky, bez limitu. Nejde o oficiálny plugin ani produkt Faktúr online; ide o riešenie tretej strany využívajúce API Faktúr online.
 * Version:           2.1.0
 * Author:            Rebiz s.r.o.
 * Author URI:        https://profiles.wordpress.org/invoicebridge/
 * Text Domain:       rebiz-invoice-bridge
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      8.2
 * Requires Plugins:  woocommerce
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'REBIZ_IB_VERSION', '2.1.0' );

// Information page about the optional PRO add-on (linked only from the
// plugin's own settings page). Hosts may override it in wp-config.php.
defined( 'REBIZ_IB_PRICING_URL' ) || define( 'REBIZ_IB_PRICING_URL', 'https://invoice-bridge.com/#pricing' );

// eFaktúra 2027 onboarding — EDIT THESE when the FS portal link or the
// provider/intermediary pair to select on the Finančná správa portal changes.
// Defined with defined()||define() so hosts may override them in wp-config.php.
defined( 'REBIZ_IB_FS_PORTAL_URL' )      || define( 'REBIZ_IB_FS_PORTAL_URL', 'https://www.financnasprava.sk/sk/elektronicke-sluzby' );
defined( 'REBIZ_IB_EINVOICE_PROVIDERS' ) || define( 'REBIZ_IB_EINVOICE_PROVIDERS', 'Ako sprostredkovateľa zvoľte Faktúry online (ISSET, s.r.o.)' );

define( 'REBIZ_IB_FILE', __FILE__ );
define( 'REBIZ_IB_DIR', plugin_dir_path( __FILE__ ) );
define( 'REBIZ_IB_URL', plugin_dir_url( __FILE__ ) );
define( 'REBIZ_IB_BASENAME', plugin_basename( __FILE__ ) );

// Load all classes directly — no Composer needed
require_once REBIZ_IB_DIR . 'src/Settings/SettingsRepository.php';
require_once REBIZ_IB_DIR . 'src/Api/FakturyOnlineClient.php';
require_once REBIZ_IB_DIR . 'src/Api/ErrorClassifier.php';
require_once REBIZ_IB_DIR . 'src/Api/InvoicePayloadBuilder.php';
require_once REBIZ_IB_DIR . 'src/EInvoice/EInvoiceService.php';
require_once REBIZ_IB_DIR . 'src/Download/SecureDownload.php';
require_once REBIZ_IB_DIR . 'src/Woo/OrderHandler.php';
require_once REBIZ_IB_DIR . 'src/Admin/SettingsPage.php';
require_once REBIZ_IB_DIR . 'src/Migration.php';
require_once REBIZ_IB_DIR . 'src/Plugin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage
// (orders are read/written only through the WC order API).
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', REBIZ_IB_FILE, true );
    }
} );

register_activation_hook( __FILE__, function() {
    try {
        \RebizInvoiceBridge\Plugin::on_activate();
    } catch ( \Throwable $e ) {
        // Surface the error so admin sees it instead of silent deactivation
        wp_die(
            '<strong>Rebiz Invoice Bridge — chyba pri aktivácii:</strong><br><pre>'
            . esc_html( $e->getMessage() ) . "\n" . esc_html( $e->getFile() ) . ':' . esc_html( (string) $e->getLine() )
            . '</pre><a href="' . esc_url( admin_url( 'plugins.php' ) ) . '">Späť na pluginy</a>',
            'Chyba aktivácie',
            [ 'response' => 500 ]
        );
    }
} );
register_deactivation_hook( __FILE__, [ \RebizInvoiceBridge\Plugin::class, 'on_deactivate' ] );

add_action( 'plugins_loaded', function () {
    // Previous release still active: do nothing until the administrator deactivates it.
    if ( \RebizInvoiceBridge\Migration::legacy_active() ) {
        add_action( 'admin_notices', [ \RebizInvoiceBridge\Migration::class, 'legacy_notice' ] );
        add_action( 'network_admin_notices', [ \RebizInvoiceBridge\Migration::class, 'legacy_notice' ] );
        return;
    }
    \RebizInvoiceBridge\Migration::maybe_run();
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p><strong>Rebiz Invoice Bridge</strong> vyžaduje aktívny plugin WooCommerce.</p></div>';
        } );
        return;
    }
    \RebizInvoiceBridge\Plugin::instance()->init();
} );
