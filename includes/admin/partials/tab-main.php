<?php

?>
<div class='bsd-scsp-settings'>
  <input type='hidden' name='tab_name' value='main'>
  <?php
    settings_fields( 'bsd_scsp_options_main' );
    do_settings_sections( 'bsd-split-pay-stripe-connect-woo' );
    submit_button();

    ?>
</div>