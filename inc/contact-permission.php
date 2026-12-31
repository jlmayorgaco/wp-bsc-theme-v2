<?php
/**
 * AUT-01: puerta única de decisión de contacto.
 *
 * Recibe persona, canal y automatización, y responde permitir o denegar con un motivo. No envía nada:
 * quien envía consulta la puerta al planificar (`bsc_contact_gate_plan`) y otra vez justo antes de enviar
 * (`bsc_contact_gate_confirm`), que vuelve a leer la evidencia y reserva el cupo de frecuencia bajo bloqueo.
 *
 * Por defecto la respuesta es «no contactar»: nadie engancha `bsc_contact_gate_facts` (la fuente de permisos) y la
 * lista de fuentes verificables `bsc_contact_gate_sources` está vacía. Atención debe decidir quién administra las
 * autorizaciones, qué texto se acepta por finalidad y qué fuente de permisos de correo es verificable; este módulo no
 * lo decide ni contiene textos legales.
 *
 * Contrato de la fuente (`bsc_contact_gate_facts`): recibe `( null, $identity, $channel, $purpose, $origin_at )` y
 * devuelve, para ese canal y esa finalidad exactos:
 * - `consent`: nulo, o `array{channel:string,purpose:string,source:string,granted_at:int,expires_at?:int}`;
 * - `withdrawn_at`: instante UTC de la baja vigente, o 0;
 * - `paid_after_origin`: hay un pedido pagado posterior al origen del recordatorio;
 * - `issue_open`: hay una incidencia o reclamo abierto.
 * Cualquier otra forma, una excepción o la ausencia de fuente niegan el contacto.
 *
 * Registro: cada decisión guarda instante, etapa, clave seudónima abreviada (HMAC con la sal del sitio, igual que la
 * reserva del chat), canal, finalidad, automatización, resultado, motivo y etiqueta de la fuente. Nunca correo,
 * teléfono, nombre ni número de cuenta en claro.
 */

defined( 'ABSPATH' ) || exit;

/** Canales conocidos. El permiso de uno nunca vale para otro. */
function bsc_contact_gate_channels(): array {
	return array( 'email', 'whatsapp' );
}

/** Finalidades separadas: mensajes operativos, permiso de seguimiento y permiso comercial. */
function bsc_contact_gate_purposes(): array {
	return array( 'operational', 'followup', 'commercial' );
}

/**
 * Automatizaciones y su finalidad. `sale` marca los recordatorios de venta, que un pedido pagado posterior suprime.
 * La clasificación es técnica y provisional hasta que Atención la confirme; un filtro permite ajustarla.
 *
 * @return array<string,array{purpose:string,sale:bool}>
 */
function bsc_contact_gate_automations(): array {
	$defaults = array(
		'order_update'     => array( 'purpose' => 'operational', 'sale' => false ),
		'payment_reminder' => array( 'purpose' => 'followup', 'sale' => true ),
		'review'           => array( 'purpose' => 'followup', 'sale' => false ),
		'stock_alert'      => array( 'purpose' => 'followup', 'sale' => false ),
		'cart'             => array( 'purpose' => 'commercial', 'sale' => true ),
		'repurchase'       => array( 'purpose' => 'commercial', 'sale' => true ),
		'inactive'         => array( 'purpose' => 'commercial', 'sale' => true ),
	);
	$list = function_exists( 'apply_filters' ) ? apply_filters( 'bsc_contact_gate_automations', $defaults ) : $defaults;
	$out  = array();
	foreach ( is_array( $list ) ? $list : array() as $name => $row ) {
		if ( is_string( $name ) && 1 === preg_match( '/^[a-z_]{3,32}$/D', $name ) && is_array( $row )
			&& in_array( $row['purpose'] ?? '', bsc_contact_gate_purposes(), true ) && is_bool( $row['sale'] ?? null ) ) {
			$out[ $name ] = array( 'purpose' => $row['purpose'], 'sale' => $row['sale'] );
		}
	}
	return $out;
}

/**
 * Decisión pura, sin WordPress: la usan la planificación, la confirmación y las pruebas.
 *
 * @param array{person:string,channel:string,automation:string,origin_at:int} $request Solicitud.
 * @param mixed                                                               $facts Evidencia de la fuente, o nulo.
 * @param array{paused:bool,sources:string[],recent:int[],limit:int,window:int,now:int} $state Estado compartido.
 * @return array{allowed:bool,reason:string,purpose:string,source:string,proof_at:int}
 */
