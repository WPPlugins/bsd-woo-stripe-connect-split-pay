<?php

// phpcs:ignoreFile
defined( 'ABSPATH' ) || exit;
global $bsd_sca, $wpdb;
$table_prefix = $wpdb->prefix;
$table_name = $table_prefix . SPP_CONNECTED_ID_TABLE;
$connected_account_query = "SELECT * FROM " . $table_name . " ORDER BY bsd_connected_id ASC";
$connected_account_results = $wpdb->get_results( $connected_account_query, ARRAY_A );
$woocommerce_stripe_settings = get_option( "woocommerce_stripe_settings" );
$bsd_split_pay_stripe_connect_woo_stripe_connected_account = get_option( 'bsd_split_pay_stripe_connect_woo_stripe_connected_account' );
// 3.7.5: the store's active Stripe mode — used to filter the account
// dropdowns so only same-mode (plus legacy/undetected) vendor accounts show.
$spp_active_mode = ( !empty( $bsd_sca ) ? $bsd_sca->active_stripe_mode() : '' );
$level = 'global';
// 3.8.0: per-business dual-mode dropdown. ONE option appears only when exact ids
// are natively the same or explicitly paired; email/name are display labels, never
// financial identity. data-live/data-test feed the Select2 mode indicators.
// Resolution is repeated at transfer time as a final fail-closed boundary.
//
// Rollback-safety / preserve-exact (a hard 3.8.0 requirement): the option for the
// business that owns the CURRENTLY-SAVED id keeps value = that saved id VERBATIM, so
// re-saving without changing the vendor writes a byte-identical row (zero mutation —
// an older plugin version reads it unchanged). Every OTHER business defaults to its
// active-mode id (fallback other mode) — exactly what an older version would store.
// A saved id that maps to no known business is preserved as its own option so a save
// can never wipe the mapping.
// 3.8.0.x (audit): the public spp_get_stored_accounts filter contract is threaded
// through the rebuilt dropdown — integrations scope the RAW account rows and the
// dual-mode grouping is built from what survives. (Pre-fix, the filter ran on a
// variable this partial never used again — a silent no-op plus a wasted query.)
// Note the filter now receives rows for BOTH modes (each row carries
// bsd_account_mode); the dropdown itself is dual-mode, so mode-scoping is no
// longer the partial's job.
$spp_conn_accounts = null;
if ( class_exists( '\\SplitPay\\Core\\ConnectedAccounts' ) ) {
    $spp_conn_accounts = new \SplitPay\Core\ConnectedAccounts();
    $spp_account_rows = apply_filters( 'spp_get_stored_accounts', $spp_conn_accounts->getStoredAccounts(), $level );
    $spp_vendors = $spp_conn_accounts->vendorsByMode( ( is_array( $spp_account_rows ) ? $spp_account_rows : array() ) );
} else {
    $spp_vendors = array();
}
// storedId (any mode) → its vendor entry, so a saved id resolves to a business (for
// preserve-exact, the duplicate-business advisory, and the connect-links notice).
$spp_id_to_vendor = array();
foreach ( $spp_vendors as $spp_v ) {
    foreach ( array('live', 'test', 'unknown') as $spp_slot ) {
        $spp_aid = (string) ($spp_v[$spp_slot] ?? '');
        if ( $spp_aid !== '' ) {
            $spp_id_to_vendor[$spp_aid] = $spp_v;
        }
    }
}
$spp_readiness = ( class_exists( '\\SplitPay\\Core\\ReadinessEvaluator' ) ? \SplitPay\Core\ReadinessEvaluator::local( $spp_active_mode ) : array(
    'recipients' => array(),
) );
$spp_vendor_options = function ( $selectedStoredId ) use(
    $spp_vendors,
    $spp_id_to_vendor,
    $spp_active_mode,
    $spp_readiness,
    $spp_conn_accounts
) {
    $selectedStoredId = trim( (string) $selectedStoredId );
    $selectedVendorKey = ( isset( $spp_id_to_vendor[$selectedStoredId] ) ? (string) $spp_id_to_vendor[$selectedStoredId]['key'] : '' );
    $html = '<option value="">' . esc_html__( 'Select', 'bsd-woo-stripe-connect-split-pay' ) . '</option>';
    $matched = false;
    foreach ( $spp_vendors as $v ) {
        $live = (string) ($v['live'] ?? '');
        $test = (string) ($v['test'] ?? '');
        $unk = (string) ($v['unknown'] ?? '');
        $mode = ( $spp_active_mode === 'test' ? 'test' : 'live' );
        $strictIdentity = $spp_conn_accounts instanceof \SplitPay\Core\ConnectedAccounts && $spp_conn_accounts->strictRecipientCatalogRequired( $mode );
        if ( !$strictIdentity && $spp_conn_accounts instanceof \SplitPay\Core\ConnectedAccounts ) {
            foreach ( array($live, $test, $unk) as $candidateId ) {
                if ( $candidateId !== '' && $spp_conn_accounts->recipientResolutionExplicitlyOptedIn( $candidateId, $mode ) ) {
                    $strictIdentity = true;
                    break;
                }
            }
        }
        $isUnpaired = false;
        if ( $strictIdentity ) {
            $routableId = \SplitPay\Core\ConnectedAccounts::accountIdForVendorMode( $v, $mode );
            $oppositeId = ( $mode === 'test' ? $live : $test );
            $isUnpaired = $routableId === '' && $oppositeId !== '' && $unk === '';
            // Preserve an already-saved opposite-mode value, but do not offer it as a
            // new selection after this exact recipient opted into strict pairing.
            $default = ( $routableId !== '' ? $routableId : $oppositeId );
        } elseif ( $spp_active_mode === 'test' ) {
            // Exact 3.8.3 default: prefer the active mode, then the opposite mode,
            // then a legacy row. Runtime resolution retains its email/name fallback.
            $default = ( $test !== '' ? $test : (( $live !== '' ? $live : $unk )) );
        } else {
            $default = ( $live !== '' ? $live : (( $test !== '' ? $test : $unk )) );
        }
        if ( $default === '' ) {
            continue;
        }
        $isSelectedVendor = $selectedVendorKey !== '' && (string) $v['key'] === $selectedVendorKey;
        // Preserve-exact: the saved business keeps its SAVED id; others use active-mode id.
        $value = ( $isSelectedVendor ? $selectedStoredId : $default );
        $name = (string) ($v['name'] ?? '');
        $email = (string) ($v['email'] ?? '');
        $label = ( $name !== '' ? $name : (( $email !== '' ? $email : $value )) );
        $text = ( $name !== '' && $email !== '' ? $name . ' - ' . $email : $label );
        $sel = ( $isSelectedVendor ? " selected='selected'" : '' );
        if ( $isSelectedVendor ) {
            $matched = true;
        }
        $title = 'Live: ' . (( $live !== '' ? $live : '—' )) . '  ·  Test: ' . (( $test !== '' ? $test : '—' ));
        if ( $strictIdentity ) {
            $effective_id = ( $isUnpaired ? '' : $routableId );
            $capability = ( $isUnpaired ? 'unpaired' : (string) ($spp_readiness['recipients'][$effective_id]['capability'] ?? 'unknown') );
        } else {
            // Exact 3.8.3 readiness identity: a missing active-mode id falls back to
            // the value the legacy dropdown would save.
            $effective_id = ( $spp_active_mode === 'test' ? ( $test !== '' ? $test : $value ) : (( $live !== '' ? $live : $value )) );
            $capability = (string) ($spp_readiness['recipients'][$effective_id]['capability'] ?? 'unknown');
        }
        if ( $strictIdentity && $isUnpaired ) {
            $text .= ( $isSelectedVendor ? sprintf( 
                /* translators: %s: Stripe mode label, Test or Live. */
                __( ' — saved; not paired for %s mode', 'bsd-woo-stripe-connect-split-pay' ),
                ucfirst( $mode )
             ) : sprintf( 
                /* translators: %s: Stripe mode label, Test or Live. */
                __( ' — not paired for %s mode', 'bsd-woo-stripe-connect-split-pay' ),
                ucfirst( $mode )
             ) );
        } elseif ( $capability === 'inactive' ) {
            $text .= ( $isSelectedVendor ? __( ' — saved; transfers inactive', 'bsd-woo-stripe-connect-split-pay' ) : __( ' — transfers inactive', 'bsd-woo-stripe-connect-split-pay' ) );
        } elseif ( $capability !== 'active' ) {
            $text .= __( ' — readiness unknown', 'bsd-woo-stripe-connect-split-pay' );
        }
        // A definitively inactive account cannot be introduced as a new choice.
        // Its already-saved row remains selected and enabled so a normal Save never
        // silently erases merchant routing.
        $disabled = ( $strictIdentity ? ( ($capability === 'inactive' || $isUnpaired) && !$isSelectedVendor ? ' disabled="disabled"' : '' ) : (( $capability === 'inactive' && !$isSelectedVendor ? ' disabled="disabled"' : '' )) );
        $html .= sprintf(
            '<option value="%s" data-name="%s" data-email="%s" data-live="%s" data-test="%s" data-readiness="%s" title="%s"%s%s>%s</option>',
            esc_attr( $value ),
            esc_attr( $label ),
            esc_attr( $email ),
            esc_attr( $live ),
            esc_attr( $test ),
            esc_attr( $capability ),
            esc_attr( $title ),
            $sel,
            $disabled,
            esc_html( $text )
        );
    }
    if ( !$matched && $selectedStoredId !== '' ) {
        // Saved id belongs to no known business (unsynced / deleted) — preserve it
        // verbatim so a save never wipes the mapping.
        $html = sprintf( '<option value="%s" data-readiness="unknown" selected=\'selected\'>%s</option>', esc_attr( $selectedStoredId ), esc_html( $selectedStoredId ) . esc_html__( ' — saved; readiness unknown', 'bsd-woo-stripe-connect-split-pay' ) ) . $html;
    }
    return $html;
};
$need_to_gray_tabs = ( !empty( $bsd_sca ) && $bsd_sca->is_stripe_enabled_and_configured() ? '' : 'grayed-tab' );
$bsd_spscwt_type = get_option( 'bsd_spscwt_type' );
$bsd_split_pay_stripe_connect_woo_transfer_percentage = get_option( 'bsd_split_pay_stripe_connect_woo_transfer_percentage' );
$bsd_spscwt_amount = get_option( 'bsd_spscwt_amount' );
$upgrade_url = SPP_PLUGIN_UPGRADE_URL;
if ( function_exists( 'bsdwcscsp_fs' ) ) {
    $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
}
// 3.8.0 (sc-7214) — when the WCFM membership tier is the commission source, vendor
// products are paid at the vendor's membership %, not these global defaults.
$spp_mp_settings_main = get_option( 'spp_marketplace_settings', array() );
// 3.8.x walling-off: gate on WCFM actually being PRESENT so a stale membership-source
// setting can't show this notice on a non-WCFM store. See MarketplaceRegistry::isActive().
$spp_membership_mode_main = class_exists( '\\SplitPay\\Core\\MarketplaceRegistry' ) && \SplitPay\Core\MarketplaceRegistry::isActive( 'wcfm' ) && is_array( $spp_mp_settings_main ) && ($spp_mp_settings_main['spp_commission_source'] ?? 'manual') === 'wcfm_membership';
// The Advanced tab (options-page.php) renders this same form. Each tab shows its own
// sections and keeps the other tab's fields in the form, hidden, so a save from either
// tab posts the same fields as before and no saved setting is lost.
$spp_main_view = ( isset( $spp_main_view ) && 'advanced' === $spp_main_view ? 'advanced' : 'main' );
$spp_view_attrs = static function ( string $view ) use($spp_main_view) : string {
    return ( $view === $spp_main_view ? '' : ' hidden style="display:none;"' );
};
?>
<div class='bsd-scsp-settings <?php 
echo $need_to_gray_tabs;
?>'>
    <input type='hidden' name='tab_name' value='main'>
    <?php 
