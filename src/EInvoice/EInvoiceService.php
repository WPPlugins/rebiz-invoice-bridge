<?php

namespace RebizInvoiceBridge\EInvoice;

use RebizInvoiceBridge\Api\FakturyOnlineClient;
use RebizInvoiceBridge\Api\InvoicePayloadBuilder;
use RebizInvoiceBridge\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * E-faktúra (Peppol) via the Faktúry online API.
 *
 * Documents created through /api/nf are NOT sent to Peppol automatically —
 * each one must be sent with /api/peppol-send (manual in the Free core,
 * automatic in the PRO add-on). State is polled with /api/peppol-status
 * (there is no webhook).
 *
 * State is stored on the document owner: the order (invoice) or the refund
 * (credit note). Meta:
 *   _rebiz_ib_einv_status    local/remote state (see STATES)
 *   _rebiz_ib_einv_message   last human-readable message (sanitized)
 *   _rebiz_ib_einv_warnings  array of warning codes from the last send/validate
 *   _rebiz_ib_einv_updated   timestamp of the last API answer
 */
class EInvoiceService {

    const META_STATUS   = '_rebiz_ib_einv_status';
    const META_MESSAGE  = '_rebiz_ib_einv_message';
    const META_WARNINGS = '_rebiz_ib_einv_warnings';
    const META_UPDATED  = '_rebiz_ib_einv_updated';

    /** Remote states that end polling. */
    const FINAL_STATES = [ 'accepted', 'rejected', 'not_valid', 'failed' ];

    /** States in which the document is already on its way — never resend (API answers 1615). */
    const IN_FLIGHT = [ 'queued', 'sent', 'accepted' ];

    /**
     * API status numbers worth retrying later (outage, rate limit,
     * unexpected error, Peppol register temporarily down).
     */
    const TRANSIENT_STATUS = [ 1620, 1621, 1623, 1712 ];

    private FakturyOnlineClient $client;

    public function __construct( FakturyOnlineClient $client ) {
        $this->client = $client;
    }

    // -------------------------------------------------------------------------
    // Eligibility
    // -------------------------------------------------------------------------

    /**
     * Domestic B2B order (Slovak buyer with DIČ or IČ DPH) — the case that
     * requires an e-invoice from 1.1.2027. B2C orders keep the PDF invoice.
     */
    public static function is_domestic_b2b( array $buyer ): bool {
        $country = strtoupper( (string) ( $buyer['country'] ?? '' ) );
        $has_tax = trim( (string) ( $buyer['dic'] ?? '' ) ) !== '' || trim( (string) ( $buyer['icdph'] ?? '' ) ) !== '';
        return ( $country === 'SK' || $country === '' ) && $has_tax;
    }

    public function order_is_eligible( \WC_Order $order ): bool {
        $buyer = ( new InvoicePayloadBuilder( SettingsRepository::get() ) )->buyer_identifiers( $order );
        return (bool) apply_filters( 'rebiz_ib_einvoice_eligible', self::is_domestic_b2b( $buyer ), $order, $buyer );
    }

    // -------------------------------------------------------------------------
    // Actions
    // -------------------------------------------------------------------------