function bsc_contact_gate_evaluate( array $request, $facts, array $state ): array {
	$automations = bsc_contact_gate_automations();
	$automation  = (string) ( $request['automation'] ?? '' );
	$channel     = (string) ( $request['channel'] ?? '' );
	$purpose     = $automations[ $automation ]['purpose'] ?? '';
	$deny        = static fn( string $reason, string $source = '', int $at = 0 ): array => array(
		'allowed'  => false,
		'reason'   => $reason,
		'purpose'  => $purpose,
		'source'   => $source,
		'proof_at' => $at,
	);
	$now = (int) ( $state['now'] ?? 0 );

	if ( '' === $purpose || ! in_array( $channel, bsc_contact_gate_channels(), true )
		|| 1 !== preg_match( '/^[0-9a-f]{64}$/D', (string) ( $request['person'] ?? '' ) ) || $now < 1 ) {
		return $deny( 'invalid' );
	}
	if ( 'operational' === $purpose ) {
		// Los mensajes operativos no usan permiso comercial ni consumen el cupo de frecuencia.
		return array( 'allowed' => true, 'reason' => 'operational', 'purpose' => $purpose, 'source' => '', 'proof_at' => 0 );
	}
	if ( false !== ( $state['paused'] ?? true ) ) {
		return $deny( 'paused' );
	}
	if ( ! is_array( $facts ) || ! is_int( $facts['withdrawn_at'] ?? null ) || ! is_bool( $facts['paid_after_origin'] ?? null )
		|| ! is_bool( $facts['issue_open'] ?? null ) || ! array_key_exists( 'consent', $facts ) ) {
		return $deny( 'no_source' );
	}

	$consent  = $facts['consent'];
	$source   = is_array( $consent ) && is_string( $consent['source'] ?? null ) ? $consent['source'] : '';
	$granted  = is_array( $consent ) && is_int( $consent['granted_at'] ?? null ) ? $consent['granted_at'] : 0;
	$listed   = '' !== $source && in_array( $source, (array) ( $state['sources'] ?? array() ), true );
	$label    = $listed ? $source : '';
	$withdraw = $facts['withdrawn_at'];

	if ( $withdraw > 0 && $withdraw >= $granted ) {
		return $deny( 'withdrawn', $label, $granted );
	}
	if ( ! is_array( $consent ) || $granted < 1 || $granted > $now || ! $listed
		|| $channel !== ( $consent['channel'] ?? '' ) || $purpose !== ( $consent['purpose'] ?? '' ) ) {
		return $deny( 'no_proof', $label, $granted );
	}
	if ( isset( $consent['expires_at'] ) && ( ! is_int( $consent['expires_at'] ) || $consent['expires_at'] <= $now ) ) {
		return $deny( 'expired', $label, $granted );
	}
	if ( $facts['issue_open'] ) {
		return $deny( 'issue_open', $label, $granted );
	}
	if ( $facts['paid_after_origin'] && $automations[ $automation ]['sale'] ) {
		return $deny( 'paid_order', $label, $granted );
	}

	$window = max( 1, (int) ( $state['window'] ?? 0 ) );
	$recent = array_filter( (array) ( $state['recent'] ?? array() ), static fn( $at ): bool => is_int( $at ) && $at > $now - $window );
	if ( count( $recent ) >= max( 1, (int) ( $state['limit'] ?? 1 ) ) ) {
		return $deny( 'frequency_limit', $label, $granted );
	}

	return array( 'allowed' => true, 'reason' => 'allowed', 'purpose' => $purpose, 'source' => $label, 'proof_at' => $granted );
}

/**
 * Clave seudónima de una persona: la cuenta si existe, si no el correo, como HMAC con la sal del sitio.
 *
 * @param array{user_id?:int,email?:string} $identity Identidad.
 */
function bsc_contact_gate_person( array $identity ): string {
	$user  = (int) ( $identity['user_id'] ?? 0 );
	$email = strtolower( trim( (string) ( $identity['email'] ?? '' ) ) );
	if ( $user < 1 && '' === $email ) {
		return '';
	}
	return hash_hmac( 'sha256', $user > 0 ? 'u:' . $user : 'e:' . $email, wp_salt( 'auth' ) );
}

