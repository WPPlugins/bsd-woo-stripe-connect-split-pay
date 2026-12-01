<?php

namespace SplitPay\Emails;

use SplitPay\Core\CurrencyHelper;
use SplitPay\Core\ConnectedAccounts;
use SplitPay\Core\VendorAutomation;
use SplitPay\Core\TransferLogger;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "You received a payment" email to the VENDOR (3.8.0, sc-7200).
 *
 * Sent when a Stripe transfer to the vendor's connected account succeeds
 * (`spp_transfer_succeeded`, dispatched via VendorAutomation so the
 * WooCommerce mailer is guaranteed to be loaded in webhook context).
 *
 * The recipient is resolved per transfer: the WP user whose `account_id`
 * meta matches the transfer destination, falling back to the cached
 * Stripe account email. Subject/heading are editable under
 * WooCommerce → Settings → Emails like any other WooCommerce email.
 *
 * @since 3.8.0
 */
class VendorTransferEmail extends \WC_Email {

	/** @var array Last trigger payload (order_id, destination, amount, transfer_id). */
	protected $transfer_payload = [];

	public function __construct() {
		$this->id             = 'spp_vendor_transfer';
		$this->title          = __( 'Split Pay: Vendor Payment Received', 'bsd-woo-stripe-connect-split-pay' );
		$this->description    = __( 'Sent to the vendor when a split payment is transferred to their connected Stripe account.', 'bsd-woo-stripe-connect-split-pay' );
		$this->heading        = __( 'You received a payment', 'bsd-woo-stripe-connect-split-pay' );
		$this->subject        = __( '[{site_title}] You received a payment', 'bsd-woo-stripe-connect-split-pay' );
		$this->customer_email = false;

		parent::__construct();
	}

