<?php

namespace RebizInvoiceBridge\Api;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Builds the invoice payload array from a WooCommerce order and plugin settings.
 *
 * Separated from FakturyOnlineClient so each class has a single responsibility:
 * the client handles HTTP, this class handles data mapping.
 */
class InvoicePayloadBuilder {

    private array $settings;

    public function __construct( array $settings ) {
        $this->settings = $settings;
    }

    /**
     * Build the full payload for the nf (new invoice) API call.
     *
     * @param \WC_Order $order
     * @return array
     */
    public function build( \WC_Order $order ): array {
        $s        = $this->settings;
        $issue    = current_time( 'Y-m-d' );
        $delivery = $this->resolve_delivery_date( $order, $s['trigger'], $issue );
        $due      = gmdate( 'Y-m-d', strtotime( $issue . ' +' . max( 0, (int) $s['due_days'] ) . ' days' ) );

        return [
            'd' => [
                'd_id'       => $s['supplier_id'],
                // Whether the supplier is a VAT payer — the API rejects p_vat
                // on non-VAT-payer invoices (error 21).
                'd_vatpayer' => $this->is_vat_payer() ? '1' : '0',
            ],
            'o' => $this->build_customer( $order ),
            'f' => $this->build_invoice_meta( $order, $s, $issue, $delivery, $due ),
            'p' => $this->build_items( $order ),
        ];
    }

    /**
     * Build a credit note (dobropis, f_type=3) for a refund.
     * Negative totals are taken from the WC_Order_Refund object directly,
     * so partial refunds produce partial amounts automatically.
     *
     * @param \WC_Order        $order   Original order with _rebiz_ib_invoice_number
     * @param \WC_Order_Refund $refund  The refund being settled
     */
    public function build_credit_note( \WC_Order $order, \WC_Order_Refund $refund ): array {
        $s        = $this->settings;
        $issue    = current_time( 'Y-m-d' );
        $original = (string) $order->get_meta( '_rebiz_ib_invoice_number' );

        $payload = [
            'd' => [
                'd_id'       => $s['supplier_id'],
                'd_vatpayer' => $this->is_vat_payer() ? '1' : '0',
            ],
            'o' => $this->build_customer( $order ),
            'p' => $this->build_refund_items( $refund ),
        ];

        $f = $this->build_invoice_meta( $order, $s, $issue, $issue, $issue );
        $f['f_type']         = '3';                    // dobropis
        // Reference to the original document. Default: the invoice NUMBER
        // (e.g. FV2026-0012). Sites whose Faktúry online integration needs
        // the internal code instead can hook this filter.
        // TODO: validate against a real Faktúry online test account
        // (apitest=1) — which reference f_original_num accepts.
        $f['f_original_num'] = apply_filters( 'rebiz_ib_credit_note_original_ref', $original, $order );
        $f['f_order']        = $order->get_order_number();
        // Distinct marker so the retry lookup can find THIS refund's credit
        // note (max 50 chars per API docs — see credit_note_marker()).
        $f['f_custom']        = self::credit_note_marker( (int) $order->get_id(), (int) $refund->get_id() );
        $f['f_internal_note'] = trim( $s['internal_note_prefix'] . ' dobropis #' . $order->get_order_number() );

        $payload['f'] = $f;
        return $payload;
    }

    /**
     * Unique credit-note marker sent in f_custom and matched by the retry
     * lookup (find_credit_note_by_reference). Truncated to the 50-char API
     * limit; order and refund ids are truncated together so both sides
     * always compute the same value.
     */
    public static function credit_note_marker( int $order_id, int $refund_id ): string {
        return substr( 'rebiz-ib-cn-' . $order_id . '-' . $refund_id, 0, 50 );
    }

