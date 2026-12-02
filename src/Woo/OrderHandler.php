<?php

namespace RebizInvoiceBridge\Woo;

use RebizInvoiceBridge\Api\ErrorClassifier;
use RebizInvoiceBridge\Api\FakturyOnlineClient;
use RebizInvoiceBridge\Api\InvoicePayloadBuilder;
use RebizInvoiceBridge\Download\SecureDownload;
use RebizInvoiceBridge\EInvoice\EInvoiceService;
use RebizInvoiceBridge\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Free core: issues invoices via the Faktúry online API from the order
 * detail (manual button: create / resync / issue new). No quota, no
 * license. Automatic triggers, the background queue, credit notes and the
 * e-mail link live in the optional PRO add-on, which calls
 * create_invoice_for_order() and hooks into `rebiz_ib_order_box`.
 *
 * Meta keys stored on the order:
 *   _rebiz_ib_invoice_code          — internal code from Faktury Online API
 *   _rebiz_ib_invoice_number        — human-readable invoice number
 *   _rebiz_ib_invoice_download_key  — one-time secure download token
 *   _rebiz_ib_invoice_last_error    — last error message (cleared on success)
 *   _rebiz_ib_invoice_status        — pending | created | failed
 *   _rebiz_ib_invoice_attempts      — number of failed processing runs
 *   _rebiz_ib_invoice_lock          — timestamp lock against concurrent workers
 */
class OrderHandler {

    const META_CODE         = '_rebiz_ib_invoice_code';
    const META_NUMBER       = '_rebiz_ib_invoice_number';
    const META_DOWNLOAD_KEY = '_rebiz_ib_invoice_download_key';
    const META_LAST_ERROR   = '_rebiz_ib_invoice_last_error';
    const META_STATUS       = '_rebiz_ib_invoice_status';
    const META_ATTEMPTS     = '_rebiz_ib_invoice_attempts';
    const META_LOCK         = '_rebiz_ib_invoice_lock';

    /** Order meta: numbers of invoices superseded by a forced re-issue. */
    const META_SUPERSEDED  = '_rebiz_ib_invoice_superseded';

    private FakturyOnlineClient $client;
    private SecureDownload      $download;
    private EInvoiceService     $einvoice;

    public function __construct( FakturyOnlineClient $client, SecureDownload $download, ?EInvoiceService $einvoice = null ) {
        $this->client   = $client;
        $this->download = $download;
        $this->einvoice = $einvoice ?? new EInvoiceService( $client );
    }

    public function einvoice(): EInvoiceService {
        return $this->einvoice;
    }

    public function init(): void {
        // Admin: order detail panel + metabox with the manual actions
        add_action( 'woocommerce_admin_order_data_after_order_details', [ $this, 'show_in_order_detail' ] );
        add_action( 'add_meta_boxes', [ $this, 'register_metaboxes' ] );

        // AJAX: manual create / resync / issue new
        add_action( 'wp_ajax_rebiz_ib_regenerate_invoice', [ $this, 'ajax_regenerate' ] );
    }

    // -------------------------------------------------------------------------
    // Core invoice creation
    // -------------------------------------------------------------------------