settings_fields( 'bsd_scsp_options_main' );
echo '<div class="spp-view-main"' . $spp_view_attrs( 'main' ) . '>';
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal attributes.
$text = sprintf( 
    /* translators: 1: opening documentation link tag, 2: closing link tag. */
    esc_html__( 'The Connected Stripe Account ID should be the Account ID for one of your connected accounts. For questions about how to configure the settings below, please refer to our %1$sDocumentation%2$s.', 'bsd-woo-stripe-connect-split-pay' ),
    '<a href="https://docs.splitpayplugin.com/" target="_blank" rel="noopener noreferrer">',
    '</a>'
 );
echo '<p>' . wp_kses_post( $text ) . ' </p>';
if ( $spp_membership_mode_main ) {
    echo '<div class="notice notice-info inline" style="margin:6px 0 14px;padding:10px 14px;background:#f0f6fc;border-left:4px solid #2271b1;"><p style="margin:0">';
    printf( 
        /* translators: 1: opening link tag, 2: closing link tag. */
        esc_html__( 'Heads up: your commission source is the %1$sWCFM membership tier%2$s, so each marketplace vendor\'s products are paid out at their membership %% automatically. The transfer values below apply only to your own (non-vendor) products and as a fallback.', 'bsd-woo-stripe-connect-split-pay' ),
        '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' ) ) . '">',
        '</a>'
     );
    echo '</p></div>';
}
// 3.8.0: active-mode badge + dual-mode explainer. The public default retains
// the 3.8.3 cross-mode resolver contract. A completed strict catalog replacement
// may require exact pairings for every recipient in this mode.
if ( !empty( $bsd_sca ) ) {
    $spp_strict_mode_ui = $spp_conn_accounts instanceof \SplitPay\Core\ConnectedAccounts && $spp_conn_accounts->strictRecipientCatalogRequired( ( $spp_active_mode === 'test' ? 'test' : 'live' ) );
    echo '<p style="margin:10px 0 4px;">' . $bsd_sca->mode_badge( $spp_active_mode ) . ' <span style="color:#555;font-size:12px;">' . (( $spp_strict_mode_ui ? esc_html__( 'Explicitly paired businesses appear once with Live and Test indicators. An unpaired account cannot be selected for the other mode.', 'bsd-woo-stripe-connect-split-pay' ) : esc_html__( 'Each connected business appears once below with Live and Test indicators. Split Pay automatically pays the account matching each order\'s Stripe mode.', 'bsd-woo-stripe-connect-split-pay' ) )) . '</span></p>';
}
// 3.8.0 (duplicate-business advisory): if 2+ saved rows map to the SAME business,
// the engine deduplicates them to one transfer per order (at the active-mode row's
// value). Non-blocking note; nothing is auto-deleted.
$spp_dupe_names = array();
if ( !empty( $connected_account_results ) && !empty( $spp_id_to_vendor ) ) {
    $spp_seen_keys = array();
    foreach ( $connected_account_results as $spp_row ) {
        $spp_sid = ( isset( $spp_row['bsd_connected_account_id'] ) ? trim( (string) $spp_row['bsd_connected_account_id'] ) : '' );
        if ( $spp_sid === '' || !isset( $spp_id_to_vendor[$spp_sid] ) ) {
            continue;
        }
        $spp_vk = (string) $spp_id_to_vendor[$spp_sid]['key'];
        if ( isset( $spp_seen_keys[$spp_vk] ) ) {
            $spp_vn = (string) (( $spp_id_to_vendor[$spp_sid]['name'] ?: (( $spp_id_to_vendor[$spp_sid]['email'] ?: $spp_vk )) ));
            $spp_dupe_names[$spp_vn] = true;
        }
        $spp_seen_keys[$spp_vk] = true;
    }
}
if ( !empty( $spp_dupe_names ) ) {
    echo '<p style="margin:4px 0 8px;color:#8a5a00;font-size:12px;">' . esc_html( sprintf( 
        /* translators: %s: comma-separated business names. */
        __( 'Note: more than one row maps to the same business (%s). Split Pay sends a single transfer per business per order, at the active-mode row\'s value — consider consolidating these rows.', 'bsd-woo-stripe-connect-split-pay' ),
        implode( ', ', array_keys( $spp_dupe_names ) )
     ) ) . '</p>';
}
/** table started */
?>
    
    <table class="form-table bsd-scsp-settings-table" role="presentation">
        <thead>
        <tr>
            <td scope="row">
                <strong><?php 
esc_html_e( 'Connected Stripe Account ID', 'bsd-woo-stripe-connect-split-pay' );
?></strong>
                <p class="bsd-scsp-helper-text">
					<?php 
printf( 
    /* translators: 1: opening Integrations link tag, 2: closing link tag. */
    esc_html__( 'Manage %1$sIntegrations & Connected Accounts%2$s.', 'bsd-woo-stripe-connect-split-pay' ),
    '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' ) ) . '">',
    '</a>'
 );
?>
                </p>


            </td>
            <td scope="row">
                <strong><?php 
esc_html_e( 'Global Transfer Value', 'bsd-woo-stripe-connect-split-pay' );
?></strong>
                <p class="bsd-scsp-helper-text"><?php 
echo __( "Used if a <a href='https://docs.splitpayplugin.com/features/how-to-transfer-payments/product-level-transfers/' target='_blank' rel='noopener noreferrer'>product-level transfer value</a> is not set.", 'bsd-woo-stripe-connect-split-pay' );
?></p>
            </td>
            <td scope="row">
                <strong><?php 
esc_html_e( 'Global Shipping Transfer Value', 'bsd-woo-stripe-connect-split-pay' );
?></strong>
                <p class="bsd-scsp-helper-text"><?php 
echo __( "Used if a <a href='https://docs.splitpayplugin.com/features/how-to-transfer-shipping-fees/product-level-shipping-transfers' target='_blank' rel='noopener noreferrer'>product-level shipping transfer value</a> is not set.", "bsd-woo-stripe-connect-split-pay" );
?></p>
                <p class="bsd-scsp-helper-text"><?php 
esc_html_e( "Applied to each product's quantity-weighted share of the order's shipping charge — every product's share adds up to exactly the shipping collected.", 'bsd-woo-stripe-connect-split-pay' );
?></p>
            </td>
            <td scope="row"></td>
        </tr>
        </thead>
        <tbody>
		<?php 
