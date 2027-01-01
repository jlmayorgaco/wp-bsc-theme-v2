<?php
/**
 * Deterministic, no-contact evaluation of synthetic recovery candidates.
 *
 * This module deliberately accepts fixtures instead of querying WooCommerce,
 * scheduling jobs, or sending messages. It can be used to validate policy
 * before any recovery campaign is enabled.
 *
 * Canales: cada candidato declara `channel` (`email` por defecto o `whatsapp`). El permiso de un
 * canal nunca vale para otro y una misma persona recibe a lo sumo un contacto entre bolsas,
 * pedidos y canales. La persona se reconoce por cualquier dato compartido (cuenta, correo o
 * celular) dentro del lote.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Canales que la simulación conoce; coinciden con los del flujo real de carritos. */
function bsc_recovery_simulation_channels(): array {
	return array( 'email', 'whatsapp' );
}

/**
 * Evaluate candidate carts and unpaid orders without side effects.
 *
 * Each fixture must contain a synthetic `id`, customer identity (`customer_id`,
 * `email` or, on WhatsApp, `phone`), age in hours and the relevant state flags.
 * Orders additionally need a `status`. `consent` is either a boolean for the
 * candidate's own channel or a map channel => boolean. Results include aggregate
 * counts and per-fixture decisions; callers must pass synthetic or already
 * anonymized fixtures.
 *
 * @param array<int,array<string,mixed>> $carts Synthetic cart fixtures.
 * @param array<int,array<string,mixed>> $orders Synthetic order fixtures.
 * @param int                            $now Unix timestamp for deterministic expiry/freshness checks.
 * @return array{mode:string,contacts_sent:int,eligible_carts:int,eligible_orders:int,eligible_people:int,eligible_by_channel:array<string,int>,excluded:array<string,int>,decisions:array<int,array<string,string>>}
 */
function bsc_recovery_simulate( array $carts, array $orders, int $now ): array {
	$excluded = array();
	$decisions = array();
	$eligible_orders = 0;
	$planned = array(); // Persona => canal del único contacto previsto.
	$suppressed = array();
	$by_channel = array_fill_keys( bsc_recovery_simulation_channels(), 0 );
	$person = bsc_recovery_simulation_people( array_merge( $orders, $carts ) );

	// Check the whole batch first. A paid order or opt-out can appear after a pending order, on any channel.
	foreach ( array_merge( $orders, $carts ) as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$status = is_string( $row['status'] ?? null ) ? strtolower( $row['status'] ) : '';
		if ( ! empty( $row['unsubscribed'] ) || ! empty( $row['reminded'] ) || ! empty( $row['recent_purchase'] ) || ! empty( $row['converted'] )
			|| ! empty( $row['payment_approved'] ) || ! empty( $row['uncertain'] ) || ! empty( $row['payment_review'] )
			|| ! empty( $row['transaction_id'] ) || in_array( $status, array( 'on-hold', 'completed', 'processing' ), true ) ) {
			$suppressed[ $person( $row ) ] = true;
		}
	}
	unset( $suppressed[''] );

	foreach ( $orders as $order ) {
		$order = is_array( $order ) ? $order : array();
		$id = bsc_recovery_simulation_id( $order );
		$reason = bsc_recovery_simulation_valid_fixture( $order, 'order' ) ? bsc_recovery_simulation_order_exclusion( $order, $now ) : 'invalid_order';
		if ( '' === $reason ) {
			$who = $person( $order );
			$channel = bsc_recovery_simulation_channel( $order );
			if ( isset( $suppressed[ $who ] ) ) {
				$reason = 'suppressed_identity';
			} elseif ( isset( $planned[ $who ] ) ) {
				$reason = $planned[ $who ] === $channel ? 'duplicate_order' : 'duplicate_channel';
			} else {
				$planned[ $who ] = $channel;
				++$eligible_orders;
				++$by_channel[ $channel ];
			}
		}
		if ( '' !== $reason ) {
			$excluded[ $reason ] = ( $excluded[ $reason ] ?? 0 ) + 1;
		}
		$decisions[] = array( 'type' => 'order', 'id' => $id, 'decision' => '' === $reason ? 'eligible' : $reason );
	}

	$order_people = $planned;
	$eligible_carts = 0;
	foreach ( $carts as $cart ) {
		$cart = is_array( $cart ) ? $cart : array();
		$id = bsc_recovery_simulation_id( $cart );
		$reason = bsc_recovery_simulation_valid_fixture( $cart, 'cart' ) ? bsc_recovery_simulation_cart_exclusion( $cart, $now ) : 'invalid_candidate';
		if ( '' === $reason ) {
			$who = $person( $cart );
			$channel = bsc_recovery_simulation_channel( $cart );
			if ( isset( $suppressed[ $who ] ) ) {
				$reason = 'suppressed_identity';
			} elseif ( isset( $order_people[ $who ] ) ) {
				// La bolsa ya generó un pedido pendiente: se recupera el pedido, no la bolsa.
				$reason = 'pending_order_exists';
			} elseif ( isset( $planned[ $who ] ) ) {
				$reason = $planned[ $who ] === $channel ? 'duplicate_cart' : 'duplicate_channel';
			} else {
				$planned[ $who ] = $channel;
				++$eligible_carts;
				++$by_channel[ $channel ];
			}
		}
		if ( '' !== $reason ) {
			$excluded[ $reason ] = ( $excluded[ $reason ] ?? 0 ) + 1;
		}
		$decisions[] = array( 'type' => 'cart', 'id' => $id, 'decision' => '' === $reason ? 'eligible' : $reason );
	}

	return array(
		'mode'                => 'simulation',
		'contacts_sent'       => 0,
		'eligible_carts'      => $eligible_carts,
		'eligible_orders'     => $eligible_orders,
		'eligible_people'     => count( $planned ),
		'eligible_by_channel' => $by_channel,
		'excluded'            => $excluded,
		'decisions'           => $decisions,
	);
}

