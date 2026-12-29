<?php
/** Cotiza sin sesión ni carrito global y materializa solo la versión aceptada. */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\OrderLink;
use BSC\Chat\Infrastructure\Configuration;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\OrderStore;
use RuntimeException;
use SensitiveParameter;
use WC_Order;
use WC_Order_Item_Product;

final class WhatsAppOrder {
	private function __construct(
		private readonly int $customer,
		private readonly string $phone,
		private readonly string $email,
		private readonly string $document,
		private readonly array $billing_profile,
		private readonly bool $simulation,
		private readonly Encryption $crypto,
		private readonly bool $consumer = false,
		private readonly array $saved = array()
	) {}

	/** El remitente procede de la identidad del webhook. El número no vincula cuentas. */
	public static function buyer( #[SensitiveParameter] string $sender, ?int $verified, bool $simulation, Encryption $crypto ): ?self {
		if ( $simulation ) {
			return new self( 0, '3000000000', '', '', array(), true, $crypto );
		}
		if ( ! preg_match( '/^\+?57(3[0-9]{9})$/D', $sender, $match ) || ! WompiCheckout::ready() ||
			'COP' !== get_woocommerce_currency() || wc_tax_enabled() ) {
			return null;
		}
		$customer = $verified ?? 0;
		$email = '';
		$document = '';
		$billing_profile = array();
		$consumer = false;
		if ( $customer > 0 ) {
			$user = get_userdata( $customer );
			if ( ! $user || ! is_email( $user->user_email ) ) {
				return null;
			}
			$email = $user->user_email;
			$first = trim( (string) get_user_meta( $customer, 'billing_first_name', true ) );
			$last = trim( (string) get_user_meta( $customer, 'billing_last_name', true ) );
			if ( '' !== $first && '' !== $last ) {
				$billing_profile = array( 'first_name' => $first, 'last_name' => $last );
				$location = array();
				foreach ( array( 'country', 'state', 'city', 'address_1', 'address_2', 'postcode' ) as $key ) {
					$location[ $key ] = trim( (string) get_user_meta( $customer, 'billing_' . $key, true ) );
				}
				if ( 'CO' === $location['country'] && $location['state'] && $location['city'] && $location['address_1'] ) {
					$billing_profile += $location;
				}
			}
			$document = trim( (string) get_user_meta( $customer, 'billing_cedula', true ) );
			if ( '' === $document ) {
				$document = trim( (string) get_user_meta( $customer, '_billing_cedula', true ) );
			}
		} elseif ( 'yes' !== get_option( 'woocommerce_enable_guest_checkout' ) ) {
			return null;
		}
		$billing = WC()->checkout()->get_checkout_fields( 'billing' );
		if ( ! is_array( $billing ) || ! $billing ) {
			return null;
		}
		if ( 0 === $customer && Configuration::flag( 'BSC_CHAT_WHATSAPP_CONSUMER' )['value'] ) {
			if ( true !== apply_filters( 'bsc_chat_whatsapp_consumer_ready', false ) ) {
				return null;
			}
			$consumer = true;
		}
		foreach ( $billing as $key => $field ) {
			if ( empty( $field['required'] ) ) {
				continue;
			}
			if ( 'billing_cedula' === $key && $billing_profile && preg_match( '/^[0-9]{5,12}$/D', $document ) ) {
				continue;
			}
			// Una excepción exclusiva del canal. El emisor debe aceptar esta modalidad en la tienda.
			if ( 'billing_cedula' === $key && $consumer ) {
				continue;
			}
			if ( ! in_array( $key, array( 'billing_first_name', 'billing_last_name', 'billing_country', 'billing_state', 'billing_city', 'billing_address_1', 'billing_email', 'billing_phone' ), true ) ) {
				return null;
			}
		}
		return new self( $customer, $match[1], $email, $document, $billing_profile, false, $crypto, $consumer, self::shipping_profile( $customer ) );
	}

	/** Solo desde la cuenta verificada. Un correo dictado no es una prueba de identidad. */
	private static function shipping_profile( int $customer ): array {
		if ( $customer < 1 || 'CO' !== get_user_meta( $customer, 'shipping_country', true ) ) {
			return array();
		}
		$read = static fn( string $key ): string => trim( (string) get_user_meta( $customer, 'shipping_' . $key, true ) );
		$city = $read( 'city' );
		$state = $read( 'state' );
		if ( ! $read( 'first_name' ) || ! $read( 'last_name' ) || ! $read( 'address_1' ) || ! $city || ! $state ) {
			return array();
		}
		return array(
			'name' => $read( 'first_name' ) . ' ' . $read( 'last_name' ),
			'city' => trim( explode( '(', $city, 2 )[0] ) . ', ' . $state,
			'address' => trim( $read( 'address_1' ) . ' ' . $read( 'address_2' ) ),
		);
	}

	public function saved_shipping(): array {
		return $this->saved;
	}