if ( empty( $connected_account_results ) ) {
    ?>
            <tr class="bsd_connect_acc_first_row bsd_connect_acc_id_row" data-crow_index="0">
                <td>
                    <div class="bsd_stripe_select_wrapper" style="max-width: 470px;min-width: 470px;">
                        <select name="bsd_split_pay_stripe_connect_woo_stripe_connected_account[0]"
                                id="sspscwsca_select_0" class="sspscwsca_select" style="width: 420px;" data-spp-active-mode="<?php 
    echo esc_attr( $spp_active_mode );
    ?>" data-spp-readiness-managed="1" aria-label="<?php 
    esc_attr_e( 'Connected Stripe account', 'bsd-woo-stripe-connect-split-pay' );
    ?>">
                            <?php 
    // 3.8.0: one option per business with Live/Test lights (preserve-exact
    // value). Every field in the builder is escaped (esc_attr/esc_html),
    // neutralising the Stripe name/email XSS vector noted in 3.7.5 (#8A).
    echo $spp_vendor_options( '' );
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?>
                        </select>
                        <button class="copy_account_id" aria-label="<?php 
    esc_attr_e( 'Copy account ID', 'bsd-woo-stripe-connect-split-pay' );
    ?>" data-select_id="sspscwsca_select_0" type="button">
                            <img src="<?php 
    echo SPP_PLUGIN_URI;
    ?>assets/copy-account-id.svg"
                                 alt="copy-account-id"
                                 title="<?php 
    esc_html_e( "Copy Account ID", "bsd-woo-stripe-connect-split-pay" );
    ?>"/>
                        </button>
                    </div>
                </td>

                <td>

                    <select name="bsd_spscwt_type[0]" class="bsd_spscwt_type" id="bsd_spscwt_type_0" aria-label="<?php 
    esc_attr_e( 'Transfer type', 'bsd-woo-stripe-connect-split-pay' );
    ?>">
                        <option value="percentage"><?php 
    esc_html_e( "Percentage", "bsd-woo-stripe-connect-split-pay" );
    ?></option>
						<?php 
    ?>
                            <option value="amount"
                                    disabled="true"><?php 
    esc_html_e( "Fixed Amount", "bsd-woo-stripe-connect-split-pay" );
    ?></option>
							<?php 
    ?>
                    </select>

					<?php 
    ?>
                        <div class="percentage_wrapper">
                            <input type='number' min='0' max="100" step="1"
                                   id='bsd_split_pay_stripe_connect_woo_transfer_percentage_0'
                                   name='bsd_split_pay_stripe_connect_woo_transfer_percentage[0]' value=""
                                   placeholder="e.g. 10" class="bsd_spscwtp_input "/>

                        </div>


						<?php 
    ?>


					<?php 
    ?>
                        <p class="bsd-scsp-helper-text"><?php 
    esc_html_e( "For Fixed amount transfers, please", 'bsd-woo-stripe-connect-split-pay' );
    ?>
                            <a href="<?php 
    echo esc_url( $upgrade_url );
    ?>"><?php 
    esc_html_e( "Upgrade >", 'bsd-woo-stripe-connect-split-pay' );
    ?></a>.
                        </p>
					<?php 
    ?>

                </td>

                <td>
					<?php 
    ?>
                        <select class="bsd_spscwt_type bsd_shipping_type" disabled="true">
                            <option value="percentage"><?php 
    esc_html_e( "Percentage", "bsd-woo-stripe-connect-split-pay" );
    ?></option>
                            <option value="amount"><?php 
    esc_html_e( "Fixed Amount", "bsd-woo-stripe-connect-split-pay" );
    ?></option>
                        </select>
						<?php 
    ?>


					<?php 
    ?>
                        <div class="percentage_wrapper">
                            <input type='number' min='0' max="100" step="1" placeholder="e.g. 10"
                                   class="bsd_spscwtp_input" disabled="true"/>

                        </div>


						<?php 
    ?>


					<?php 
    ?>
                        <p class="bsd-scsp-helper-text"><?php 
    esc_html_e( "For Shipping transfers, please", 'bsd-woo-stripe-connect-split-pay' );
    ?>
                            <a href="<?php 
    echo esc_url( $upgrade_url );
    ?>"><?php 
    esc_html_e( "Upgrade >", 'bsd-woo-stripe-connect-split-pay' );
    ?></a>.
                        </p>
					<?php 
    ?>

                </td>

                <td>

                    <input type="hidden" name="bsd_connected_acc_action" value="add">


                </td>
            </tr>
		<?php 
} else {
    foreach ( $connected_account_results as $cark => $carv ) {
        if ( !\BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code() ) {
            if ( $cark > 0 ) {
                continue;
            }
        }
        ?>
                <tr class="<?php 
        echo ( $cark == 0 ? "bsd_connect_acc_first_row" : "" );
        ?> bsd_connect_acc_id_row"
                    data-crow_index="<?php 
        echo $cark;
        ?>">
                    <td>
                        <div class="bsd_stripe_select_wrapper" style="max-width: 470px; min-width: 470px;">
                            <select name="bsd_split_pay_stripe_connect_woo_stripe_connected_account[<?php 
        echo $cark;
        ?>]"
                                    id="sspscwsca_select_<?php 
        echo $cark;
        ?>" class="sspscwsca_select" style="width: 420px;" data-spp-active-mode="<?php 
        echo esc_attr( $spp_active_mode );
        ?>" data-spp-readiness-managed="1" aria-label="<?php 
        esc_attr_e( 'Connected Stripe account', 'bsd-woo-stripe-connect-split-pay' );
        ?>">
                                <?php 
        // 3.8.0: one option per business with Live/Test lights. The selected
        // business keeps its SAVED id verbatim (preserve-exact / rollback-safe);
        // an unrecognised saved id is preserved as its own option. Replaces the
        // 3.7.5 "unavailable in <mode>" labelling + the same-mode-only loop.
        echo $spp_vendor_options( ( isset( $carv['bsd_connected_account_id'] ) ? $carv['bsd_connected_account_id'] : '' ) );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        ?>
                            </select>
                            <button class="copy_account_id" aria-label="<?php 
        esc_attr_e( 'Copy account ID', 'bsd-woo-stripe-connect-split-pay' );
        ?>" data-select_id="sspscwsca_select_<?php 
        echo $cark;
        ?>"
                                    type="button">
                                <img src="<?php 
        echo SPP_PLUGIN_URI;
        ?>assets/copy-account-id.svg"
                                     alt="copy-account-id"
                                     title="<?php 
        esc_html_e( "Copy Account ID", "bsd-woo-stripe-connect-split-pay" );
        ?>"/>
                            </button>
                        </div>
                    </td>

                    <td>
                        <select name="bsd_spscwt_type[<?php 
        echo $cark;
        ?>]" class="bsd_spscwt_type"
                                id="bsd_spscwt_type_<?php 
        echo $cark;
        ?>" aria-label="<?php 
        esc_attr_e( 'Transfer type', 'bsd-woo-stripe-connect-split-pay' );
        ?>">
                            <option value="percentage" <?php 
        echo ( "percentage" == $carv["bsd_spscwt_type"] ? "selected='selected'" : "" );
        ?>><?php 
        esc_html_e( "Percentage", "bsd-woo-stripe-connect-split-pay" );
        ?></option>
							<?php 
        ?>
                                <option value="amount" <?php 
        echo ( "amount" == $carv["bsd_spscwt_type"] ? "selected='selected'" : "" );
        ?>
                                        disabled="true"><?php 
        esc_html_e( "Fixed Amount", "bsd-woo-stripe-connect-split-pay" );
        ?></option>
								<?php 
        ?>
                        </select>

						<?php 
        ?>
                            <div class="percentage_wrapper">
                                <input type='number' min='0' max="100" step="1"
                                       id='bsd_split_pay_stripe_connect_woo_transfer_percentage_<?php 
        echo $cark;
        ?>'
                                       name='bsd_split_pay_stripe_connect_woo_transfer_percentage[<?php 
        echo $cark;
        ?>]'
                                       value="<?php 
        echo $carv["bsd_spscwt_percentage_amount"];
        ?>"
                                       placeholder="e.g. 10" class="bsd_spscwtp_input"/>

                            </div>


							<?php 
        ?>



						<?php 
        ?>
                            <p class="bsd-scsp-helper-text"><?php 
        esc_html_e( "For Fixed amount transfers, please", 'bsd-woo-stripe-connect-split-pay' );
        ?>
                                <a href="<?php 
        echo esc_url( $upgrade_url );
        ?>"><?php 
        esc_html_e( "Upgrade >", 'bsd-woo-stripe-connect-split-pay' );
        ?></a>.
                            </p>
						<?php 
        ?>

                    </td>

                    <td>
						<?php 
        ?>
                            <select class="bsd_spscwt_type bsd_shipping_type" disabled="true">
                                <option value="percentage"><?php 
        echo __( "Percentage", 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
                                <option value="amount"><?php 
        echo __( "Fixed Amount", 'bsd-woo-stripe-connect-split-pay' );
        ?></option>
                            </select>
							<?php 
        ?>
						<?php 
        ?>
                            <div class="percentage_wrapper">
                                <input type='number' min='0' max="100" step="1" disabled="true" placeholder="e.g. 10"
                                       class="bsd_spscwtp_input"/>
                            </div>
							<?php 
        ?>



						<?php 
        ?>
                            <p class="bsd-scsp-helper-text"><?php 
        esc_html_e( "For Shipping transfers, please", 'bsd-woo-stripe-connect-split-pay' );
        ?>
                                <a href="<?php 
        echo esc_url( $upgrade_url );
        ?>"><?php 
        esc_html_e( "Upgrade >", 'bsd-woo-stripe-connect-split-pay' );
        ?></a>.
                            </p>
						<?php 
        ?>

                    </td>

                    <td>
                        <input type="hidden" name="bsd_connected_acc_primary_id[<?php 
        echo $cark;
        ?>]"
                               value="<?php 
        echo $carv["bsd_connected_id"];
        ?>" class="bsd_connected_acc_primary_id">


						<?php 
        ?>


                    </td>
                </tr>
				<?php 
    }
}
?>

		<?php 
