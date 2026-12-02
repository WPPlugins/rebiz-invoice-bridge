<?php

namespace RebizInvoiceBridge\Api;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * HTTP client for the Faktury Online REST API.
 *
 * Docs: https://www.faktury-online.com/faktury-online-api/manual
 *
 * All public methods return an array on success or WP_Error on failure.
 */
class FakturyOnlineClient {

    const BASE_URL = 'https://www.faktury-online.com/api/';

    private string $api_key   = '';
    private string $api_email = '';
    private bool   $test_mode = true;

    public function configure( string $api_key, string $api_email, bool $test_mode ): void {
        $this->api_key   = $api_key;
        $this->api_email = $api_email;
        $this->test_mode = $test_mode;
    }

    /**
     * Create a new invoice (nf endpoint).
     *
     * @param array $payload Full invoice payload (d, o, f, p arrays).
     * @return array|\WP_Error
     */
    public function create_invoice( array $payload ) {
        $payload['key']     = $this->api_key;
        $payload['email']   = $this->api_email;
        $payload['apitest'] = $this->test_mode ? '1' : '0';
        return $this->get( 'nf', $payload );
    }

    /**
     * Init a session and return cookies for subsequent PDF requests.
     *
     * @return array|\WP_Error  Array of WP_HTTP_Cookie objects.
     */
    public function init_session() {
        $url = self::BASE_URL . 'init?data=' . rawurlencode(
            wp_json_encode( [ 'key' => $this->api_key, 'email' => $this->api_email ] )
        );
        $response = wp_remote_get( $url, [ 'timeout' => 30 ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            // Transport/non-JSON — transient, safe to retry.
            return new \WP_Error( 'rebiz_ib_init_failed', 'Inicializácia sedenia zlyhala: ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) );
        }
        if ( empty( $json['status'] ) || (int) $json['status'] !== 1 ) {
            $code = isset( $json['error'] ) ? (int) $json['error'] : 0;
            // Auth/credentials/user errors 102–107 are permanent — retrying
            // with the same key/email always fails.
            $err_code = ( $code >= 102 && $code <= 107 ) ? 'rebiz_ib_init_auth' : 'rebiz_ib_init_failed';
            return new \WP_Error( $err_code, 'Inicializácia sedenia zlyhala' . ( $code ? ' — API error ' . $code : '.' ) );
        }
        return wp_remote_retrieve_cookies( $response );
    }

    /**
     * Look up an already-created invoice by order reference — duplicate
     * protection for retries after a timeout (the API may have created the
     * invoice even though the response never arrived).
     *
     * Endpoint: GET /api/list/created with init session cookies, restricted
     * to a from/to window around the order date. The manual does not state
     * clearly which fields the list returns, so a row matches when ANY of
     * the candidate reference fields equals $ref or $alt_ref:
     *   f_order (WC order number we send) and f_custom (our rebiz-ib-<id> marker)
     *   plus plausible aliases (order, custom, invoice_api_custom, api_custom).
     *
     * Never returns a credit note (dobropis) — credit notes are looked up
     * separately via find_credit_note_by_reference().
     *
     * TODO: confirm the exact field names in a real list/created response
     * on a Faktúry online test account (apitest=1).
     *
     * @param string[] $exclude  Code/number values of documents that must
     *                           NOT be adopted (e.g. a superseded invoice
     *                           when the admin issues a new one).
     * @return array|\WP_Error|null  Invoice row on match, null when not
     *                               found, WP_Error when the lookup failed.
     */
    public function find_invoice_by_reference( string $ref, string $from, string $to, ?string $alt_ref = null, array $exclude = [] ) {
        return $this->find_created_document( [ $ref, $alt_ref ], $from, $to, false, $exclude );
    }

    /**
     * Credit-note variant of find_invoice_by_reference(): returns ONLY rows
     * that are credit notes (f_type/type in 3, dobropis, credit_note) and
     * match the unique marker rebiz-ib-cn-<order_id>-<refund_id> in one of the
     * custom-marker fields (f_custom, invoice_api_custom, custom, api_custom).
     *
     * f_order is deliberately NOT matched — all credit notes of an order
     * share the order number, so it cannot distinguish refunds.
     *
     * @return array|\WP_Error|null  Credit-note row on match, null when not
     *                               found, WP_Error when the lookup failed.
     */
    public function find_credit_note_by_reference( string $marker, string $from, string $to ) {
        return $this->find_created_document( [ $marker ], $from, $to, true );
    }

    /**
     * Shared list/created fetch + row matcher behind
     * find_invoice_by_reference() / find_credit_note_by_reference().
     *
     * @param string[] $refs             Reference values identifying the document.
     * @param bool     $want_credit_note true → return only credit-note rows;
     *                                   false → skip credit-note rows.
     * @param string[] $exclude          Rows whose code/number match are
     *                                   skipped — never adopted.
     * @return array|\WP_Error|null
     */
    private function find_created_document( array $refs, string $from, string $to, bool $want_credit_note, array $exclude = [] ) {
        $cookies = $this->init_session();
        if ( is_wp_error( $cookies ) ) {
            return $cookies;
        }

        $payload = [
            'key'   => $this->api_key,
            'email' => $this->api_email,
            'from'  => $from,
            'to'    => $to,
        ];
        $url      = self::BASE_URL . 'list/created?data=' . rawurlencode( wp_json_encode( $payload ) );
        $response = wp_remote_get( $url, [ 'timeout' => 30, 'cookies' => $cookies ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            return new \WP_Error( 'rebiz_ib_bad_response', 'Neplatná odpoveď API: ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) );
        }
        if ( isset( $json['status'] ) && (int) $json['status'] !== 1 ) {
            $code = isset( $json['error'] ) ? (int) $json['error'] : 0;
            // list error groups 502–513 per the manual: 502–509 auth
            // (permanent), 510–513 request errors (permanent).
            if ( $code >= 502 && $code <= 509 ) {
                $err_code = 'rebiz_ib_list_auth';
            } elseif ( $code >= 510 && $code <= 513 ) {
                $err_code = 'rebiz_ib_list_request';
            } else {
                $err_code = 'rebiz_ib_list_failed';
            }
            return new \WP_Error( $err_code, 'Zoznam faktúr zlyhal' . ( $code ? ' — API error ' . $code : '.' ) );
        }

        // Rows live under 'invoices'/'data', or the response IS the list.
        $rows = [];
        if ( isset( $json['invoices'] ) && is_array( $json['invoices'] ) ) {
            $rows = $json['invoices'];
        } elseif ( isset( $json['data'] ) && is_array( $json['data'] ) && isset( $json['data'][0] ) ) {
            $rows = $json['data'];
        } elseif ( isset( $json[0] ) ) {
            $rows = $json;
        }

        // Credit notes match ONLY the custom-marker fields — f_order is the
        // order number shared by every credit note of that order.
        $fields = $want_credit_note
            ? [ 'f_custom', 'invoice_api_custom', 'custom', 'api_custom' ]
            : [ 'f_order', 'f_custom', 'order', 'order_num', 'custom', 'invoice_api_custom', 'api_custom' ];

        $refs = array_filter( $refs );
        foreach ( $rows as $row ) {
            if ( ! is_array( $row ) ) {
                continue;
            }
            $doc_type  = (string) ( $row['f_type'] ?? $row['type'] ?? '' );
            $is_credit = in_array( $doc_type, [ '3', 'dobropis', 'credit_note' ], true );
            if ( $is_credit !== $want_credit_note ) {
                continue;
            }
            // Never adopt an explicitly excluded (superseded) document.
            if ( $exclude ) {
                $row_code   = (string) ( $row['code'] ?? '' );
                $row_number = (string) ( $row['number'] ?? $row['invoice_num'] ?? '' );
                if ( ( $row_code !== '' && in_array( $row_code, $exclude, true ) )
                    || ( $row_number !== '' && in_array( $row_number, $exclude, true ) ) ) {
                    continue;
                }
            }
            foreach ( $fields as $field ) {
                $value = isset( $row[ $field ] ) ? (string) $row[ $field ] : '';
                if ( $value !== '' && in_array( $value, $refs, true ) ) {
                    return $row;
                }
            }
        }

        return null;
    }

    /**
     * Get the PDF download URL for a given invoice code (zf endpoint).
     *
     * @param string $code     Invoice internal code from create_invoice response.
     * @param array  $cookies  Session cookies from init_session().
     * @return array|\WP_Error  ['url' => string, 'cookies' => array]
     */
    public function get_pdf_url( string $code, array $cookies ) {
        $payload = [ 'key' => $this->api_key, 'email' => $this->api_email, 'code' => $code ];
        $url     = self::BASE_URL . 'zf?data=' . rawurlencode( wp_json_encode( $payload ) );
        $response = wp_remote_get( $url, [ 'timeout' => 30, 'cookies' => $cookies, 'redirection' => 5 ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            // Non-JSON — transient.
            return new \WP_Error( 'rebiz_ib_no_pdf_url', 'API nevrátilo URL PDF: ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) );
        }
        if ( empty( $json['status'] ) || (int) $json['status'] !== 1 || empty( $json['url'] ) ) {
            $code = isset( $json['error'] ) ? (int) $json['error'] : 0;
            // Same grouping as list/created: 502–509 auth, 510–513 request.
            if ( $code >= 502 && $code <= 509 ) {
                $err_code = 'rebiz_ib_pdf_auth';
            } elseif ( $code >= 510 && $code <= 513 ) {
                $err_code = 'rebiz_ib_pdf_request';
            } else {
                $err_code = 'rebiz_ib_no_pdf_url';
            }
            return new \WP_Error( $err_code, 'API nevrátilo URL PDF' . ( $code ? ' — API error ' . $code : ': ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) ) );
        }
        return [ 'url' => esc_url_raw( $json['url'] ), 'cookies' => $cookies ];
    }

    // -------------------------------------------------------------------------
    // E-faktúra (Peppol) — https://www.faktury-online.com/faktury-online-api/manual-efaktura
    // -------------------------------------------------------------------------

    /**
     * Send an issued document to the Peppol network (or only validate it).
     *
     * Invoices created via /api/nf are NOT sent automatically — this call is
     * required per document. Prerequisite: the company activated the
     * "E-faktúra" service in its Faktúry online account (cannot be done via
     * API) and has an active package or credit.
     *
     * @param bool $validate_only    1 = check + validate only, nothing is sent, no credit used.
     * @param bool $ignore_warnings  1 = send even with warnings (errors always block).
     * @return array|\WP_Error  Normalized result (see peppol_call()) or WP_Error
     *                          for transport/session failures.
     */
    public function peppol_send( string $code, bool $validate_only = false, bool $ignore_warnings = false ) {
        return $this->peppol_call( 'peppol-send', [
            'code'            => $code,
            'validate_only'   => $validate_only ? 1 : 0,
            'ignore_warnings' => $ignore_warnings ? 1 : 0,
        ] );
    }

    /**
     * Current Peppol state of a document (no webhook exists — poll this).
     * Poll at most once per 10 minutes per document (manual recommendation).
     *
     * @return array|\WP_Error
     */
    public function peppol_status( string $code ) {
        return $this->peppol_call( 'peppol-status', [ 'code' => $code ] );
    }

    /**
     * Shared Peppol call: init session (cookies required — error 1606
     * otherwise), call the endpoint, normalize the answer.
     *
     * Peppol endpoints answer `status` = 1 on success, otherwise the error
     * number itself (e.g. 1618) plus `error_code` and `message`.
     *
     * @return array{ok:bool, status:int, error_code:string, message:string,
     *               peppol_status:string, warnings:array, errors:array,
     *               receiver_registered:mixed, test_mode:bool, validated:bool}|\WP_Error
     */
    private function peppol_call( string $endpoint, array $data ) {
        $cookies = $this->init_session();
        if ( is_wp_error( $cookies ) ) {
            return $cookies;
        }

        $data['key']   = $this->api_key;
        $data['email'] = $this->api_email;
        $url      = self::BASE_URL . $endpoint . '?data=' . rawurlencode( wp_json_encode( $data ) );
        $response = wp_remote_get( $url, [ 'timeout' => 30, 'cookies' => $cookies ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        if ( ! is_array( $json ) ) {
            return new \WP_Error( 'rebiz_ib_peppol_bad_response', 'Neplatná odpoveď API e-faktúry: ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) );
        }

        return self::normalize_peppol_response( $json );
    }

    /**
     * Pure normalizer (unit-tested) for peppol-send / peppol-status answers.
     */
    public static function normalize_peppol_response( array $json ): array {
        $status = (int) ( $json['status'] ?? 0 );
        $list   = static function ( $v ): array {
            if ( ! is_array( $v ) ) {
                return [];
            }
            $out = [];
            foreach ( $v as $item ) {
                if ( is_array( $item ) ) {
                    $out[] = sanitize_text_field( (string) ( $item['code'] ?? $item['message'] ?? wp_json_encode( $item ) ) );
                } else {
                    $out[] = sanitize_text_field( (string) $item );
                }
            }
            return array_values( array_filter( $out, 'strlen' ) );
        };

        return [
            'ok'                  => $status === 1,
            'status'              => $status,
            'error_code'          => sanitize_key( (string) ( $json['error_code'] ?? '' ) ),
            'message'             => sanitize_text_field( (string) ( $json['message'] ?? '' ) ),
            'peppol_status'       => sanitize_key( (string) ( $json['peppol_status'] ?? '' ) ),
            'peppol_error'        => sanitize_text_field( (string) ( $json['peppol_error'] ?? '' ) ),
            'warnings'            => $list( $json['warnings'] ?? [] ),
            'errors'              => $list( $json['errors'] ?? [] ),
            'receiver_registered' => $json['receiver_registered'] ?? null,
            'test_mode'           => ! empty( $json['test_mode'] ),
            'validated'           => ! empty( $json['validated'] ),
        ];
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * @param string $endpoint  API endpoint slug (e.g. 'nf', 'zf').
     * @param array  $data      Data to send.
     * @return array|\WP_Error
     */
    private function get( string $endpoint, array $data ) {
        $url      = self::BASE_URL . $endpoint . '?data=' . rawurlencode( wp_json_encode( $data ) );
        $response = wp_remote_get( $url, [ 'timeout' => 30 ] );
        if ( is_wp_error( $response ) ) {
            return $response;
        }
        $json = json_decode( wp_remote_retrieve_body( $response ), true );
        return is_array( $json ) ? $json : new \WP_Error( 'rebiz_ib_bad_response', 'Neplatná odpoveď API: ' . $this->sanitize_error_body( wp_remote_retrieve_body( $response ) ) );
    }

    /**
     * Strip API credentials and truncate a raw API response body before it
     * ends up in an error message — the key travels in the GET parameter and
     * must never be stored in order meta or logs.
     */
    private function sanitize_error_body( string $body ): string {
        foreach ( [ $this->api_key, $this->api_email ] as $secret ) {
            if ( $secret !== '' ) {
                $body = str_replace( $secret, '***', $body );
            }
        }
        return mb_substr( $body, 0, 300 );
    }
}
