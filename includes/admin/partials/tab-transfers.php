<?php

if ( !function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\Inc\\Admin\\render_transfers_list_table' ) ) {
    function render_transfers_list_table()
    {
    }

}
if ( !function_exists( 'render_list_table_screenshot' ) ) {
    function render_list_table_screenshot()
    {
        $image_path = BSD_SCSP_PLUGIN_ASSETS . '/stripe-connect-transfers-table.png';
        $upgrade_url = '?billing_cycle=annual&page=bsd-split-pay-stripe-connect-woo-pricing';
        if ( function_exists( 'bsdwcscsp_fs' ) ) {
            $upgrade_url = bsdwcscsp_fs()->get_upgrade_url();
        }
        $text = 'You can also view Transfers in the <a href="https://dashboard.stripe.com/connect/transfers" target="_blank">Stripe Dashboard</a>. Be sure to switch to TEST or LIVE mode accordingly.';
        echo  '<section>' ;
        echo  '<h1>' . __( 'PRO Feature', 'bsd-split-pay-stripe-connect-woo' ) . '</h1>' ;
        echo  '<a href="' . esc_url( $upgrade_url ) . '">' . __( 'Upgrade >', 'bsd-split-pay-stripe-connect-woo' ) . '</a><br/>' ;
        echo  wp_kses_post( $text ) ;
        echo  '</section>' ;
        echo  '<figure>' ;
        echo  '<img src="' . esc_attr( $image_path ) . '" alt="Blurred example of Stripe Connect Transfers list table" style="width:100%">' ;
        echo  '</figure>' ;
    }

}
?>

<div class='bsd-scsp-settings'>
  <?php 

if ( function_exists( 'BSD_Split_Pay_Stripe_Connect_Woo\\bsdwcscsp_fs' ) ) {
    if ( BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->can_use_premium_code() ) {
        render_transfers_list_table();
    }
    if ( BSD_Split_Pay_Stripe_Connect_Woo\bsdwcscsp_fs()->is_not_paying() ) {
        render_list_table_screenshot();
    }
} else {
    render_list_table_screenshot();
}

?>
</div>