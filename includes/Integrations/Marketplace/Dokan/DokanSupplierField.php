<?php

namespace SplitPay\Integrations\Marketplace\Dokan;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The per-product "Supplier Vendor" field — the UI half of the headline Dokan
 * feature, the per-product control Jess (KegSwappa) asked for.
 *
 * Renders inside the Split Pay product tab (the spp_after_product_split_pay_fields
 * extension point, present only when Dokan is active) a Dokan-vendor dropdown plus
 * a fixed-amount / percentage payment. On save it persists three dedicated metas
 * that DokanSupplierResolver reads at transfer time:
 *   _bsd_spp_dokan_supplier_vendor_id  → the supplier (e.g. brewery) Dokan user id
 *   _bsd_spp_dokan_supplier_type       → 'amount' | 'percentage'
 *   _bsd_spp_dokan_supplier_value      → the wholesale amount / percentage
 *
 * It deliberately does NOT touch the manual recipient arrays — the supplier is
 * injected as a separate recipient at charge time — so a manual split and a
 * supplier can coexist on one product with no index juggling.
 *
 * @since 3.8.0
 */
class DokanSupplierField {

	private VendorAccountResolver $resolver;
	private DokanIntegration $adapter;

	public function __construct( VendorAccountResolver $resolver, DokanIntegration $adapter ) {
		$this->resolver = $resolver;
		$this->adapter  = $adapter;
	}

	public function registerHooks(): void {
		add_action( 'spp_after_product_split_pay_fields', [ $this, 'render' ], 10, 1 );
		add_action( 'woocommerce_process_product_meta', [ $this, 'save' ], 20, 1 );
		add_action( 'dokan_process_product_meta', [ $this, 'save' ], 20, 1 );
		// The supplier is a per-product setting, so the SPP product tab (default
		// show_if_simple) must also show on VARIABLE products.
		add_filter( 'spp_product_data_tab_classes', [ $this, 'showForVariable' ] );
		// Headroom warning when the saved supplier exceeds the product's commission.
		add_action( 'admin_notices', [ $this, 'maybeShowHeadroomNotice' ] );
	}

	/** Opt the SPP product tab into variable products so the supplier field shows. */
	public function showForVariable( $classes ) {
		if ( is_array( $classes ) && ! in_array( 'show_if_variable', $classes, true ) ) {
			$classes[] = 'show_if_variable';
		}
		return $classes;
	}