    /**
     * Create the invoice NOW (synchronous API call).
     * Used by the manual (re)create button and by add-ons (PRO queue).
     * Returns a result array:
     *   ok        — invoice exists afterwards
     *   permanent — true when retrying cannot fix it (disabled, missing
     *               config, API validation error 3–28)
     *   message   — admin-readable reason (credentials stripped)
     *
     * $check_existing — when true, first ask Faktúry online whether the
     * invoice already exists (a previous call may have timed out after the
     * document was created). An existing invoice is adopted instead of
     * creating a duplicate; a failed lookup is a retryable failure.
     *
     * $force_new — "Vystaviť novú faktúru": the order's CURRENT invoice is
     * superseded. The duplicate lookup still runs (a timed-out duplicate
     * may exist) but the stored invoice is excluded from adoption; a new
     * invoice is then created and the superseded number is appended to
     * _rebiz_ib_invoice_superseded.
     */
    public function create_invoice_for_order( \WC_Order $order, bool $check_existing = true, bool $force_new = false ): array {
        $s = SettingsRepository::get();

        if ( $s['enabled'] !== 'yes' ) {
            return [ 'ok' => false, 'permanent' => true, 'message' => 'Plugin je vypnutý.' ];
        }

        // Capture BEFORE any write — needed for adoption exclusion and the
        // superseded-numbers audit trail.
        $existing_code   = (string) $order->get_meta( self::META_CODE,   true );
        $existing_number = (string) $order->get_meta( self::META_NUMBER, true );

        if ( $existing_code !== '' && ! $force_new ) {
            return [ 'ok' => true, 'permanent' => false, 'message' => '' ]; // already created — idempotent
        }

        if ( empty( $s['api_email'] ) || empty( $s['api_key'] ) || empty( $s['supplier_id'] ) ) {
            $msg = 'Chýba API email, API kľúč alebo d_id dodávateľa.';
            $this->record_error( $order, $msg );
            return [ 'ok' => false, 'permanent' => true, 'message' => $msg ];
        }

        $this->client->configure( $s['api_key'], $s['api_email'], $s['apitest'] === 'yes' );

        // Duplicate protection: the previous attempt may have timed out
        // AFTER the invoice was created on the server. Look it up first.
        if ( $check_existing ) {
            // A forced re-issue must not re-adopt the invoice it replaces —
            // any OTHER matching row (a timed-out duplicate) is adopted.
            $exclude = $force_new ? array_filter( [ $existing_code, $existing_number ] ) : [];
            $adopted = $this->adopt_existing_invoice( $order, $exclude );
            if ( $adopted === true ) {
                $this->fire_created( $order, true );
                return [ 'ok' => true, 'permanent' => false, 'message' => '' ];
            }
            if ( is_wp_error( $adopted ) ) {
                // Lookup itself failed — creating now could make a second
                // invoice, so this is a failure, not a create. Transient
                // errors retry; auth/request errors are permanent.
                $permanent = ErrorClassifier::is_permanent( $adopted );
                $msg = 'Overenie existujúcej faktúry zlyhalo: ' . $adopted->get_error_message()
                    . ( $permanent ? ' Skontrolujte API email a API kľúč v nastaveniach.' : '' );
                $this->record_error( $order, $msg );
                return [ 'ok' => false, 'permanent' => $permanent, 'message' => $msg ];
            }
        }

        $builder = new InvoicePayloadBuilder( $s );
        $payload = $builder->build( $order );
        $result  = $this->client->create_invoice( $payload );

        if ( is_wp_error( $result ) ) {
            // Transport timeout / non-JSON → transient (retry with backoff);
            // *_auth and *_request codes → permanent (bad credentials or a
            // malformed request fail every time).
            $permanent = ErrorClassifier::is_permanent( $result );
            $msg = $result->get_error_message();
            if ( $permanent ) {
                $msg .= ' Skontrolujte API email a API kľúč v nastaveniach.';
            }
            $this->record_error( $order, $msg );
            return [ 'ok' => false, 'permanent' => $permanent, 'message' => $msg ];
        }

        if ( empty( $result['status'] ) || (int) $result['status'] !== 1 ) {
            // Store only a short message + API error code — never the raw
            // response or the request URL (the API key travels in it).
            $err_code = isset( $result['error'] ) ? (int) $result['error'] : 0;
            $msg      = $err_code ? 'API error ' . $err_code : 'API chyba';
            if ( ! empty( $result['message'] ) && is_string( $result['message'] ) ) {
                $msg .= ': ' . $result['message'];
            }
            $this->record_error( $order, $msg );
            return [ 'ok' => false, 'permanent' => ErrorClassifier::is_permanent( $err_code ), 'message' => $msg ];
        }

        $code   = sanitize_text_field( $result['code']   ?? '' );
        $number = sanitize_text_field( $result['number'] ?? '' );

        if ( $force_new && $existing_number !== '' ) {
            // Audit trail: the superseded invoice number stays on the order.
            $superseded   = $order->get_meta( self::META_SUPERSEDED, true );
            $superseded   = is_array( $superseded ) ? $superseded : [];
            $superseded[] = $existing_number;
            $order->update_meta_data( self::META_SUPERSEDED, $superseded );
            // Fresh download token — the old link belongs to the old invoice.
            $order->delete_meta_data( self::META_DOWNLOAD_KEY );
        }

        $order->update_meta_data( self::META_CODE,   $code );
        $order->update_meta_data( self::META_NUMBER, $number );
        $order->update_meta_data( self::META_STATUS, 'created' );
        $order->delete_meta_data( self::META_LAST_ERROR );

        if ( ! $order->get_meta( self::META_DOWNLOAD_KEY, true ) ) {
            $order->update_meta_data( self::META_DOWNLOAD_KEY, wp_generate_password( 32, false, false ) );
        }

        $order->save();

        if ( $force_new && $existing_number !== '' ) {
            $order->add_order_note( 'Rebiz Invoice Bridge: vystavená NOVÁ faktúra ' . ( $number ?: $code ) . ' — pôvodná ' . $existing_number . ' zostáva na Faktúry online (storno riešte dobropisom).' );
        } else {
            $order->add_order_note( 'Rebiz Invoice Bridge: vytvorená faktúra ' . ( $number ?: $code ) . '.' );
        }
        if ( $force_new ) {
            // New document → its e-invoice state starts from scratch.
            foreach ( [ EInvoiceService::META_STATUS, EInvoiceService::META_MESSAGE, EInvoiceService::META_WARNINGS, EInvoiceService::META_UPDATED ] as $k ) {
                $order->delete_meta_data( $k );
            }
            $order->save();
        }
        $this->fire_created( $order, false );
        return [ 'ok' => true, 'permanent' => false, 'message' => '' ];
    }

