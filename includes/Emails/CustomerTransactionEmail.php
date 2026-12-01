<?php

namespace SplitPay\Emails;

use SplitPay\Core\CurrencyHelper;
use SplitPay\Core\VendorAutomation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Your money was sent" email to the paying CUSTOMER (3.8.0, sc-7200).
 *
 * Complements (does not replace) WooCommerce's standard order emails: it
 * confirms that the split transfer to the vendor actually happened, which
 * the stock "order processing" email cannot promise. Sent at most once per
 * order — guarded by `_spp_customer_tx_email_sent` order meta so multi-item
 * orders with several transfers don't spam the customer.
 *
 * @since 3.8.0
 */
class CustomerTransactionEmail extends \WC_Email {

	private const SENT_FLAG_META = '_spp_customer_tx_email_sent';

	/** @var array Last trigger payload (order_id, destination, amount, transfer_id). */
	protected $transfer_payload = [];

	public function __construct() {
		$this->id             = 'spp_customer_transaction';
		$this->title          = __( 'Split Pay: Money Sent Confirmation', 'bsd-woo-stripe-connect-split-pay' );
		$this->description    = __( 'Sent to the customer when their payment has been transferred to the vendor.', 'bsd-woo-stripe-connect-split-pay' );
		$this->heading        = __( 'Your money was sent', 'bsd-woo-stripe-connect-split-pay' );
		$this->subject        = __( '[{site_title}] Your money was sent', 'bsd-woo-stripe-connect-split-pay' );
		$this->customer_email = true;

		parent::__construct();
	}

	/**
	 * Send the email for a successful transfer (once per order).
	 *
	 * @param array $payload ['order_id','destination','amount','transfer_id'] — amount in Stripe minor units.
	 */
	public function trigger( $payload ): void {
		if ( ! is_array( $payload ) || empty( $payload['order_id'] ) ) {
			return;
		}

		$order = wc_get_order( (int) $payload['order_id'] );
		if ( ! $order ) {
			return;
		}

		// Once per order: several transfers (multi-vendor order, retries)
		// must not produce several customer emails.
		if ( $order->get_meta( self::SENT_FLAG_META ) === '1' ) {
			return;
		}

		$this->object           = $order;
		$this->recipient        = $order->get_billing_email();
		$this->transfer_payload = $payload;

		$this->placeholders['{order_number}'] = $order->get_order_number();

		if ( ! $this->is_enabled() || ! $this->get_recipient() ) {
			return;
		}

		$sent = $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		if ( $sent ) {
			$order->update_meta_data( self::SENT_FLAG_META, '1' );
			$order->save();
		}
	}

	public function get_content_html() {
		return $this->buildContent( false );
	}

	public function get_content_plain() {
		return $this->buildContent( true );
	}

	protected function buildContent( bool $plain ): string {
		$order    = $this->object;
		$payload  = $this->transfer_payload;
		$currency = $order instanceof \WC_Order ? $order->get_currency() : get_woocommerce_currency();
		// The customer paid the ORDER total — not the vendor's split portion
		// (the transfer amount in the payload is net of the platform share).
		$amount = $order instanceof \WC_Order
			? (float) $order->get_total()
			: CurrencyHelper::fromStripeAmount( (int) ( $payload['amount'] ?? 0 ), $currency );
		$vendor = VendorAutomation::resolveVendorLabel( (string) ( $payload['destination'] ?? '' ) );

		$lines   = [];
		$lines[] = sprintf(
			/* translators: 1: formatted amount, 2: vendor name, 3: order number. */
			__( 'Your payment of %1$s to %2$s was sent successfully (order #%3$s).', 'bsd-woo-stripe-connect-split-pay' ),
			wp_strip_all_tags( wc_price( $amount, [ 'currency' => $currency ] ) ),
			$vendor,
			$order instanceof \WC_Order ? $order->get_order_number() : (string) ( $payload['order_id'] ?? '' )
		);
		$lines[] = __( 'Thank you for your payment!', 'bsd-woo-stripe-connect-split-pay' );

		// 3.8.5: the "Additional content" box WooCommerce shows for this email is
		// now included (it was displayed on the settings screen but never sent).
		$additional = method_exists( $this, 'get_additional_content' ) ? trim( (string) $this->get_additional_content() ) : '';
		if ( $plain ) {
			if ( $additional !== '' ) {
				$lines[] = $additional;
			}
			return implode( "\n\n", array_map( 'wp_strip_all_tags', $lines ) );
		}

		$body = '<p>' . implode( '</p><p>', array_map( 'esc_html', $lines ) ) . '</p>';
		if ( $additional !== '' ) {
			$body .= wp_kses_post( wpautop( wptexturize( $additional ) ) );
		}

		$mailer  = function_exists( 'WC' ) ? WC()->mailer() : null;
		$wrapped = $mailer ? $mailer->wrap_message( $this->get_heading(), $body ) : $body;

		return $this->style_inline( $wrapped );
	}
}