	/** Únicos datos para iniciar el diálogo. Nunca persistir el perfil en el marcador. */
	public function checkout(): array {
		return array( 'binding' => $this->binding(), 'consumer' => $this->consumer );
	}

	public function needs_email(): bool {
		return '' === $this->email;
	}

	public function binding(): string {
		$identity = array( $this->customer, $this->phone, $this->email, $this->document, $this->billing_profile, $this->simulation, $this->consumer, $this->saved );
		return bin2hex( $this->crypto->fingerprint( json_encode( $identity, JSON_THROW_ON_ERROR ), 'wa_buyer' ) );
	}

	/** No elegir entre municipios homónimos sin conocer el departamento. */
	public static function destination( string $input, array $places ): ?array {
		$needle = bsc_normalize_shipping_text( $input );
		if ( in_array( $needle, array( 'bogota dc', 'bogota d c' ), true ) ) {
			$needle = 'bogota';
		}
		$matches = array();
		foreach ( $places as $region => $cities ) {
			$state = bsc_normalize_shipping_text( $region );
			foreach ( $cities as $label ) {
				$city = trim( explode( '(', $label, 2 )[0] );
				$name = bsc_normalize_shipping_text( $city );
				if ( $needle === $name || $needle === $name . ' ' . $state || $needle === bsc_normalize_shipping_text( $label ) ) {
					$matches[] = array( 'state' => $region, 'city' => $label, 'display' => $city );
				}
			}
		}
		return 1 === count( $matches ) ? $matches[0] : null;
	}

	/** Sin save(), add_product() ni calculate_totals() durante la consulta. */
	private function draft( Cart $cart, #[SensitiveParameter] array $fields, array $place ): WC_Order {
		$order = new WC_Order();
		$order->set_created_via( 'bsc-whatsapp' );
		$order->set_customer_id( $this->customer );
		$order->set_currency( 'COP' );
		$order->set_payment_method( 'wompi' );
		$order->set_payment_method_title( 'Wompi' );
		$order->set_status( 'pending' );
		[ $first, $last ] = explode( ' ', $fields['name'], 2 );
		$address = array(
			'first_name' => $first, 'last_name' => trim( $last ), 'phone' => $this->phone,
			'country' => 'CO', 'state' => $place['state'], 'city' => $place['city'], 'address_1' => $fields['address'],
		);
		$order->set_address( $address, 'shipping' );
		$order->set_address( $this->billing_profile + $address + array( 'email' => $this->email ?: $fields['email'] ), 'billing' );
		if ( $this->consumer ) {
			if ( true !== ( $fields['consumer'] ?? false ) ) {
				throw new RuntimeException( 'consumer_consent_missing' );
			}
			$order->update_meta_data( '_bsc_chat_invoice_mode', 'consumer_final' );
		} elseif ( '' !== $this->document ) {
			$order->update_meta_data( '_billing_cedula', $this->document );
		}
		$catalog = new BscCatalog();
		$stock = new WooCheckout();
		foreach ( $cart->lines as $line ) {
			$old = $line->offer;
			$offer = $catalog->find( $old->product_id, $old->variation_id, $old->variant_key );
			$product = wc_get_product( $old->variation_id ?? $old->product_id );
			if ( ! $offer || ! $product || ! $product->needs_shipping() || ! $offer->available || ! $stock->can_buy( $offer, $line->quantity ) ||
				( $product->is_sold_individually() && $line->quantity > 1 ) || 'COP' !== $offer->price->currency || $offer->label !== $old->label ) {
				throw new RuntimeException( 'offer_unavailable' );
			}
			$item = new WC_Order_Item_Product();
			$item->set_product( $product );
			$item->set_name( $offer->label );
			$item->set_quantity( $line->quantity );
			$amount = $offer->price->times( $line->quantity )->cents / 100;
			$item->set_subtotal( $amount );
			$item->set_total( $amount );
			if ( null !== $old->variant_key ) {
				$item->add_meta_data( '_bsc_product_variant_key', $old->variant_key, true );
			}
			$order->add_item( $item );
		}
		return $order;
	}

	private static function cop( int $cents ): string {
		return '$' . number_format( $cents / 100, $cents % 100 ? 2 : 0, ',', '.' );
	}

