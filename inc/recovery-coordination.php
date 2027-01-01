<?php
/**
 * Coordinación de recuperaciones y recompra entre la tienda y el chat (SEG01).
 *
 * Registro compartido mínimo, una entrada por objeto (bolsa, pedido u origen de recompra), con las claves seudónimas de la
 * persona (HMAC con la sal del sitio, las mismas de `bsc_marketing_reminder_person_key()`). Nunca guarda correos, nombres,
 * teléfonos ni identificadores de pedido en claro: el objeto también es un HMAC con prefijo de tipo.
 *
 * Reglas:
 * - Un objeto se recupera una sola vez, por cualquier canal y en cualquier semana: `held` (envío en curso) → `sent`,
 *   `released` (fallo claro, se puede reintentar) o `reconcile` (pudo haber salido: no se reintenta).
 * - Una recompra no sale mientras la persona tenga una recuperación abierta (pendiente, en curso, en conciliación o enviada
 *   hace menos de 7 días) en el registro o una bolsa vigente en la tienda.
 * - Un pago o una baja cancela lo pendiente de esa persona en el registro y detiene sus bolsas pendientes en la tienda.
 *   La acción `bsc_recovery_followups_cancelled` avisa al chat para que cancele su agenda.
 * - Reintentos y ejecuciones concurrentes no duplican: toda escritura ocurre bajo `BSC_DB_Lock` y releyendo la opción.
 *
 * Apagado de fábrica (`bsc_recovery_coordination_enabled` = `no`): sin él, ninguna función cambia el comportamiento previo.
 * Desactivarlo conserva el registro (las claves de deduplicación) para cuando se vuelva a encender.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

/** Días que una entrada cerrada se conserva. */
const BSC_RECOVERY_RETENTION_DAYS = 30;
/** Días en que una recuperación enviada sigue abierta para la recompra (vigencia del enlace). */
const BSC_RECOVERY_SENT_OPEN_DAYS = 7;
/** Días que una recuperación pendiente (`open`) se considera vigente. */
const BSC_RECOVERY_PENDING_DAYS = 14;
/** Segundos tras los que un envío en curso sin cierre se trata como dudoso (`reconcile`). */
const BSC_RECOVERY_HELD_SECONDS = 900;
/** Entradas máximas del registro. */
const BSC_RECOVERY_MAX_ENTRIES = 2000;

/** Interruptor general, apagado por defecto. */
function bsc_recovery_coordination_enabled(): bool {
	$on = 'yes' === get_option( 'bsc_recovery_coordination_enabled', 'no' );
	try {
		return true === apply_filters( 'bsc_recovery_coordination_enabled', $on );
	} catch ( Throwable $error ) {
		return false;
	}
}

/** Instante actual; un filtro lo fija en pruebas. */
function bsc_recovery_now(): int {
	return (int) apply_filters( 'bsc_recovery_now', time() );
}

/**
 * Objeto seudónimo: `tipo:hmac`. El mismo origen produce siempre el mismo objeto.
 *
 * @param string     $type `cart`, `order`, `quote`, `repurchase` o `inactive`.
 * @param string|int ...$parts Identificadores internos del origen.
 * @return string Vacío si el tipo no es válido.
 */
function bsc_recovery_object( string $type, ...$parts ): string {
	if ( ! in_array( $type, array( 'cart', 'order', 'quote', 'repurchase', 'inactive' ), true ) || array() === $parts ) {
		return '';
	}
	$id = implode( '|', array_map( 'strval', $parts ) );
	return $type . ':' . substr( hash_hmac( 'sha256', $type . '|' . $id, wp_salt( 'auth' ) ), 0, 32 );
}

/** @param mixed $object Objeto. */
function bsc_recovery_valid_object( $object ): bool {
	return is_string( $object ) && 1 === preg_match( '/^(?:cart|order|quote|repurchase|inactive):[0-9a-f]{32}$/D', $object );
}

/**
 * Añade el objeto al sujeto de un recordatorio solo con la coordinación encendida: apagada, el sujeto queda idéntico.
 *
 * @param array  $subject Sujeto de `bsc_marketing_reminder_context()`.
 * @param string $object Objeto.
 */
