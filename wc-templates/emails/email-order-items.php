<?php
/**
 * Email Order Items
 *
 * This template can be overridden by copying it to yourtheme/woocommerce/emails/email-order-items.php.
 *
 * HOWEVER, on occasion WooCommerce will need to update template files and you
 * (the theme developer) will need to copy the new files to your theme to
 * maintain compatibility. We try to do this as little as possible, but it does
 * happen. When this occurs the version of the template file will be bumped and
 * the readme will list any important changes.
 *
 * @see     https://woo.com/document/template-structure/
 * @package WooCommerce\Templates\Emails
 * @version 3.7.0
 */

defined( 'ABSPATH' ) || exit;
global $email_obj;
// \WC_Stripe_Logger::log( ': email-order-items-args ' . print_r( $args, true ) );
require_once SPP_PLUGIN_INCLUDES . '/admin/list-tables/class-bsd-split-pay-stripe-connect-woo-table-transfers.php';
$bsd_scsp_list_table = new \BSD_Split_Pay_Stripe_Connect_Woo\Inc\Admin\BSD_SCSP_List_Table_Transfers();
$stripe_mode         = $bsd_scsp_list_table->get_stripe_mode();

$text_align  = is_rtl() ? 'right' : 'left';
$margin_side = is_rtl() ? 'left' : 'right';

$transfer_taxes = get_option( 'transfer_taxes', false );

// 3.7.6 (sc-EMAIL-ITEMS-NULL): when WC invokes this template via
// wc_get_template_html() in some contexts (action-scheduled re-sends,
// manual re-sends from the order admin, certain email plugin overrides),
// $items is NOT pre-populated. Fall back to deriving it from the order
// so we never throw "Undefined variable" warnings into a customer's
// inbox. Found by gap-test G6 (email HTML structure verification).
if ( ! isset( $items ) ) {
	$items = ( isset( $order ) && is_object( $order ) && method_exists( $order, 'get_items' ) )
		? $order->get_items()
		: array();
}