    /**
     * "Znovu načítať údaje faktúry" — re-sync order meta from Faktúry
     * Online: runs the duplicate lookup and adopts the found document's
     * code/number. NEVER creates an invoice.
     */
    public function resync_invoice( \WC_Order $order ): array {
        $s = SettingsRepository::get();

        if ( $s['enabled'] !== 'yes' ) {
            return [ 'ok' => false, 'permanent' => true, 'message' => 'Plugin je vypnutý.' ];
        }
        if ( empty( $s['api_email'] ) || empty( $s['api_key'] ) || empty( $s['supplier_id'] ) ) {
            return [ 'ok' => false, 'permanent' => true, 'message' => 'Chýba API email, API kľúč alebo d_id dodávateľa.' ];
        }

        $this->client->configure( $s['api_key'], $s['api_email'], $s['apitest'] === 'yes' );

        // Never re-adopt an invoice that was superseded by "issue new".
        $superseded = $order->get_meta( self::META_SUPERSEDED, true );
        $exclude    = is_array( $superseded ) ? array_values( array_filter( array_map( 'strval', $superseded ) ) ) : [];

        $adopted = $this->adopt_existing_invoice( $order, $exclude );
        if ( $adopted === true ) {
            return [ 'ok' => true, 'permanent' => false, 'message' => '' ];
        }
        if ( is_wp_error( $adopted ) ) {
            $permanent = ErrorClassifier::is_permanent( $adopted );
            $msg = 'Overenie existujúcej faktúry zlyhalo: ' . $adopted->get_error_message()
                . ( $permanent ? ' Skontrolujte API email a API kľúč v nastaveniach.' : '' );
            $this->record_error( $order, $msg );
            return [ 'ok' => false, 'permanent' => $permanent, 'message' => $msg ];
        }
        return [ 'ok' => false, 'permanent' => false, 'message' => 'Na Faktúry online sa pre túto objednávku žiadna faktúra nenašla.' ];
    }

