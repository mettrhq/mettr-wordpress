<?php
/**
 * WooCommerce and WooCommerce Subscriptions.
 *
 * @package Mettr
 */

namespace Mettr\WordPress;

defined( 'ABSPATH' ) || exit;

/**
 * A shop's side: a product added to the cart, an order paid and a refund as
 * revenue (before tax), and WooCommerce Subscriptions' subscriptions for MRR.
 *
 * Payments are the customer's (their user id), never the request's
 * visitor: a gateway's webhook often marks an order paid, and its address
 * is not the customer's.
 */
final class WooCommerce {

	const SENT = '_mettr_sent';

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private $plugin;

	/**
	 * The shop's side of the plugin.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Hooks it in.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'woocommerce_add_to_cart', array( $this, 'added_to_cart' ), 10, 4 );
		add_action( 'woocommerce_payment_complete', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_processing', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_status_completed', array( $this, 'paid' ) );
		add_action( 'woocommerce_order_refunded', array( $this, 'refunded' ), 10, 2 );
		add_action( 'woocommerce_subscription_status_updated', array( $this, 'subscription' ) );
		add_action( 'woocommerce_subscription_payment_complete', array( $this, 'subscription' ) );
	}

	/**
	 * Whether the shop's events are sent.
	 *
	 * @return bool
	 */
	private function on() {
		return $this->plugin->client()->settings()->track( 'woocommerce' );
	}

	/**
	 * A product added to the cart, with the visitor who added it.
	 *
	 * @param string $key        The cart item's key.
	 * @param int    $product_id The product.
	 * @param int    $quantity   How many.
	 * @param int    $variation  The variation, if any.
	 * @return void
	 */
	public function added_to_cart( $key, $product_id, $quantity, $variation ) {
		$product = wc_get_product( $variation > 0 ? $variation : $product_id );

		if ( ! $this->on() || ! $product ) {
			return;
		}

		$this->plugin->client()->event(
			'add_to_cart',
			array(
				'product'  => $product->get_name(),
				'quantity' => (int) $quantity,
			),
			$this->plugin->visitor()
		);
	}

	/**
	 * An order paid: revenue before tax, once, as the customer's.
	 *
	 * @param int $order_id The order.
	 * @return void
	 */
	public function paid( $order_id ) {
		$order = wc_get_order( $order_id );

		if ( ! $this->on() || ! $order || $order->get_meta( self::SENT ) ) {
			return;
		}

		$order->update_meta_data( self::SENT, '1' );
		$order->save_meta_data();

		$this->plugin->client()->revenue(
			'order',
			(float) $order->get_total() - (float) $order->get_total_tax(),
			$order->get_currency(),
			array( 'items' => $order->get_item_count() ),
			self::customer( $order->get_customer_id() )
		);
	}

	/**
	 * A refund: negative revenue before tax, as the customer's.
	 *
	 * @param int $order_id  The order.
	 * @param int $refund_id The refund.
	 * @return void
	 */
	public function refunded( $order_id, $refund_id ) {
		$order  = wc_get_order( $order_id );
		$refund = wc_get_order( $refund_id );

		if ( ! $this->on() || ! $order || ! $refund ) {
			return;
		}

		$this->plugin->client()->revenue(
			'refund',
			-( abs( (float) $refund->get_total() ) - abs( (float) $refund->get_total_tax() ) ),
			$order->get_currency(),
			array(),
			self::customer( $order->get_customer_id() )
		);
	}

	/**
	 * A WooCommerce Subscriptions subscription as it is now, for MRR.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return void
	 */
	public function subscription( $subscription ) {
		if ( ! $this->on() || ! is_object( $subscription ) ) {
			return;
		}

		$status = self::status( $subscription );

		if ( null === $status ) {
			return;
		}

		$items = $subscription->get_items();
		$first = reset( $items );
		$ended = $subscription->get_date( 'cancelled' );
		$ended = $ended ? $ended : $subscription->get_date( 'end' );

		$this->plugin->client()->subscription(
			array_filter(
				array(
					'id'             => (string) $subscription->get_id(),
					'status'         => $status,
					'amount'         => round( (float) $subscription->get_total() - (float) $subscription->get_total_tax(), 2 ),
					'currency'       => $subscription->get_currency(),
					'interval'       => $subscription->get_billing_period(),
					'interval_count' => max( 1, (int) $subscription->get_billing_interval() ),
					'user_id'        => $subscription->get_customer_id() > 0 ? (string) $subscription->get_customer_id() : null,
					'plan'           => $first ? $first->get_name() : null,
					'started_at'     => self::moment( $subscription->get_date( 'start' ) ),
					'canceled_at'    => 'canceled' === $status ? self::moment( $ended ) : null,
				),
				static function ( $value ) {
					return null !== $value;
				}
			)
		);
	}

	/**
	 * The status mettr reads for WooCommerce Subscriptions' own: on hold waits for
	 * a payment (past due), pending cancellation pays to its end; a pending
	 * one has never paid, and is not sent.
	 *
	 * @param \WC_Subscription $subscription The subscription.
	 * @return string|null
	 */
	private static function status( $subscription ) {
		$status = $subscription->get_status();
		$trial  = $subscription->get_time( 'trial_end' );

		if ( 'active' === $status ) {
			return $trial > time() ? 'trialing' : 'active';
		}

		$map = array(
			'pending-cancel' => 'active',
			'on-hold'        => 'past_due',
			'cancelled'      => 'canceled',
			'expired'        => 'canceled',
			'switched'       => 'canceled',
		);

		return isset( $map[ $status ] ) ? $map[ $status ] : null;
	}

	/**
	 * A date as mettr takes it (UTC, ISO 8601), from WooCommerce's MySQL GMT date.
	 *
	 * @param string|int|null $date The date ("Y-m-d H:i:s" GMT), or 0.
	 * @return string|null
	 */
	private static function moment( $date ) {
		return $date ? gmdate( 'Y-m-d\TH:i:s\Z', (int) strtotime( $date . ' UTC' ) ) : null;
	}

	/**
	 * The customer, by user id only.
	 *
	 * @param int $customer_id The customer's user id, 0 for a guest.
	 * @return Visitor
	 */
	private static function customer( $customer_id ) {
		return new Visitor( null, null, null, $customer_id > 0 ? (string) $customer_id : null );
	}
}