function bsc_recovery_tag( array $subject, string $object ): array {
	if ( bsc_recovery_valid_object( $object ) && bsc_recovery_coordination_enabled() ) {
		$subject['recovery_object'] = $object;
	}
	return $subject;
}

/** Tipo de seguimiento según el motivo comercial: la recuperación de carrito o pedido, o la recompra e inactividad. */
function bsc_recovery_kind_of( string $purpose ): string {
	return 'cart' === $purpose ? 'recovery' : 'repurchase';
}

/**
 * Claves seudónimas válidas del sujeto: `person` y `aliases` de `bsc_marketing_reminder_context()`.
 *
 * @param array $subject Sujeto.
 * @return string[]
 */
function bsc_recovery_aliases( array $subject ): array {
	$keys = array_merge( array( $subject['person'] ?? '' ), is_array( $subject['aliases'] ?? null ) ? $subject['aliases'] : array() );
	$out  = array();
	foreach ( $keys as $key ) {
		if ( is_string( $key ) && 1 === preg_match( '/^[0-9a-f]{64}$/D', $key ) ) {
			$out[] = $key;
		}
	}
	return array_slice( array_values( array_unique( $out ) ), 0, 4 );
}

/** Claves seudónimas de un pedido: la cuenta y el correo de facturación. */
function bsc_recovery_order_aliases( WC_Order $order ): array {
	if ( ! function_exists( 'bsc_marketing_reminder_person_key' ) ) {
		return array();
	}
	$email = strtolower( trim( (string) $order->get_billing_email() ) );
	$user  = (int) $order->get_customer_id();
	$keys  = array();
	if ( $user > 0 ) {
		$keys[] = bsc_marketing_reminder_person_key( $email, $user );
	}
	if ( '' !== $email ) {
		$keys[] = bsc_marketing_reminder_person_key( $email );
	}
	return array_values( array_unique( $keys ) );
}

