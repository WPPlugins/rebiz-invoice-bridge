<?php

namespace RebizInvoiceBridge\Api;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Pure permanent/transient classification for Faktúry online failures.
 *
 * PERMANENT — retrying cannot help:
 *  - nf validation errors (API codes 3–28): the same payload is rejected again.
 *  - WP_Error codes ending in _auth (rebiz_ib_init_auth, rebiz_ib_list_auth,
 *    rebiz_ib_pdf_auth): init auth/credentials/user errors 102–107, list/zf
 *    auth group 502–509.
 *  - rebiz_ib_list_request / rebiz_ib_pdf_request: list/zf request errors 510–513.
 *
 * TRANSIENT — safe to retry with backoff:
 *  - transport WP_Error (timeouts, DNS, HTTP 5xx),
 *  - non-JSON/unexpected responses (rebiz_ib_bad_response, rebiz_ib_init_failed,
 *    rebiz_ib_no_pdf_url, rebiz_ib_list_failed),
 *  - unknown API codes.
 */
final class ErrorClassifier {

    /** nf validation error range — the same payload is rejected again. */
    public static function is_permanent_api_error( int $code ): bool {
        return $code >= 3 && $code <= 28;
    }

    /**
     * @param int|\WP_Error $error  API status code or a WP_Error instance.
     */
    public static function is_permanent( $error ): bool {
        if ( is_int( $error ) ) {
            return self::is_permanent_api_error( $error );
        }
        if ( $error instanceof \WP_Error ) {
            $code = (string) $error->get_error_code();
            if ( substr( $code, -5 ) === '_auth' ) {
                return true;
            }
            return in_array( $code, [ 'rebiz_ib_list_request', 'rebiz_ib_pdf_request' ], true );
        }
        return false;
    }
}