    /**
     * Resolve the delivery date for the invoice (f_date_delivery).
     *
     * Rules (prepared for mandatory eFaktúra from 1.1.2027):
     *  - completed  → date when order was marked completed (actual delivery)
     *  - paid       → date_paid (payment confirmation = delivery for digital goods)
     *  - processing → date_paid if available, otherwise issue date
     *  - checkout   → issue date (order placed, not yet delivered)
     *
     * Falls back to issue date if the expected timestamp is unavailable.
     */
    private function resolve_delivery_date( \WC_Order $order, string $trigger, string $issue ): string {
        $trigger = \RebizInvoiceBridge\Settings\SettingsRepository::normalize_trigger( $trigger );
        if ( $trigger === 'status:completed' ) {
            $completed_ts = null;

            // Try order date_completed (set by WooCommerce when status → completed)
            if ( method_exists( $order, 'get_date_completed' ) ) {
                $dt = $order->get_date_completed();
                if ( $dt instanceof \WC_DateTime ) {
                    $completed_ts = $dt->getTimestamp();
                }
            }

            if ( $completed_ts ) {
                return wp_date( 'Y-m-d', $completed_ts ); // shop timezone
            }
        }

        if ( $trigger === 'paid' || strpos( $trigger, 'status:' ) === 0 ) {
            $paid_ts = null;

            if ( method_exists( $order, 'get_date_paid' ) ) {
                $dt = $order->get_date_paid();
                if ( $dt instanceof \WC_DateTime ) {
                    $paid_ts = $dt->getTimestamp();
                }
            }

            if ( $paid_ts ) {
                return wp_date( 'Y-m-d', $paid_ts ); // shop timezone
            }
        }

        return $issue;
    }

    // -------------------------------------------------------------------------

    /**
     * Buyer identifiers as they will be sent on the invoice — used to decide
     * whether the order is domestic B2B (e-faktúra obligation from 1.1.2027).
     *
     * @return array{ico:string, dic:string, icdph:string, country:string}
     */
    public function buyer_identifiers( \WC_Order $order ): array {
        $c = $this->build_customer( $order );
        return [
            'ico'     => trim( (string) $c['o_ico'] ),
            'dic'     => trim( (string) $c['o_dic'] ),
            'icdph'   => trim( (string) $c['o_icdph'] ),
            'country' => strtoupper( trim( (string) $c['o_state'] ) ),
        ];
    }

    private function build_customer( \WC_Order $order ): array {
        $s    = $this->settings;
        $name = trim( $order->get_billing_company() );
        if ( ! $name ) {
            $name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        }

        $billing_email = $order->get_billing_email();
        $billing_phone = $order->get_billing_phone();

        $customer = [
            'o_name'   => $name ?: 'Zákazník',
            'o_street' => trim( $order->get_billing_address_1() . ' ' . $order->get_billing_address_2() ),
            'o_city'   => $order->get_billing_city(),
            'o_zip'    => $order->get_billing_postcode(),
            'o_state'  => $order->get_billing_country(),
            // IČO / DIČ / IČ DPH — meta keys differ across SK/CZ checkout
            // plugins, so the lists are filterable.
            'o_ico'    => $this->first_meta( $order, (array) apply_filters( 'rebiz_ib_customer_ico_meta_keys',
                [ '_billing_ic', 'billing_ic', '_billing_ico', 'billing_ico', '_billing_ico_dic', '_billing_company_ic', 'billing_company_ic' ] ) ),
            'o_dic'    => $this->first_meta( $order, (array) apply_filters( 'rebiz_ib_customer_dic_meta_keys',
                [ '_billing_dic', 'billing_dic', '_billing_dic_tax', 'billing_dic_tax' ] ) ),
            'o_icdph'  => $this->first_meta( $order, (array) apply_filters( 'rebiz_ib_customer_icdph_meta_keys',
                [ '_billing_ic_dph', 'billing_ic_dph', '_billing_icdph', 'billing_icdph' ] ) ),
        ];

        if ( $s['send_customer_email'] === 'yes' && $billing_email ) {
            $customer['o_email'] = sanitize_email( $billing_email );
        }

        $idx = 1;
        if ( $s['send_customer_phone'] === 'yes' && $s['phone_as_custom_field'] === 'yes' && $billing_phone ) {
            $customer[ 'o_custom_key_' . $idx ]   = 'Telefón';
            $customer[ 'o_custom_value_' . $idx ] = sanitize_text_field( $billing_phone );
            $idx++;
        }
        if ( $s['send_customer_email'] === 'yes' && $s['email_as_custom_field'] === 'yes' && $billing_email && $idx <= 2 ) {
            $customer[ 'o_custom_key_' . $idx ]   = 'Email';
            $customer[ 'o_custom_value_' . $idx ] = sanitize_email( $billing_email );
        }

        return $customer;
    }