    /**
     * Send (or only validate) a document and store the outcome on $target.
     *
     * @param \WC_Order|\WC_Order_Refund $target  meta owner
     * @return array{ok:bool, transient:bool, status:string, message:string, warnings:array}
     */
    public function send( $target, string $code, bool $validate_only = false, bool $ignore_warnings = false ): array {
        if ( $code === '' ) {
            return $this->fail( $target, 'Doklad zatiaľ nie je vytvorený vo Faktúrach online.', false );
        }
        $current = (string) $target->get_meta( self::META_STATUS, true );
        if ( ! $validate_only && in_array( $current, self::IN_FLIGHT, true ) ) {
            return [ 'ok' => true, 'transient' => false, 'status' => $current, 'message' => 'E-faktúra už bola odoslaná.', 'warnings' => [] ];
        }
        if ( ! $this->configure() ) {
            return $this->fail( $target, 'Chýba API e-mail alebo API kľúč v nastaveniach.', false );
        }

        // Test mode (apitest): test documents are deleted by Faktúry online
        // after a few minutes — they must never reach the real Peppol
        // network. Only validate.
        $test_mode = SettingsRepository::get( 'apitest' ) === 'yes';
        if ( $test_mode && ! $validate_only ) {
            $validate_only = true;
        }

        $r = $this->client->peppol_send( $code, $validate_only, $ignore_warnings );
        if ( is_wp_error( $r ) ) {
            $permanent = \RebizInvoiceBridge\Api\ErrorClassifier::is_permanent( $r );
            return $this->fail( $target, 'Spojenie s Faktúrami online zlyhalo: ' . $r->get_error_message(), ! $permanent );
        }

        if ( $r['ok'] ) {
            if ( $validate_only ) {
                $msg = $test_mode
                    ? 'Testovací režim: e-faktúra bola len skontrolovaná, neodoslala sa (testovacie doklady sa do siete Peppol neposielajú). Kontrola bez chýb.'
                    : 'Kontrola prebehla bez chýb — e-faktúru možno odoslať.';
                $this->store( $target, $current !== '' ? $current : 'not_sent', $msg, $r['warnings'] );
                return [ 'ok' => true, 'transient' => false, 'status' => 'validated', 'message' => $msg . $this->warnings_suffix( $r['warnings'] ), 'warnings' => $r['warnings'] ];
            }
            $status = $r['peppol_status'] !== '' ? $r['peppol_status'] : 'queued';
            $msg    = 'E-faktúra zaradená na odoslanie.';
            if ( $r['receiver_registered'] === false ) {
                $msg .= ' Odberateľ zatiaľ nie je registrovaný v sieti Peppol — doklad sa podľa Faktúr online aj tak odošle/nahlási.';
            }
            if ( $r['test_mode'] ) {
                $msg .= ' (Testovací poštár — doklad nejde do ostrej siete.)';
            }
            $this->store( $target, $status, $msg, $r['warnings'] );
            return [ 'ok' => true, 'transient' => false, 'status' => $status, 'message' => $msg, 'warnings' => $r['warnings'] ];
        }

        // 1622 — warnings block sending unless ignore_warnings=1
        if ( $r['status'] === 1622 || $r['error_code'] === 'warnings' ) {
            $msg = 'E-faktúra nebola odoslaná — doklad má upozornenia: ' . implode( '; ', array_map( [ self::class, 'warning_text' ], $r['warnings'] ) )
                . '. Opravte údaje (nová faktúra) alebo odošlite aj s upozorneniami.';
            $this->store( $target, 'warnings', $msg, $r['warnings'] );
            return [ 'ok' => false, 'transient' => false, 'status' => 'warnings', 'message' => $msg, 'warnings' => $r['warnings'] ];
        }

        // 1615 — already sent (e.g. from the Faktúry online app)
        if ( $r['status'] === 1615 || $r['error_code'] === 'resend_blocked' ) {
            $this->refresh_status( $target, $code );
            return [ 'ok' => true, 'transient' => false, 'status' => (string) $target->get_meta( self::META_STATUS, true ), 'message' => 'E-faktúra už bola odoslaná skôr.', 'warnings' => [] ];
        }

        $transient = in_array( $r['status'], self::TRANSIENT_STATUS, true ) || $r['error_code'] === 'too_many_requests';
        $text      = self::error_text( $r['error_code'], $r['status'], $r['message'] );
        if ( $r['errors'] ) {
            $text .= ' (' . implode( '; ', array_slice( $r['errors'], 0, 5 ) ) . ')';
        }
        return $this->fail( $target, $text, $transient );
    }