/** Lectura fresca del registro: otro proceso pudo escribirlo. */
function bsc_recovery_rows(): array {
	wp_cache_delete( 'bsc_recovery_ledger', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
	$rows = get_option( 'bsc_recovery_ledger', array() );
	return is_array( $rows ) ? $rows : array();
}

/**
 * Retención: fuera lo cerrado hace más de 30 días; lo dudoso y lo en curso se conservan. Tope de entradas por antigüedad.
 *
 * @param array $rows Registro.
 * @param int   $now Instante.
 */
function bsc_recovery_prune( array $rows, int $now ): array {
	$limit = $now - BSC_RECOVERY_RETENTION_DAYS * DAY_IN_SECONDS;
	$rows  = array_filter(
		$rows,
		static fn( $row, $object ): bool => bsc_recovery_valid_object( $object ) && is_array( $row )
			&& ( in_array( $row['state'] ?? '', array( 'held', 'reconcile' ), true ) || (int) ( $row['updated'] ?? 0 ) >= $limit ),
		ARRAY_FILTER_USE_BOTH
	);
	if ( count( $rows ) > BSC_RECOVERY_MAX_ENTRIES ) {
		uasort( $rows, static fn( array $a, array $b ): int => (int) ( $b['updated'] ?? 0 ) <=> (int) ( $a['updated'] ?? 0 ) );
		$rows = array_slice( $rows, 0, BSC_RECOVERY_MAX_ENTRIES, true );
	}
	return $rows;
}

/**
 * Lee, cambia y guarda el registro bajo un candado. `$edit` devuelve `array( $rows, $result )`.
 *
 * @param callable $edit Cambio.
 * @return mixed Resultado de `$edit`.
 * @throws RuntimeException Si no hay candado o la base no responde.
 */
function bsc_recovery_mutate( callable $edit ) {
	if ( ! class_exists( 'BSC_DB_Lock' ) ) {
		throw new RuntimeException( 'recovery_lock_unavailable' );
	}
	$out = BSC_DB_Lock::run(
		'recovery-ledger',
		static function () use ( $edit ) {
			$rows = bsc_recovery_rows();
			list( $next, $result ) = $edit( $rows );
			if ( $next !== $rows ) {
				update_option( 'bsc_recovery_ledger', bsc_recovery_prune( $next, bsc_recovery_now() ), false );
			}
			return array( 'ok' => true, 'result' => $result );
		},
		3
	);
	if ( ! is_array( $out ) || true !== ( $out['ok'] ?? null ) ) {
		throw new RuntimeException( 'recovery_ledger_busy' );
	}
	return $out['result'];
}

/** Estado efectivo: un envío en curso que nadie cerró pasa a dudoso. */
function bsc_recovery_state( array $row, int $now ): string {
	$state = (string) ( $row['state'] ?? '' );
	if ( 'held' === $state && (int) ( $row['updated'] ?? 0 ) < $now - BSC_RECOVERY_HELD_SECONDS ) {
		return 'reconcile';
	}
	return $state;
}

/** Si dos listas de claves comparten alguna. */
function bsc_recovery_same_person( array $row, array $aliases ): bool {
	return array() !== array_intersect( is_array( $row['persons'] ?? null ) ? $row['persons'] : array(), $aliases );
}

/**
 * Bolsas de la tienda que siguen abiertas para esa persona: guardadas con permiso, sin compra ni parada, dentro de la retención.
 *
 * @param string[] $aliases Claves.
 */
function bsc_recovery_store_carts_open( array $aliases ): bool {
	if ( ! function_exists( 'bsc_abandoned_cart_get_rows' ) || ! function_exists( 'bsc_abandoned_cart_prune_rows' ) ) {
		return false;
	}
	wp_cache_delete( 'bsc_abandoned_carts', 'options' );
	foreach ( bsc_abandoned_cart_prune_rows( bsc_abandoned_cart_get_rows() ) as $row ) {
		if ( empty( $row['authorized_at'] ) || ! empty( $row['converted_at'] ) || ! empty( $row['stopped_at'] ) ) {
			continue;
		}
		if ( array() !== array_intersect( bsc_recovery_cart_aliases( $row ), $aliases ) ) {
			return true;
		}
	}
	return false;
}

/** Claves seudónimas de una bolsa guardada. */
function bsc_recovery_cart_aliases( array $row ): array {
	if ( ! function_exists( 'bsc_marketing_reminder_person_key' ) ) {
		return array();
	}
	$email = strtolower( trim( (string) ( $row['email'] ?? '' ) ) );
	$user  = (int) ( $row['customer_id'] ?? 0 );
	$keys  = array();
	if ( $user > 0 ) {
		$keys[] = bsc_marketing_reminder_person_key( $email, $user );
	}
	if ( '' !== $email ) {
		$keys[] = bsc_marketing_reminder_person_key( $email );
	}
	return $keys;
}

/** Objeto de una bolsa guardada: la misma fila (hash y creación) es siempre el mismo objeto. */
function bsc_recovery_cart_object( array $row ): string {
	$hash = (string) ( $row['cart_hash'] ?? '' );
	return '' === $hash ? '' : bsc_recovery_object( 'cart', $hash, (string) ( $row['created_at'] ?? '' ) );
}

/**
 * Si la persona tiene una recuperación abierta en el registro, salvo el objeto indicado.
 *
 * @param array    $rows Registro.
 * @param string[] $aliases Claves.
 * @param int      $now Instante.
 * @param string   $except Objeto que no cuenta.
 */
function bsc_recovery_open_for( array $rows, array $aliases, int $now, string $except = '' ): bool {
	foreach ( $rows as $object => $row ) {
		if ( $object === $except || ! is_array( $row ) || 'recovery' !== ( $row['kind'] ?? '' ) || ! bsc_recovery_same_person( $row, $aliases ) ) {
			continue;
		}
		$state   = bsc_recovery_state( $row, $now );
		$updated = (int) ( $row['updated'] ?? 0 );
		if ( in_array( $state, array( 'held', 'reconcile' ), true )
			|| ( in_array( $state, array( 'open', 'released' ), true ) && $updated >= $now - BSC_RECOVERY_PENDING_DAYS * DAY_IN_SECONDS )
			|| ( 'sent' === $state && $updated >= $now - BSC_RECOVERY_SENT_OPEN_DAYS * DAY_IN_SECONDS ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Baja vigente según la puerta única de contacto (AUT-01, PR #405), si está instalada. Sin ella no se deduce nada.
 *
 * @param array  $subject Sujeto.
 * @param string $channel Canal.
 */
function bsc_recovery_gate_withdrawn( array $subject, string $channel ): bool {
	if ( ! function_exists( 'bsc_contact_gate_facts' ) ) {
		return false;
	}
	$facts = bsc_contact_gate_facts(
		array(
			'user_id' => (int) ( $subject['user_id'] ?? 0 ),
			'email'   => (string) ( $subject['email'] ?? '' ),
		),
		$channel,
		'commercial',
		(int) ( $subject['origin_at'] ?? 0 )
	);
	if ( ! is_array( $facts ) || ! is_int( $facts['withdrawn_at'] ?? null ) || $facts['withdrawn_at'] < 1 ) {
		return false;
	}
	$granted = is_array( $facts['consent'] ?? null ) ? (int) ( $facts['consent']['granted_at'] ?? 0 ) : 0;
	return $facts['withdrawn_at'] >= $granted;
}

/**
 * Registra una recuperación pendiente (por ejemplo, el chat agendó un seguimiento). No reabre lo cerrado.
 *
 * @param array  $subject Sujeto.
 * @param string $object Objeto.
 * @param string $source `store` o `chat`.
 * @return string `opened`, `exists`, `off` o `error`.
 */
function bsc_recovery_open( array $subject, string $object, string $source = 'store' ): string {
	if ( ! bsc_recovery_coordination_enabled() ) {
		return 'off';
	}
	$aliases = bsc_recovery_aliases( $subject );
	if ( ! bsc_recovery_valid_object( $object ) || array() === $aliases || ! in_array( $source, array( 'store', 'chat' ), true ) ) {
		return 'error';
	}
	try {
		return bsc_recovery_mutate(
			static function ( array $rows ) use ( $object, $aliases, $source ): array {
				if ( isset( $rows[ $object ] ) ) {
					return array( $rows, 'exists' );
				}
				$now              = bsc_recovery_now();
				$rows[ $object ] = array(
					'kind'    => 'recovery',
					'state'   => 'open',
					'persons' => $aliases,
					'source'  => $source,
					'channel' => '',
					'token'   => '',
					'reason'  => '',
					'created' => $now,
					'updated' => $now,
				);
				return array( $rows, 'opened' );
			}
		);
	} catch ( Throwable $error ) {
		return 'error';
	}
}

/**
 * Reserva un objeto para un envío. Solo `won` autoriza a enviar; `off` significa que la coordinación está apagada y el
 * llamador sigue como antes.
 *
 * Resultados: `won`; `sent` (otro canal ya lo recuperó); `taken` (otro envío en curso); `reconcile` (un envío dudoso);
 * `cancelled` (pago, baja o bolsa cerrada); `recovery_open` (recompra con una recuperación abierta); `off`; `error`.
 *
 * @param array  $subject Sujeto de `bsc_marketing_reminder_context()`.
 * @param string $object Objeto.
 * @param string $kind `recovery` o `repurchase`.
 * @param string $channel Canal (`email`, `whatsapp`...).
 * @param string $source `store` o `chat`.
 * @return array{result:string,object:string,token:string}
 */
function bsc_recovery_claim( array $subject, string $object, string $kind, string $channel, string $source = 'store' ): array {
	$answer = static fn( string $result, string $token = '' ): array => array(
		'result' => $result,
		'object' => $object,
		'token'  => $token,
	);
	if ( ! bsc_recovery_coordination_enabled() ) {
		return $answer( 'off' );
	}
	$aliases = bsc_recovery_aliases( $subject );
	if ( ! bsc_recovery_valid_object( $object ) || array() === $aliases || ! in_array( $kind, array( 'recovery', 'repurchase' ), true )
		|| 1 !== preg_match( '/^[a-z]{3,12}$/D', $channel ) || ! in_array( $source, array( 'store', 'chat' ), true ) ) {
		return $answer( 'error' );
	}
	try {
		if ( bsc_recovery_gate_withdrawn( $subject, $channel ) ) {
			bsc_recovery_cancel_person( $aliases, 'withdrawn' );
			return $answer( 'cancelled' );
		}
		if ( 'repurchase' === $kind && bsc_recovery_store_carts_open( $aliases ) ) {
			return $answer( 'recovery_open' );
		}
		$token  = wp_generate_uuid4();
		$result = bsc_recovery_mutate(
			static function ( array $rows ) use ( $object, $aliases, $kind, $channel, $source, $token ): array {
				$now = bsc_recovery_now();
				if ( 'repurchase' === $kind && bsc_recovery_open_for( $rows, $aliases, $now, $object ) ) {
					return array( $rows, 'recovery_open' );
				}
				$row = $rows[ $object ] ?? null;
				if ( is_array( $row ) ) {
					$state = bsc_recovery_state( $row, $now );
					$map   = array(
						'sent'      => 'sent',
						'cancelled' => 'cancelled',
						'closed'    => 'cancelled',
						'reconcile' => 'reconcile',
						'held'      => 'taken',
					);
					if ( isset( $map[ $state ] ) ) {
						if ( 'reconcile' === $state && 'held' === ( $row['state'] ?? '' ) ) {
							$rows[ $object ]['state']  = 'reconcile';
							$rows[ $object ]['token']  = '';
							$rows[ $object ]['reason'] = 'stale';
							return array( $rows, 'reconcile' );
						}
						return array( $rows, $map[ $state ] );
					}
				}
				$rows[ $object ] = array(
					'kind'    => is_array( $row ) ? (string) $row['kind'] : $kind,
					'state'   => 'held',
					'persons' => array_slice( array_values( array_unique( array_merge( is_array( $row['persons'] ?? null ) ? $row['persons'] : array(), $aliases ) ) ), 0, 8 ),
					'source'  => $source,
					'channel' => $channel,
					'token'   => $token,
					'reason'  => '',
					'created' => is_array( $row ) ? (int) ( $row['created'] ?? $now ) : $now,
					'updated' => $now,
				);
				return array( $rows, 'won' );
			}
		);
		return $answer( (string) $result, 'won' === $result ? $token : '' );
	} catch ( Throwable $error ) {
		return $answer( 'error' );
	}
}

/**
 * Cierra una reserva ganada con el resultado del envío.
 *
 * @param array  $claim Resultado de `bsc_recovery_claim()`.
 * @param string $outcome `sent`, `failed`, `aborted` o `ambiguous`.
 * @return string `sent`, `released`, `reconcile`, `cancelled` o `not_held`.
 */
function bsc_recovery_finish( array $claim, string $outcome ): string {
	$object = (string) ( $claim['object'] ?? '' );
	$token  = (string) ( $claim['token'] ?? '' );
	if ( 'won' !== ( $claim['result'] ?? '' ) || '' === $token || ! bsc_recovery_valid_object( $object ) ) {
		return 'not_held';
	}
	$state = match ( $outcome ) {
		'sent'              => 'sent',
		'failed', 'aborted' => 'released',
		default             => 'reconcile',
	};
	try {
		return bsc_recovery_mutate(
			static function ( array $rows ) use ( $object, $token, $state, $outcome ): array {
				$row = $rows[ $object ] ?? null;
				if ( ! is_array( $row ) || 'held' !== ( $row['state'] ?? '' ) || ! hash_equals( (string) ( $row['token'] ?? '' ), $token ) ) {
					return array( $rows, 'not_held' );
				}
				// Un pago o una baja llegó mientras se enviaba: lo que no salió queda cancelado, no disponible.
				$final                     = 'released' === $state && '' !== (string) ( $row['cancel'] ?? '' ) ? 'cancelled' : $state;
				$rows[ $object ]['state']  = $final;
				$rows[ $object ]['token']  = '';
				$rows[ $object ]['reason'] = 'cancelled' === $final ? (string) $row['cancel'] : $outcome;
				$rows[ $object ]['updated'] = bsc_recovery_now();
				return array( $rows, $final );
			}
		);
	} catch ( Throwable $error ) {
		return 'reconcile';
	}
}

/**
 * Cierra una recuperación pendiente porque su origen cambió (bolsa vaciada o convertida en pedido).
 *
 * @param string $object Objeto.
 * @param string $reason Motivo.
 */
function bsc_recovery_close( string $object, string $reason ): bool {
	if ( ! bsc_recovery_coordination_enabled() || ! bsc_recovery_valid_object( $object ) ) {
		return false;
	}
	try {
		return (bool) bsc_recovery_mutate(
			static function ( array $rows ) use ( $object, $reason ): array {
				if ( ! in_array( $rows[ $object ]['state'] ?? '', array( 'open', 'released' ), true ) ) {
					return array( $rows, false );
				}
				$rows[ $object ]['state']   = 'closed';
				$rows[ $object ]['reason']  = $reason;
				$rows[ $object ]['updated'] = bsc_recovery_now();
				return array( $rows, true );
			}
		);
	} catch ( Throwable $error ) {
		return false;
	}
}

/**
 * Una bolsa se convirtió en pedido: si ya se recordó la bolsa, el pedido cuenta como recuperado (no hay segundo aviso por el
 * pago fallido de esa misma compra). La bolsa pendiente se cierra.
 *
 * @param array  $subject Sujeto.
 * @param string $cart Objeto de la bolsa.
 * @param string $order Objeto del pedido.
 * @param bool   $reminded Si la tienda ya envió el recordatorio de esa bolsa.
 */
function bsc_recovery_link( array $subject, string $cart, string $order, bool $reminded ): string {
	if ( ! bsc_recovery_coordination_enabled() ) {
		return 'off';
	}
	$aliases = bsc_recovery_aliases( $subject );
	if ( ! bsc_recovery_valid_object( $cart ) || ! bsc_recovery_valid_object( $order ) || array() === $aliases ) {
		return 'error';
	}
	try {
		return bsc_recovery_mutate(
			static function ( array $rows ) use ( $cart, $order, $aliases, $reminded ): array {
				$now   = bsc_recovery_now();
				$state = is_array( $rows[ $cart ] ?? null ) ? bsc_recovery_state( $rows[ $cart ], $now ) : '';
				if ( in_array( $state, array( 'open', 'released' ), true ) ) {
					$rows[ $cart ]['state']   = 'closed';
					$rows[ $cart ]['reason']  = 'ordered';
					$rows[ $cart ]['updated'] = $now;
				}
				$covered = $reminded || in_array( $state, array( 'sent', 'held', 'reconcile' ), true );
				if ( ! $covered || ( isset( $rows[ $order ] ) && ! in_array( $rows[ $order ]['state'] ?? '', array( 'open', 'released' ), true ) ) ) {
					return array( $rows, $covered ? 'kept' : 'closed' );
				}
				$rows[ $order ] = array(
					'kind'    => 'recovery',
					'state'   => 'sent',
					'persons' => $aliases,
					'source'  => 'store',
					'channel' => '',
					'token'   => '',
					'reason'  => 'linked',
					'created' => $now,
					'updated' => $now,
				);
				return array( $rows, 'linked' );
			}
		);
	} catch ( Throwable $error ) {
		return 'error';
	}
}

/**
 * Cancela lo pendiente de una persona (pago o baja) en el registro y en las bolsas de la tienda, y avisa al chat.
 *
 * @param string[] $aliases Claves seudónimas.
 * @param string   $reason `paid` o `withdrawn`.
 * @return int Entradas y bolsas cambiadas.
 */
function bsc_recovery_cancel_person( array $aliases, string $reason ): int {
	$aliases = bsc_recovery_aliases( array( 'aliases' => $aliases ) );
	if ( ! bsc_recovery_coordination_enabled() || array() === $aliases || ! in_array( $reason, array( 'paid', 'withdrawn' ), true ) ) {
		return 0;
	}
	$count = 0;
	try {
		$count = (int) bsc_recovery_mutate(
			static function ( array $rows ) use ( $aliases, $reason ): array {
				$now     = bsc_recovery_now();
				$changed = 0;
				foreach ( $rows as $object => $row ) {
					if ( ! is_array( $row ) || ! bsc_recovery_same_person( $row, $aliases ) ) {
						continue;
					}
					$state = (string) ( $row['state'] ?? '' );
					if ( in_array( $state, array( 'open', 'released' ), true ) ) {
						$rows[ $object ]['state']   = 'cancelled';
						$rows[ $object ]['reason']  = $reason;
						$rows[ $object ]['updated'] = $now;
						++$changed;
					} elseif ( 'held' === $state && '' === (string) ( $row['cancel'] ?? '' ) ) {
						$rows[ $object ]['cancel'] = $reason; // El envío en curso decide al cerrar.
						++$changed;
					}
				}
				return array( $rows, $changed );
			}
		);
	} catch ( Throwable $error ) {
		$count = 0;
	}
	$count += bsc_recovery_stop_store_carts( $aliases, $reason );
	try {
		do_action( 'bsc_recovery_followups_cancelled', $aliases, $reason, $count );
	} catch ( Throwable $error ) {
		unset( $error ); // Un oyente que falla no deshace la cancelación.
	}
	return $count;
}

/**
 * Detiene las bolsas pendientes de esa persona en la tienda.
 *
 * @param string[] $aliases Claves.
 * @param string   $reason Motivo.
 */
function bsc_recovery_stop_store_carts( array $aliases, string $reason ): int {
	if ( ! function_exists( 'bsc_abandoned_cart_update_rows' ) ) {
		return 0;
	}
	$stopped = 0;
	try {
		bsc_abandoned_cart_update_rows(
			static function ( array $rows ) use ( $aliases, $reason, &$stopped ): array {
				foreach ( $rows as $index => $row ) {
					if ( ! is_array( $row ) || ! empty( $row['converted_at'] ) || ! empty( $row['stopped_at'] )
						|| array() === array_intersect( bsc_recovery_cart_aliases( $row ), $aliases ) ) {
						continue;
					}
					$rows[ $index ]['stopped_at']  = current_time( 'mysql' );
					$rows[ $index ]['stop_reason'] = $reason;
					$rows[ $index ]['token']       = '';
					++$stopped;
				}
				return $rows;
			}
		);
	} catch ( Throwable $error ) {
		return 0;
	}
	return $stopped;
}

/**
 * Evidencia para el chat (lectura, sin reservar): si el objeto del pedido ya se recuperó o está en curso, y si la persona
 * tiene una recuperación abierta que impide la recompra. Vacío con la coordinación apagada.
 *
 * @param string   $purpose `cart`, `repurchase` o `inactive`.
 * @param string[] $aliases Claves seudónimas.
 * @param int      $origin_order_id Pedido de origen, o cero.
 * @return array{object_sent?:bool,object_busy?:bool,recovery_open?:bool}
 * @throws RuntimeException Si el registro no se puede leer.
 */
function bsc_recovery_contact_facts( string $purpose, array $aliases, int $origin_order_id = 0 ): array {
	if ( ! bsc_recovery_coordination_enabled() ) {
		return array();
	}
	$aliases = bsc_recovery_aliases( array( 'aliases' => $aliases ) );
	if ( array() === $aliases ) {
		throw new RuntimeException( 'recovery_subject_invalid' );
	}
	$rows  = bsc_recovery_rows();
	$now   = bsc_recovery_now();
	$facts = array(
		'object_sent'   => false,
		'object_busy'   => false,
		'recovery_open' => false,
	);
	if ( 'cart' === $purpose && $origin_order_id > 0 ) {
		$row = $rows[ bsc_recovery_object( 'order', $origin_order_id ) ] ?? null;
		if ( is_array( $row ) ) {
			$state                = bsc_recovery_state( $row, $now );
			$facts['object_sent'] = in_array( $state, array( 'sent', 'reconcile', 'cancelled', 'closed' ), true );
			$facts['object_busy'] = 'held' === $state;
		}
	}
	if ( 'cart' !== $purpose ) {
		$facts['recovery_open'] = bsc_recovery_open_for( $rows, $aliases, $now ) || bsc_recovery_store_carts_open( $aliases );
	}
	return $facts;
}

/** Rastro agregado, sin personas ni objetos: cuántas entradas hay por tipo y estado. */
function bsc_recovery_trace(): array {
	$out = array();
	$now = bsc_recovery_now();
	foreach ( bsc_recovery_rows() as $row ) {
		if ( is_array( $row ) ) {
			$key         = ( $row['kind'] ?? '?' ) . '.' . bsc_recovery_state( $row, $now );
			$out[ $key ] = ( $out[ $key ] ?? 0 ) + 1;
		}
	}
	ksort( $out );
	return $out;
}

/** Un pago verificado (cualquier canal que termine en WooCommerce) cancela lo pendiente de esa persona. */
function bsc_recovery_on_paid( $order_id ): void {
	if ( ! bsc_recovery_coordination_enabled() || ! function_exists( 'wc_get_order' ) || ! function_exists( 'bsc_analytics_order_is_paid' ) ) {
		return;
	}
	try {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || 'shop_order' !== $order->get_type() || ! bsc_analytics_order_is_paid( $order ) ) {
			return;
		}
		bsc_recovery_cancel_person( bsc_recovery_order_aliases( $order ), 'paid' );
	} catch ( Throwable $error ) {
		unset( $error ); // La coordinación nunca interrumpe el pago.
	}
}
add_action( 'woocommerce_payment_complete', 'bsc_recovery_on_paid', 25 );
add_action( 'bsc_wompi_payment_verified', 'bsc_recovery_on_paid', 25 );
add_action( 'woocommerce_order_status_changed', 'bsc_recovery_on_paid', 95 );

/**
 * Baja en cualquier canal. La emite quien la registra (el chat, la puerta de contacto o el tema).
 *
 * @param array  $identity `user_id` y `email`.
 * @param string $channel Canal de la baja.
 */
function bsc_recovery_on_withdrawn( $identity, $channel = '' ): void {
	if ( ! bsc_recovery_coordination_enabled() || ! is_array( $identity ) || ! function_exists( 'bsc_marketing_reminder_context' ) ) {
		return;
	}
	unset( $channel ); // Una baja comercial detiene toda recuperación y recompra pendiente, no solo la de su canal.
	$email = strtolower( trim( (string) ( $identity['email'] ?? '' ) ) );
	$user  = (int) ( $identity['user_id'] ?? 0 );
	if ( '' === $email && $user < 1 ) {
		return;
	}
	$keys = array();
	if ( $user > 0 ) {
		$keys[] = bsc_marketing_reminder_person_key( $email, $user );
	}
	if ( '' !== $email ) {
		$keys[] = bsc_marketing_reminder_person_key( $email );
	}
	bsc_recovery_cancel_person( $keys, 'withdrawn' );
}
add_action( 'bsc_contact_withdrawn', 'bsc_recovery_on_withdrawn', 10, 2 );

/** Bolsa vaciada: su recuperación pendiente se cierra. */
function bsc_recovery_on_cart_emptied(): void {
	if ( ! bsc_recovery_coordination_enabled() || ! function_exists( 'bsc_abandoned_cart_get_rows' ) ) {
		return;
	}
	$customer = get_current_user_id();
	if ( $customer < 1 ) {
		return;
	}
	wp_cache_delete( 'bsc_abandoned_carts', 'options' );
	foreach ( bsc_abandoned_cart_get_rows() as $row ) {
		if ( is_array( $row ) && $customer === (int) ( $row['customer_id'] ?? 0 ) && ! empty( $row['emptied_at'] ) ) {
			bsc_recovery_close( bsc_recovery_cart_object( $row ), 'emptied' );
		}
	}
}
add_action( 'woocommerce_cart_emptied', 'bsc_recovery_on_cart_emptied', 20 );
add_action( 'woocommerce_cart_item_removed', 'bsc_recovery_on_cart_emptied', 20 );

/** Tras ligar la bolsa al pedido (prioridad 20): el pedido hereda la recuperación de su bolsa. */
function bsc_recovery_on_order_processed( $order_id ): void {
	if ( ! bsc_recovery_coordination_enabled() || ! function_exists( 'bsc_abandoned_cart_get_rows' ) ) {
		return;
	}
	try {
		$order_id = (int) $order_id;
		wp_cache_delete( 'bsc_abandoned_carts', 'options' );
		foreach ( bsc_abandoned_cart_get_rows() as $row ) {
			if ( is_array( $row ) && $order_id === (int) ( $row['order_id'] ?? 0 ) ) {
				bsc_recovery_link(
					array( 'aliases' => bsc_recovery_cart_aliases( $row ) ),
					bsc_recovery_cart_object( $row ),
					bsc_recovery_object( 'order', $order_id ),
					! empty( $row['reminded_at'] )
				);
			}
		}
	} catch ( Throwable $error ) {
		unset( $error ); // La coordinación nunca interrumpe el pago.
	}
}
add_action( 'woocommerce_checkout_order_processed', 'bsc_recovery_on_order_processed', 25 );