/** Reject incomplete or incorrectly typed fixture data before applying policy. */
function bsc_recovery_simulation_valid_fixture( $candidate, string $type ): bool {
	if ( ! is_array( $candidate ) || ! isset( $candidate['id'] ) || ! is_string( $candidate['id'] ) || ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $candidate['id'] ) ) {
		return false;
	}
	if ( array_key_exists( 'channel', $candidate ) && ! in_array( $candidate['channel'], bsc_recovery_simulation_channels(), true ) ) {
		return false;
	}
	$channel = bsc_recovery_simulation_channel( $candidate );
	if ( array_key_exists( 'email', $candidate ) && ( ! is_string( $candidate['email'] ) || false === filter_var( $candidate['email'], FILTER_VALIDATE_EMAIL ) ) ) {
		return false;
	}
	if ( array_key_exists( 'phone', $candidate ) && '' === bsc_recovery_simulation_phone( $candidate['phone'] ) ) {
		return false;
	}
	$has_customer = isset( $candidate['customer_id'] ) && is_int( $candidate['customer_id'] ) && $candidate['customer_id'] > 0;
	if ( ! $has_customer && ! isset( $candidate['email'] ) && ! ( 'whatsapp' === $channel && isset( $candidate['phone'] ) ) ) {
		return false;
	}
	$contact_flag = 'whatsapp' === $channel ? 'phone_valid' : 'email_valid';
	$required = 'cart' === $type
		? array( 'consent', $contact_flag, 'valid', 'idle_hours' )
		: array( 'consent', $contact_flag, 'valid', 'needs_payment', 'status' );
	foreach ( $required as $key ) {
		if ( ! array_key_exists( $key, $candidate ) ) {
			return false;
		}
	}
	if ( is_array( $candidate['consent'] ) ) {
		foreach ( $candidate['consent'] as $consent_channel => $granted ) {
			if ( ! in_array( $consent_channel, bsc_recovery_simulation_channels(), true ) || ! is_bool( $granted ) ) {
				return false;
			}
		}
	} elseif ( ! is_bool( $candidate['consent'] ) ) {
		return false;
	}
	foreach ( array( 'email_valid', 'phone_valid', 'valid', 'needs_payment', 'converted', 'recent_purchase', 'unsubscribed', 'reminded', 'payment_approved', 'uncertain', 'payment_review' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_bool( $candidate[ $key ] ) ) {
			return false;
		}
	}
	foreach ( array( 'idle_hours', 'minimum_idle_hours', 'expires_at' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_int( $candidate[ $key ] ) ) {
			return false;
		}
	}
	foreach ( array( 'status', 'fingerprint', 'transaction_id' ) as $key ) {
		if ( array_key_exists( $key, $candidate ) && ! is_string( $candidate[ $key ] ) ) {
			return false;
		}
	}
	return 'cart' === $type || in_array( strtolower( $candidate['status'] ), array( 'pending', 'processing', 'completed', 'on-hold', 'failed', 'cancelled', 'refunded' ), true );
}

