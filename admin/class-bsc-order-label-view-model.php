<?php
/**
 * Shipping details for the BSC dispatch label.
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

/** Each instance describes one order for both printing paths. */
final class BSC_Order_Label_ViewModel {

	/**
	 * Map the dispatch fields available to the two renderers.
	 *
	 * @param string $order_number  Store order reference.
	 * @param string $name          Recipient.
	 * @param string $phone         Contact phone.
	 * @param string $address_line1 Street address.
	 * @param string $address_line2 Complement and neighborhood.
	 * @param string $city          City name.
	 * @param string $state         Department name.
	 * @param string $observations  Optional dispatch note.
	 * @param string $year          Order year in store time.
	 */
	private function __construct(
		public string $order_number,
		public string $name,
		public string $phone,
		public string $address_line1,
		public string $address_line2,
		public string $city,
		public string $state,
		public string $observations,
		public string $year
	) {}

	/**
	 * Read the order without changing its status.
	 *
	 * @param WC_Order $order Source order.
	 * @return self
	 */
	public static function from_order( WC_Order $order ): self {
		list( $line1, $line2 ) = self::resolve_address( $order );
		$created               = $order->get_date_created();
		return new self(
			(string) $order->get_order_number(),
			self::resolve_name( $order ),
			self::resolve_phone( $order ),
			$line1,
			$line2,
			self::resolve_city( $order ),
			self::resolve_state( $order ),
			self::resolve_observations( $order ),
			$created ? $created->date( 'Y' ) : wp_date( 'Y' )
		);
	}

	/**
	 * Prefer the shipping contact over the billing contact.
	 *
	 * @param WC_Order $order Source order.
	 * @return string
	 */
	private static function resolve_name( WC_Order $order ): string {
		$name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		if ( '' === $name ) {
			$user = $order->get_user();
			$name = $user ? $user->display_name : 'Cliente';
		}
		return $name;
	}

	/**
	 * Fall back to the billing number if needed.
	 *
	 * @param WC_Order $order Source order.
	 * @return string
	 */
	private static function resolve_phone( WC_Order $order ): string {
		$phone = trim( $order->get_shipping_phone() );
		if ( '' === $phone ) {
			$phone = trim( (string) $order->get_billing_phone() );
		}
		return $phone;
	}

	/**
	 * Include the neighborhood on the second address line.
	 *
	 * @param WC_Order $order Source order.
	 * @return array
	 */
	private static function resolve_address( WC_Order $order ): array {
		$line1 = trim( $order->get_shipping_address_1() );
		$line2 = trim( $order->get_shipping_address_2() );

		if ( '' === $line1 ) {
			$line1 = trim( $order->get_billing_address_1() );
			$line2 = trim( $order->get_billing_address_2() );
		}

		$barrio = trim( (string) $order->get_meta( '_shipping_barrio' ) );
		if ( '' === $barrio ) {
			$barrio = trim( (string) $order->get_meta( '_billing_barrio' ) );
		}
		if ( '' !== $barrio ) {
			$line2 = '' !== $line2 ? $line2 . ', ' . $barrio : $barrio;
		}

		return array( $line1, $line2 );
	}

	/**
	 * Expand the Colombian city code.
	 *
	 * @param WC_Order $order Source order.
	 * @return string
	 */
	private static function resolve_city( WC_Order $order ): string {
		$city = trim( $order->get_shipping_city() );
		if ( '' === $city ) {
			$city = trim( $order->get_billing_city() );
		}

		if ( '' !== $city && function_exists( 'bsc_resolve_colombia_city_label' ) ) {
			return bsc_resolve_colombia_city_label( $city );
		}

		if ( '' !== $city && function_exists( 'bsc_get_colombia_shipping_places' ) ) {
			foreach ( bsc_get_colombia_shipping_places() as $_dept => $cities ) {
				if ( is_array( $cities ) && isset( $cities[ $city ] ) ) {
					$city = (string) $cities[ $city ];
					break;
				}
			}
		}

		return $city;
	}

	/**
	 * Expand the department code using WooCommerce.
	 *
	 * @param WC_Order $order Source order.
	 * @return string
	 */
	private static function resolve_state( WC_Order $order ): string {
		$country = $order->get_shipping_country();
		$state   = $order->get_shipping_state();
		if ( '' === $country ) {
			$country = $order->get_billing_country();
		}
		if ( '' === $state ) {
			$state = $order->get_billing_state();
		}

		if ( '' !== $state ) {
			$states = WC()->countries->get_states( '' !== $country ? $country : 'CO' );
			if ( is_array( $states ) && isset( $states[ $state ] ) ) {
				$state = $states[ $state ];
			}
		}

		return (string) $state;
	}

	/**
	 * Prefer the dispatch note over the customer note.
	 *
	 * @param WC_Order $order Source order.
	 * @return string
	 */
	private static function resolve_observations( WC_Order $order ): string {
		$obs = trim( (string) $order->get_meta( '_bsc_dispatch_notes' ) );
		if ( '' !== $obs ) {
			return $obs;
		}

		return trim( $order->get_customer_note() );
	}
}