	/**
	 * Send the email for a successful transfer.
	 *
	 * @param array $payload ['order_id','destination','amount','transfer_id'] — amount in Stripe minor units.
	 */
	public function trigger( $payload ): void {
		if ( ! is_array( $payload ) || empty( $payload['order_id'] ) || empty( $payload['destination'] ) ) {
			return;
		}

		$order = wc_get_order( (int) $payload['order_id'] );
		if ( ! $order ) {
			return;
		}

		$this->object           = $order;
		$this->transfer_payload = $payload;

		$this->placeholders['{order_number}'] = $order->get_order_number();

		$recipient = $this->resolveVendorEmail( (string) $payload['destination'] );
		if ( ! $this->is_enabled() || $recipient === '' ) {
			return;
		}

		$this->send( $recipient, $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
	}

	public function get_content_html() {
		return $this->buildContent( false );
	}

	public function get_content_plain() {
		return $this->buildContent( true );
	}

	protected function buildContent( bool $plain ): string {
		$order               = $this->object;
		$payload             = $this->transfer_payload;
		$currency            = $order instanceof \WC_Order ? $order->get_currency() : get_woocommerce_currency();
		$settlement_meta     = $order instanceof \WC_Order ? $order->get_meta( '_spp_settlement_currency', true ) : '';
		$settlement_currency = is_string( $settlement_meta ) ? trim( $settlement_meta ) : '';
		if ( preg_match( '/^[A-Za-z]{3}$/', $settlement_currency ) ) {
			$currency = $settlement_currency;
		}
		$currency = strtoupper( trim( $currency ) );
		$amount   = CurrencyHelper::fromStripeAmount( (int) ( $payload['amount'] ?? 0 ), $currency );
		$unit     = CurrencyHelper::toStripeAmount( 1.0, $currency );
		$decimals = 1 === $unit ? 0 : ( 1000 === $unit ? 3 : 2 );

		$lines   = [];
		$lines[] = sprintf(
			/* translators: 1: formatted amount, 2: order number. */
			__( 'A payment of %1$s has been transferred to your connected Stripe account for order #%2$s.', 'bsd-woo-stripe-connect-split-pay' ),
			wp_strip_all_tags( wc_price( $amount, [ 'currency' => $currency, 'decimals' => $decimals ] ) ),
			$order instanceof \WC_Order ? $order->get_order_number() : (string) ( $payload['order_id'] ?? '' )
		);
		// 3.8.5: name the sold product(s) this transfer paid for, so a vendor can
		// match the payment to an item without opening the order.
		$sold = $order instanceof \WC_Order ? $this->soldItemLabelsForOrder( $order, $payload ) : [];
		if ( $sold !== [] ) {
			$lines[] = sprintf(
				/* translators: %s: comma-separated product names (with "× quantity" when more than one was bought). */
				_n( 'Product: %s', 'Products: %s', count( $sold ), 'bsd-woo-stripe-connect-split-pay' ),
				implode( ', ', $sold )
			);
		}
		if ( ! empty( $payload['transfer_id'] ) ) {
			/* translators: %s: Stripe transfer id. */
			$lines[] = sprintf( __( 'Stripe transfer reference: %s', 'bsd-woo-stripe-connect-split-pay' ), $payload['transfer_id'] );
		}
		$lines[] = __( 'The funds will appear in your Stripe balance and pay out per your Stripe payout schedule.', 'bsd-woo-stripe-connect-split-pay' );
		/**
		 * 3.8.5: lets a site adjust or extend the vendor payment email body.
		 *
		 * @param string[]      $lines   Plain-text paragraphs, in order.
		 * @param \WC_Order|null $order   The paid order.
		 * @param array         $payload ['order_id','destination','amount','transfer_id'].
		 */
		$lines = (array) apply_filters( 'spp_vendor_transfer_email_lines', $lines, $order, $payload );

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

	/**
	 * Order line items the transfer paid for, as "Name × qty" labels.
	 *
	 * Core supplies the exact order line before its log row exists. Legacy
	 * callers fall back to the transfer log; an order-level (global) transfer
	 * has no product id and lists every line.
	 * Any lookup failure yields an empty list, never an error.
	 *
	 * @return string[]
	 */
	protected function soldItemLabelsForOrder( \WC_Order $order, array $payload ): array {
		try {
			$items = [];
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				if ( ! $item instanceof \WC_Order_Item_Product ) {
					continue;
				}
				$items[] = [
					'order_item_id' => (int) $item->get_id(),
					'product_id'    => (int) $item->get_product_id(),
					'variation_id'  => (int) $item->get_variation_id(),
					'name'          => (string) $item->get_name(),
					'quantity'      => (int) $item->get_quantity(),
				];
			}
			// The success hook runs before the transfer log is written. Core supplies
			// the exact local plan row; an empty context identifies a global transfer.
			if ( isset( $payload['item_context'] ) && is_array( $payload['item_context'] ) ) {
				return self::soldItemLabels( $items, [], '', '', $payload['item_context'] );
			}
			$rows = defined( 'SPP_TRANSFER_LOG_TABLE' )
				? ( new TransferLogger() )->getTransfersByOrderId( (int) $order->get_id(), 'woocommerce' )
				: [];
			return self::soldItemLabels( $items, is_array( $rows ) ? $rows : [], (string) ( $payload['transfer_id'] ?? '' ), (string) ( $payload['destination'] ?? '' ) );
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * Pure matcher behind soldItemLabelsForOrder() (offline-testable).
	 *
	 * @param array<int,array{product_id:int,variation_id:int,name:string,quantity:int}> $items   Order lines, in order.
	 * @param array<int,array<string,mixed>>                                             $logRows Transfer-log rows for the order.
	 * @param array|null $itemContext Exact core line ids, [] for global, null for legacy log lookup.
	 * @return string[] Exact core labels, or the legacy log-based fallback when no context was supplied.
	 */
	public static function soldItemLabels( array $items, array $logRows, string $transferId, string $destination, ?array $itemContext = null ): array {
		if ( $itemContext !== null ) {
			$logRows = [];
			if ( $itemContext !== [] ) {
				$orderItemId = (int) ( $itemContext['order_item_id'] ?? 0 );
				$productId = (int) ( $itemContext['ordered_product_id'] ?? 0 );
				$productId = $productId > 0 ? $productId : (int) ( $itemContext['product_id'] ?? 0 );
				$items = array_filter( $items, static function ( array $item ) use ( $orderItemId, $productId ): bool {
					if ( $orderItemId > 0 ) {
						return (int) ( $item['order_item_id'] ?? 0 ) === $orderItemId;
					}
					return $productId > 0 && ( (int) ( $item['variation_id'] ?? 0 ) === $productId || (int) ( $item['product_id'] ?? 0 ) === $productId );
				} );
			}
		}
		$ids = [];
		foreach ( [ 'transfer', 'destination' ] as $pass ) {
			$foundTransfer = false;
			foreach ( $logRows as $row ) {
				if ( ! is_array( $row ) ) {
					continue;
				}
				if ( 'transfer' === $pass ) {
					if ( $transferId === '' || (string) ( $row['transfer_id'] ?? '' ) !== $transferId ) {
						continue;
					}
					$foundTransfer = true;
				} elseif ( $destination === '' || (string) ( $row['transfer_destination'] ?? '' ) !== $destination ) {
					continue;
				}
				$id = (int) ( $row['ordered_product_id'] ?? 0 );
				if ( $id <= 0 ) {
					$id = (int) ( $row['product_id'] ?? 0 );
				}
				if ( $id > 0 ) {
					$ids[ $id ] = true;
				}
			}
			if ( $foundTransfer || $ids !== [] ) {
				break;
			}
		}
		$all     = [];
		$matched = [];
		foreach ( $items as $item ) {
			$name = trim( (string) ( $item['name'] ?? '' ) );
			if ( $name === '' ) {
				continue;
			}
			$qty   = max( 1, (int) ( $item['quantity'] ?? 1 ) );
			$label = $qty > 1 ? $name . ' × ' . $qty : $name;
			$all[] = $label;
			if ( isset( $ids[ (int) ( $item['variation_id'] ?? 0 ) ] ) || isset( $ids[ (int) ( $item['product_id'] ?? 0 ) ] ) ) {
				$matched[] = $label;
			}
		}
		return $matched !== [] ? $matched : $all;
	}

	/**
	 * Vendor user email for a destination account, falling back to the
	 * cached Stripe account email.
	 */
	protected function resolveVendorEmail( string $destination ): string {
		$user = VendorAutomation::findVendorUserByAccountId( $destination );
		if ( $user instanceof \WP_User && is_email( $user->user_email ) ) {
			return $user->user_email;
		}

		if ( defined( 'SPP_STRP_ACCNT_TABLE' ) ) {
			$row   = ( new ConnectedAccounts() )->getPreferredAccountById( $destination, 'live' );
			$email = is_array( $row ) ? (string) ( $row['bsd_account_email'] ?? '' ) : '';
			if ( is_email( $email ) ) {
				return $email;
			}
		}

		return '';
	}

	public function init_form_fields() {
		parent::init_form_fields();
		// The recipient is resolved per transfer from the destination
		// account — a static recipient field would be misleading.
		unset( $this->form_fields['recipient'] );
	}
}