    /**
     * Poll /api/peppol-status and store it.
     *
     * @return array{ok:bool, transient:bool, status:string, final:bool, message:string}
     */
    public function refresh_status( $target, string $code ): array {
        if ( $code === '' || ! $this->configure() ) {
            return [ 'ok' => false, 'transient' => false, 'status' => '', 'final' => true, 'message' => 'Chýba kód dokladu alebo API údaje.' ];
        }
        $r = $this->client->peppol_status( $code );
        if ( is_wp_error( $r ) ) {
            return [ 'ok' => false, 'transient' => true, 'status' => '', 'final' => false, 'message' => $r->get_error_message() ];
        }
        if ( ! $r['ok'] ) {
            $transient = in_array( $r['status'], self::TRANSIENT_STATUS, true );
            return [ 'ok' => false, 'transient' => $transient, 'status' => '', 'final' => ! $transient, 'message' => self::error_text( $r['error_code'], $r['status'], $r['message'] ) ];
        }

        $status = $r['peppol_status'] !== '' ? $r['peppol_status'] : 'not_sent';
        $msg    = self::status_text( $status );
        if ( $r['peppol_error'] !== '' ) {
            $msg .= ' — ' . $r['peppol_error'];
        }
        if ( in_array( $r['error_code'], [ 'receiver_unregistered', 'reported_not_delivered' ], true ) ) {
            $msg .= ' Údaje už boli nahlásené Finančnej správe — doklad znova neposielajte.';
        }
        $this->store( $target, $status, $msg, (array) $target->get_meta( self::META_WARNINGS, true ) );

        return [ 'ok' => true, 'transient' => false, 'status' => $status, 'final' => in_array( $status, self::FINAL_STATES, true ), 'message' => $msg ];
    }

    // -------------------------------------------------------------------------
    // Texts (Slovak, from the Faktúry online e-faktúra manual)
    // -------------------------------------------------------------------------

    public static function status_text( string $status ): string {
        $map = [
            ''          => 'E-faktúra nebola odoslaná.',
            'not_sent'  => 'E-faktúra nebola odoslaná.',
            'queued'    => 'Čaká vo fronte na odoslanie.',
            'sent'      => 'Odoslaná — digitálny poštár ju prevzal.',
            'accepted'  => 'Doručená odberateľovi (prijatá v sieti Peppol).',
            'rejected'  => 'Odmietnutá poštárom alebo sieťou.',
            'not_valid' => 'Neprešla validáciou v sieti — opravte údaje a vystavte opravný doklad.',
            'failed'    => 'Odoslanie zlyhalo.',
            'warnings'  => 'Neodoslaná — doklad má upozornenia.',
            'error'     => 'Odoslanie sa nepodarilo.',
            'retry'     => 'Odoslanie sa zopakuje.',
        ];
        return $map[ $status ] ?? $status;
    }

    public static function warning_text( string $code ): string {
        $map = [
            'missing_supplier_street'       => 'chýba ulica dodávateľa',
            'missing_supplier_city'         => 'chýba mesto dodávateľa',
            'missing_supplier_zip'          => 'chýba PSČ dodávateľa',
            'missing_buyer_street'          => 'chýba ulica odberateľa',
            'missing_buyer_city'            => 'chýba mesto odberateľa',
            'missing_buyer_zip'             => 'chýba PSČ odberateľa',
            'missing_delivery_date'         => 'chýba dátum dodania',
            'issue_date_not_today'          => 'dátum vystavenia nie je dnešný',
            'buyer_tax_id_not_found'        => 'DIČ odberateľa sa nenašlo v registri',
            'buyer_tax_id_other_company'    => 'DIČ patrí inej firme',
            'buyer_vat_id_not_registered'   => 'IČ DPH odberateľa nie je registrované',
            'buyer_vat_id_other_company'    => 'IČ DPH patrí inej firme',
            'buyer_vat_id_tax_id_mismatch'  => 'IČ DPH nesedí s DIČ',
            'buyer_vat_id_missing'          => 'chýba IČ DPH odberateľa',
        ];
        return $map[ $code ] ?? $code;
    }