	/** @param \WP_Post|int $post */
	public function render( $post ): void {
		$postId = is_object( $post ) ? (int) $post->ID : (int) $post;
		if ( $postId <= 0 ) {
			$postId = (int) get_the_ID();
		}
		if ( $postId <= 0 ) {
			return;
		}

		$selectedVendor = (int) get_post_meta( $postId, '_bsd_spp_dokan_supplier_vendor_id', true );
		$type           = get_post_meta( $postId, '_bsd_spp_dokan_supplier_type', true );
		$type           = ( $type === 'percentage' ) ? 'percentage' : 'amount';
		$value          = (string) get_post_meta( $postId, '_bsd_spp_dokan_supplier_value', true );
		$vendors        = $this->vendorChoices();
		?>
		<div class="options_group spp-dokan-supplier" style="padding:10px 12px;border-top:1px solid #eee">
			<input type="hidden" name="bsd_spp_dokan_supplier_present" value="1" />
			<p class="form-field" style="margin-bottom:6px">
				<strong><?php esc_html_e( 'Supplier Vendor (Dokan)', 'bsd-woo-stripe-connect-split-pay' ); ?></strong>
			</p>
			<p class="bsd-scsp-helper-text" style="margin:0 0 10px">
				<?php esc_html_e( 'Pay a second Dokan vendor (for example, the brewery that supplies this product) its own Stripe transfer on each sale. Dokan still pays the listing vendor as usual. This payment comes out of your Dokan commission on this product, so set that commission high enough to cover this payment plus what you want to keep.', 'bsd-woo-stripe-connect-split-pay' ); ?>
			</p>

			<p class="form-field">
				<label for="bsd_spp_dokan_supplier_vendor_id"><?php esc_html_e( 'Supplier vendor', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
				<select name="bsd_spp_dokan_supplier_vendor_id" id="bsd_spp_dokan_supplier_vendor_id" class="wc-enhanced-select" style="width:60%">
					<option value="0"><?php esc_html_e( '— None —', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
					<?php foreach ( $vendors as $vid => $vlabel ) : ?>
						<option value="<?php echo esc_attr( (string) $vid ); ?>" <?php selected( $selectedVendor, $vid ); ?>><?php echo esc_html( $vlabel ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>

			<p class="form-field">
				<label for="bsd_spp_dokan_supplier_type"><?php esc_html_e( 'Supplier payment', 'bsd-woo-stripe-connect-split-pay' ); ?></label>
				<select name="bsd_spp_dokan_supplier_type" id="bsd_spp_dokan_supplier_type" style="width:30%">
					<option value="amount" <?php selected( $type, 'amount' ); ?>><?php esc_html_e( 'Fixed amount', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
					<option value="percentage" <?php selected( $type, 'percentage' ); ?>><?php esc_html_e( 'Percentage', 'bsd-woo-stripe-connect-split-pay' ); ?></option>
				</select>
				<input type="number" min="0" step="0.01" name="bsd_spp_dokan_supplier_value" id="bsd_spp_dokan_supplier_value" value="<?php echo esc_attr( $value ); ?>" placeholder="<?php esc_attr_e( 'e.g. 20', 'bsd-woo-stripe-connect-split-pay' ); ?>" style="width:28%" />
			</p>

			<?php $c = $this->dokanCommission( $postId ); if ( $c['pct'] !== null ) : ?>
				<p class="bsd-scsp-helper-text" style="margin:4px 0 0">
					<?php
					echo esc_html__( 'Dokan commission on this product:', 'bsd-woo-stripe-connect-split-pay' ) . ' ';
					echo '<strong>' . esc_html( rtrim( rtrim( number_format( (float) $c['pct'], 2 ), '0' ), '.' ) . '%' );
					if ( $c['amount'] !== null && function_exists( 'wc_price' ) ) {
						echo ' (' . wp_kses_post( wc_price( (float) $c['amount'] ) ) . ')';
					}
					echo '</strong>. ';
					echo esc_html__( 'The supplier payment must fit inside this commission, with room left for what you keep, or the transfer can fail.', 'bsd-woo-stripe-connect-split-pay' );
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The product's Dokan commission as { pct, amount, price } — what the platform
	 * retains, hence the ceiling for (supplier + platform fee). pct is null when
	 * Dokan can't resolve a clean percentage (then no headroom hint/warning).
	 *
	 * @return array{pct:?float,amount:?float,price:float}
	 */
	private function dokanCommission( int $productId ): array {
		$out     = array( 'pct' => null, 'amount' => null, 'price' => 0.0 );
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $productId ) : null;
		if ( ! $product ) {
			return $out;
		}
		$out['price'] = (float) $product->get_price();
		$transferPct  = ( new DokanCommissionHandler() )->transferPercentForProduct( $productId );
		if ( $transferPct === null ) {
			return $out;
		}
		$out['pct']    = max( 0.0, 100.0 - (float) $transferPct );
		$out['amount'] = $out['price'] > 0 ? ( $out['price'] * $out['pct'] / 100.0 ) : null;
		return $out;
	}

	/** Warn (once) after a save where the supplier payment exceeds the commission. */
	public function maybeShowHeadroomNotice(): void {
		$key = 'spp_dokan_headroom_' . get_current_user_id();
		$pid = (int) get_transient( $key );
		if ( $pid <= 0 ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-warning is-dismissible"><p>' .
			esc_html__( 'Split Pay: the Supplier Vendor payment exceeds this product\'s Dokan commission. The supplier transfer may fail or leave nothing for your platform fee — lower the supplier amount or raise the product\'s Dokan commission.', 'bsd-woo-stripe-connect-split-pay' ) .
			'</p></div>';
	}

	/**
	 * Persist the supplier metas. Short-circuits when our marker isn't posted (so a
	 * programmatic / partial save never clears the field), mirroring the SPP product
	 * tab's own form-presence guard. Runs on both the WP-admin and Dokan dashboard
	 * product saves; WooCommerce/Dokan have already verified the save nonce, which
	 * only proves the user may edit this product. 3.8.5 (N-13): the field is shown
	 * only to store managers in wp-admin, so writing it also requires
	 * manage_woocommerce — a Dokan seller cannot set the supplier payout.
	 *
	 * @param int $postId
	 */
	public function save( $postId ): void {
		$postId = (int) $postId;
		if ( $postId <= 0 || empty( $_POST['bsd_spp_dokan_supplier_present'] ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$vendorId = isset( $_POST['bsd_spp_dokan_supplier_vendor_id'] ) ? absint( wp_unslash( $_POST['bsd_spp_dokan_supplier_vendor_id'] ) ) : 0;
		$type     = isset( $_POST['bsd_spp_dokan_supplier_type'] ) ? sanitize_text_field( wp_unslash( $_POST['bsd_spp_dokan_supplier_type'] ) ) : 'amount';
		$type     = ( $type === 'percentage' ) ? 'percentage' : 'amount';
		$value    = isset( $_POST['bsd_spp_dokan_supplier_value'] ) ? (float) wp_unslash( $_POST['bsd_spp_dokan_supplier_value'] ) : 0.0;

		$headroomKey = 'spp_dokan_headroom_' . get_current_user_id();
		if ( $vendorId > 0 && $value > 0 ) {
			update_post_meta( $postId, '_bsd_spp_dokan_supplier_vendor_id', $vendorId );
			update_post_meta( $postId, '_bsd_spp_dokan_supplier_type', $type );
			update_post_meta( $postId, '_bsd_spp_dokan_supplier_value', (string) $value );

			// Headroom check: a supplier payment above the product's Dokan commission
			// leaves nothing for the platform fee and can fail the transfer.
			$c       = $this->dokanCommission( $postId );
			$exceeds = ( $type === 'percentage' && $c['pct'] !== null && $value > $c['pct'] )
				|| ( $type === 'amount' && $c['amount'] !== null && $value > $c['amount'] );
			if ( $exceeds ) {
				set_transient( $headroomKey, $postId, MINUTE_IN_SECONDS );
			} else {
				delete_transient( $headroomKey );
			}
		} else {
			delete_post_meta( $postId, '_bsd_spp_dokan_supplier_vendor_id' );
			delete_post_meta( $postId, '_bsd_spp_dokan_supplier_type' );
			delete_post_meta( $postId, '_bsd_spp_dokan_supplier_value' );
			delete_transient( $headroomKey );
		}
	}

	/**
	 * Dokan vendors as id => shop name for the dropdown. Prefers the Dokan vendor
	 * manager (store names); falls back to a seller WP_User_Query.
	 *
	 * @return array<int,string>
	 */
	private function vendorChoices(): array {
		$out = [];

		if ( function_exists( 'dokan' ) ) {
			$dokan = dokan();
			// dokan()->vendor resolves via a __get container magic method, so isset()
			// is always false — read it directly and null-check.
			$vendorMgr = is_object( $dokan ) ? $dokan->vendor : null;
			if ( is_object( $vendorMgr ) && method_exists( $vendorMgr, 'get_vendors' ) ) {
				$list = $vendorMgr->get_vendors( [ 'number' => 300 ] );
				foreach ( (array) $list as $v ) {
					if ( is_object( $v ) && method_exists( $v, 'get_id' ) ) {
						$id = (int) $v->get_id();
						if ( $id <= 0 ) {
							continue;
						}
						$name      = method_exists( $v, 'get_shop_name' ) ? trim( (string) $v->get_shop_name() ) : '';
						$out[ $id ] = $name !== '' ? $name : ( '#' . $id );
					}
				}
			}
		}

		if ( empty( $out ) && class_exists( 'WP_User_Query' ) ) {
			$q = new \WP_User_Query( [ 'role' => 'seller', 'number' => 300, 'fields' => [ 'ID', 'display_name' ], 'orderby' => 'display_name' ] );
			foreach ( (array) $q->get_results() as $u ) {
				$out[ (int) $u->ID ] = $u->display_name !== '' ? $u->display_name : ( '#' . (int) $u->ID );
			}
		}

		asort( $out );
		return $out;
	}
}
