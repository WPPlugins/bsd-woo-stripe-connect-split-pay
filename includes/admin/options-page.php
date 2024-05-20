<?php

namespace BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin;

if (!function_exists('BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\bsd_scsp_options')) {
    function bsd_scsp_options()
    {
?>
        <div class='wrap'>
            <h1><?php esc_html_e('Split Pay for Stripe Connect on WooCommerce', 'bsd-split-pay-stripe-connect-woo'); ?></h1>
            <?php settings_errors(); ?>
            <div id='poststuff'>
                <div id='post-body' class='metabox-holder columns-1'>
                    <!-- Content -->
                    <div id='post-body-content'>
                        <div class='inside' id='bsd-split-pay-stripe-connect-woo-settings'>
                            <?php $active_tab = isset($_GET['tab']) ? sanitize_text_field($_GET['tab']) : 'main'; ?>
                            <div class='nav-tab-wrapper bsd-split-pay-stripe-connect-woo-settings-header'>
                                <a href='?page=bsd-split-pay-stripe-connect-woo-settings&tab=main' class="nav-tab <?php echo $active_tab == 'main' ? 'nav-tab-active' : ''; ?>">
                                    <?php esc_html_e('Settings', 'bsd-split-pay-stripe-connect-woo'); ?>
                                </a>

                                <a href='?page=bsd-split-pay-stripe-connect-woo-settings&tab=transfers' class="nav-tab <?php echo $active_tab == 'transfers' ? 'nav-tab-active' : ''; ?>">
                                    <?php esc_html_e('Transfers', 'bsd-split-pay-stripe-connect-woo'); ?>
                                </a>

                                <a href='?page=bsd-split-pay-stripe-connect-woo-settings&tab=bulk-editor' class="nav-tab <?php echo $active_tab == 'bulk-editor' ? 'nav-tab-active' : ''; ?>">
                                    <?php esc_html_e('Bulk Editor', 'bsd-split-pay-stripe-connect-woo'); ?>
                                </a>
                            </div>

                            <!-- <form method='POST' action='admin-post.php'> -->
                            <?php
                            switch ($active_tab) {
                                case 'main':
                                    echo "<form method='POST' action='options.php'>";
                                    include_once('partials/tab-main.php');
                                    echo '</form>';
                                    break;
                                case 'transfers':
                                    include_once('partials/tab-transfers.php');
                                    break;
                                case 'bulk-editor':
                                    include_once('partials/spp-bulk-editor-html.php');
                                    break;
                            }
                            ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
<?php
    }
}