/** Instante de la puerta; un filtro lo fija en pruebas. */
function bsc_contact_gate_now(): int {
	return (int) apply_filters( 'bsc_contact_gate_now', time() );
}

/** Pausa general. Encendida, niega todo contacto de seguimiento y comercial. */
function bsc_contact_gate_is_paused(): bool {
	return '1' === (string) get_option( 'bsc_contact_gate_paused', '0' );
}

/** Lee la evidencia de la fuente. Un fallo de la fuente se trata como ausencia de evidencia. */
function bsc_contact_gate_facts( array $identity, string $channel, string $purpose, int $origin_at ) {
	if ( ! has_filter( 'bsc_contact_gate_facts' ) ) {
		return null;
	}
	try {
		return apply_filters( 'bsc_contact_gate_facts', null, $identity, $channel, $purpose, $origin_at );
	} catch ( Throwable $error ) {
		return null;
	}
}

/** Envíos confirmados por persona dentro de la ventana, de cualquier automatización y canal. */
function bsc_contact_gate_ledger(): array {
	wp_cache_delete( 'bsc_contact_gate_ledger', 'options' );
	$ledger = get_option( 'bsc_contact_gate_ledger', array() );
	return is_array( $ledger ) ? $ledger : array();
}

/** Estado compartido para una persona. */
function bsc_contact_gate_state( string $person ): array {
	$sources = apply_filters( 'bsc_contact_gate_sources', array() );
	$rows    = bsc_contact_gate_ledger()[ $person ] ?? array();
	return array(
		'paused'  => bsc_contact_gate_is_paused(),
		'sources' => is_array( $sources ) ? array_values( array_filter( $sources, 'is_string' ) ) : array(),
		'recent'  => array_map( static fn( $row ): int => (int) ( $row['at'] ?? 0 ), is_array( $rows ) ? $rows : array() ),
		'limit'   => max( 1, (int) get_option( 'bsc_contact_gate_max_per_window', 1 ) ),
		'window'  => max( 1, (int) get_option( 'bsc_contact_gate_window_days', 7 ) ) * DAY_IN_SECONDS,
		'now'     => bsc_contact_gate_now(),
	);
}

/** Agrega una decisión al registro, sin datos personales en claro. Conserva las 500 más recientes. */
function bsc_contact_gate_log( string $stage, string $person, string $channel, string $automation, array $decision ): void {
	$entry = array(
		'at'         => bsc_contact_gate_now(),
		'stage'      => $stage,
		'person'     => substr( $person, 0, 16 ),
		'channel'    => $channel,
		'purpose'    => (string) $decision['purpose'],
		'automation' => $automation,
		'allowed'    => (bool) $decision['allowed'],
		'reason'     => (string) $decision['reason'],
		'source'     => (string) $decision['source'],
		'proof_at'   => (int) $decision['proof_at'],
	);
	$write = static function () use ( $entry ): bool {
		wp_cache_delete( 'bsc_contact_gate_log', 'options' );
		$log   = get_option( 'bsc_contact_gate_log', array() );
		$log   = is_array( $log ) ? $log : array();
		$log[] = $entry;
		return update_option( 'bsc_contact_gate_log', array_slice( $log, -500 ), false );
	};
	// Bajo bloqueo para que dos decisiones simultáneas no se pisen en el registro.
	class_exists( 'BSC_DB_Lock' ) ? BSC_DB_Lock::run( 'contact-gate-log', $write ) : $write();
}

/**
 * Planificación: decide sin reservar cupo. Su resultado no autoriza a enviar; antes de enviar hay que confirmar.
 *
 * @param array{user_id?:int,email?:string} $identity Identidad; nunca se registra.
 */
function bsc_contact_gate_plan( array $identity, string $channel, string $automation, int $origin_at ): array {
	$person   = bsc_contact_gate_person( $identity );
	$purpose  = bsc_contact_gate_automations()[ $automation ]['purpose'] ?? '';
	$facts    = '' === $person || '' === $purpose || 'operational' === $purpose ? null : bsc_contact_gate_facts( $identity, $channel, $purpose, $origin_at );
	$decision = bsc_contact_gate_evaluate( compact( 'person', 'channel', 'automation', 'origin_at' ), $facts, bsc_contact_gate_state( $person ) );
	bsc_contact_gate_log( 'plan', $person, $channel, $automation, $decision );
	return $decision + array( 'token' => '' );
}