	public function price( Cart $cart, #[SensitiveParameter] array $fields ): array {
		$place = self::destination( $fields['city'], bsc_get_colombia_shipping_places() );
		if ( ! $place ) {
			return array( 'invalid' => 'city' );
		}
		$draft = $this->draft( $cart, $fields, $place );
		$subtotal = 0;
		$lines = array();
		foreach ( $draft->get_items() as $item ) {
			$amount = (int) round( (float) $item->get_subtotal() * 100 );
			$subtotal += $amount;
			$lines[] = $item->get_quantity() . ' × ' . $item->get_name() . ' · ' . self::cop( $amount );
			// WC_Discounts indexa por ID. El borrador nunca se persiste.
			$item->set_id( count( $lines ) );
		}
		$discount = 0;
		$free = false;
		if ( isset( $fields['coupon'] ) ) {
			$coupon = new \WC_Coupon( wc_format_coupon_code( $fields['coupon'] ) );
			$discounts = new \WC_Discounts( $draft );
			if ( ! wc_coupons_enabled() || ! WaCouponReservation::supported( $coupon, $this->customer ) ||
				is_wp_error( $discounts->apply_coupon( $coupon ) ) ) {
				return array( 'invalid' => 'coupon' );
			}
			$discount = (int) round( array_sum( $discounts->get_discounts_by_item() ) * 100 );
			$free = $coupon->get_free_shipping();
		}
		$freight = self::shipping( $place, $subtotal - $discount, $free );
		$total = $subtotal - $discount + $freight;
		if ( $total < 1 || $discount > $subtotal || $freight < 0 ) {
			throw new RuntimeException( 'invalid_total' );
		}
		$text = implode( "\n", $lines ) . "\nDescuento · " . self::cop( $discount ) .
			"\nEnvío a " . $place['display'] . ' · ' . self::cop( $freight ) . "\nTotal · " . self::cop( $total ) . ' COP' .
			"\nRecibe " . mb_substr( $fields['name'], 0, 1 ) . '… · celular terminado en ' . substr( $this->phone, -2 ) . ' · dirección terminada en ' . mb_substr( $fields['address'], -3 ) .
			"\nDirección de facturación · " . ( isset( $this->billing_profile['address_1'] ) ? 'la de tu cuenta' : 'la misma del envío' );
		$digest = bin2hex( $this->crypto->fingerprint( json_encode( array( $this->binding(), $cart->id, $cart->version, $fields, $place, $text ), JSON_THROW_ON_ERROR ), 'wa_quote' ) );
		return compact( 'total', 'freight', 'discount', 'place', 'text', 'digest' );
	}

	private static function shipping( array $place, int $net, bool $free ): int {
		$destination = array( 'country' => 'CO', 'state' => $place['state'], 'city' => $place['city'], 'postcode' => '' );
		$zone = \WC_Shipping_Zones::get_zone_matching_package( array( 'destination' => $destination ) );
		$methods = wp_list_pluck( $zone->get_shipping_methods( true ), 'id' );
		if ( ! in_array( 'flat_rate', $methods, true ) ) {
			throw new RuntimeException( 'shipping_unavailable' );
		}
		if ( $free || $net >= round( (float) get_option( 'bsc_free_shipping_threshold', 300000 ) * 100 ) ) {
			return 0;
		}
		$state = $place['state'];
		$city = $place['city'];
		$fee = bsc_is_san_andres_destination( $state, $city ) ? bsc_get_san_andres_shipping_price()
			: ( bsc_is_bogota_or_cundinamarca_destination( $state, $city ) ? bsc_get_bogota_shipping_price() : bsc_get_other_shipping_price() );
		return (int) round( $fee * 100 );
	}

	/** Ejecutar en la misma transacción que la respuesta pendiente del hilo. */
	public function place( Cart $cart, #[SensitiveParameter] array $fields, array $summary, OrderStore $orders, int $generation ): int {
		if ( $this->simulation || ! WompiCheckout::ready() ) {
			throw new RuntimeException( 'payment_unavailable' );
		}
		$link = new OrderLink( $cart->id, $cart->version, $cart->thread_id, '', $this->binding(), array(), wp_generate_uuid4() );
		if ( OrderStore::WON !== $orders->reserve( $link ) ) {
			throw new RuntimeException( 'cart_conflict' );
		}
		$order = $this->draft( $cart, $fields, $summary['place'] );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_id( 'flat_rate' );
		$shipping->set_method_title( $summary['freight'] ? 'Envío a domicilio' : 'Envío gratis' );
		$shipping->set_total( (string) ( $summary['freight'] / 100 ) );
		$order->add_item( $shipping );
		$orders->stamp( $order, $link );
		$order->update_meta_data( '_bsc_chat_generation', $generation );
		$order->update_meta_data( '_bsc_chat_pay_until', time() + 15 * MINUTE_IN_SECONDS );
		$order->update_meta_data( '_bsc_chat_approved_cents', $summary['total'] );
		$order->calculate_totals();
		if ( isset( $fields['coupon'] ) ) {
			WaCouponReservation::apply( $order, $fields['coupon'], $this->customer );
		}
		$id = (int) $order->get_id();
		if ( ! $id || ! $order->needs_payment() || $summary['total'] !== (int) round( 100 * (float) $order->get_total() ) ||
			$summary['discount'] !== (int) round( 100 * (float) $order->get_discount_total() ) ||
			OrderStore::BOUND !== $orders->bind( $link, $id, wp_generate_uuid4() ) ) {
			throw new RuntimeException( 'order_changed' );
		}
		wc_reserve_stock_for_order( $order );
		if ( true !== \BSC_Order_Stock::allocate( $id, false ) ) {
			throw new RuntimeException( 'stock_changed' );
		}
		return $id;
	}
}