    private function build_invoice_meta( \WC_Order $order, array $s, string $issue, string $delivery, string $due ): array {
        $f = [
            'f_ks'            => '308',
            'f_date_issue'    => $issue,
            'f_date_delivery' => $delivery,
            'f_date_due'      => $due,
            'f_order'         => $order->get_order_number(),
            'f_payment'       => $s['payment_default'] === 'auto'
                                    ? $this->map_payment( $order->get_payment_method() )
                                    : $s['payment_default'],
            'f_logo'          => $s['show_logo'] === 'yes' ? '1' : '0',
            'f_stamp'         => $s['show_stamp'] === 'yes' ? '1' : '0',
            'f_currency'      => $order->get_currency(),
            'f_type'          => $s['invoice_type'],
            'f_style'         => $s['invoice_style'],
            'f_language'      => $s['language'],
            'f_qr'            => $s['qr'],
            'f_rounding'      => $s['rounding'],
            'f_omit_stats'    => $s['omit_stats'],
            'f_internal_note' => trim( $s['internal_note_prefix'] . ' #' . $order->get_order_number() ),
            // Idempotency marker for the pre-create duplicate lookup — a
            // retry after a timeout can find the invoice it already made
            // even if f_order is not returned by list/created (max 50 chars).
            'f_custom'        => substr( 'rebiz-ib-' . $order->get_id(), 0, 50 ),
        ];

        if ( ! empty( $s['note_above'] ) ) {
            $f['f_note_above'] = $s['note_above'];
        }
        if ( ! empty( $s['note_below'] ) ) {
            $f['f_note'] = $s['note_below'];
        }

        return $f;
    }

    private function build_items( \WC_Order $order ): array {
        $items = [];

        foreach ( $order->get_items() as $item ) {
            $qty            = max( 1, abs( (float) $item->get_quantity() ) );
            $total_with_tax = (float) $item->get_total() + (float) $item->get_total_tax();

            $items[] = $this->make_line(
                $item->get_name(),
                $qty,
                $total_with_tax / $qty,
                $this->get_item_tax_rate( $item ),
                $this->unit_for( $item, $order )
            );
        }

        // Coupons / discounts — a separate negative line so the invoice total
        // still matches the order total exactly.
        $discount_with_tax = (float) $order->get_discount_total() + (float) $order->get_discount_tax();
        if ( $discount_with_tax > 0.0001 ) {
            $items[] = $this->make_line(
                'Zľava / kupón',
                1,
                -$discount_with_tax,
                $this->get_discount_tax_rate( $order )
            );
        }

        $ship_total = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax();
        if ( abs( $ship_total ) > 0.0001 ) {
            $items[] = $this->make_line(
                'Doprava',
                1,
                $ship_total,
                $this->get_shipping_tax_rate( $order )
            );
        }

        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $fee_total = (float) $fee->get_total() + (float) $fee->get_total_tax();
            if ( abs( $fee_total ) < 0.0001 ) {
                continue;
            }
            $items[] = $this->make_line(
                $fee->get_name() ?: 'Poplatok',
                1,
                $fee_total,
                $this->get_fee_tax_rate( $fee )
            );
        }