/**
 * Confirmación justo antes de enviar: bajo un bloqueo por persona vuelve a leer la evidencia (una baja entre la
 * planificación y el envío gana) y, si permite, reserva el cupo de frecuencia compartido. De dos automatizaciones en
 * conflicto solo la primera obtiene el cupo. Con `$dry_run` decide y registra, pero no reserva: prueba sin salida.
 *
 * @param array{user_id?:int,email?:string} $identity Identidad; nunca se registra.
 * @return array{allowed:bool,reason:string,purpose:string,source:string,proof_at:int,token:string}
 */
function bsc_contact_gate_confirm( array $identity, string $channel, string $automation, int $origin_at, bool $dry_run = false ): array {
	$person = bsc_contact_gate_person( $identity );
	$stage  = $dry_run ? 'dry_run' : 'send';
	$fail   = static fn( string $reason ): array => array(
		'allowed'  => false,
		'reason'   => $reason,
		'purpose'  => bsc_contact_gate_automations()[ $automation ]['purpose'] ?? '',
		'source'   => '',
		'proof_at' => 0,
		'token'    => '',
	);
	if ( '' === $person || ! class_exists( 'BSC_DB_Lock' ) ) {
		$decision = $fail( '' === $person ? 'invalid' : 'lock_unavailable' );
		bsc_contact_gate_log( $stage, $person, $channel, $automation, $decision );
		return $decision;
	}

	$result = BSC_DB_Lock::run(
		'contact-gate:' . substr( $person, 0, 32 ),
		static function () use ( $identity, $person, $channel, $automation, $origin_at, $dry_run ): array {
			$purpose  = bsc_contact_gate_automations()[ $automation ]['purpose'] ?? '';
			$facts    = '' === $purpose || 'operational' === $purpose ? null : bsc_contact_gate_facts( $identity, $channel, $purpose, $origin_at );
			$state    = bsc_contact_gate_state( $person );
			$decision = bsc_contact_gate_evaluate( compact( 'person', 'channel', 'automation', 'origin_at' ), $facts, $state ) + array( 'token' => '' );
			if ( $decision['allowed'] && 'operational' !== $decision['purpose'] && ! $dry_run ) {
				$ledger = bsc_contact_gate_ledger();
				$keep   = array();
				foreach ( $ledger as $key => $rows ) {
					$rows = array_values( array_filter( is_array( $rows ) ? $rows : array(), static fn( $row ): bool => (int) ( $row['at'] ?? 0 ) > $state['now'] - $state['window'] ) );
					if ( $rows ) {
						$keep[ $key ] = $rows;
					}
				}
				$decision['token'] = bin2hex( random_bytes( 8 ) );
				$keep[ $person ][] = array( 'at' => $state['now'], 'automation' => $automation, 'channel' => $channel, 'token' => $decision['token'] );
				update_option( 'bsc_contact_gate_ledger', $keep, false );
			}
			return $decision;
		}
	);
	$decision = is_array( $result ) ? $result : $fail( 'busy' );
	bsc_contact_gate_log( $stage, $person, $channel, $automation, $decision );
	return $decision;
}

/** Devuelve el cupo si el envío falló de forma inequívoca antes de salir. Un resultado dudoso conserva el cupo. */
function bsc_contact_gate_release( array $identity, string $token ): bool {
	$person = bsc_contact_gate_person( $identity );
	if ( '' === $person || '' === $token || ! class_exists( 'BSC_DB_Lock' ) ) {
		return false;
	}
	$result = BSC_DB_Lock::run(
		'contact-gate:' . substr( $person, 0, 32 ),
		static function () use ( $person, $token ): bool {
			$ledger = bsc_contact_gate_ledger();
			$rows   = is_array( $ledger[ $person ] ?? null ) ? $ledger[ $person ] : array();
			$left   = array_values( array_filter( $rows, static fn( $row ): bool => ! hash_equals( (string) ( $row['token'] ?? '' ), $token ) ) );
			if ( count( $left ) === count( $rows ) ) {
				return false;
			}
			if ( $left ) {
				$ledger[ $person ] = $left;
			} else {
				unset( $ledger[ $person ] );
			}
			update_option( 'bsc_contact_gate_ledger', $ledger, false );
			return true;
		}
	);
	return true === $result;
}
