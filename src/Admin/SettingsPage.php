<?php

namespace RebizInvoiceBridge\Admin;

use RebizInvoiceBridge\Settings\SettingsRepository;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Registers and renders the plugin settings page in WooCommerce admin menu.
 *
 * Tabs:
 *   general — API connection, invoice settings, appearance, payment, notes
 *   pro     — information about the optional PRO add-on (only while it is
 *             not installed)
 *   add-ons may add tabs via the `rebiz_ib_settings_tabs` filter and render them
 *   on `rebiz_ib_settings_tab_{slug}`; extra general fields go on
 *   `rebiz_ib_settings_general_fields`.
 */
class SettingsPage {

    public function init(): void {
        add_action( 'admin_menu',  [ $this, 'register_menu' ] );
        add_filter( 'plugin_action_links_' . REBIZ_IB_BASENAME, [ $this, 'plugin_action_links' ] );
        add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 2 );
        add_action( 'admin_init',  [ $this, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_notices', [ $this, 'settings_saved_notice' ] );
        add_action( 'admin_notices', [ $this, 'apitest_notice' ] );
        add_action( 'admin_notices', [ $this, 'einvoice_notice' ] );

        // E-invoice checklist (Phase 2D) — manual ticks, own option, no remote calls
        add_action( 'admin_post_rebiz_ib_einvoice_checklist', [ $this, 'save_einvoice_checklist' ] );
        add_action( 'admin_post_rebiz_ib_einvoice_dismiss',   [ $this, 'dismiss_einvoice_notice' ] );

        // WooCommerce → Nastavenia → záložka (ako v pôvodnom plugine)
        add_filter( 'woocommerce_settings_tabs_array',        [ $this, 'add_wc_settings_tab' ], 50 );
        add_action( 'woocommerce_settings_tabs_rebiz_ib',          [ $this, 'render_wc_settings_tab' ] );
        add_action( 'woocommerce_update_options_rebiz_ib',         [ $this, 'save_wc_settings_tab' ] );
    }

    public function plugin_action_links( array $links ): array {
        array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=rebiz-ib-settings' ) ) . '">Nastavenia</a>' );
        return $links;
    }

    public function plugin_row_meta( array $meta, string $file ): array {
        if ( $file === REBIZ_IB_BASENAME ) {
            $meta[] = defined( 'REBIZ_IB_PRO_VERSION' )
                ? '<span style="color:#0a6b20">✓ PRO doplnok je aktívny</span>'
                : '<a href="' . esc_url( admin_url( 'admin.php?page=rebiz-ib-settings&tab=pro' ) ) . '">PRO doplnok</a>';
        }
        return $meta;
    }

    public function register_menu(): void {
        add_submenu_page(
            'woocommerce',
            'Rebiz Invoice Bridge',
            'Rebiz Invoice Bridge',
            'manage_woocommerce',
            'rebiz-ib-settings',
            [ $this, 'render' ]
        );
    }

    // -------------------------------------------------------------------------
    // WooCommerce → Nastavenia → záložka "Rebiz Invoice Bridge"
    // -------------------------------------------------------------------------

    public function add_wc_settings_tab( array $tabs ): array {
        $tabs['rebiz_ib'] = 'Rebiz Invoice Bridge';
        return $tabs;
    }

    public function render_wc_settings_tab(): void {
        $s   = SettingsRepository::get();
        $key = esc_attr( SettingsRepository::OPTION_KEY );
        // WC renders its own <form> and Save button — we only output the fields
        $this->render_general_fields( $s, $key );
    }

    public function save_wc_settings_tab(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            return;
        }
        check_admin_referer( 'woocommerce-settings' ); // WooCommerce settings form nonce
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field is sanitized individually in SettingsRepository::sanitize().
        $raw = isset( $_POST[ SettingsRepository::OPTION_KEY ] ) ? (array) wp_unslash( $_POST[ SettingsRepository::OPTION_KEY ] ) : [];
        update_option( SettingsRepository::OPTION_KEY, SettingsRepository::sanitize( $raw ) );
        SettingsRepository::flush_cache();
    }

    public function register_settings(): void {
        register_setting( 'rebiz_ib_settings_group', SettingsRepository::OPTION_KEY, [ SettingsRepository::class, 'sanitize' ] );
    }