        return $items;
    }

    /**
     * Credit-note lines built from the refund object — refund totals and
     * quantities are negative in WooCommerce, which is exactly what the API
     * expects for a dobropis.
     */
    private function build_refund_items( \WC_Order_Refund $refund ): array {
        $items = [];

        foreach ( $refund->get_items() as $item ) {
            $qty            = max( 1, abs( (float) $item->get_quantity() ) );
            $total_with_tax = (float) $item->get_total() + (float) $item->get_total_tax();

            $items[] = $this->make_line(
                $item->get_name(),
                $qty,
                $total_with_tax / $qty,
                $this->get_item_tax_rate( $item ),
                $this->unit_for( $item, $refund )
            );
        }

        foreach ( $refund->get_items( 'shipping' ) as $ship_item ) {
            $ship_total = (float) $ship_item->get_total() + (float) $ship_item->get_total_tax();
            if ( abs( $ship_total ) < 0.0001 ) {
                continue;
            }
            $items[] = $this->make_line( 'Doprava', 1, $ship_total, $this->get_tax_rate_from_item( $ship_item ) );
        }

        foreach ( $refund->get_items( 'fee' ) as $fee ) {
            $fee_total = (float) $fee->get_total() + (float) $fee->get_total_tax();
            if ( abs( $fee_total ) < 0.0001 ) {
                continue;
            }
            $items[] = $this->make_line( $fee->get_name() ?: 'Poplatok', 1, $fee_total, $this->get_fee_tax_rate( $fee ) );
        }

        return $items;
    }

    /**
     * One invoice line — VAT payers use p_pricevat + p_vat, non-VAT payers
     * send only p_price (the API rejects p_vat for them — error 21).
     */
    private function make_line( string $text, float $qty, float $unit_price_with_tax, float $tax_rate, string $unit = 'ks' ): array {
        $line = [
            'p_text'     => $text,
            'p_quantity' => $qty,
            'p_unit'     => $unit,
        ];

        if ( $this->is_vat_payer() ) {
            $line['p_pricevat'] = round( $unit_price_with_tax, 4 );
            $line['p_vat']      = $tax_rate;
        } else {
            $line['p_price'] = round( $unit_price_with_tax, 4 );
        }

        return $line;
    }

    private function is_vat_payer(): bool {
        return ( $this->settings['vat_payer'] ?? 'yes' ) === 'yes';
    }

    /**
     * Unit for an invoice line — filterable, unknown values fall back to 'ks'.
     */
    private function unit_for( $item, $order ): string {
        $unit = (string) apply_filters( 'rebiz_ib_invoice_unit', 'ks', $item, $order );
        $unit = trim( $unit );

        // Common units accepted by accounting software; anything else → ks
        $allowed = [ 'ks', 'hod', 'm', 'm2', 'm3', 'km', 'kg', 'g', 'l', 'ml', 'bal', 'sad', 'deň', 'den', 'mesiac', 'rok', 'os' ];
        return in_array( $unit, $allowed, true ) ? $unit : 'ks';
    }

    /**
     * First non-empty meta value for any of the given keys.
     */
    private function first_meta( \WC_Order $order, array $keys ): string {
        foreach ( $keys as $key ) {
            $val = $order->get_meta( $key );
            if ( is_string( $val ) && trim( $val ) !== '' ) {
                return trim( $val );
            }
        }
        return '';
    }

    /**
     * Effective VAT rate of the discount portion of an order.
     */
    private function get_discount_tax_rate( \WC_Order $order ): float {
        $discount = (float) $order->get_discount_total();
        if ( $discount <= 0 ) {
            return 0.0;
        }
        return round( ( (float) $order->get_discount_tax() / $discount ) * 100, 2 );
    }

    /**
     * Tax rate of any order item type carrying get_taxes().
     */
    private function get_tax_rate_from_item( $item ): float {
        $taxes = $item->get_taxes();
        if ( ! empty( $taxes['total'] ) ) {
            foreach ( array_keys( $taxes['total'] ) as $rate_id ) {
                $rate = \WC_Tax::_get_tax_rate( (int) $rate_id );
                if ( $rate && isset( $rate['tax_rate'] ) ) {
                    return (float) $rate['tax_rate'];
                }
            }
        }
        if ( (float) $item->get_total() != 0.0 ) {
            return round( ( (float) $item->get_total_tax() / (float) $item->get_total() ) * 100, 2 );
        }
        return 0.0;
    }

    private function get_item_tax_rate( \WC_Order_Item_Product $item ): float {
        $taxes = $item->get_taxes();
        if ( ! empty( $taxes['total'] ) ) {
            foreach ( array_keys( $taxes['total'] ) as $rate_id ) {
                $rate = \WC_Tax::_get_tax_rate( (int) $rate_id );
                if ( $rate && isset( $rate['tax_rate'] ) ) {
                    return (float) $rate['tax_rate'];
                }
            }
        }
        if ( (float) $item->get_total() > 0 ) {
            return round( ( (float) $item->get_total_tax() / (float) $item->get_total() ) * 100, 2 );
        }
        return 0.0;
    }

    private function get_fee_tax_rate( \WC_Order_Item_Fee $fee ): float {
        $taxes = $fee->get_taxes();
        if ( ! empty( $taxes['total'] ) ) {
            foreach ( array_keys( $taxes['total'] ) as $rate_id ) {
                $rate = \WC_Tax::_get_tax_rate( (int) $rate_id );
                if ( $rate && isset( $rate['tax_rate'] ) ) {
                    return (float) $rate['tax_rate'];
                }
            }
        }
        if ( (float) $fee->get_total() > 0 ) {
            return round( ( (float) $fee->get_total_tax() / (float) $fee->get_total() ) * 100, 2 );
        }
        return 0.0;
    }

    private function get_shipping_tax_rate( \WC_Order $order ): float {
        foreach ( $order->get_items( 'shipping' ) as $ship_item ) {
            $taxes = $ship_item->get_taxes();
            if ( ! empty( $taxes['total'] ) ) {
                foreach ( array_keys( $taxes['total'] ) as $rate_id ) {
                    $rate = \WC_Tax::_get_tax_rate( (int) $rate_id );
                    if ( $rate && isset( $rate['tax_rate'] ) ) {
                        return (float) $rate['tax_rate'];
                    }
                }
            }
        }
        if ( (float) $order->get_shipping_total() > 0 ) {
            return round( ( (float) $order->get_shipping_tax() / (float) $order->get_shipping_total() ) * 100, 2 );
        }
        return 0.0;
    }

    private function map_payment( string $method ): string {
        $map = [
            'bacs'              => 'prevod',
            'cod'               => 'dobierka',
            'woocommerce_cod'   => 'dobierka',
            'cash_on_delivery'  => 'dobierka',
            'cheque'            => 'ina',     // cheque ≠ bank transfer for FO API
            'stripe'            => 'karta',
            'stripe_cc'         => 'karta',
            'paypal'            => 'eprovider',
            'ppec_paypal'       => 'eprovider',
            'gopay'             => 'eprovider',
            'comgate'           => 'eprovider',
            'cardpay'           => 'karta',
            'tatrapay'          => 'eprovider',
            'sporopay'          => 'eprovider',
        ];

        if ( ! isset( $map[ $method ] ) && $method !== '' && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debug-only hint for unmapped gateways.
            error_log( 'Rebiz Invoice Bridge: unknown payment method "' . $method . '" — mapped to "ina". Add it to InvoicePayloadBuilder::map_payment().' );
        }

        $mapped = $map[ $method ] ?? 'ina';

        // API accepts only documented f_payment values
        $valid = [ 'prevod', 'poukazka', 'hotovost', 'dobierka', 'pokladna', 'eprovider', 'karta', 'zapocet', 'ina' ];
        return in_array( $mapped, $valid, true ) ? $mapped : 'ina';
    }
}