    public static function error_text( string $error_code, int $status, string $api_message = '' ): string {
        $map = [
            'fa_not_found'                => 'Doklad sa vo Faktúrach online nenašiel.',
            'unsupported_type'            => 'Tento typ dokladu (napr. zálohová faktúra) sa ako e-faktúra neposiela.',
            'vat_mismatch_platca_bez_icdph' => 'Údaje dodávateľa o DPH nesedia (platca DPH bez IČ DPH).',
            'rovnake_icdph'               => 'Dodávateľ a odberateľ majú rovnaké IČ DPH.',
            'missing_dic'                 => 'Chýba DIČ.',
            'invalid_sk_dic'              => 'Neplatné slovenské DIČ.',
            'no_postar'                   => 'Vo Faktúrach online nie je aktivovaná služba E-faktúra (alebo poštár nie je aktívny). Dokončite aktiváciu v konte Faktúr online a výber poskytovateľa na portáli Finančnej správy.',
            'no_permission'               => 'API účet nemá oprávnenie odosielať e-faktúry za túto firmu.',
            'resend_blocked'              => 'E-faktúra už bola odoslaná.',
            'no_credit'                   => 'Vo Faktúrach online nie je aktívny balík ani kredit na e-faktúry.',
            'no_credit_delegate'          => 'Delegovaný účet nemá kredit na e-faktúry.',
            'err_country_buyer'           => 'Krajina odberateľa nebola rozpoznaná.',
            'rezim_k_bez_icdph'           => 'Režim dodania tovaru do EÚ vyžaduje IČ DPH odberateľa.',
            'rezim_k_bez_datumu'          => 'Režim dodania do EÚ vyžaduje dátum dodania.',
            'validation_failed'           => 'E-faktúra neprešla validáciou.',
            'receiver_unregistered'       => 'Odberateľ nie je v sieti Peppol — údaje boli nahlásené Finančnej správe, doklad znova neposielajte.',
            'reported_not_delivered'      => 'Doklad nebol doručený a bol nahlásený Finančnej správe — znova neposielajte.',
            'too_many_requests'           => 'Príliš veľa požiadaviek (limit 60/min) — skúsi sa neskôr.',
        ];
        $by_status = [
            1614 => $map['no_postar'],
            1616 => $map['no_credit'],
            1618 => 'Zvolený režim DPH nie je pre e-faktúru prípustný.',
            1619 => $map['validation_failed'],
            1620 => 'Neočakávaná chyba Faktúr online — skúsi sa neskôr.',
            1621 => $map['too_many_requests'],
            1623 => 'Register účastníkov Peppol je dočasne nedostupný — skúsi sa o pár minút.',
        ];
        $text = $map[ $error_code ] ?? ( $by_status[ $status ] ?? '' );
        if ( $text === '' ) {
            $text = 'E-faktúra: chyba API ' . $status . ( $api_message !== '' ? ' — ' . $api_message : '' );
        }
        return $text;
    }

    // -------------------------------------------------------------------------

    private function configure(): bool {
        $s = SettingsRepository::get();
        if ( empty( $s['api_key'] ) || empty( $s['api_email'] ) ) {
            return false;
        }
        $this->client->configure( $s['api_key'], $s['api_email'], $s['apitest'] === 'yes' );
        return true;
    }

    private function store( $target, string $status, string $message, array $warnings ): void {
        $target->update_meta_data( self::META_STATUS, sanitize_key( $status ) );
        $target->update_meta_data( self::META_MESSAGE, sanitize_text_field( function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 500 ) : substr( $message, 0, 500 ) ) );
        $target->update_meta_data( self::META_WARNINGS, array_values( array_map( 'sanitize_key', $warnings ) ) );
        $target->update_meta_data( self::META_UPDATED, time() );
        $target->save();
    }

    private function fail( $target, string $message, bool $transient ): array {
        $this->store( $target, $transient ? 'retry' : 'error', $message, [] );
        return [ 'ok' => false, 'transient' => $transient, 'status' => $transient ? 'retry' : 'error', 'message' => $message, 'warnings' => [] ];
    }

    private function warnings_suffix( array $warnings ): string {
        return $warnings ? ' Upozornenia: ' . implode( '; ', array_map( [ self::class, 'warning_text' ], $warnings ) ) . '.' : '';
    }
}