/**
 * Contact preconditions shared by carts and orders: consent for this exact channel, no opt-out,
 * no earlier reminder and a usable address on that channel.
 *
 * @param array<string,mixed> $candidate
 */
function bsc_recovery_simulation_contact_exclusion( array $candidate ): string {
	if ( ! bsc_recovery_simulation_channel_consent( $candidate ) ) {
		return 'no_consent';
	}
	if ( ! empty( $candidate['unsubscribed'] ) ) {
		return 'unsubscribed';
	}
	if ( ! empty( $candidate['reminded'] ) ) {
		return 'frequency_limit';
	}
	$channel = bsc_recovery_simulation_channel( $candidate );
	if ( empty( $candidate[ 'whatsapp' === $channel ? 'phone_valid' : 'email_valid' ] ) ) {
		return 'invalid_contact';
	}
	return '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_cart_exclusion( array $candidate, int $now ): string {
	$reason = bsc_recovery_simulation_contact_exclusion( $candidate );
	if ( '' !== $reason ) {
		return $reason;
	}
	if ( ! empty( $candidate['converted'] ) || ! empty( $candidate['recent_purchase'] ) ) {
		return 'recent_purchase_or_converted';
	}
	if ( empty( $candidate['valid'] ) ) {
		return 'invalid_candidate';
	}
	if ( (int) ( $candidate['idle_hours'] ?? 0 ) < max( 1, (int) ( $candidate['minimum_idle_hours'] ?? 4 ) ) ) {
		return 'not_inactive';
	}
	if ( isset( $candidate['expires_at'] ) && (int) $candidate['expires_at'] <= $now ) {
		return 'expired';
	}
	return '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_order_exclusion( array $candidate, int $now ): string {
	$status = strtolower( (string) ( $candidate['status'] ?? '' ) );
	if ( 'processing' === $status || 'completed' === $status || ! empty( $candidate['payment_approved'] ) ) {
		return 'payment_approved';
	}
	if ( 'on-hold' === $status || ! empty( $candidate['uncertain'] ) || ! empty( $candidate['payment_review'] ) || ! empty( $candidate['transaction_id'] ) ) {
		return 'payment_uncertain';
	}
	if ( 'pending' !== $status || empty( $candidate['needs_payment'] ) ) {
		return 'invalid_order';
	}
	$reason = bsc_recovery_simulation_contact_exclusion( $candidate );
	if ( '' !== $reason ) {
		return $reason;
	}
	if ( empty( $candidate['valid'] ) ) {
		return 'invalid_order';
	}
	if ( isset( $candidate['expires_at'] ) && (int) $candidate['expires_at'] <= $now ) {
		return 'expired';
	}
	return '';
}