    /**
     * Ask Faktúry online whether an invoice for this order already exists
     * (narrow from/to window around the order date) and, if so, adopt it:
     * store code/number, mark created, and skip the create call entirely.
     *
     * @return true|\WP_Error|null  true = adopted, null = not found,
     *                              WP_Error = lookup failed (retryable).
     */
    private function adopt_existing_invoice( \WC_Order $order, array $exclude = [] ) {
        $created = method_exists( $order, 'get_date_created' ) ? $order->get_date_created() : null;
        $base    = $created instanceof \WC_DateTime ? $created->getTimestamp() : time();
        $from    = gmdate( 'Y-m-d', $base - 2 * DAY_IN_SECONDS );
        $to      = gmdate( 'Y-m-d', max( $base, time() ) + DAY_IN_SECONDS );

        $row = $this->client->find_invoice_by_reference(
            (string) $order->get_order_number(),
            $from,
            $to,
            substr( 'rebiz-ib-' . $order->get_id(), 0, 50 ),
            $exclude
        );

        if ( is_wp_error( $row ) ) {
            return $row; // retryable — do NOT create a possible duplicate
        }
        if ( ! is_array( $row ) ) {
            return null;  // nothing found → safe to create
        }

        $code   = sanitize_text_field( (string) ( $row['code'] ?? '' ) );
        $number = sanitize_text_field( (string) ( $row['number'] ?? $row['invoice_num'] ?? '' ) );

        $order->update_meta_data( self::META_CODE,   $code );
        $order->update_meta_data( self::META_NUMBER, $number );
        $order->update_meta_data( self::META_STATUS, 'created' );
        $order->delete_meta_data( self::META_LAST_ERROR );
        if ( ! $order->get_meta( self::META_DOWNLOAD_KEY, true ) ) {
            $order->update_meta_data( self::META_DOWNLOAD_KEY, wp_generate_password( 32, false, false ) );
        }
        $order->save();
        $order->add_order_note( 'Rebiz Invoice Bridge: nájdená existujúca faktúra ' . ( $number ?: $code ) . ' — priradená, nová sa nevytvára.' );

        return true;
    }

    // -------------------------------------------------------------------------
    // Admin UI
    // -------------------------------------------------------------------------

    public function register_metaboxes(): void {
        add_meta_box( 'rebiz_ib_invoice', 'Rebiz Invoice Bridge', [ $this, 'render_metabox_post' ], 'shop_order', 'side' );
        add_meta_box( 'rebiz_ib_invoice', 'Rebiz Invoice Bridge', [ $this, 'render_metabox_hpos' ], 'woocommerce_page_wc-orders', 'side' );
    }

    public function render_metabox_post( \WP_Post $post ): void {
        $this->render_order_box( (int) $post->ID );
    }

    public function render_metabox_hpos( $order ): void {
        if ( $order instanceof \WC_Order ) {
            $this->render_order_box( $order->get_id() );
        }
    }