?>
            <tr class=" multi-account-upgrade-row disabled">
                <td>
                    <div class="bsd_stripe_select_wrapper" style="min-width: 470px;">
                                    
                                    <span class="select2 select2-container select2-container--default" dir="ltr"
                                          data-select2-id="4" style="width: 205.6px;">
                                    <span class="selection">
                                        <span class="select2-selection select2-selection--single" role="combobox"
                                              aria-haspopup="true" aria-expanded="false" tabindex="-1"
                                              aria-disabled="true"
                                              aria-labelledby="select2-sspscwsca_select_1-container">
                                        <span class="select2-selection__rendered"
                                              id="select2-sspscwsca_select_1-container" role="textbox"
                                              aria-readonly="true" title="">
                                        <span class="select2-selection__clear" title="Remove all items"
                                              data-select2-id="6">x</span></span>
                                        <span class="select2-selection__arrow" role="presentation"><b
                                                    role="presentation"></b></span>
                                        </span>
                                    </span>
                                    <span class="dropdown-wrapper" aria-hidden="true"></span></span>
                        <button class="copy_account_id" aria-label="<?php 
esc_attr_e( 'Copy account ID', 'bsd-woo-stripe-connect-split-pay' );
?>" type="button" disabled="disabled" aria-disabled="true">
                            <img src="<?php 
echo SPP_PLUGIN_URI;
?>assets/copy-account-id.svg"
                                 alt="copy-account-id" title="<?php 
esc_html_e( "Copy Account ID", 'bsd-woo-stripe-connect-split-pay' );
?>"/>
                        </button>
                    </div>
                </td>
                <td>
                    <select class="bsd_spscwt_type" disabled="disabled" aria-disabled="true">
                        <option value="percentage">Percentage</option>
                        <option value="amount" selected="selected">Fixed Amount</option>
                    </select>

                    <input type="number" placeholder="e.g. 20" class="bsd_spscwt_amount " disabled="disabled" aria-disabled="true">
                </td>
                <td>
                    <select class="bsd_spscwt_type" disabled="disabled" aria-disabled="true">
                        <option value="percentage">Percentage</option>
                        <option value="amount" selected="selected">Fixed Amount</option>
                    </select>

                    <input type="number" placeholder="e.g. 20" class="bsd_spscwt_amount " disabled="disabled" aria-disabled="true">


                </td>
                <td>


                    <button class="remove_account" aria-label="<?php 
esc_attr_e( 'Remove account', 'bsd-woo-stripe-connect-split-pay' );
?>" type="button" disabled="disabled" aria-disabled="true">
                        <img src="<?php 
echo SPP_PLUGIN_URI;
?>assets/remove-account-id.png"
                             alt="remove-account-id"
                             title="<?php 
esc_html_e( "Remove account", 'bsd-woo-stripe-connect-split-pay' );
?>"/>
                    </button>
                </td>
            </tr>
            <tr class="multi-account-upgrade-row text-center">
                <td colspan="4">
                    <p class="bsd-scsp-helper-text"><?php 
esc_html_e( "The free version sends every order's split to this one recipient. To pay several recipients, or route each product to its own vendor, please", 'bsd-woo-stripe-connect-split-pay' );
?>
                        <a href="<?php 
echo esc_url( $upgrade_url );
?>"><?php 
esc_html_e( "Upgrade >", 'bsd-woo-stripe-connect-split-pay' );
?></a>.
                    </p>
                </td>
            </tr>
			<?php 
?>

            <?php 
/*
 * 3.8.0 — "Sync connected accounts" welded to the bottom of the
 * accounts table, beside "Add new account". After the per-integration
 * redesign the only sync control lived on the Integrations tab, which
 * users loop past. This pulls newly-added Stripe
 * accounts straight into the dropdowns above. Always rendered (free +
 * PRO) — a single-account free store still needs to sync its account.
 * Calls the same mode-agnostic sync the Integrations tab uses
 * (spp_sync_all_modes), then reloads so the options re-render.
 */
?>
            <tr class="bsd_sync_accounts_row">
                <td colspan="4">
                    <button type="button" class="button button-secondary" id="spp-main-sync-accounts" data-nonce="<?php 
echo esc_attr( wp_create_nonce( 'spp_sync_all_modes' ) );
?>">
                        <?php 
esc_html_e( 'Sync connected accounts', 'bsd-woo-stripe-connect-split-pay' );
?>
                    </button>
                    <span id="spp-main-sync-status" role="status" aria-live="polite" style="margin-left:8px;font-size:12px;"></span>
                    <p class="bsd-scsp-helper-text" style="margin-top:6px;">
                        <?php 
esc_html_e( 'Added a new account in Stripe and it is missing from the dropdowns above? Click to pull in the latest connected accounts (live + test).', 'bsd-woo-stripe-connect-split-pay' );
?>
                    </p>
                </td>
            </tr>

        </tbody>
    </table>

    <input type="hidden" name="bsd_connected_acc_primary_remove_ids" id="bsd_connected_acc_primary_remove_ids"
           value=""/>

	<?php 
$can_use_premium_code = false;
$documentation_link = '';
$upgrade_text = sprintf( 
    /* translators: %s: upgrade URL. */
    __( '<a href="%s" target="_blank" rel="noopener noreferrer">Upgrade ></a>', 'bsd-woo-stripe-connect-split-pay' ),
    $upgrade_url
 );