foreach ( $items as $item_id => $item ) :
	$product       = $item->get_product();
	$sku           = '';
	$purchase_note = '';
	$image         = '';

	if ( ! apply_filters( 'woocommerce_order_item_visible', true, $item ) ) {
		continue;
	}

	if ( is_object( $product ) ) {
		$sku           = $product->get_sku();
		$purchase_note = $product->get_purchase_note();
		$image         = $product->get_image( $image_size );
	}

	?>
	<tr class="<?php echo esc_attr( apply_filters( 'woocommerce_order_item_class', 'order_item', $item, $order ) ); ?>">
		<td class="td" style="text-align:<?php echo esc_attr( $text_align ); ?>; vertical-align: middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; word-wrap:break-word;">
		<?php

		// Show title/image etc.
		if ( $show_image ) {
			echo wp_kses_post( apply_filters( 'woocommerce_order_item_thumbnail', $image, $item ) );
		}

		// Product name.
		echo wp_kses_post( apply_filters( 'woocommerce_order_item_name', $item->get_name(), $item, false ) );

		// SKU.
		if ( $show_sku && $sku ) {
			echo wp_kses_post( ' (#' . $sku . ')' );
		}

		// allow other plugins to add additional product information here.
		do_action( 'woocommerce_order_item_meta_start', $item_id, $item, $order, $plain_text );

		wc_display_item_meta(
			$item,
			array(
				'label_before' => '<strong class="wc-item-meta-label" style="float: ' . esc_attr( $text_align ) . '; margin-' . esc_attr( $margin_side ) . ': .25em; clear: both">',
			)
		);

		// allow other plugins to add additional product information here.
		do_action( 'woocommerce_order_item_meta_end', $item_id, $item, $order, $plain_text );

		?>
		</td>
		<td class="td" style="text-align:<?php echo esc_attr( $text_align ); ?>; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;">
			<?php
			$qty          = $item->get_quantity();
			$refunded_qty = $order->get_qty_refunded_for_item( $item_id );

			if ( $refunded_qty ) {
				$qty_display = '<del>' . esc_html( $qty ) . '</del> <ins>' . esc_html( $qty - ( $refunded_qty * -1 ) ) . '</ins>';
			} else {
				$qty_display = esc_html( $qty );
			}
			echo wp_kses_post( apply_filters( 'woocommerce_email_order_item_quantity', $qty_display, $item ) );
			?>
		</td>
		<td class="td" style="text-align:<?php echo esc_attr( $text_align ); ?>; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;">
			<?php echo wp_kses_post( $order->get_formatted_line_subtotal( $item ) ); ?>
		</td>
		<?php
		if ( $sent_to_admin && isset( $email_obj->transfer_data ) ) {
			// Sum this line's expected transfers across every bucket that targets it,
			// so the "Expected Transfer Amount" column is meaningful instead of a
			// hardcoded 0.00 (the per-account breakdown still renders in the rows below).
			$line_expected_transfer = 0.0;
			$pid_for_total          = $product->get_id();
			foreach ( array( 'product_transfer', 'product_shipping_transfer' ) as $bucket_key ) {
				if ( empty( $email_obj->transfer_data[ $bucket_key ] ) || ! is_array( $email_obj->transfer_data[ $bucket_key ] ) ) {
					continue;
				}
				foreach ( $email_obj->transfer_data[ $bucket_key ] as $line_td ) {
					if ( isset( $line_td['product_id'], $line_td['transfer_value'] )
						&& (int) $line_td['product_id'] === (int) $pid_for_total
						&& ( ! isset( $line_td['status'] ) || $line_td['status'] !== 'failed' ) ) {
						$line_expected_transfer += (float) $line_td['transfer_value'];
					}
				}
			}
			if ( ! empty( $email_obj->transfer_data['product_extras_transfer'] ) && is_array( $email_obj->transfer_data['product_extras_transfer'] ) ) {
				foreach ( $email_obj->transfer_data['product_extras_transfer'] as $line_td ) {
					if ( isset( $line_td['entered_transfer_value'] ) && isset( $line_td['product_id'] ) && (int) $line_td['product_id'] === (int) $pid_for_total ) {
						$line_expected_transfer += isset( $line_td['transfer_value'] )
							? (float) $line_td['transfer_value']
							: (float) $line_td['entered_transfer_value'];
					}
				}
			}
			?>
			<td class="td" style="text-align:<?php echo esc_attr( $text_align ); ?>; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;">
				<?php echo $line_expected_transfer > 0 ? wp_kses_post( wc_price( $line_expected_transfer ) ) : ''; ?>
			</td>
		<?php } ?>
	</tr>
	<?php
	if ( isset( $email_obj->transfer_data ) ) {

		$transfer_account = $email_obj->transfer_data;
		foreach ( $transfer_account['product_transfer'] as $transfer_detail ) {
			if ( $product->get_id() == $transfer_detail['product_id'] ) {
				$font_color = '';

				$transfer_url = '#';
				if ( isset( $transfer_detail['transfer']->id ) && ! empty( $transfer_detail['transfer']->id ) ) {
					$transfer_url = 'https://dashboard.stripe.com/' . $stripe_mode . '/connect/transfers/' . esc_attr( $transfer_detail['transfer']->id );
					}

				if ( $transfer_detail['transfer_type'] == 'percentage' ) {
					$transfer_type = esc_html__( 'Percentage:', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . $transfer_detail['transfer_percentage_or_fixed'] . '%';
					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['transfer_value'] ) . '</a>';
				} else {
					$entered_value = isset( $transfer_detail['entered_transfer_value'] )
						? $transfer_detail['entered_transfer_value']
						: $transfer_detail['transfer_value'];
					$transfer_type = esc_html__( 'Fixed Amount :', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . wc_price( $entered_value );
					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['transfer_value'] ) . '</a>';
					}
				if ( isset( $transfer_detail['status'] ) && $transfer_detail['status'] == 'failed' ) {
					$account_value = esc_html__( 'Failed', 'bsd-woo-stripe-connect-split-pay' );
					$font_color    = 'color: red;';
				}
				?>
					<tr>
						<td colspan="2" class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"> <?php esc_html_e( 'Transfer to', 'bsd-woo-stripe-connect-split-pay' ); ?> : <?php echo esc_html( $transfer_detail['account_id'] ); ?></td>
						<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"><?php echo wp_kses_post( $transfer_type ); ?></td>
						<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; <?php echo esc_attr( $font_color ); ?>"><?php echo wp_kses_post( $account_value ); ?></td>
					</tr>
				<?php
			}
		}
	
		
		/** Product extras tansfer start */
		if ( isset( $transfer_account['product_extras_transfer'] ) && ! empty( $transfer_account['product_extras_transfer'] ) ) {
			foreach ( $transfer_account['product_extras_transfer'] as $transfer_detail ) {
		
				if($product->get_id() == $transfer_detail['product_id'] || $product->get_variation_id() == $transfer_detail['variation_id'] ) {

		
					if ( isset( $transfer_detail['entered_transfer_value'] ) && ! empty( $transfer_detail['entered_transfer_value'] ) ) {
						$font_color = '';
						$actual_transfer_value = isset( $transfer_detail['transfer_value'] )
							? (float) $transfer_detail['transfer_value']
							: (float) $transfer_detail['entered_transfer_value'];
						
						$transfer_url = '#';
						if ( isset( $transfer_detail['product_extras_transfer']->id ) && ! empty( $transfer_detail['product_extras_transfer']->id ) ) {
								$transfer_url = 'https://dashboard.stripe.com/' . $stripe_mode . '/connect/transfers/' . esc_attr( $transfer_detail['product_extras_transfer']->id );
	}

						if ( $transfer_detail['transfer_type'] == '12' ) {
								$transfer_type = $transfer_detail['label'];

								$transfer_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $actual_transfer_value ) . '</a>';
						} 
						if ( isset( $transfer_detail['status'] ) && $transfer_detail['status'] == 'failed' ) {
								$transfer_value = esc_html__( 'Failed', 'bsd-woo-stripe-connect-split-pay' );
								$font_color     = 'color: red;';
						}

					?>
							<tr>
								<td colspan="2" class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"> <?php echo esc_html($transfer_detail['group_title']); esc_html_e( ' Transfer to', 'bsd-woo-stripe-connect-split-pay' ); ?> : <?php echo esc_html( $transfer_detail['account_id'] ); ?></td>
								<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"><?php echo wp_kses_post( $transfer_type ); ?></td>
								<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; <?php echo esc_attr( $font_color ); ?>"><?php echo wp_kses_post( $transfer_value ); ?></td>
							</tr>								
					<?php }
				}
			}
		}
		/** Product extras tansfer end */
	}

	?>
	<?php

	if ( isset( $email_obj->transfer_data ) ) {

		$transfer_account = $email_obj->transfer_data;
		foreach ( $transfer_account['product_shipping_transfer'] as $transfer_detail ) {
			if ( $product->get_id() == $transfer_detail['product_id'] ) {
				$font_color = '';

				$transfer_url = '#';
				if ( isset( $transfer_detail['transfer']->id ) && ! empty( $transfer_detail['transfer']->id ) ) {
					$transfer_url = 'https://dashboard.stripe.com/' . $stripe_mode . '/connect/transfers/' . esc_attr( $transfer_detail['transfer']->id );
				}

				if ( $transfer_detail['transfer_type'] == 'percentage' ) {
					$transfer_type = esc_html__( 'Percentage:', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . $transfer_detail['transfer_percentage_or_fixed'] . '%';
					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['transfer_value'] ) . '</a>';
				} else {
					$entered_value = isset( $transfer_detail['entered_transfer_value'] )
						? $transfer_detail['entered_transfer_value']
						: $transfer_detail['transfer_value'];
					$transfer_type = esc_html__( 'Fixed Amount :', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . wc_price( $entered_value );
					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['transfer_value'] ) . '</a>';
				}
				if ( isset( $transfer_detail['status'] ) && $transfer_detail['status'] == 'failed' ) {
					$account_value = esc_html__( 'Failed', 'bsd-woo-stripe-connect-split-pay' );
					$font_color    = 'color: red;';
				}

				?>
					<tr>
						<td colspan="2" class="td" style="text-align: right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"> <?php esc_html_e( 'Shipping Transfer to', 'bsd-woo-stripe-connect-split-pay' ); ?> : <?php echo esc_html( $transfer_detail['account_id'] ); ?></td>
						<td class="td" style="text-align: right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"><?php echo wp_kses_post( $transfer_type ); ?></td>
						<td class="td" style="text-align: right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; <?php echo esc_attr( $font_color ); ?>"><?php echo wp_kses_post( $account_value ); ?></td>
					</tr>
				<?php
			}
		}
	}

	if ( isset( $email_obj->transfer_data ) && $transfer_taxes == '1' ) {

		$transfer_account = $email_obj->transfer_data;
		foreach ( $transfer_account['product_transfer'] as $transfer_detail ) {
			if ( $product->get_id() == $transfer_detail['product_id'] && isset( $transfer_detail['account_wise_tax'] ) && ! empty( $transfer_detail['account_wise_tax'] ) ) {
				$font_color = '';

				$transfer_url = '#';
				if ( isset( $transfer_detail['transfer']->id ) && ! empty( $transfer_detail['transfer']->id ) ) {
					$transfer_url = 'https://dashboard.stripe.com/' . $stripe_mode . '/connect/transfers/' . esc_attr( $transfer_detail['transfer']->id );
					}

				if ( $transfer_detail['transfer_type'] == 'percentage' ) {
					// 3.8.1 (V6): the tax line's percentage must reflect the TAX
					// transferred, not the product commission %. Derive it from the
					// tax figures ("All" -> 100%, "partial" -> the product %). The
					// transferred amount below is unchanged.
					$tax_total     = isset( $transfer_detail['item_tax_total'] ) ? (float) $transfer_detail['item_tax_total'] : 0;
					$tax_percent   = $tax_total > 0 ? round( (float) $transfer_detail['account_wise_tax'] / $tax_total * 100, 2 ) . '%' : '';
					$transfer_type = esc_html__( 'Percentage:', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . $tax_percent;

					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['account_wise_tax'] ) . '</a>';
					} else {
					$transfer_type = esc_html__( 'Fixed Amount :', 'bsd-woo-stripe-connect-split-pay' ) . '<br/>' . wc_price( $transfer_detail['account_wise_tax'] );

					$account_value = '<a href="' . esc_url( $transfer_url ) . '" target="_blank" rel="noopener noreferrer">' . wc_price( $transfer_detail['account_wise_tax'] ) . '</a>';
					}
				if ( isset( $transfer_detail['status'] ) && $transfer_detail['status'] == 'failed' ) {
					$account_value = esc_html__( 'Failed', 'bsd-woo-stripe-connect-split-pay' );
					$font_color    = 'color: red;';
					}
				?>
						<tr>
							<td colspan="2" class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"> <?php esc_html_e( 'Tax Transfer to', 'bsd-woo-stripe-connect-split-pay' ); ?> : <?php echo esc_html( $transfer_detail['account_id'] ); ?></td>
							<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;"><?php echo wp_kses_post( $transfer_type ); ?></td>
							<td class="td" style="text-align:right; background-color: #f7f7f7; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif; <?php echo esc_attr( $font_color ); ?>"><?php echo wp_kses_post( $account_value ); ?></td>
						</tr>
					<?php
			}
		}
	}


	if ( $show_purchase_note && $purchase_note ) {
		?>
		<tr>
			<td colspan="3" style="text-align:<?php echo esc_attr( $text_align ); ?>; vertical-align:middle; font-family: 'Helvetica Neue', Helvetica, Roboto, Arial, sans-serif;">
				<?php
				echo wp_kses_post( wpautop( do_shortcode( $purchase_note ) ) );
				?>
			</td>
		</tr>
		<?php
	}
	?>

<?php endforeach; ?>