    private function render_order_box( int $order_id ): void {
        $order  = wc_get_order( $order_id );
        $number = $order ? $order->get_meta( self::META_NUMBER, true ) : '';
        $code   = $order ? $order->get_meta( self::META_CODE,   true ) : '';
        $error  = $order ? $order->get_meta( self::META_LAST_ERROR, true ) : '';

        if ( $order && $code ) {
            $url = $this->download->get_secure_url( $order );
            echo '<p><a class="button" target="_blank" href="' . esc_url( $url ) . '">Stiahnuť PDF</a></p>';
        }

        if ( ! $code ) {
            // No invoice yet — plain create (duplicate lookup still runs).
            echo '<p>'
                . '<button type="button" class="button rebiz-ib-regenerate" data-order="' . esc_attr( $order_id ) . '" data-mode="create" data-nonce="' . esc_attr( wp_create_nonce( 'rebiz_ib_regen_' . $order_id ) ) . '">'
                . 'Vytvoriť faktúru'
                . '</button>'
                . '</p>';
        } else {
            // Invoice exists — two clearly different actions.
            echo '<p>'
                . '<button type="button" class="button rebiz-ib-regenerate" data-order="' . esc_attr( $order_id ) . '" data-mode="resync" data-nonce="' . esc_attr( wp_create_nonce( 'rebiz_ib_regen_' . $order_id ) ) . '">'
                . 'Znovu načítať údaje faktúry'
                . '</button>'
                . '</p>'
                . '<p>'
                . '<button type="button" class="button rebiz-ib-regenerate" data-order="' . esc_attr( $order_id ) . '" data-mode="new" data-nonce="' . esc_attr( wp_create_nonce( 'rebiz_ib_regen_' . $order_id ) ) . '">'
                . 'Vystaviť novú faktúru (storno pôvodnej)'
                . '</button>'
                . '</p>';

            $superseded = $order ? $order->get_meta( self::META_SUPERSEDED, true ) : [];
            if ( is_array( $superseded ) && $superseded ) {
                echo '<p style="color:#555;font-size:11px">Stornované faktúry: '
                    . esc_html( implode( ', ', array_map( 'strval', $superseded ) ) )
                    . '</p>';
            }
        }

        if ( $error ) {
            echo '<p style="color:#b32d2e"><strong>Chyba:</strong> ' . esc_html( $error ) . '</p>';
        }

        if ( $order && $code ) {
            $this->render_einvoice_box( $order, $order_id );
        }

        if ( $order ) {
            /**
             * Add-ons append their order-box UI here (e.g. PRO queue state).
             *
             * @param \WC_Order $order
             */
            do_action( 'rebiz_ib_order_box', $order );
            if ( ! defined( 'REBIZ_IB_PRO_VERSION' ) ) {
                echo '<p style="font-size:11px;color:#8c8f94;margin-top:10px">🔒 Automatické vystavenie a e-mail s faktúrou zákazníkovi — <a href="'
                    . esc_url( admin_url( 'admin.php?page=rebiz-ib-settings&tab=pro' ) ) . '">PRO doplnok</a></p>';
            }
        }

        $this->enqueue_metabox_script();
    }

    public function show_in_order_detail( \WC_Order $order ): void {
        $number = $order->get_meta( self::META_NUMBER, true );
        $code   = $order->get_meta( self::META_CODE,   true );
        if ( $code ) {
            $url = $this->download->get_secure_url( $order );
            echo '<p class="form-field form-field-wide"><strong>Rebiz Invoice Bridge:</strong> '
                . '<a target="_blank" href="' . esc_url( $url ) . '">Stiahnuť faktúru'
                . ( $number ? ' ' . esc_html( $number ) : '' )
                . '</a></p>';
        }
    }

    // -------------------------------------------------------------------------
    // AJAX: manual regeneration
    // -------------------------------------------------------------------------

    public function ajax_regenerate(): void {
        $order_id = absint( $_POST['order_id'] ?? 0 );
        check_ajax_referer( 'rebiz_ib_regen_' . $order_id, 'nonce' );

        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( 'Nedostatočné oprávnenia.' );
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( 'Objednávka neexistuje.' );
        }

        // resync = adopt/refresh meta from Faktúry online, NEVER creates.
        // new    = force-issue a new invoice (supersedes the stored one).
        // create = plain create for orders without an invoice.
        $mode = sanitize_key( (string) ( $_POST['mode'] ?? 'create' ) );
        if ( ! in_array( $mode, [ 'create', 'resync', 'new', 'einv_validate', 'einv_send', 'einv_send_force', 'einv_status' ], true ) ) {
            wp_send_json_error( 'Neplatný režim.' );
        }

