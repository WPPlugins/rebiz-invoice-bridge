<?php

namespace RebizInvoiceBridge\Settings;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Central access point for plugin settings stored in wp_options.
 *
 * Usage: SettingsRepository::get()  — returns merged array with defaults.
 *        SettingsRepository::get('api_key')  — returns single value.
 */
class SettingsRepository {

    const OPTION_KEY = 'rebiz_ib_settings';

    /** Settings rendered and used by the PRO add-on only. */
    const ADDON_KEYS = [ 'trigger', 'email_enabled', 'email_invoice_send', 'email_text', 'email_button_text', 'email_button_color', 'einvoice_auto' ];

    private static ?array $cache = null;

    public static function get( ?string $key = null ) {
        if ( self::$cache === null ) {
            self::$cache = wp_parse_args( get_option( self::OPTION_KEY, [] ), self::defaults() );
        }
        if ( $key !== null ) {
            return self::$cache[ $key ] ?? null;
        }
        return self::$cache;
    }

    public static function flush_cache(): void {
        self::$cache = null;
    }

    public static function defaults(): array {
        return [
            // Core
            'enabled'              => 'yes',
            'api_email'            => '',
            'api_key'              => '',
            'supplier_id'          => '',
            'apitest'              => 'yes',
            // Supplier VAT registration — controls d_vatpayer + p_price vs p_pricevat
            'vat_payer'            => 'yes',
            // Invoice creation
            'trigger'              => 'checkout',
            'invoice_type'         => '1',
            'due_days'             => '14',
            // Appearance
            'invoice_style'        => 'styl_7',
            'language'             => 'SK',
            'qr'                   => '1',
            'rounding'             => '3',
            'show_logo'            => 'yes',
            'show_stamp'           => 'no',
            'omit_stats'           => '0',
            // Payment
            'payment_default'      => 'auto',
            // Customer data
            'send_customer_email'  => 'yes',
            'send_customer_phone'  => 'yes',
            'phone_as_custom_field'=> 'yes',
            'email_as_custom_field'=> 'no',
            // Notes
            'note_above'           => '',
            'note_below'           => '',
            'internal_note_prefix' => 'WooCommerce objednávka',
            // PRO: automatic e-invoice (Peppol) for domestic B2B documents
            'einvoice_auto'        => 'b2b',
            // PRO: separate e-mail with the invoice link right after it is created
            'email_invoice_send'   => 'yes',
            // Email
            'email_enabled'        => 'yes',
            'email_text'           => 'Faktúru k objednávke si môžete stiahnuť tu:',
            'email_button_text'    => 'Stiahnuť faktúru',
            // '' = WooCommerce e-mail base colour; otherwise #rrggbb
            'email_button_color'   => '',
            // License
            'license_key'          => '',
            'license_status'       => '',
            'license_expires'      => '',
            'license_domain'       => '',
            'license_last_check'   => 0,
            // GDPR opt-in: may we send admin_email to the license server?
            'share_admin_email'    => 'no',
        ];
    }