$sending_meta = get_option( "sending_meta", false );
$transfer_email = get_option( "transfer_email", false );
$transfer_taxes = get_option( "transfer_taxes", false );
$tax_transfer_type = get_option( "tax_transfer_type", false );
$coupon_adjust_transfers = get_option( "coupon_adjust_transfers", false );
$spp_sequential_global_splits = get_option( "spp_sequential_global_splits", '0' );
$spp_delayed_transfers_enabled = get_option( "spp_delayed_transfers_enabled", '0' );
$spp_enable_vendor_debt_ledger = get_option( "spp_enable_vendor_debt_ledger", '0' );
$spp_vendor_fee_allocation_enabled = get_option( "spp_vendor_fee_allocation_enabled", '0' );
$spp_wcfm_identity_bound_generic_connect_enabled = get_option( "spp_wcfm_identity_bound_generic_connect_enabled", '0' );
$is_disabled = "";
if ( !$can_use_premium_code ) {
    $is_disabled = "disabled";
}
$tax_transfer_type_dropdown = '<select name="tax_transfer_type" id="tax_transfer_type" aria-label="' . esc_attr__( 'Tax transfer type', 'bsd-woo-stripe-connect-split-pay' ) . '" ' . $is_disabled . '>';
$selected = "";
if ( $tax_transfer_type == "all" ) {
    $selected = "selected='selected'";
}
$tax_transfer_type_dropdown .= '<option value="all" ' . $selected . '>' . esc_html__( "All (100%)", 'bsd-woo-stripe-connect-split-pay' ) . '</option>';
$selected = "";
if ( $tax_transfer_type == "partial" ) {
    $selected = "selected='selected'";
}
$tax_transfer_type_dropdown .= '<option value="partial" ' . $selected . '>' . esc_html__( "Partial", 'bsd-woo-stripe-connect-split-pay' ) . '</option>';
$tax_transfer_type_dropdown .= ' </select>';
$settings = [
    'transfer_taxes'                                  => [
        'label'              => sprintf( 
            /* translators: %s: tax-transfer type select element. */
            __( 'Transfer %s Tax for each product to Connected Accounts.', 'bsd-woo-stripe-connect-split-pay' ),
            $tax_transfer_type_dropdown
         ),
        'description'        => sprintf( 
            /* translators: %s: tax-handling documentation URL. */
            __( 'Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ),
            esc_url( 'https://docs.splitpayplugin.com/features/tax-handling/' )
         ),
        'checked'            => ( $can_use_premium_code && $transfer_taxes ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'transfer_email'                                  => [
        'label'              => __( 'Enable a Transfer Confirmation email after transactions occur.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/features/transfer-confirmation-email/' ) ),
        'checked'            => ( $can_use_premium_code && $transfer_email ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'sending_meta'                                    => [
        'label'              => __( 'Include Order Details in Stripe Transfer Metadata.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ), 'https://docs.splitpayplugin.com/features/stripe-metadata' ),
        'checked'            => ( $can_use_premium_code && $sending_meta ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'coupon_adjust_transfers'                         => [
        'label'              => __( 'Adjust transfer amounts based on coupon discounts.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/features/coupon-handling/' ) ),
        'checked'            => ( $can_use_premium_code && $coupon_adjust_transfers ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'spp_sequential_global_splits'                    => [
        'label'              => __( 'Calculate WooCommerce global product splits one after another.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => __( 'For WooCommerce orders. Off (default): each global percentage uses the gross eligible product total. On: Split Pay subtracts fixed product-level transfers first, then applies global rows from top to bottom to the amount left. Product percentages, tax, shipping, fees, and add-ons keep their current calculation.', 'bsd-woo-stripe-connect-split-pay' ),
        'checked'            => ( $can_use_premium_code && $spp_sequential_global_splits === '1' ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'spp_shipping_class_split'                        => [
        'label'        => __( 'Split product shipping by shipping class.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'  => __( 'For WooCommerce orders shipped with one Flat rate whose calculation type is "Per class". Off (default): each product\'s shipping transfer uses its quantity share of the order\'s shipping. On: for orders placed while it is on, each shipping class\'s charge goes to the products in that class (by quantity within the class), and the base cost is shared by quantity. Orders whose recorded charges do not add up to the shipping paid keep the quantity split. Code that changes shipping prices can report what it charged each class with the spp_shipping_class_charges filter. Turning this off does not change orders already placed.', 'bsd-woo-stripe-connect-split-pay' ),
        'checked'      => ( $can_use_premium_code && get_option( 'spp_shipping_class_split', '0' ) === '1' ? "checked = checked" : '' ),
        'disabled'     => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text' => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'class'        => '',
    ],
    'spp_delayed_transfers_enabled'                   => [
        'label'              => __( 'Delay transfers until order is marked Completed (WooCommerce).', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => __( 'When enabled, Stripe transfers are not created on payment. They are released when the order moves to Completed. Refunds recorded in WooCommerce before then are deducted from the released transfer (with Stripe-fee allocation on, any refund that reaches Stripe before release, including WooCommerce\'s Refund via Stripe button, stops that order\'s transfers and they must be paid by hand). Release follows WooCommerce\'s built-in Completed status even if your store renames it; a separate custom status does not release transfers. Keep enough money in the platform Stripe balance until then; automatic payouts can leave too little balance and make a delayed transfer fail.', 'bsd-woo-stripe-connect-split-pay' ),
        'checked'            => ( $can_use_premium_code && $spp_delayed_transfers_enabled === '1' ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'spp_enable_vendor_debt_ledger'                   => [
        'label'              => __( 'Reclaim refund shortfalls from a vendor\'s future transfers.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'When a refund reversal fails because the vendor\'s Stripe balance is too low, Split Pay records the unreversed amount as outstanding debt, then deducts it from that vendor\'s next transfers until it is cleared. Outstanding balances are shown on the Platform Status tab. Please read our <a href="%s" target="_blank" rel="noopener noreferrer">documentation</a> for details.', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/features/refund-handling/#reclaim-shortfalls-from-future-transfers' ) ),
        'checked'            => ( $can_use_premium_code && $spp_enable_vendor_debt_ledger === '1' ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'spp_vendor_fee_allocation_enabled'               => [
        'label'              => __( 'Deduct Stripe\'s actual processing fee from WooCommerce connected-account transfers.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'For new WooCommerce transfer plans only. Split Pay reads the charge\'s exact Stripe fee and allocates it proportionally across all connected-account transfer legs. Existing and in-progress orders keep their saved behavior. Stripe Dashboard platform-pricing rules do not apply. <a href="%s" target="_blank" rel="noopener noreferrer">Read the setup guide.</a>', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/getting-started/how-stripe-transfers-work/#stripe-fee-allocation' ) ),
        'checked'            => ( $can_use_premium_code && $spp_vendor_fee_allocation_enabled === '1' ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
    'spp_wcfm_identity_bound_generic_connect_enabled' => [
        'label'              => __( 'Use identity-bound generic Stripe Connect links for WCFM vendors.', 'bsd-woo-stripe-connect-split-pay' ),
        'description'        => sprintf( __( 'Routes signed generic Connect links to the WCFM Stripe Payouts screen and allows the Connect action only for a signed-in WCFM vendor without administrative capabilities. Requires the WCFM integration to be enabled. Existing generic links are unchanged until you enable this option. <a href="%s" target="_blank" rel="noopener noreferrer">Read the setup guide.</a>', 'bsd-woo-stripe-connect-split-pay' ), esc_url( 'https://docs.splitpayplugin.com/features/integrations-and-compatibility/wcfm-marketplace/#identity-bound-connect-links' ) ),
        'checked'            => ( $can_use_premium_code && $spp_wcfm_identity_bound_generic_connect_enabled === '1' ? "checked = checked" : '' ),
        'disabled'           => ( !$can_use_premium_code ? "disabled" : '' ),
        'upgrade_text'       => ( !$can_use_premium_code ? $upgrade_text : '' ),
        'is_visible_in_free' => true,
        'class'              => '',
        'type'               => 'checkbox',
    ],
];
/*
 * 3.8.4 — one renderer for every entitlement branch (the three branches used
 * to repeat identical markup). Rarely-needed money options are shown on the
 * Advanced tab under "Advanced transfer options"; on Global Transfer Settings
 * they stay in the form, hidden, so saving there keeps their values.
 * Field names, ids and save handling are unchanged.
 */
$spp_advanced_setting_keys = array(
    'spp_sequential_global_splits',
    'spp_shipping_class_split',
    'spp_vendor_fee_allocation_enabled',
    'spp_wcfm_identity_bound_generic_connect_enabled'
);
$spp_render_setting_row = static function ( $key, $setting ) {
    ?>
		<div class="form-block-row form-block-checkbox-row <?php 
    echo esc_attr( (string) $setting['class'] );
    ?>">
			<div class="form-block-checkbox">
				<div class="form-block-checkbox">
					<input type="checkbox" name="<?php 
    echo esc_attr( $key );
    ?>" id="<?php 
    echo esc_attr( $key );
    ?>"
						value="1" <?php 
    echo $setting['checked'];
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal
    ?>  <?php 
    echo $setting['disabled'];
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal
    ?>/>
					<label for="<?php 
    echo esc_attr( $key );
    ?>"><?php 
    echo "{$setting['label']} <i>{$setting['upgrade_text']}</i>";
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- translated markup
    ?> </label>
				</div>
			</div>
			<div class="form-block-nots">
				<?php 
    echo $setting['description'];
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- translated markup
    ?>
			</div>
		</div>
		<?php 
};
?>
	<div class="form-table sps_connect_accounts">
		<?php 
foreach ( $settings as $key => $setting ) {
    if ( in_array( $key, $spp_advanced_setting_keys, true ) ) {
        continue;
    }
    $spp_render_setting_row( $key, $setting );
}
?>
	</div>
	</div><?php 
// .spp-view-main
?>

	<div class="form-table sps_connect_accounts spp-advanced-transfer-options"<?php 
echo $spp_view_attrs( 'advanced' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal attributes.
?>>
		<h3 style="margin-bottom:4px;"><?php 
esc_html_e( 'Advanced transfer options', 'bsd-woo-stripe-connect-split-pay' );
?>
			<span style="font-weight:normal;color:#646970;font-size:12px;">(<?php 
esc_html_e( 'optional — sequential global splits, shipping by shipping class, Stripe-fee allocation, WCFM identity-bound Connect links', 'bsd-woo-stripe-connect-split-pay' );
?>)</span>
		</h3>
		<?php 
foreach ( $spp_advanced_setting_keys as $key ) {
    if ( isset( $settings[$key] ) ) {
        $spp_render_setting_row( $key, $settings[$key] );
    }
}
?>
	</div>

	<?php 
// Fee and field-value routing are shown on the Advanced tab only. On Global
// Transfer Settings they are not rendered, so their "rendered" sentinels are
// absent and spp_sanitize_fee_routing / spp_sanitize_field_routing keep the
// saved rules unchanged.
if ( 'advanced' === $spp_main_view ) {
    /*
     * Native order-fee routing (opt-in, advanced) — UI card. Maps a WooCommerce
     * ORDER-LEVEL fee (WC_Order_Item_Fee, e.g. a "Handling" fee) by NAME to a
     * connected account so the fee is split to that vendor, riding the normal
     * product-transfer pass (see WCOrderAdapter::getItems()). Optional: with no rows
     * saved the feature is OFF and transfers behave exactly as before. This card
     * is registered with the Main Settings API group and is saved by the page's one
     * native Save Changes action.
     */
    $spp_fee_routing_rows = get_option( 'spp_fee_routing', array() );
    if ( !is_array( $spp_fee_routing_rows ) ) {
        $spp_fee_routing_rows = array();
    }
    // Single source of truth for one row, so the PHP-rendered rows and the JS
    // "add row" template stay byte-identical. $idx is the row's array index
    // ('__IDX__' in the template, replaced client-side on add). The account select
    // reuses $spp_vendor_options() (the same builder the account dropdowns above use)
    // but a dedicated CSS class keeps it out of the tab's Select2 / bulk-select /
    // add-account jQuery, which would otherwise clear or re-wire these selects.
    $spp_fee_routing_row_html = function (
        $idx,
        $fee_name,
        $account,
        $percent
    ) use($spp_vendor_options) {
        ob_start();
        ?>
		<tr class="spp-fee-routing-row">
			<td>
				<input type="text" class="regular-text spp-fee-routing-name"
					name="spp_fee_routing[<?php 
        echo esc_attr( $idx );
        ?>][fee_name]"
					value="<?php 
        echo esc_attr( $fee_name );
        ?>"
					placeholder="<?php 
        esc_attr_e( 'e.g. Handling', 'bsd-woo-stripe-connect-split-pay' );
        ?>"
					aria-label="<?php 
        esc_attr_e( 'Fee name (must match the WooCommerce fee label)', 'bsd-woo-stripe-connect-split-pay' );
        ?>" />
			</td>
			<td>
				<select class="spp-fee-routing-account"
					name="spp_fee_routing[<?php 
        echo esc_attr( $idx );
        ?>][account]"
					aria-label="<?php 
        esc_attr_e( 'Connected Stripe account', 'bsd-woo-stripe-connect-split-pay' );
        ?>">
					<?php 
        echo $spp_vendor_options( $account );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- builder escapes each field.
        ?>
				</select>
			</td>
			<td>
				<input type="number" min="0" max="100" step="0.01" class="small-text spp-fee-routing-percent"
					name="spp_fee_routing[<?php 
        echo esc_attr( $idx );
        ?>][percent]"
					value="<?php 
        echo esc_attr( $percent );
        ?>"
					placeholder="100"
					aria-label="<?php 
        esc_attr_e( 'Percent of the fee to transfer', 'bsd-woo-stripe-connect-split-pay' );
        ?>" /> %
			</td>
			<td>
				<button type="button" class="button-link spp-fee-routing-remove">
					<?php 
        esc_html_e( 'Remove', 'bsd-woo-stripe-connect-split-pay' );
        ?>
				</button>
			</td>
		</tr>
		<?php 
        return ob_get_clean();
    };
    ?>
	<div class="form-table sps_connect_accounts spp-fee-routing-card">
		<input type="hidden" name="spp_fee_routing_rendered" value="1" />
		<h3 style="margin-bottom:4px;"><?php 
    esc_html_e( 'Fee routing', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			<span style="font-weight:normal;color:#646970;font-size:12px;">(<?php 
    esc_html_e( 'optional, advanced', 'bsd-woo-stripe-connect-split-pay' );
    ?>)</span>
		</h3>
		<p class="bsd-scsp-helper-text" style="margin-top:0;">
			<?php 
    esc_html_e( 'Route WooCommerce order-level fees (e.g. a "Handling" fee) to a connected account. Match the fee by the exact name shown on the order, choose the account, and set the percent to transfer (defaults to 100%). Leave this empty to keep fees with the platform, as before. Use Save Changes below to save these rules with the rest of this page.', 'bsd-woo-stripe-connect-split-pay' );
    ?>
		</p>
		<table class="widefat striped spp-fee-routing-table" style="max-width:820px;">
			<thead>
				<tr>
					<th><?php 
    esc_html_e( 'Fee name', 'bsd-woo-stripe-connect-split-pay' );
    ?></th>
					<th><?php 
    esc_html_e( 'Connected account', 'bsd-woo-stripe-connect-split-pay' );
    ?></th>
					<th><?php 
    esc_html_e( 'Percent', 'bsd-woo-stripe-connect-split-pay' );
    ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody id="spp-fee-routing-body">
				<?php 
    $spp_fr_next_index = 0;
    if ( !empty( $spp_fee_routing_rows ) ) {
        foreach ( $spp_fee_routing_rows as $spp_fr_row ) {
            if ( !is_array( $spp_fr_row ) ) {
                continue;
            }
            echo $spp_fee_routing_row_html(
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row builder escapes internally.
                $spp_fr_next_index,
                ( isset( $spp_fr_row['fee_name'] ) ? $spp_fr_row['fee_name'] : '' ),
                ( isset( $spp_fr_row['account'] ) ? $spp_fr_row['account'] : '' ),
                ( isset( $spp_fr_row['percent'] ) ? $spp_fr_row['percent'] : '100' )
            );
            $spp_fr_next_index++;
        }
    }
    if ( 0 === $spp_fr_next_index ) {
        // One empty starter row when nothing is configured yet.
        echo $spp_fee_routing_row_html(
            0,
            '',
            '',
            ''
        );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row builder escapes internally.
        $spp_fr_next_index = 1;
    }
    ?>
			</tbody>
		</table>
		<p>
			<button type="button" class="button button-secondary" id="spp-fee-routing-add">
				<?php 
    esc_html_e( 'Add fee routing rule', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			</button>
		</p>
		<script>
		( function () {
			var body   = document.getElementById( 'spp-fee-routing-body' );
			var addBtn = document.getElementById( 'spp-fee-routing-add' );
			if ( ! body || ! addBtn ) { return; }
			var tpl     = <?php 
    echo wp_json_encode( $spp_fee_routing_row_html(
        '__IDX__',
        '',
        '',
        ''
    ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
    ?>;
			var nextIdx = <?php 
    echo (int) $spp_fr_next_index;
    ?>;
			addBtn.addEventListener( 'click', function () {
				var wrap = document.createElement( 'tbody' );
				wrap.innerHTML = tpl.replace( /__IDX__/g, String( nextIdx++ ) );
				var row = wrap.querySelector( 'tr' );
				if ( row ) { body.appendChild( row ); }
			} );
			body.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest ? e.target.closest( '.spp-fee-routing-remove' ) : null;
				if ( ! btn ) { return; }
				var tr = btn.closest( 'tr' );
				if ( tr && tr.parentNode ) { tr.parentNode.removeChild( tr ); }
			} );
		} )();
		</script>
	</div>

	<?php 
    /*
     * sc-6999 (PRO) — field-value → connected-account routing card. Routes a
     * line's PRIMARY recipient to a different connected account when the value
     * the customer selected for a product/checkout field matches a rule. Split
     * percentages, fixed amounts, tax, and shipping are never changed — only the
     * destination of the FIRST configured product recipient moves. Registered
     * with the Main Settings API group and saved by the page's one native Save
     * Changes action (no AJAX, no second save button).
     *
     * PRO gating: inputs are disabled and the rendered sentinel is OMITTED
     * unless the premium build is licensed — so a free/lapsed save preserves the
     * exact saved option (see spp_sanitize_field_routing) and an installed PRO
     * build with a lapsed entitlement keeps its saved rules operating (the
     * runtime gate in WCOrderAdapter is build-level, not license-level).
     */
    $spp_field_routing_opt = get_option( 'spp_field_routing', array() );
    if ( !is_array( $spp_field_routing_opt ) ) {
        $spp_field_routing_opt = array();
    }
    $spp_fv_enabled = '1' === (string) ($spp_field_routing_opt['enabled'] ?? '0');
    $spp_fv_label = (string) ($spp_field_routing_opt['field_label'] ?? '');
    $spp_fv_rules = ( isset( $spp_field_routing_opt['rules'] ) && is_array( $spp_field_routing_opt['rules'] ) ? $spp_field_routing_opt['rules'] : array() );
    $spp_fv_disabled = ( $can_use_premium_code ? '' : ' disabled="disabled"' );
    // Single source of truth for one row, so PHP-rendered rows and the JS "add
    // row" template stay byte-identical (same pattern as the fee-routing card).
    $spp_field_routing_row_html = function ( $idx, $match, $account ) use($spp_vendor_options, $spp_fv_disabled) {
        ob_start();
        ?>
		<tr class="spp-field-routing-row">
			<td>
				<input type="text" class="regular-text spp-field-routing-match"
					name="spp_field_routing[rules][<?php 
        echo esc_attr( $idx );
        ?>][match]"
					value="<?php 
        echo esc_attr( $match );
        ?>"
					placeholder="<?php 
        esc_attr_e( 'e.g. Castle Hill', 'bsd-woo-stripe-connect-split-pay' );
        ?>"
					aria-label="<?php 
        esc_attr_e( 'Field value to match (raw value or displayed label)', 'bsd-woo-stripe-connect-split-pay' );
        ?>"<?php 
        echo $spp_fv_disabled;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
        ?> />
			</td>
			<td>
				<select class="spp-field-routing-account"
					name="spp_field_routing[rules][<?php 
        echo esc_attr( $idx );
        ?>][account]"
					aria-label="<?php 
        esc_attr_e( 'Connected Stripe account to route to', 'bsd-woo-stripe-connect-split-pay' );
        ?>"<?php 
        echo $spp_fv_disabled;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
        ?>>
					<?php 
        echo $spp_vendor_options( $account );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- builder escapes each field.
        ?>
				</select>
			</td>
			<td>
				<button type="button" class="button-link spp-field-routing-remove"<?php 
        echo $spp_fv_disabled;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
        ?>>
					<?php 
        esc_html_e( 'Remove', 'bsd-woo-stripe-connect-split-pay' );
        ?>
				</button>
			</td>
		</tr>
		<?php 
        return ob_get_clean();
    };
    ?>
	<div class="form-table sps_connect_accounts spp-field-routing-card">
		<?php 
    if ( $can_use_premium_code ) {
        ?>
			<input type="hidden" name="spp_field_routing_rendered" value="1" />
		<?php 
    }
    ?>
		<h3 style="margin-bottom:4px;"><?php 
    esc_html_e( 'Field-value routing', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			<span style="font-weight:normal;color:#646970;font-size:12px;">(<?php 
    esc_html_e( 'optional, advanced', 'bsd-woo-stripe-connect-split-pay' );
    ?>)</span>
			<?php 
    if ( !$can_use_premium_code ) {
        ?>
				<i><?php 
        echo $upgrade_text;
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- trusted literal with esc_url'd link.
        ?></i>
			<?php 
    }
    ?>
		</h3>
		<p class="bsd-scsp-helper-text" style="margin-top:0;">
			<?php 
    esc_html_e( 'Route a product\'s transfer to a different connected account based on the value the customer selected for a field. Field identifier: the field\'s label as shown on the order line item (product fields, e.g. "Nearest Store"), the raw line-item meta key, or the checkout/order meta key (checkout fields). Each rule matches one field value — exact, trimmed, case-insensitive — against the raw value or the displayed label. A line-item match wins over an order-level match. Values with no rule, and products without a product-level split, keep their configured account. Split percentages and amounts are never changed. Use Save Changes below to save these rules with the rest of this page.', 'bsd-woo-stripe-connect-split-pay' );
    ?>
		</p>
		<p>
			<label>
				<input type="checkbox" name="spp_field_routing[enabled]" value="1"
					<?php 
    checked( $spp_fv_enabled );
    // Saved state, NOT license state: a lapsed PRO build keeps routing, and the disabled checkbox must show that truthfully.
    echo $spp_fv_disabled;
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
    ?> />
				<?php 
    esc_html_e( 'Enable field-value routing', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			</label>
		</p>
		<p>
			<label for="spp-field-routing-label"><?php 
    esc_html_e( 'Field identifier', 'bsd-woo-stripe-connect-split-pay' );
    ?></label><br />
			<input type="text" class="regular-text" id="spp-field-routing-label"
				name="spp_field_routing[field_label]"
				value="<?php 
    echo esc_attr( $spp_fv_label );
    ?>"
				placeholder="<?php 
    esc_attr_e( 'e.g. Nearest Store', 'bsd-woo-stripe-connect-split-pay' );
    ?>"<?php 
    echo $spp_fv_disabled;
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
    ?> />
		</p>
		<table class="widefat striped spp-field-routing-table" style="max-width:820px;">
			<thead>
				<tr>
					<th><?php 
    esc_html_e( 'Field value', 'bsd-woo-stripe-connect-split-pay' );
    ?></th>
					<th><?php 
    esc_html_e( 'Connected account', 'bsd-woo-stripe-connect-split-pay' );
    ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody id="spp-field-routing-body">
				<?php 
    $spp_fv_next_index = 0;
    foreach ( $spp_fv_rules as $spp_fv_row ) {
        if ( !is_array( $spp_fv_row ) ) {
            continue;
        }
        echo $spp_field_routing_row_html( 
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row builder escapes internally.
            $spp_fv_next_index,
            ( isset( $spp_fv_row['match'] ) ? $spp_fv_row['match'] : '' ),
            ( isset( $spp_fv_row['account'] ) ? $spp_fv_row['account'] : '' )
         );
        $spp_fv_next_index++;
    }
    if ( 0 === $spp_fv_next_index ) {
        // One empty starter row when nothing is configured yet.
        echo $spp_field_routing_row_html( 0, '', '' );
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- row builder escapes internally.
        $spp_fv_next_index = 1;
    }
    ?>
			</tbody>
		</table>
		<p>
			<button type="button" class="button button-secondary" id="spp-field-routing-add"<?php 
    echo $spp_fv_disabled;
    // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- literal attribute.
    ?>>
				<?php 
    esc_html_e( 'Add routing rule', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			</button>
		</p>
		<script>
		( function () {
			var body   = document.getElementById( 'spp-field-routing-body' );
			var addBtn = document.getElementById( 'spp-field-routing-add' );
			if ( ! body || ! addBtn ) { return; }
			var tpl     = <?php 
    echo wp_json_encode( $spp_field_routing_row_html( '__IDX__', '', '' ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
    ?>;
			var nextIdx = <?php 
    echo (int) $spp_fv_next_index;
    ?>;
			addBtn.addEventListener( 'click', function () {
				var wrap = document.createElement( 'tbody' );
				wrap.innerHTML = tpl.replace( /__IDX__/g, String( nextIdx++ ) );
				var row = wrap.querySelector( 'tr' );
				if ( row ) { body.appendChild( row ); }
			} );
			body.addEventListener( 'click', function ( e ) {
				var btn = e.target.closest ? e.target.closest( '.spp-field-routing-remove' ) : null;
				if ( ! btn ) { return; }
				var tr = btn.closest( 'tr' );
				if ( tr && tr.parentNode ) { tr.parentNode.removeChild( tr ); }
			} );
		} )();
		</script>
	</div>
	<?php 
}
// Advanced tab: fee and field-value routing.
?>

    <div class="form-block-submit">
		<?php 
submit_button();
?>
    </div>

	<?php 
/*
 * 3.7.5 (PT-9): the "Integration Setup Required" notice text talks
 * about a supported e-commerce plugin (WooCommerce or FluentCart)
 * being installed — but the previous gate counted stored
 * connected accounts (`count( $bsd_sca->get_stored_accounts() )`).
 * That meant the notice fired any time there were 0 synced accounts,
 * even on sites where WC was clearly active. The Connected Accounts
 * state already lives on the Integrations tab, so this notice's only
 * job is to surface a TRULY missing supported integration. Gate it
 * on that, not on the accounts count.
 */
$_spp_has_supported_integration = class_exists( 'WooCommerce' ) || defined( 'FLUENTCART_VERSION' );
if ( !$_spp_has_supported_integration ) {
    ?>
	<div class="notice notice-info" style="max-width:700px;margin:20px 0;padding:12px 16px;">
		<p><strong><?php 
    esc_html_e( 'Integration Setup Required', 'bsd-woo-stripe-connect-split-pay' );
    ?></strong></p>
		<p>
			<?php 
    printf( 
        /* translators: 1: opening Integrations tab link, 2: closing link tag. */
        esc_html__( 'To use Split Pay, you must have a supported e-commerce plugin (WooCommerce or FluentCart) installed with a Stripe payment gateway configured. Visit the %1$sIntegrations tab%2$s to verify your setup, sync connected accounts, and configure gateway-specific settings.', 'bsd-woo-stripe-connect-split-pay' ),
        '<a href="' . esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=integrations' ) ) . '">',
        '</a>'
     );
    ?>
		</p>
	</div>
	<?php 
}
?>

	<?php 
$_spp_is_premium = function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is__premium_only() && \BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code();
if ( !$_spp_is_premium ) {
    ?>
		<div style="max-width:700px;margin:20px 0;padding:16px 24px;background:linear-gradient(135deg,#f0f0f1 0%,#e8edf3 100%);border:1px solid #c3c4c7;border-left:4px solid #2271b1;border-radius:4px;display:flex;align-items:center;justify-content:space-between;gap:16px;">
			<p style="margin:0;color:#1d2327;font-size:13px;"><?php 
    esc_html_e( 'Product-level split pay configuration and other useful features below require PRO.', 'bsd-woo-stripe-connect-split-pay' );
    ?></p>
			<a href="<?php 
    echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings-pricing' ) );
    ?>" class="button button-primary" style="white-space:nowrap;">
				<?php 
    esc_html_e( 'Upgrade to PRO', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			</a>
		</div>
	<?php 
}
?>

	<?php 
/*
 * 3.7.5 — Uninstall data-retention toggle.
 *
 * Defaults to UNCHECKED — safe. Customer-initiated uninstall deletes
 * the wp_options the plugin owns (settings, schema-version sentinels)
 * but PRESERVES the five custom transfer, account, connected-ID, and
 * vendor-debt tables.
 * Connected accounts, transfer history, and product-level splits
 * survive a remove → reinstall cycle.
 *
 * Customers who want destructive account/transfer cleanup can opt in
 * BEFORE clicking "Delete plugin" in WP Plugins. Once the checkbox is
 * saved + the plugin is uninstalled, that data is gone — no undo. The
 * red warning callout below is shown via JS only when the box is checked;
 * the static label + helper text are always visible.
 */
$_spp_wipe_on_uninstall = get_option( 'spp_uninstall_remove_all_data', '0' );
$_spp_wipe_checked = $_spp_wipe_on_uninstall === '1' || $_spp_wipe_on_uninstall === 1 || $_spp_wipe_on_uninstall === true;
?>
	<div id="spp-uninstall-danger-zone" style="max-width:700px;margin:40px 0 20px;padding:0;">

		<?php 
if ( 'advanced' === $spp_main_view ) {
    ?>
		<?php 
    /*
     * 3.8.1 (M3/M4) — first-class "Reset / reconnect Split Pay accounts" control.
     * Clears the connected-accounts cache and re-syncs from Stripe (via the
     * spp_reset_accounts AJAX handler), giving merchants a SAFE way to clear
     * phantom/stale accounts. Previously the only "fix" doing the rounds was
     * uninstall/reinstall, which deletes the saved Stripe keys and disrupts
     * service. This keeps the keys and just rebuilds the account list.
     */
    ?>
		<h3 style="margin:0 0 8px;color:#1d2327;font-size:15px;font-weight:600;">
			<?php 
    esc_html_e( 'Reset / reconnect Split Pay accounts', 'bsd-woo-stripe-connect-split-pay' );
    ?>
		</h3>
		<p style="margin:0 0 12px;color:#50575e;font-size:13px;">
			<?php 
    esc_html_e( 'Clears the stored connected-account list and pulls it fresh from Stripe using your saved keys. Use this to remove phantom or deleted accounts, or if the account dropdowns look out of date. Your Stripe keys, transfer history, and per-product splits are NOT affected.', 'bsd-woo-stripe-connect-split-pay' );
    ?>
		</p>
		<p style="margin:0 0 16px;">
			<button type="button" class="button" id="spp-reset-accounts" data-nonce="<?php 
    echo esc_attr( wp_create_nonce( 'spp_reset_accounts' ) );
    ?>">
				<?php 
    esc_html_e( 'Reset / reconnect Split Pay accounts', 'bsd-woo-stripe-connect-split-pay' );
    ?>
			</button>
			<span id="spp-reset-accounts-status" role="status" aria-live="polite" style="margin-left:8px;font-size:12px;"></span>
		</p>
		<?php 
}
// Advanced tab: reset / reconnect.
?>

		<div class="spp-uninstall-behavior"<?php 
echo $spp_view_attrs( 'main' );
// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed literal attributes.
?>>
		<h3 style="margin:0 0 8px;color:#1d2327;font-size:15px;font-weight:600;">
			<?php 
esc_html_e( 'Uninstall behavior', 'bsd-woo-stripe-connect-split-pay' );
?>
		</h3>
		<p style="margin:0 0 12px;color:#50575e;font-size:13px;">
			<?php 
esc_html_e( 'By default, removing this plugin keeps your transfer history, connected vendor account records, and product-level vendor splits intact. Saved Stripe keys and ordinary settings are removed; if product-settings recovery is pending, only the recovery-owned state needed for a safe reinstall is retained.', 'bsd-woo-stripe-connect-split-pay' );
?>
		</p>

		<label style="display:flex;align-items:flex-start;gap:8px;cursor:pointer;font-size:13px;color:#1d2327;">
			<input
				type="checkbox"
				id="spp_uninstall_remove_all_data"
				name="spp_uninstall_remove_all_data"
				value="1"
				<?php 
checked( $_spp_wipe_checked, true );
?>
				style="margin-top:2px;"
			/>
			<span>
				<strong><?php 
esc_html_e( 'Delete stored account and transfer data on uninstall', 'bsd-woo-stripe-connect-split-pay' );
?></strong><br/>
				<span style="color:#50575e;">
					<?php 
esc_html_e( 'Uninstall removes ordinary Split Pay settings, including saved Stripe keys. If product-settings recovery is pending, only the recovery-owned state needed for a safe reinstall is retained. When checked, uninstall also removes this site’s transfer logs, connected-account records, and vendor debt records after that recovery check. On multisite, shared Split Pay vendor connection metadata is removed only when every site opts in. Product-level split values remain stored on products.', 'bsd-woo-stripe-connect-split-pay' );
?>
				</span>
			</span>
		</label>

		<?php 
// 3.8.1 (M3/M4) — steer merchants away from the uninstall/reinstall foot-gun.
?>
		<p style="margin:10px 0 0;color:#50575e;font-size:12px;font-style:italic;">
			<?php 
esc_html_e( 'Note: uninstalling Split Pay also removes your saved Stripe secret keys — reinstalling will NOT restore them and you will have to paste them again. To just clear or refresh connected accounts, use “Reset / reconnect Split Pay accounts” on the Advanced tab instead of uninstalling and reinstalling.', 'bsd-woo-stripe-connect-split-pay' );
?>
		</p>

		<div
			id="spp-uninstall-wipe-warning"
			role="alert"
			style="<?php 
echo ( $_spp_wipe_checked ? '' : 'display:none;' );
?>margin-top:12px;padding:14px 16px;background:#fef2f2;border:1px solid #fecaca;border-left:4px solid #d63638;border-radius:4px;color:#7a1a1d;font-size:13px;line-height:1.5;">
			<strong style="display:block;margin-bottom:4px;font-size:13px;color:#7a1a1d;">
				<?php 
esc_html_e( '⚠ Warning — irreversible', 'bsd-woo-stripe-connect-split-pay' );
?>
			</strong>
			<?php 
esc_html_e( 'This removes this site’s local transfer history, connected-account records, and vendor debt records after Split Pay verifies that no product-settings recovery is pending; otherwise recovery-owned data is retained for a safe reinstall. On multisite, shared Split Pay vendor mappings are removed only if every site opts in. Product-level split values remain stored on products, and Stripe-side transfer records remain in your Stripe Dashboard.', 'bsd-woo-stripe-connect-split-pay' );
?>
		</div>
		</div><?php 
// .spp-uninstall-behavior
?>
	</div>

	<script type="text/javascript">
		(function() {
			var cb = document.getElementById('spp_uninstall_remove_all_data');
			var warn = document.getElementById('spp-uninstall-wipe-warning');
			if (cb && warn) {
				cb.addEventListener('change', function() {
					warn.style.display = cb.checked ? '' : 'none';
				});
			}
		})();
	</script>

	<script type="text/javascript">
		/*
		 * 3.8.0 — in-context "Sync connected accounts" on the Global Transfer
		 * Settings tab. After the per-integration redesign, the
		 * only way to pull a newly-added Stripe account into these dropdowns was
		 * the Integrations tab, which is easy to miss (users loop between
		 * "Manage Integrations & Connected Accounts" and the account picker).
		 * This button calls the same mode-agnostic sync the Integrations tab uses
		 * (spp_sync_all_modes), then reloads so the dropdowns re-render with the
		 * freshly-synced accounts.
		 */
		jQuery( function ( $ ) {
			$( '#spp-main-sync-accounts' ).on( 'click', function () {
				var btn    = $( this );
				var status = $( '#spp-main-sync-status' );
				if ( btn.prop( 'disabled' ) ) { return; }
				btn.prop( 'disabled', true );
				status.css( 'color', '' ).text( '<?php 
echo esc_js( __( 'Syncing connected accounts…', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
				$.post( ajaxurl, { action: 'spp_sync_all_modes', _wpnonce: btn.data( 'nonce' ) } )
					.done( function ( r ) {
						if ( r && r.success ) {
							var msg = ( r.data && r.data.message ) ? r.data.message : '<?php 
echo esc_js( __( 'Synced.', 'bsd-woo-stripe-connect-split-pay' ) );
?>';
							status.css( 'color', '#1a7f37' ).text( msg + ' <?php 
echo esc_js( __( 'Reloading…', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
							window.location.reload();
						} else {
							btn.prop( 'disabled', false );
							status.css( 'color', '#d63638' ).text( ( r && r.data && r.data.message ) ? r.data.message : '<?php 
echo esc_js( __( 'Sync failed. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
						}
					} )
					.fail( function () {
						btn.prop( 'disabled', false );
						status.css( 'color', '#d63638' ).text( '<?php 
echo esc_js( __( 'Sync request failed. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
					} );
			} );
		} );
	</script>

	<script type="text/javascript">
		/*
		 * 3.8.1 (M3/M4) — "Reset / reconnect Split Pay accounts" danger-zone button.
		 * Confirms first (it TRUNCATEs the connected-accounts cache), calls the
		 * spp_reset_accounts AJAX handler (which clears the cache then re-runs the
		 * mode-aware sync), and reloads so the dropdowns re-render. Wired inline here
		 * so no shared JS bundle change is needed.
		 */
		jQuery( function ( $ ) {
			$( '#spp-reset-accounts' ).on( 'click', function () {
				var btn    = $( this );
				var status = $( '#spp-reset-accounts-status' );
				if ( btn.prop( 'disabled' ) ) { return; }
				if ( ! window.confirm( '<?php 
echo esc_js( __( 'Reset Split Pay connected accounts? This clears the stored account list and re-fetches it from Stripe. Your Stripe keys, transfer history, and per-product splits are not affected.', 'bsd-woo-stripe-connect-split-pay' ) );
?>' ) ) { return; }
				btn.prop( 'disabled', true );
				status.css( 'color', '' ).text( '<?php 
echo esc_js( __( 'Resetting and re-syncing…', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
				$.post( ajaxurl, { action: 'spp_reset_accounts', _wpnonce: btn.data( 'nonce' ) } )
					.done( function ( r ) {
						if ( r && r.success ) {
							var msg = ( r.data && r.data.message ) ? r.data.message : '<?php 
echo esc_js( __( 'Reset complete.', 'bsd-woo-stripe-connect-split-pay' ) );
?>';
							status.css( 'color', '#1a7f37' ).text( msg + ' <?php 
echo esc_js( __( 'Reloading…', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
							window.location.reload();
						} else {
							btn.prop( 'disabled', false );
							status.css( 'color', '#d63638' ).text( ( r && r.data && r.data.message ) ? r.data.message : '<?php 
echo esc_js( __( 'Reset failed. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
						}
					} )
					.fail( function () {
						btn.prop( 'disabled', false );
						status.css( 'color', '#d63638' ).text( '<?php 
echo esc_js( __( 'Reset request failed. Please try again.', 'bsd-woo-stripe-connect-split-pay' ) );
?>' );
					} );
			} );
		} );
	</script>

</div>