        if ( strpos( $mode, 'einv_' ) === 0 ) {
            $code = (string) $order->get_meta( self::META_CODE, true );
            if ( $mode === 'einv_status' ) {
                $r = $this->einvoice->refresh_status( $order, $code );
            } else {
                $r = $this->einvoice->send( $order, $code, $mode === 'einv_validate', $mode === 'einv_send_force' );
                if ( $mode !== 'einv_validate' && $r['ok'] ) {
                    $order->add_order_note( 'Rebiz Invoice Bridge: e-faktúra ' . ( (string) $order->get_meta( self::META_NUMBER, true ) ) . ' — ' . $r['message'] );
                }
            }
            if ( $r['ok'] ) {
                wp_send_json_success( $r['message'] !== '' ? $r['message'] : EInvoiceService::status_text( $r['status'] ) );
            }
            wp_send_json_error( $r['message'] );
        }

        if ( $mode === 'resync' ) {
            // Meta intentionally untouched — a failed resync keeps the
            // currently stored invoice reference.
            $result = $this->resync_invoice( $order );
        } else {
            if ( $mode === 'create' ) {
                // Clear stale state so a plain re-create is possible.
                // ('new' MUST keep meta — the stored invoice is the
                // exclusion for adoption and goes to _rebiz_ib_invoice_superseded.)
                $order->delete_meta_data( self::META_CODE );
                $order->delete_meta_data( self::META_NUMBER );
                $order->delete_meta_data( self::META_DOWNLOAD_KEY );
            }
            $order->delete_meta_data( self::META_STATUS );
            $order->delete_meta_data( self::META_ATTEMPTS );
            $order->delete_meta_data( self::META_LOCK );
            $order->save();

            // Manual (re)create is synchronous. Always check for an
            // existing invoice first (duplicate protection).
            $result = $this->create_invoice_for_order( $order, true, $mode === 'new' );
        }

        // Re-fetch to get updated meta
        $order  = wc_get_order( $order_id );
        $number = $order ? $order->get_meta( self::META_NUMBER, true ) : '';

        if ( ! empty( $result['ok'] ) ) {
            if ( $mode === 'resync' ) {
                wp_send_json_success( 'Údaje faktúry boli znovu načítané: ' . $number );
            }
            if ( $mode === 'new' ) {
                wp_send_json_success( 'Vystavená nová faktúra: ' . $number . ' — pôvodná zostáva na Faktúry online (storno riešte dobropisom).' );
            }
            wp_send_json_success( 'Faktúra bola úspešne vytvorená: ' . $number );
        }

        wp_send_json_error(
            ( $result['message'] ?? '' ) !== ''
                ? $result['message']
                : ( ( $order ? $order->get_meta( self::META_LAST_ERROR, true ) : '' ) ?: 'Neznáma chyba.' )
        );
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Notify add-ons (PRO auto e-invoice) that the order now has an invoice.
     *
     * @param bool $adopted true when an existing invoice was adopted.
     */
    private function fire_created( \WC_Order $order, bool $adopted ): void {
        do_action( 'rebiz_ib_invoice_created', $order, (string) $order->get_meta( self::META_CODE, true ), $adopted );
    }

