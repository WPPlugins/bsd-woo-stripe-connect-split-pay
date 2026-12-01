<?php
/**
 * Platform Status (3.8.5) — what Split Pay does on its own, what each of those
 * needs, and the diagnostics that were only reachable from WP-CLI or a
 * tab-less screen. Static text plus one read-only AJAX check.
 *
 * Included from tab-status.php.
 *
 * @package BSD_Split_Pay_Stripe_Connect_Woo
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$spp_help_integrity   = wp_create_nonce( 'spp_integrity_check' );
$spp_help_docs        = 'https://docs.splitpayplugin.com/';
?>

<div class="spp-card">
	<h2><?php esc_html_e( 'What Split Pay does automatically', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
	<ul class="spp-checks">
		<li><span class="spp-ok">&#8635;</span><span>
			<strong><?php esc_html_e( 'Failed transfers are retried.', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
			<?php esc_html_e( 'When every transfer on an order fails with an error that can clear on its own, Split Pay tries again up to 3 times, 5 minutes apart. Otherwise, or after that, open the order and choose Retry Split Pay Transfers from the order actions. Don\'t retry an order whose vendor you already paid by hand in Stripe; Split Pay cannot see that payment.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			<a href="<?php echo esc_url( $spp_help_docs . 'features/retry-failed-transfers/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
		</span></li>
		<li><span class="spp-ok">&#8635;</span><span>
			<strong><?php esc_html_e( 'Bank-debit payments are rechecked.', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
			<?php esc_html_e( 'If a delayed transfer is released before an ACH, SEPA or Bacs payment has settled, Split Pay checks again every 6 hours, up to 14 times.', 'bsd-woo-stripe-connect-split-pay' ); ?>
		</span></li>
		<li><span class="spp-ok">&#8635;</span><span>
			<strong><?php esc_html_e( 'Refunds reverse vendor transfers.', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
			<?php esc_html_e( 'A refund made on the WooCommerce order reverses the matching share of each vendor transfer. A refund made before a delayed transfer is released is deducted from it instead.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			<a href="<?php echo esc_url( $spp_help_docs . 'features/refund-handling/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'bsd-woo-stripe-connect-split-pay' ); ?> &rarr;</a>
		</span></li>
	</ul>

	<p style="margin:14px 0 6px"><strong><?php esc_html_e( 'These also run, but only when Stripe sends the event to your store:', 'bsd-woo-stripe-connect-split-pay' ); ?></strong></p>
	<ul class="spp-checks">
		<li><span class="spp-muted">&#8226;</span><span>
			<?php esc_html_e( 'Chargebacks: vendor transfers are reversed in proportion to the dispute. If you win, Split Pay adds an order note and does not re-pay the vendor.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			<code>charge.dispute.*</code>
		</span></li>
		<li><span class="spp-muted">&#8226;</span><span>
			<?php esc_html_e( 'Failed bank-debit payments: the order’s vendor transfers are reversed in full.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			<code>charge.failed</code>
		</span></li>
	</ul>
	<p class="spp-muted" style="margin:8px 0 0">
		<?php esc_html_e( 'Both arrive through the webhook you set up for the WooCommerce Stripe Payment Gateway (WooCommerce → Settings → Payments → Stripe). That webhook must be saved with its signing secret, and the endpoint in your Stripe Dashboard must include the events shown.', 'bsd-woo-stripe-connect-split-pay' ); ?>
	</p>
</div>

<div class="spp-card">
	<h2><?php esc_html_e( 'Diagnostics and help', 'bsd-woo-stripe-connect-split-pay' ); ?></h2>
	<p style="margin:0">
		<button type="button" class="button" id="spp-integrity-check" data-nonce="<?php echo esc_attr( $spp_help_integrity ); ?>">
			<?php esc_html_e( 'Check data integrity', 'bsd-woo-stripe-connect-split-pay' ); ?>
		</button>
		<span class="spp-muted" style="margin-left:8px"><?php esc_html_e( 'Read-only checks of Split Pay’s saved transfer records. Nothing is changed. Also available as wp spp verify-integrity.', 'bsd-woo-stripe-connect-split-pay' ); ?></span>
	</p>
	<div id="spp-integrity-results" style="margin-top:10px"></div>
	<ul class="spp-benefits" style="margin-top:12px">
		<li><a href="<?php echo esc_url( $spp_help_docs . 'support/troubleshooting/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Troubleshooting', 'bsd-woo-stripe-connect-split-pay' ); ?></a></li>
		<li><a href="<?php echo esc_url( $spp_help_docs . 'support/common-errors/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Common errors', 'bsd-woo-stripe-connect-split-pay' ); ?></a></li>
		<li><a href="<?php echo esc_url( $spp_help_docs . 'features/viewing-transfers/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Viewing transfers', 'bsd-woo-stripe-connect-split-pay' ); ?></a></li>
		<li><a href="<?php echo esc_url( $spp_help_docs . 'features/developer-filters/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Developer filters', 'bsd-woo-stripe-connect-split-pay' ); ?></a></li>
		<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=bsd-split-pay-stripe-connect-woo-settings&tab=stripe-configuration' ) ); ?>"><?php esc_html_e( 'Legacy Stripe keys, webhook check and account sync', 'bsd-woo-stripe-connect-split-pay' ); ?></a></li>
	</ul>
</div>

<script>
( function () {
	var btn = document.getElementById( 'spp-integrity-check' );
	if ( ! btn ) {
		return;
	}
	btn.addEventListener( 'click', function () {
		var out = document.getElementById( 'spp-integrity-results' );
		var fd  = new FormData();
		btn.disabled = true;
		out.textContent = <?php echo wp_json_encode( __( 'Checking…', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
		fd.append( 'action', 'spp_integrity_check' );
		fd.append( '_wpnonce', btn.getAttribute( 'data-nonce' ) );
		fetch( window.ajaxurl || <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', credentials: 'same-origin', body: fd } )
			.then( function ( r ) { return r.json(); } )
			.then( function ( j ) {
				btn.disabled = false;
				if ( ! j || ! j.success || ! j.data || ! j.data.rows ) {
					out.textContent = ( j && j.data && j.data.message ) ? j.data.message : <?php echo wp_json_encode( __( 'The check could not run.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
					return;
				}
				out.textContent = '';
				j.data.rows.forEach( function ( row ) {
					var d = document.createElement( 'div' );
					var icon = document.createElement( 'span' );
					d.className = 'spp-pf-row';
					icon.className = row.ok ? 'spp-ok' : 'spp-warn';
					icon.textContent = row.ok ? '✓' : '⚠';
					d.appendChild( icon );
					d.appendChild( document.createTextNode( ' ' + row.label ) );
					out.appendChild( d );
				} );
			} )
			.catch( function () {
				btn.disabled = false;
				out.textContent = <?php echo wp_json_encode( __( 'The check could not run.', 'bsd-woo-stripe-connect-split-pay' ) ); ?>;
			} );
	} );
} )();
</script>