/** Canal declarado; las filas sin canal son de correo, como en el flujo real. */
function bsc_recovery_simulation_channel( array $candidate ): string {
	$channel = $candidate['channel'] ?? 'email';
	return in_array( $channel, bsc_recovery_simulation_channels(), true ) ? $channel : '';
}

/** El permiso de un canal nunca vale para otro. Un booleano se refiere al canal del candidato. */
function bsc_recovery_simulation_channel_consent( array $candidate ): bool {
	$channel = bsc_recovery_simulation_channel( $candidate );
	$consent = $candidate['consent'] ?? false;
	return '' !== $channel && ( is_array( $consent ) ? true === ( $consent[ $channel ] ?? false ) : true === $consent );
}

/** Celular normalizado a dígitos (7 a 15); vacío si no es usable. */
function bsc_recovery_simulation_phone( $phone ): string {
	if ( ! is_string( $phone ) || ! preg_match( '/^\+?[0-9 ()-]{7,20}$/D', $phone ) ) {
		return '';
	}
	$digits = preg_replace( '/\D/', '', $phone );
	return strlen( $digits ) >= 7 && strlen( $digits ) <= 15 ? $digits : '';
}

/**
 * Claves de identidad de un candidato: cuenta, correo y celular.
 *
 * @param array<string,mixed> $candidate
 * @return string[]
 */
function bsc_recovery_simulation_identity_keys( array $candidate ): array {
	$keys = array();
	if ( is_int( $candidate['customer_id'] ?? null ) && $candidate['customer_id'] > 0 ) {
		$keys[] = 'customer:' . $candidate['customer_id'];
	}
	$email = is_string( $candidate['email'] ?? null ) ? strtolower( trim( $candidate['email'] ) ) : '';
	if ( '' !== $email ) {
		$keys[] = 'email:' . $email;
	}
	$phone = bsc_recovery_simulation_phone( $candidate['phone'] ?? null );
	if ( '' !== $phone ) {
		$keys[] = 'phone:' . $phone;
	}
	return $keys;
}

/**
 * Agrupa en una sola persona los candidatos que comparten cuenta, correo o celular, aunque lleguen
 * por canales distintos. Devuelve una función candidato => persona ('' sin identidad).
 *
 * @param array<int,mixed> $rows
 */
function bsc_recovery_simulation_people( array $rows ): callable {
	$parent = array();
	$find = static function ( string $key ) use ( &$parent ): string {
		while ( $parent[ $key ] !== $key ) {
			$parent[ $key ] = $parent[ $parent[ $key ] ];
			$key = $parent[ $key ];
		}
		return $key;
	};
	foreach ( $rows as $row ) {
		$keys = is_array( $row ) ? bsc_recovery_simulation_identity_keys( $row ) : array();
		foreach ( $keys as $key ) {
			$parent[ $key ] = $parent[ $key ] ?? $key;
		}
		for ( $i = 1, $n = count( $keys ); $i < $n; ++$i ) {
			$a = $find( $keys[0] );
			$b = $find( $keys[ $i ] );
			if ( $a !== $b ) {
				// Raíz estable: la menor en orden de texto, para que el resultado no dependa del orden del lote.
				if ( $a < $b ) {
					$parent[ $b ] = $a;
				} else {
					$parent[ $a ] = $b;
				}
			}
		}
	}
	return static function ( array $candidate ) use ( $find, &$parent ): string {
		$keys = bsc_recovery_simulation_identity_keys( $candidate );
		return $keys && isset( $parent[ $keys[0] ] ) ? $find( $keys[0] ) : '';
	};
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_identity( array $candidate ): string {
	$keys = bsc_recovery_simulation_identity_keys( $candidate );
	return $keys ? $keys[0] : '';
}

/** @param array<string,mixed> $candidate */
function bsc_recovery_simulation_id( array $candidate ): string {
	return is_string( $candidate['id'] ?? null ) && preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $candidate['id'] ) ? $candidate['id'] : 'synthetic';
}