    /**
     * Notices are limited to the screens where the plugin is used: its own
     * pages, its WooCommerce settings tab and the WooCommerce order screens.
     */
    private static function is_plugin_screen(): bool {
        $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
        if ( ! $screen ) {
            return false;
        }
        $id = (string) $screen->id;
        if ( strpos( $id, 'woocommerce_page_rebiz-ib-' ) === 0
            || in_array( $id, [ 'woocommerce_page_wc-orders', 'edit-shop_order', 'shop_order' ], true ) ) {
            return true;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
        return $id === 'woocommerce_page_wc-settings' && sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ) === 'rebiz_ib';
    }

    /**
     * Prominent warning while the Faktúry online test mode is enabled —
     * test documents are deleted by the API after ~5–10 minutes.
     */
    public function apitest_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_plugin_screen() ) {
            return;
        }
        $s = SettingsRepository::get();
        if ( ( $s['enabled'] ?? 'yes' ) !== 'yes' || ( $s['apitest'] ?? 'yes' ) !== 'yes' ) {
            return;
        }
        echo '<div class="notice notice-warning"><p>'
            . '<strong>Rebiz Invoice Bridge:</strong> Integrácia beží v <strong>testovacom režime (apitest)</strong> — '
            . 'vytvorené faktúry sú len testovacie a Faktúry online ich po cca 5–10 minútach automaticky zmaže. '
            . 'Pred ostrým spustením vypnite testovací režim v '
            . '<a href="' . esc_url( admin_url( 'admin.php?page=rebiz-ib-settings' ) ) . '">nastaveniach pluginu</a>.'
            . '</p></div>';
    }

    /**
     * E-invoice onboarding reminder (Phase 2D) — shown from 1.10.2026 until
     * 1.1.2027 while checklist items are unticked; dismissible per user.
     */
    public function einvoice_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_plugin_screen() ) {
            return;
        }
        $now = time();
        if ( $now < strtotime( '2026-10-01' ) || $now >= strtotime( '2027-01-01' ) ) {
            return;
        }
        if ( get_user_meta( get_current_user_id(), 'rebiz_ib_einvoice_notice_dismissed', true ) ) {
            return;
        }
        $done = (array) get_option( 'rebiz_ib_einvoice_checklist', [] );
        if ( count( array_filter( $done ) ) >= count( self::einvoice_items() ) ) {
            return;
        }
        $dismiss = wp_nonce_url( admin_url( 'admin-post.php?action=rebiz_ib_einvoice_dismiss' ), 'rebiz_ib_einvoice_dismiss' );
        echo '<div class="notice notice-warning"><p>'
            . '<strong>Rebiz Invoice Bridge:</strong> Od 1.1.2027 je povinná e-fakturácia (eFaktúra). '
            . 'Skontrolujte <a href="' . esc_url( admin_url( 'admin.php?page=rebiz-ib-settings' ) ) . '">checklist prípravy</a> — '
            . 'niektoré kroky ešte nie sú označené. '
            . '<a href="' . esc_url( $dismiss ) . '" style="margin-left:8px">Skryť toto upozornenie</a>.'
            . '</p></div>';
    }

    public function dismiss_einvoice_notice(): void {
        check_admin_referer( 'rebiz_ib_einvoice_dismiss' );
        if ( current_user_can( 'manage_woocommerce' ) ) {
            update_user_meta( get_current_user_id(), 'rebiz_ib_einvoice_notice_dismissed', 1 );
        }
        wp_safe_redirect( wp_get_referer() ?: admin_url() );
        exit;
    }

    public function settings_saved_notice(): void {
        $notice = get_transient( 'rebiz_ib_admin_notice' );
        if ( ! $notice ) {
            return;
        }
        delete_transient( 'rebiz_ib_admin_notice' );
        $class = $notice['type'] === 'success' ? 'notice-success' : 'notice-error';
        echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
    }

    // -------------------------------------------------------------------------
    // Page render
    // -------------------------------------------------------------------------

    public function render(): void {
        $tabs = $this->get_tabs();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only tab switch, no state change.
        $tab  = sanitize_key( wp_unslash( $_GET['tab'] ?? 'general' ) );
        if ( ! isset( $tabs[ $tab ] ) ) {
            $tab = 'general';
        }
        $s = SettingsRepository::get();
        ?>
        <div class="wrap rebiz-ib-wrap">
            <h1>Rebiz Invoice Bridge</h1>
            <?php $this->render_tabs( $tabs, $tab ); ?>

            <?php if ( $tab === 'general' ) : ?>
                <?php $this->render_general_tab( $s ); ?>
            <?php elseif ( $tab === 'pro' ) : ?>
                <?php $this->render_pro_info_tab(); ?>
            <?php else : ?>
                <?php do_action( 'rebiz_ib_settings_tab_' . $tab ); ?>
            <?php endif; ?>

            <?php $this->render_feedback_footer(); ?>
        </div>
        <?php
    }

    // -------------------------------------------------------------------------
    // Tabs
    // -------------------------------------------------------------------------

    /**
     * @return array<string,string> slug => label
     */
    private function get_tabs(): array {
        $tabs = [ 'general' => 'Faktúry online' ];
        $tabs = (array) apply_filters( 'rebiz_ib_settings_tabs', $tabs );
        if ( ! defined( 'REBIZ_IB_PRO_VERSION' ) ) {
            $tabs['pro'] = 'PRO doplnok';
        }
        return $tabs;
    }

    private function render_tabs( array $tabs, string $active ): void {
        echo '<nav class="nav-tab-wrapper">';
        foreach ( $tabs as $slug => $label ) {
            $url   = admin_url( 'admin.php?page=rebiz-ib-settings&tab=' . $slug );
            $class = $slug === $active ? 'nav-tab nav-tab-active' : 'nav-tab';
            if ( $slug === 'pro' && $active !== 'pro' ) {
                $class .= ' rebiz-ib-tab-pro';
            }
            echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
        }
        echo '</nav>';
    }

    // -------------------------------------------------------------------------
    // General tab
    // -------------------------------------------------------------------------

    private function render_general_tab( array $s ): void {
        $key = esc_attr( SettingsRepository::OPTION_KEY );
        ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'rebiz_ib_settings_group' ); ?>
            <?php $this->render_general_fields( $s, $key ); ?>
            <?php submit_button( 'Uložiť nastavenia' ); ?>
        </form>

        <?php $this->render_einvoice_checklist(); ?>
        <?php
    }

    /**
     * Checklist items for the e-invoice onboarding card (Phase 2D).
     */
    private static function einvoice_items(): array {
        return [
            'vat'      => 'Zistite, či ste platca DPH — od 1. 1. 2027 platitelia DPH vystavujú tuzemským firmám (B2B) e-faktúry; prijímať ich musia všetci podnikatelia.',
            'account'  => 'Máte účet vo Faktúrach online (faktury-online.com) a v konte ste dokončili aktiváciu služby E-faktúra (aktivácia cez API nie je možná).',
            'postman'  => 'Na portáli Finančnej správy ste pri svojom DIČ zvolili Faktúry online ako sprostredkovateľa (digitálny poštár).',
            'test'     => 'V detaile objednávky ste na jednej B2B faktúre vyskúšali „Skontrolovať“ — kontrola nič neodosiela ani nemíňa kredit.',
            'live'     => 'Viete, že faktúry vytvorené cez API sa do siete Peppol NEODOSIELAJÚ samé — pošlete ich tlačidlom „Odoslať e-faktúru“ (alebo automaticky s PRO doplnkom).',
        ];
    }

    /**
     * "Príprava na e-faktúru 2027" card — manual checklist stored in the
     * separate option rebiz_ib_einvoice_checklist. Purely informative UI; the
     * plugin does NOT verify the postman registration and sends nothing.
     * Rendered in both Free and PRO builds, no remote calls.
     */
    private function render_einvoice_checklist(): void {
        $done = (array) get_option( 'rebiz_ib_einvoice_checklist', [] );
        ?>
        <div class="rebiz-ib-card">
            <h2>7. Príprava na e-faktúru 2027</h2>
            <p class="rebiz-ib-section-desc">
                E-faktúru do siete Peppol odosiela Faktúry online na pokyn pluginu (API <code>peppol-send</code>) — pre každý doklad zvlášť.
                Plugin ukazuje stav odoslania až po doručenie odberateľovi. Registráciu na portáli Finančnej správy plugin neoveruje.
            </p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'rebiz_ib_einvoice_checklist' ); ?>
                <input type="hidden" name="action" value="rebiz_ib_einvoice_checklist">
                <ol style="margin:0 0 0 20px;line-height:2">
                    <?php foreach ( self::einvoice_items() as $item_key => $label ) : ?>
                    <li>
                        <label>
                            <input type="checkbox" name="rebiz_ib_einvoice_checklist[<?php echo esc_attr( $item_key ); ?>]" value="1" <?php checked( ! empty( $done[ $item_key ] ) ); ?>>
                            <?php echo esc_html( $label ); ?>
                        </label>
                        <?php if ( $item_key === 'postman' ) : ?>
                            <br><span style="color:#646970;font-size:12px">
                                Portál: <a href="<?php echo esc_url( REBIZ_IB_FS_PORTAL_URL ); ?>" target="_blank" rel="noopener"><?php echo esc_html( REBIZ_IB_FS_PORTAL_URL ); ?></a><br>
                                <?php echo esc_html( REBIZ_IB_EINVOICE_PROVIDERS ); ?> — postup: <a href="https://www.faktury-online.com/e-faktura/aktivacia-financna-sprava" target="_blank" rel="noopener">návod Faktúr online</a>.
                            </span>
                        <?php endif; ?>
                    </li>
                    <?php endforeach; ?>
                </ol>
                <p style="color:#646970;font-size:12px"><em>Označujete sami — plugin registráciu neoveruje.</em></p>
                <p><em>Nejde o oficiálny plugin ani produkt Faktúr online; ide o riešenie tretej strany využívajúce API Faktúr online.</em></p>
                <?php submit_button( 'Uložiť checklist', 'secondary' ); ?>
            </form>
        </div>
        <?php
    }

    /**
     * Persist the e-invoice checklist (admin-post handler, own option).
     */
    public function save_einvoice_checklist(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( 'Nedostatočné oprávnenia.', 'Rebiz Invoice Bridge', [ 'response' => 403 ] );
        }
        check_admin_referer( 'rebiz_ib_einvoice_checklist' );

        $raw  = isset( $_POST['rebiz_ib_einvoice_checklist'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['rebiz_ib_einvoice_checklist'] ) ) : [];
        $done = [];
        foreach ( array_keys( self::einvoice_items() ) as $item_key ) {
            $done[ $item_key ] = ! empty( $raw[ $item_key ] ) ? 1 : 0;
        }
        update_option( 'rebiz_ib_einvoice_checklist', $done, false );

        wp_safe_redirect( admin_url( 'admin.php?page=rebiz-ib-settings&rebiz_ib_checklist=saved' ) );
        exit;
    }

    private function render_general_fields( array $s, string $key ): void {
        $api_ready = ! empty( $s['api_email'] ) && ! empty( $s['api_key'] ) && ! empty( $s['supplier_id'] );
        ?>
        <div class="rebiz-ib-hero">
            <h2>Fakturácia cez Faktúry online API</h2>
            <p>V detaile objednávky vytvoríte faktúru vo Faktúrach online jedným kliknutím a stiahnete jej PDF — bez limitu počtu faktúr.</p>
            <div class="rebiz-ib-status">
                <span class="rebiz-ib-badge <?php echo class_exists( 'WooCommerce' ) ? 'rebiz-ib-ok' : 'rebiz-ib-warn'; ?>"><?php echo class_exists( 'WooCommerce' ) ? 'WooCommerce aktívny' : 'WooCommerce chýba'; ?></span>
                <span class="rebiz-ib-badge <?php echo $api_ready ? 'rebiz-ib-ok' : 'rebiz-ib-warn'; ?>"><?php echo $api_ready ? 'API nastavené' : 'Chýbajú API údaje'; ?></span>
                <span class="rebiz-ib-badge <?php echo $s['apitest'] === 'yes' ? 'rebiz-ib-warn' : 'rebiz-ib-ok'; ?>"><?php echo $s['apitest'] === 'yes' ? 'Testovací režim' : 'Produkčný režim'; ?></span>
                <span class="rebiz-ib-badge rebiz-ib-ok">Bezpečné PDF — bez ukladania na hosting</span>
            </div>
        </div>

            <?php $this->card( '1. API pripojenie', 'Základné prihlasovacie údaje z účtu Faktúry online.' ); ?>
            <table class="form-table">
                <tr><th>Zapnúť integráciu <?php $this->print_tip( 'Ak je vypnuté, faktúry sa nevytvárajú, ale nastavenia ostanú.' ); ?></th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[enabled]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[enabled]" value="yes" <?php checked( $s['enabled'], 'yes' ); ?>> Áno</label></td></tr>
                <tr><th>API email <?php $this->print_tip( 'Email na prihlásenie do Faktúry online.' ); ?></th><td><input class="regular-text" type="email" name="<?php echo esc_attr( $key ); ?>[api_email]" value="<?php echo esc_attr( $s['api_email'] ); ?>"></td></tr>
                <tr><th>API kľúč <?php $this->print_tip( 'Kľúč nájdete v nastaveniach Faktúry online → API.' ); ?></th><td><input class="regular-text" type="password" name="<?php echo esc_attr( $key ); ?>[api_key]" value="<?php echo esc_attr( $s['api_key'] ); ?>"></td></tr>
                <tr><th>ID dodávateľa (d_id) <?php $this->print_tip( 'ID firmy vo Faktúry online. Nájdete ho v nastaveniach účtu.' ); ?></th><td><input class="regular-text" type="text" name="<?php echo esc_attr( $key ); ?>[supplier_id]" value="<?php echo esc_attr( $s['supplier_id'] ); ?>"></td></tr>
                <tr><th>Testovací režim <?php $this->print_tip( 'Počas testovania nechajte zapnuté. Pred ostrým spustením vypnúť.' ); ?></th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[apitest]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[apitest]" value="yes" <?php checked( $s['apitest'], 'yes' ); ?>> Áno (apitest)</label><p class="description" style="color:#7a4d00">⚠ Testovacie doklady Faktúry online automaticky maže po cca 5–10 minútach.</p></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php $this->card( '2. Vystavenie faktúry', 'Aký doklad sa vytvorí. Faktúru vytvoríte v detaile objednávky tlačidlom „Vytvoriť faktúru“.' ); ?>
            <?php if ( ! defined( 'REBIZ_IB_PRO_VERSION' ) ) : ?>
                <p class="description" style="margin:-4px 0 8px">Automatické vystavenie (pri odoslaní objednávky, zaplatení alebo zmene stavu) a odkaz na faktúru v e-maile zákazníkovi pridáva voliteľný <a href="<?php echo esc_url( admin_url( 'admin.php?page=rebiz-ib-settings&tab=pro' ) ); ?>">PRO doplnok</a>.</p>
            <?php else : ?>
                <p class="description" style="margin:-4px 0 8px">Kedy sa faktúra vytvorí automaticky a odkaz v e-maile nastavíte v karte <strong>Automatizácia (PRO)</strong> nižšie.</p>
            <?php endif; ?>
            <table class="form-table">
                <tr><th>Platca DPH <?php $this->print_tip( 'Ak nie ste platcom DPH, vypnite — API by inak zamietlo faktúru (chyba 21) a položky sa posielajú bez p_vat.' ); ?></th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[vat_payer]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[vat_payer]" value="yes" <?php checked( $s['vat_payer'], 'yes' ); ?>> Som platca DPH</label></td></tr>
                <tr><th>Typ dokladu</th><td>
                    <select name="<?php echo esc_attr( $key ); ?>[invoice_type]">
                        <option value="1" <?php selected( $s['invoice_type'], '1' ); ?>>Faktúra</option>
                        <option value="2" <?php selected( $s['invoice_type'], '2' ); ?>>Zálohová faktúra</option>
                        <option value="3" <?php selected( $s['invoice_type'], '3' ); ?>>Dobropis</option>
                        <option value="4" <?php selected( $s['invoice_type'], '4' ); ?>>Ťarchopis</option>
                        <option value="5" <?php selected( $s['invoice_type'], '5' ); ?>>Doklad k prijatej platbe</option>
                    </select></td></tr>
                <tr><th>Splatnosť (dni)</th><td><input type="number" min="0" name="<?php echo esc_attr( $key ); ?>[due_days]" value="<?php echo esc_attr( $s['due_days'] ); ?>"></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php $this->card( '3. Vzhľad faktúry', 'Štýl, jazyk, logo a pečiatka.' ); ?>
            <table class="form-table">
                <tr><th>Štýl faktúry</th><td><select name="<?php echo esc_attr( $key ); ?>[invoice_style]">
                    <?php foreach ( ['styl_1','styl_2','styl_3','styl_4','styl_5','styl_6','styl_7'] as $style ) : ?>
                        <option value="<?php echo esc_attr( $style ); ?>" <?php selected( $s['invoice_style'], $style ); ?>><?php echo esc_html( $style . ( $style === 'styl_7' ? ' (dizajnérska)' : '' ) ); ?></option>
                    <?php endforeach; ?>
                </select></td></tr>
                <tr><th>Jazyk</th><td><select name="<?php echo esc_attr( $key ); ?>[language]">
                    <?php foreach ( ['SK','CS','EN','DE','FR','ES','IT','HU','PL','RU','NO','DK'] as $lang ) : ?>
                        <option value="<?php echo esc_attr( $lang ); ?>" <?php selected( $s['language'], $lang ); ?>><?php echo esc_html( $lang ); ?></option>
                    <?php endforeach; ?>
                </select></td></tr>
                <tr><th>Logo</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[show_logo]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[show_logo]" value="yes" <?php checked( $s['show_logo'], 'yes' ); ?>> Zobraziť</label></td></tr>
                <tr><th>Pečiatka</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[show_stamp]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[show_stamp]" value="yes" <?php checked( $s['show_stamp'], 'yes' ); ?>> Zobraziť</label></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php $this->card( '4. Platba, QR a zaokrúhlenie', '' ); ?>
            <table class="form-table">
                <tr><th>QR kód</th><td><select name="<?php echo esc_attr( $key ); ?>[qr]">
                    <option value="0" <?php selected( $s['qr'], '0' ); ?>>nezobraziť</option>
                    <option value="1" <?php selected( $s['qr'], '1' ); ?>>Pay by square</option>
                    <option value="2" <?php selected( $s['qr'], '2' ); ?>>SPD formát</option>
                    <option value="3" <?php selected( $s['qr'], '3' ); ?>>EPC formát</option>
                </select></td></tr>
                <tr><th>Typ úhrady</th><td><select name="<?php echo esc_attr( $key ); ?>[payment_default]">
                    <option value="auto"       <?php selected( $s['payment_default'], 'auto' ); ?>>automaticky podľa WooCommerce</option>
                    <option value="prevod"     <?php selected( $s['payment_default'], 'prevod' ); ?>>prevod</option>
                    <option value="poukazka"   <?php selected( $s['payment_default'], 'poukazka' ); ?>>poukážka</option>
                    <option value="dobierka"   <?php selected( $s['payment_default'], 'dobierka' ); ?>>dobierka</option>
                    <option value="pokladna"   <?php selected( $s['payment_default'], 'pokladna' ); ?>>pokladňa</option>
                    <option value="karta"      <?php selected( $s['payment_default'], 'karta' ); ?>>karta</option>
                    <option value="eprovider"  <?php selected( $s['payment_default'], 'eprovider' ); ?>>internetový platobný poskytovateľ</option>
                    <option value="hotovost"   <?php selected( $s['payment_default'], 'hotovost' ); ?>>hotovosť</option>
                    <option value="zapocet"   <?php selected( $s['payment_default'], 'zapocet' ); ?>>zápočet</option>
                    <option value="ina"        <?php selected( $s['payment_default'], 'ina' ); ?>>iná</option>
                </select></td></tr>
                <tr><th>Zaokrúhlenie</th><td><select name="<?php echo esc_attr( $key ); ?>[rounding]">
                    <option value="0" <?php selected( $s['rounding'], '0' ); ?>>žiadne</option>
                    <option value="1" <?php selected( $s['rounding'], '1' ); ?>>hore</option>
                    <option value="2" <?php selected( $s['rounding'], '2' ); ?>>dole</option>
                    <option value="3" <?php selected( $s['rounding'], '3' ); ?>>na 5 centov</option>
                </select></td></tr>
                <tr><th>Vynechať zo štatistiky</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[omit_stats]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[omit_stats]" value="yes" <?php checked( $s['omit_stats'], '1' ); ?>> Áno</label></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php $this->card( '5. Zákazník', 'Prenos kontaktných údajov z objednávky na faktúru.' ); ?>
            <table class="form-table">
                <tr><th>Email zákazníka</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[send_customer_email]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[send_customer_email]" value="yes" <?php checked( $s['send_customer_email'], 'yes' ); ?>> Prenášať</label></td></tr>
                <tr><th>Telefón zákazníka</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[send_customer_phone]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[send_customer_phone]" value="yes" <?php checked( $s['send_customer_phone'], 'yes' ); ?>> Prenášať</label></td></tr>
                <tr><th>Telefón ako vlastné pole</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[phone_as_custom_field]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[phone_as_custom_field]" value="yes" <?php checked( $s['phone_as_custom_field'], 'yes' ); ?>> Áno</label></td></tr>
                <tr><th>Email aj ako vlastné pole</th><td><label><input type="hidden" name="<?php echo esc_attr( $key ); ?>[email_as_custom_field]" value=""><input type="checkbox" name="<?php echo esc_attr( $key ); ?>[email_as_custom_field]" value="yes" <?php checked( $s['email_as_custom_field'], 'yes' ); ?>> Áno</label></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php $this->card( '6. Poznámky', 'Texty na faktúre a interná poznámka.' ); ?>
            <table class="form-table">
                <tr><th>Poznámka nad položkami</th><td><textarea class="large-text" rows="2" name="<?php echo esc_attr( $key ); ?>[note_above]"><?php echo esc_textarea( $s['note_above'] ); ?></textarea></td></tr>
                <tr><th>Poznámka pod položkami</th><td><textarea class="large-text" rows="2" name="<?php echo esc_attr( $key ); ?>[note_below]"><?php echo esc_textarea( $s['note_below'] ); ?></textarea></td></tr>
                <tr><th>Interná poznámka — prefix</th><td><input class="regular-text" type="text" name="<?php echo esc_attr( $key ); ?>[internal_note_prefix]" value="<?php echo esc_attr( $s['internal_note_prefix'] ); ?>"></td></tr>
            </table>
            <?php $this->card_end(); ?>

            <?php
            /**
             * Add-ons render extra setting cards inside the same form.
             *
             * @param array  $s   current settings
             * @param string $key option key used in field names
             */
            do_action( 'rebiz_ib_settings_general_fields', $s, $key );
            if ( ! defined( 'REBIZ_IB_PRO_VERSION' ) ) {
                $this->render_pro_preview();
            }
            ?>

        <?php
    }

    // -------------------------------------------------------------------------
    // PRO add-on information (settings page only — WP.org guideline 11)
    // -------------------------------------------------------------------------

    /**
     * Free core only: read-only preview of what the optional PRO add-on adds.
     * Pure markup — no PRO code, controls are disabled and have no name, so
     * nothing is submitted (WP.org guidelines 5 and 11: own settings page).
     */
    private function render_pro_preview(): void {
        $pro_tab = admin_url( 'admin.php?page=rebiz-ib-settings&tab=pro' );
        $badge   = '<span class="rebiz-ib-pro-badge">🔒 PRO</span>';
        ?>
        <div class="rebiz-ib-card rebiz-ib-pro-preview">
            <h2>Automatizácia <?php echo wp_kses_post( $badge ); ?></h2>
            <p class="rebiz-ib-section-desc">Dostupné s voliteľným doplnkom Rebiz Invoice Bridge PRO. Tento plugin funguje aj bez neho — faktúry vystavujete tlačidlom v detaile objednávky.</p>
            <table class="form-table">
                <tr><th>Automaticky vytvoriť faktúru</th><td><select disabled><option>po zaplatení objednávky / pri zmene stavu (napr. Spracováva sa)</option></select></td></tr>
                <tr><th>E-mail s faktúrou</th><td><label><input type="checkbox" disabled checked> Poslať zákazníkovi e-mail s odkazom na faktúru hneď po jej vytvorení</label></td></tr>
                <tr><th>E-faktúra (Peppol)</th><td><label><input type="checkbox" disabled checked> Automaticky odoslať B2B faktúry a dobropisy a sledovať doručenie</label></td></tr>
                <tr><th>Dobropisy</th><td><label><input type="checkbox" disabled checked> Pri refunde vystaviť dobropis automaticky</label></td></tr>
                <tr><th>Kuriérske exporty</th><td><span class="rebiz-ib-muted">GLS, Packeta, DPD, PPL, Slovenská a Česká pošta (CSV)</span></td></tr>
            </table>
            <p><a class="button" href="<?php echo esc_url( $pro_tab ); ?>">Čo obsahuje PRO doplnok →</a></p>
        </div>
        <?php
    }

    private function render_pro_info_tab(): void {
        ?>
        <div class="rebiz-ib-card rebiz-ib-upgrade-card">
            <h2>Rebiz Invoice Bridge PRO — voliteľný doplnok</h2>
            <p class="rebiz-ib-section-desc">Tento plugin je plne funkčný sám o sebe: faktúry vystavujete ručne v detaile objednávky, bez obmedzenia počtu. PRO je samostatný platený doplnok pre e-shopy, ktoré chcú fakturáciu zautomatizovať.</p>

            <table class="rebiz-ib-compare-table">
                <thead><tr><th></th><th>Tento plugin</th><th>+ PRO doplnok</th></tr></thead>
                <tbody>
                    <tr><td>Vystavenie faktúry cez API Faktúr online</td><td>ručne, bez limitu</td><td>automaticky pri objednávke / platbe / zmene stavu</td></tr>
                    <tr><td>PDF faktúry v administrácii</td><td>✅</td><td>✅</td></tr>
                    <tr><td>E-faktúra (Peppol)</td><td>ručne: kontrola, odoslanie, stav</td><td>automaticky pre B2B faktúry a dobropisy + sledovanie doručenia</td></tr>
                    <tr><td>Odkaz na faktúru v e-maile zákazníkovi</td><td>—</td><td>✅</td></tr>
                    <tr><td>Dobropis pri refunde</td><td>—</td><td>✅ automaticky</td></tr>
                    <tr><td>Fronta s opakovaním a prehľad chybných faktúr</td><td>—</td><td>✅</td></tr>
                    <tr><td>Kuriérske CSV exporty (GLS, Packeta, DPD, PPL, Pošta SK/CZ)</td><td>—</td><td>✅</td></tr>
                </tbody>
            </table>

            <p style="margin-top:20px">
                <a href="<?php echo esc_url( REBIZ_IB_PRICING_URL ); ?>" target="_blank" rel="noopener" class="button button-primary">Viac o PRO doplnku &rarr;</a>
            </p>
            <p class="description">PRO sa inštaluje ako samostatný plugin popri tomto plugine; nastavenia aj vystavené faktúry zostávajú.</p>
        </div>
        <?php
    }

    // -------------------------------------------------------------------------
    // UI helpers
    // -------------------------------------------------------------------------

    private function card( string $title, string $desc ): void {
        echo '<div class="rebiz-ib-card"><h2>' . esc_html( $title ) . '</h2>';
        if ( $desc ) {
            echo '<p class="rebiz-ib-section-desc">' . esc_html( $desc ) . '</p>';
        }
    }

    private function card_end(): void {
        echo '</div>';
    }

    private function print_tip( string $text ): void {
        echo ' <span class="rebiz-ib-tip" tabindex="0">?<span class="rebiz-ib-tip-text">' . esc_html( $text ) . '</span></span>';
    }

    private function render_feedback_footer(): void {
        $subject = rawurlencode( 'Rebiz Invoice Bridge ' . REBIZ_IB_VERSION . ' — podnet od ' . wp_parse_url( home_url(), PHP_URL_HOST ) );
        $mailto  = 'mailto:support@invoice-bridge.com?subject=' . $subject;
        echo '<p style="margin-top:24px;color:#646970;font-size:12px">'
            . 'Rebiz Invoice Bridge v' . esc_html( REBIZ_IB_VERSION ) . ' &nbsp;·&nbsp; '
            . '<a href="' . esc_url( $mailto ) . '">Návrh na vylepšenie alebo nahlásenie chyby</a>'
            . ' &nbsp;·&nbsp; <a href="https://invoice-bridge.com/terms" target="_blank" rel="noopener">Obchodné podmienky</a>'
            . ' &nbsp;·&nbsp; '
            . '<em>Nejde o oficiálny plugin ani produkt Faktúr online a nevzniká v spolupráci so spoločnosťou ISSET, s.r.o. (prevádzkovateľ Faktúr online) ani s jej podporou; ide o riešenie tretej strany využívajúce API Faktúr online.</em>'
            . '</p>'
            . '<p style="margin-top:6px;color:#a0a5ab;font-size:11px">'
            . '⚠ Za správnosť nastavení, obsah faktúr a údajov na kuriérskych štítkoch zodpovedá výlučne prevádzkovateľ e-shopu. Plugin je technická pomôcka — každý doklad a stav e-faktúry si skontrolujte; neručíme za daňovú ani právnu správnosť dokladov ani za ich doručenie.'
            . '</p>';
    }

    /**
     * Settings CSS — only on the plugin's own admin pages and its
     * WooCommerce → Settings tab.
     */
    public function enqueue_assets( string $hook ): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
        $wc_tab = $hook === 'woocommerce_page_wc-settings' && sanitize_key( wp_unslash( $_GET['tab'] ?? '' ) ) === 'rebiz_ib';
        if ( strpos( $hook, 'woocommerce_page_rebiz-ib-' ) !== 0 && ! $wc_tab ) {
            return;
        }
        wp_enqueue_style( 'rebiz-ib-admin', REBIZ_IB_URL . 'assets/css/admin.css', [], REBIZ_IB_VERSION );
    }
}
