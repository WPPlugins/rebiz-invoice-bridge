<?php

namespace RebizInvoiceBridge\Download;

use RebizInvoiceBridge\Api\FakturyOnlineClient;
use RebizInvoiceBridge\Settings\SettingsRepository;
use RebizInvoiceBridge\Woo\OrderHandler;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Handles secure PDF streaming.
 *
 * Flow:
 *   1. Customer clicks the link: ?rebiz_ib_dl=ORDER_ID&rebiz_ib_key=TOKEN
 *   2. Token is verified against order meta.
 *   3. API session is initialised.
 *   4. PDF URL is retrieved.
 *   5. PDF is fetched and streamed directly to the browser.
 *
 * PDF is NEVER stored on the hosting.
 */
class SecureDownload {

    const QUERY_ORDER = 'rebiz_ib_dl';
    const QUERY_KEY   = 'rebiz_ib_key';

    private FakturyOnlineClient $client;

    public function __construct( FakturyOnlineClient $client ) {
        $this->client = $client;
    }

    public function init(): void {
        add_filter( 'query_vars',       [ $this, 'register_query_vars' ] );
        add_action( 'template_redirect', [ $this, 'maybe_stream_pdf' ], 1 );
    }

    public function register_query_vars( array $vars ): array {
        $vars[] = self::QUERY_ORDER;
        $vars[] = self::QUERY_KEY;
        return $vars;
    }

    // -------------------------------------------------------------------------

    /**
     * Get (or create) the secure download URL for an order.
     */
    public function get_secure_url( \WC_Order $order ): string {
        $code = $order->get_meta( OrderHandler::META_CODE, true );
        if ( ! $code ) {
            return '';
        }

        $token = $order->get_meta( OrderHandler::META_DOWNLOAD_KEY, true );
        if ( ! $token ) {
            $token = wp_generate_password( 32, false, false );
            $order->update_meta_data( OrderHandler::META_DOWNLOAD_KEY, $token );
            $order->save();
        }

        return add_query_arg(
            [ self::QUERY_ORDER => $order->get_id(), self::QUERY_KEY => $token ],
            home_url( '/' )
        );
    }

    // -------------------------------------------------------------------------

    /**
     * Max failed download attempts per IP within the window before hard block.
     */
    const RATE_LIMIT_MAX    = 10;
    const RATE_LIMIT_WINDOW = 600; // seconds (10 minutes)

    public function maybe_stream_pdf(): void {
        $order_id_raw = get_query_var( self::QUERY_ORDER, '' );
        $token_raw    = get_query_var( self::QUERY_KEY, '' );

        if ( $order_id_raw === '' || $token_raw === '' ) {
            return;
        }

        $order_id = absint( $order_id_raw );
        $token    = sanitize_text_field( $token_raw );

        // Rate-limit per IP: block after too many failed attempts
        $ip         = $this->get_client_ip();
        $rate_key   = 'rebiz_ib_rl_' . md5( $ip );
        $attempts   = (int) get_transient( $rate_key );

        if ( $attempts >= self::RATE_LIMIT_MAX ) {
            wp_die( 'Príliš veľa neúspešných pokusov. Skúste to neskôr.', 'Rebiz Invoice Bridge', [ 'response' => 429 ] );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            set_transient( $rate_key, $attempts + 1, self::RATE_LIMIT_WINDOW );
            wp_die( 'Objednávka neexistuje.', 'Rebiz Invoice Bridge', [ 'response' => 404 ] );
        }

        $saved = $order->get_meta( OrderHandler::META_DOWNLOAD_KEY, true );
        if ( ! $saved || ! hash_equals( $saved, $token ) ) {
            set_transient( $rate_key, $attempts + 1, self::RATE_LIMIT_WINDOW );
            wp_die( 'Neplatný alebo expirovaný odkaz na faktúru.', 'Rebiz Invoice Bridge', [ 'response' => 403 ] );
        }

        // Successful auth — clear the failure counter
        delete_transient( $rate_key );

        $code   = $order->get_meta( OrderHandler::META_CODE,   true );
        $number = $order->get_meta( OrderHandler::META_NUMBER, true ) ?: $order->get_order_number();

        $s = SettingsRepository::get();
        $this->client->configure( $s['api_key'], $s['api_email'], $s['apitest'] === 'yes' );

        $cookies = $this->client->init_session();
        if ( is_wp_error( $cookies ) ) {
            wp_die( esc_html( $cookies->get_error_message() ), 'Rebiz Invoice Bridge', [ 'response' => 500 ] );
        }

        $pdf_source = $this->client->get_pdf_url( $code, $cookies );
        if ( is_wp_error( $pdf_source ) ) {
            wp_die( esc_html( $pdf_source->get_error_message() ), 'Rebiz Invoice Bridge', [ 'response' => 500 ] );
        }

        $response = wp_remote_get( $pdf_source['url'], [
            'timeout'     => 30,
            'cookies'     => $pdf_source['cookies'],
            'redirection' => 5,
        ] );

        if ( is_wp_error( $response ) ) {
            wp_die( esc_html( $response->get_error_message() ), 'Rebiz Invoice Bridge', [ 'response' => 500 ] );
        }

        // Only a clean HTTP 200 upstream may stream — anything else is an error
        $http_code = (int) wp_remote_retrieve_response_code( $response );
        if ( $http_code !== 200 ) {
            wp_die( esc_html( 'PDF faktúry sa nepodarilo načítať (HTTP ' . $http_code . ').' ), 'Rebiz Invoice Bridge', [ 'response' => 502 ] );
        }

        $body = wp_remote_retrieve_body( $response );
        if ( ! $body || strpos( $body, '%PDF' ) !== 0 ) {
            wp_die( 'PDF faktúry sa nepodarilo načítať.', 'Rebiz Invoice Bridge', [ 'response' => 500 ] );
        }

        nocache_headers();
        header( 'Content-Type: application/pdf' );
        header( 'X-Content-Type-Options: nosniff' );
        header( 'Content-Disposition: inline; filename="faktura-' . sanitize_file_name( $number ) . '.pdf"' );
        header( 'Content-Length: ' . strlen( $body ) );
        // phpcs:ignore WordPress.Security.EscapeOutput
        echo $body;
        exit;
    }

    // -------------------------------------------------------------------------

    /**
     * Client address for the failed-attempt limit. Only REMOTE_ADDR is used:
     * forwarded headers (X-Forwarded-For etc.) come from the client and could
     * be changed to bypass the limit. Behind a reverse proxy all visitors then
     * share one counter, which only makes the limit stricter.
     */
    private function get_client_ip(): string {
        $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
    }
}
