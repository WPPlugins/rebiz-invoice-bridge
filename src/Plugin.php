<?php

namespace RebizInvoiceBridge;

use RebizInvoiceBridge\Admin\SettingsPage;
use RebizInvoiceBridge\Api\FakturyOnlineClient;
use RebizInvoiceBridge\Download\SecureDownload;
use RebizInvoiceBridge\Woo\OrderHandler;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Main plugin bootstrapper (Free core). Singleton.
 *
 * The core is fully functional on its own: unlimited manual invoicing via
 * the Faktúry online API from the order detail. It contacts no server other
 * than Faktúry online. Optional add-ons (e.g. Rebiz Invoice Bridge PRO) hook
 * into `rebiz_ib_core_loaded` and reuse the services exposed below.
 */
final class Plugin {

    private static ?Plugin $instance = null;

    private FakturyOnlineClient $client;
    private SecureDownload      $download;
    private OrderHandler        $orders;
    private SettingsPage        $settings;

    private function __construct() {}

    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function init(): void {
        $this->client   = new FakturyOnlineClient();
        $this->download = new SecureDownload( $this->client );
        $this->orders   = new OrderHandler( $this->client, $this->download, new \RebizInvoiceBridge\EInvoice\EInvoiceService( $this->client ) );
        $this->settings = new SettingsPage();

        $this->orders->init();
        $this->settings->init();
        $this->download->init();

        /**
         * Fires once the core services exist. Add-ons register here.
         *
         * @param Plugin $plugin
         */
        do_action( 'rebiz_ib_core_loaded', $this );
    }

    public function client(): FakturyOnlineClient { return $this->client; }
    public function download(): SecureDownload    { return $this->download; }
    public function orders(): OrderHandler        { return $this->orders; }
    public function settings(): SettingsPage      { return $this->settings; }
    public function einvoice(): \RebizInvoiceBridge\EInvoice\EInvoiceService { return $this->orders->einvoice(); }

    public static function on_activate(): void {
        // Nothing to schedule — the core has no cron and no remote calls.
        if ( ! Migration::legacy_active() ) {
            Migration::maybe_run();
        }
    }

    public static function on_deactivate(): void {
    }

}