    /**
     * E-faktúra block (Free core: manual check / send / status refresh).
     */
    private function render_einvoice_box( \WC_Order $order, int $order_id ): void {
        $status   = (string) $order->get_meta( EInvoiceService::META_STATUS, true );
        $message  = (string) $order->get_meta( EInvoiceService::META_MESSAGE, true );
        $eligible = $this->einvoice->order_is_eligible( $order );
        $nonce    = wp_create_nonce( 'rebiz_ib_regen_' . $order_id );
        $btn      = function ( string $mode, string $label ) use ( $order_id, $nonce ): void {
            echo '<button type="button" class="button button-small rebiz-ib-regenerate" style="margin:2px 4px 2px 0" data-order="' . esc_attr( $order_id ) . '" data-mode="' . esc_attr( $mode ) . '" data-nonce="' . esc_attr( $nonce ) . '">' . esc_html( $label ) . '</button>';
        };

        echo '<hr style="margin:10px 0"><p style="margin-bottom:4px"><strong>E-faktúra (Peppol)</strong>';
        echo $eligible
            ? ' <span style="color:#0a6b20;font-size:11px">B2B — od 1. 1. 2027 povinná</span>'
            : ' <span style="color:#646970;font-size:11px">B2C / zahraničie — spravidla netreba</span>';
        echo '</p>';

        $color = in_array( $status, [ 'accepted', 'sent', 'queued' ], true ) ? '#0a6b20' : ( in_array( $status, [ 'warnings', 'retry', '' , 'not_sent' ], true ) ? '#7a4d00' : '#b32d2e' );
        if ( $eligible || ( $status !== '' && $status !== 'not_sent' ) ) {
            echo '<p style="color:' . esc_attr( $color ) . ';margin-top:0">' . esc_html( EInvoiceService::status_text( $status ) ) . '</p>';
        }
        if ( $message !== '' && $message !== EInvoiceService::status_text( $status ) ) {
            echo '<p style="font-size:11px;color:#555">' . esc_html( $message ) . '</p>';
        }

        $sent    = in_array( $status, EInvoiceService::IN_FLIGHT, true ) || in_array( $status, [ 'rejected', 'not_valid', 'failed' ], true );
        $touched = $status !== '' && $status !== 'not_sent';
        $actions = function () use ( $btn, $sent, $status, $touched ): void {
            echo '<p>';
            if ( ! $sent ) {
                $btn( 'einv_validate', 'Skontrolovať' );
                $btn( 'einv_send', 'Odoslať e-faktúru' );
                if ( $status === 'warnings' ) {
                    $btn( 'einv_send_force', 'Odoslať aj s upozorneniami' );
                }
            }
            if ( $touched ) {
                $btn( 'einv_status', 'Obnoviť stav' );
            }
            echo '</p>';
            if ( ! $sent ) {
                echo '<p style="font-size:11px;color:#646970">Vyžaduje aktivovanú službu E-faktúra vo Faktúrach online. Každý doklad sa dá odoslať iba raz.</p>';
            }
        };

        // Consumers / foreign buyers: e-invoice is not sent — the customer gets
        // the PDF. Buttons stay reachable for the rare case that the checkout
        // stores the buyer's tax ID under a meta key the plugin does not know.
        if ( ! $eligible && ! $touched ) {
            echo '<p style="font-size:12px;color:#646970;margin-top:0">E-faktúra sa spotrebiteľom ani zahraničným odberateľom neposiela — zákazník dostane PDF faktúru.</p>';
            echo '<details style="font-size:11px;color:#646970"><summary style="cursor:pointer">Odberateľ je slovenská firma s DIČ / IČ DPH? Zobraziť možnosti e-faktúry</summary>';
            $actions();
            echo '</details>';
            return;
        }

        $actions();
    }

    /**
     * Store a sanitized error on the order (+ order note). Public so add-ons
     * report errors the same way. Credentials and URLs are stripped.
     */
    public function record_error( \WC_Order $order, string $message ): void {
        $s = SettingsRepository::get();

        // Never persist API credentials or full request URLs — the API key
        // travels inside a GET parameter and can leak into error messages.
        $message = (string) preg_replace( '#https?://\S+#', '[url]', $message );
        foreach ( [ $s['api_key'] ?? '', $s['api_email'] ?? '' ] as $secret ) {
            if ( is_string( $secret ) && $secret !== '' ) {
                $message = str_replace( $secret, '***', $message );
            }
        }
        $message = mb_substr( trim( $message ), 0, 300 );

        $order->update_meta_data( self::META_LAST_ERROR, sanitize_textarea_field( $message ) );
        $order->save();
        $order->add_order_note( 'Rebiz Invoice Bridge chyba: ' . $message );
    }

    private function enqueue_metabox_script(): void {
        wp_enqueue_script(
            'rebiz-ib-admin-metabox',
            REBIZ_IB_URL . 'assets/js/admin-metabox.js',
            [],
            REBIZ_IB_VERSION,
            true
        );
    }
}