    public static function sanitize( array $input ): array {
        $defaults   = self::defaults();
        $out        = $defaults;
        $checkboxes = [
            'enabled', 'apitest', 'vat_payer', 'show_logo', 'show_stamp',
            'send_customer_email', 'send_customer_phone',
            'phone_as_custom_field', 'email_as_custom_field', 'email_enabled', 'email_invoice_send',
        ];

        foreach ( $checkboxes as $k ) {
            $out[ $k ] = ( isset( $input[ $k ] ) && $input[ $k ] === 'yes' ) ? 'yes' : 'no';
        }
        $out['omit_stats'] = ( isset( $input['omit_stats'] ) && $input['omit_stats'] === 'yes' ) ? '1' : '0';

        $out['api_email']   = isset( $input['api_email'] )   ? sanitize_email( $input['api_email'] )             : '';
        $out['api_key']     = isset( $input['api_key'] )     ? sanitize_text_field( $input['api_key'] )           : '';
        $out['supplier_id'] = isset( $input['supplier_id'] ) ? sanitize_text_field( $input['supplier_id'] )       : '';
        $out['due_days']    = isset( $input['due_days'] )    ? (string) max( 0, (int) $input['due_days'] )        : $defaults['due_days'];
        // Preserve license_key from DB if not submitted (e.g. saving general tab, not license tab)
        $current = wp_parse_args( get_option( self::OPTION_KEY, [] ), $defaults );
        $out['license_key'] = ( isset( $input['license_key'] ) && $input['license_key'] !== '' )
            ? sanitize_text_field( $input['license_key'] )
            : $current['license_key'];

        $out['trigger']         = self::sanitize_trigger( (string) ( $input['trigger'] ?? '' ), $defaults['trigger'] );
        $out['invoice_type']    = self::choice( $input['invoice_type']   ?? '', ['1','2','3','4','5'],                         $defaults['invoice_type'] );
        $out['invoice_style']   = self::choice( $input['invoice_style']  ?? '', ['styl_1','styl_2','styl_3','styl_4','styl_5','styl_6','styl_7'], $defaults['invoice_style'] );
        $out['language']        = self::choice( $input['language']       ?? '', ['SK','CS','EN','DE','FR','ES','IT','HU','PL','RU','NO','DK'], $defaults['language'] );
        $out['qr']              = self::choice( $input['qr']             ?? '', ['0','1','2','3'],                             $defaults['qr'] );
        $out['rounding']        = self::choice( $input['rounding']       ?? '', ['0','1','2','3'],                             $defaults['rounding'] );
        $out['payment_default'] = self::choice( $input['payment_default']?? '', ['auto','prevod','poukazka','dobierka','pokladna','karta','eprovider','hotovost','zapocet','ina'], $defaults['payment_default'] );

        $out['einvoice_auto']        = self::choice( $input['einvoice_auto'] ?? '', [ 'b2b', 'off' ], $defaults['einvoice_auto'] );
        $out['email_text']           = sanitize_text_field( $input['email_text']           ?? $defaults['email_text'] );
        $out['email_button_text']    = sanitize_text_field( $input['email_button_text']     ?? $defaults['email_button_text'] );
        $out['email_button_color']   = ( ( $input['email_button_color_custom'] ?? '' ) === 'yes' )
            ? self::hex_color( (string) ( $input['email_button_color'] ?? '' ) )
            : '';
        $out['note_above']           = sanitize_textarea_field( $input['note_above']         ?? '' );
        $out['note_below']           = sanitize_textarea_field( $input['note_below']         ?? '' );
        $out['internal_note_prefix'] = sanitize_text_field( $input['internal_note_prefix']  ?? $defaults['internal_note_prefix'] );

        // Add-on (PRO) owned fields: only taken from the form when the add-on
        // rendered them (hidden _pro marker) — otherwise keep stored values so
        // saving the core form never resets the PRO configuration.
        if ( empty( $input['_pro'] ) ) {
            foreach ( self::ADDON_KEYS as $k ) {
                $out[ $k ] = $current[ $k ];
            }
        }

        // License runtime fields are never part of the settings form, so a form
        // save keeps the stored values. Programmatic writes (the PRO add-on
        // storing an activation / verify result via update_option) pass them
        // explicitly — those values must win, otherwise a new key would keep
        // the previous key's expiry and the GDPR opt-in would never be saved.
        $out['share_admin_email']  = array_key_exists( 'share_admin_email', $input )
            ? ( $input['share_admin_email'] === 'yes' ? 'yes' : 'no' ) : $current['share_admin_email'];
        $out['license_status']     = array_key_exists( 'license_status', $input )
            ? sanitize_text_field( (string) $input['license_status'] ) : $current['license_status'];
        $out['license_expires']    = array_key_exists( 'license_expires', $input )
            ? sanitize_text_field( (string) $input['license_expires'] ) : $current['license_expires'];
        $out['license_domain']     = array_key_exists( 'license_domain', $input )
            ? sanitize_text_field( (string) $input['license_domain'] ) : $current['license_domain'];
        $out['license_last_check'] = array_key_exists( 'license_last_check', $input )
            ? (int) $input['license_last_check'] : $current['license_last_check'];

        self::flush_cache();
        return $out;
    }

    /**
     * Invoice trigger: 'checkout' | 'paid' | 'status:<WooCommerce status slug>'.
     * Legacy values 'processing' / 'completed' map to the status form.
     */
    public static function normalize_trigger( string $t ): string {
        $t = strtolower( trim( $t ) );
        if ( in_array( $t, [ 'processing', 'completed' ], true ) ) {
            return 'status:' . $t;
        }
        if ( strpos( $t, 'status:wc-' ) === 0 ) {
            $t = 'status:' . substr( $t, 10 );
        }
        return $t;
    }

    public static function sanitize_trigger( string $t, string $default ): string {
        $t = self::normalize_trigger( $t );
        if ( in_array( $t, [ 'checkout', 'paid' ], true ) || preg_match( '/^status:[a-z0-9_-]{1,40}$/', $t ) ) {
            return $t;
        }
        return $default;
    }

    /** '#rrggbb' (lower-case) or '' when invalid. */
    public static function hex_color( string $c ): string {
        $c = strtolower( trim( $c ) );
        if ( preg_match( '/^#([0-9a-f]{3})$/', $c, $m ) ) {
            $c = '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        }
        return preg_match( '/^#[0-9a-f]{6}$/', $c ) ? $c : '';
    }

    private static function choice( string $value, array $allowed, string $default ): string {
        $value = sanitize_text_field( $value );
        return in_array( $value, $allowed, true ) ? $value : $default;
    }
}
