<?php
/** Historias locales por canal. El único almacén es el diario aislado de Run. */
declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use Closure;
use InvalidArgumentException;

final class PracticeSession {
	private const CHANNELS = array( 'web', 'whatsapp', 'instagram' );
	private const ROLES    = array( 'customer', 'agent', 'supervisor' );

	/** Cada evento guarda solo sus mensajes nuevos. Nunca se duplica el historial completo. */
	public static function states( array $events ): array {
		$states = array();
		foreach ( $events as $event ) {
			if ( 'practice' !== $event['kind'] || ! isset( $event['result']['story'] ) ) {
				continue;
			}
			$story = $event['result']['story'];
			$key   = $story['channel'];
			if ( empty( $event['result']['reset'] ) ) {
				$story['messages'] = array_merge( $states[ $key ]['messages'] ?? array(), $story['messages'] );
			}
			$states[ $key ] = $story;
		}
		return $states;
	}

	/** Retira el estado privado de la lectura general del diario. */
	public static function public_event( array $event ): array {
		if ( 'practice' === $event['kind'] ) {
			$event['result'] = array( 'channel' => $event['result']['story']['channel'] ?? '' );
		}
		return $event;
	}

	private static function inputs( array $params ): array {
		$channel = $params['channel'] ?? '';
		$role    = $params['role'] ?? '';
		if ( ! in_array( $channel, self::CHANNELS, true ) || ! in_array( $role, self::ROLES, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return array( $channel, $role );
	}

	public static function read( Run $run, array $params ): array {
		list( $channel, $role ) = self::inputs( $params );
		$events = $run->events();
		$states = self::states( $events );
		$state  = $states[ $channel ] ?? Practice::initial( $channel );
		$info   = $run->describe();
		// La versión corresponde al último evento visto, incluso si otra pestaña acaba de escribir.
		$info['version'] = $events ? (int) end( $events )['version'] : 0;
		$result = self::project( $state, $role );
		if ( 'supervisor' === $role ) {
			$result['timeline'] = self::timeline( $events, $channel );
		} elseif ( 'agent' === $role ) {
			$result['activity'] = array_map(
				static fn( string $key ): array => array( 'channel' => $key, 'count' => count( $states[ $key ]['messages'] ?? array() ) ),
				self::CHANNELS
			);
		}
		return array( 'run' => $info, 'result' => $result );
	}

	/** Solo datos sintéticos de la historia actual. El reloj virtual es común a los tres canales. */
	private static function timeline( array $events, string $channel ): array {
		$rows = array();
		foreach ( $events as $event ) {
			$advance = 'advance' === $event['kind'];
			$story   = $event['result']['story'] ?? null;
			if ( ! $advance ) {
				if ( 'practice' !== $event['kind'] || ( $story['channel'] ?? null ) !== $channel ) {
					continue;
				}
				if ( ! empty( $event['result']['reset'] ) ) {
					$rows = array();
					continue;
				}
			}
			$rows[] = array(
				'step'    => count( $rows ) + 1,
				'role'    => $advance ? 'system' : $event['role'],
				'action'  => $advance ? 'advance' : ( $event['result']['action'] ?? 'practice' ),
				'seconds' => $advance ? (int) ( $event['result']['seconds'] ?? 0 ) : 0,
				'stage'   => $story['stage'] ?? '',
				'ledger'  => (int) ( $story['ledger'] ?? 0 ),
			);
		}
		return $rows;
	}

	private static function project( array $state, string $role ): array {
		$view = Practice::view( $state, $role );
		$view['next_role'] = match ( true ) {
			'bot' !== $state['owner'] => 'agent',
			'consult_payment' === ( $state['desk'] ?? '' ) => 'supervisor',
			'consult_form' === ( $state['desk'] ?? '' ) => 'customer',
			! empty( $state['account'] ) && in_array( $state['stage'], array( 'payment_pending', 'paid' ), true ) => 'supervisor',
			! empty( $state['account'] ) && 'shipped' === $state['stage'] => 'customer',
			'shipped' === $state['stage'], 'delivered' === $state['stage'] => 'supervisor',
			default => 'customer',
		};
		return $view;
	}

	/** Frases ficticias cortas. No se permiten archivos, enlaces, correos, teléfonos ni identificadores largos. */
	private static function phrase( array $body, bool $store ): string {
		$text = trim( (string) ( $body['text'] ?? '' ) );
		if ( 'message' !== $body['action'] ) {
			if ( isset( $body['text'] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			return '';
		}
		// Nombres comerciales como «Soothing & Moisture» y «DR.ALTHEA».
		$check = $store ? preg_replace( '/\bdr\.(?=althea\b|jart\b)/i', 'Dr ', str_replace( array( '&', '%' ), ' ', $text ) ) : $text;
		if ( 'customer' !== $body['role'] || '' === $text || mb_strlen( $text ) > 180
			|| ! preg_match( '/^[\pL\pM0-9 ,.!¡?¿$()+\'"-]+$/uD', $check )
			|| preg_match( '/\pL\.\pL|(?:\d[ .()-]*){7}/u', $check ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $text;
	}

	public static function command( Run $run, array $body, Closure $exchange, ?Closure $advisor = null, ?Closure $catalog = null, ?Closure $store = null ): array {
		list( $channel, $role ) = self::inputs( $body );
		if ( ! isset( $body['action'] ) || array_intersect( array( 'thread', 'campaign', 'paused', 'version' ), array_keys( $body ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$text   = self::phrase( $body, null !== $store );
		$data   = array( 'channel' => $channel, 'action' => $body['action'], 'phrase' => hash( 'sha256', $text ) );
		if ( isset( $body['quote_cop'] ) ) {
			if ( ! $store || 'agent' !== $role || 'special_reply' !== $body['action']
				|| ! is_int( $body['quote_cop'] ) || $body['quote_cop'] < 1 || $body['quote_cop'] > 9999999 ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$data['quote_cop'] = $body['quote_cop'];
		}
		$events = $run->events();
		$id     = (string) $body['event_id'];
		if ( ! preg_match( '/^[A-Za-z0-9_.:-]{1,80}$/D', $id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$advice = array( 'source' => 'local' );
		if ( null !== $advisor ) {
			$data['advisor'] = true;
		}
		if ( $store ) {
			$data['store_catalog'] = true;
		}
		$seen   = in_array( $id, array_column( $events, 'event_id' ), true );
		$state  = self::states( $events )[ $channel ] ?? Practice::initial( $channel );
		$story  = array();
		if ( ! $seen ) {
			$version = $events ? (int) end( $events )['version'] : 0;
			if ( $version !== (int) $body['expected_version'] ) {
				throw new OperationRejected( 'conflict' );
			}
			// Nunca mezclar las referencias del ejercicio guiado con las de la tienda.
			if ( 'reset' !== $body['action'] && ( $state['messages'] || $state['items'] )
				&& ! empty( $state['store_catalog'] ) !== (bool) $store ) {
				throw new OperationRejected( 'conflict' );
			}
			if ( $store ) {
				$state = Practice::store_actions( $state );
			}
			$action = '' !== $text ? Practice::interpret( $state, $text ) : $body['action'];
			$can_act = in_array( $action, array_column( Practice::view( $state, $role )['actions'], 'id' ), true );
			$fallback = '' !== $text && in_array( $action, array( 'search', 'off_topic', 'clarify', 'greet' ), true );
			// En pausa solo se registra el texto: sin asesor de IA, tienda ni respuesta.
			$held = '' !== $text && 'customer' === $role && in_array( $state['owner'], array( 'waiting', 'agent' ), true );
			if ( ! $can_act && ! $fallback && ! $held ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$offers = $catalog && in_array( $action, array( 'search', 'add_proposed', 'product' ), true ) ? $catalog( $events ) : array();
			$question = '' !== $text && ( in_array( $action, array( 'search', 'off_topic' ), true ) || ( $store && 'product' === $action ) );
			$local = $store && ( \BSC\Chat\Domain\Assistant\StoreReplies::match( $text )
				|| AssistantPolicy::off_topic( $text ) || null !== AssistantPolicy::health_risk( $text )
				|| preg_match( '/\b(?:comprobante|pague|transferi|consigne|pago|guia|direccion|cedula|cuenta)\b/', Practice::normalize( $text ) )
				|| ! in_array( $state['stage'], array( 'browse', 'catalog', 'cart', 'quoted' ), true ) );
			if ( $advisor && $question && ! $local && 'customer' === $role && ! PracticeCatalog::sensitive( $text ) ) {
				// El asesor recibe únicamente filtros públicos, jamás mensajes anteriores ni datos privados.
				$public = array_intersect_key( $state, array_flip( array( 'stage', 'owner', 'price', 'stock', 'total', 'discount' ) ) );
				$public['available'] = array_column( $state['actions'], 'id' );
				$public['store_catalog'] = (bool) $store;
				if ( $store && isset( $state['store_focus'] ) ) {
					$public['store_focus'] = array_intersect_key( $state['store_focus'], array_flip( array( 'family', 'texture', 'skin' ) ) );
				}
				$advice = $advisor( $text, $public, $run->id(), $version );
			}
			try {
				$storeTurn = null;
				if ( $store && ! $held ) {
					$state['store_catalog'] = true;
					$storeTurn = $store( $action, $text, $state, $advice['intent'] ?? '', $advice['plan'] ?? array() );
				}
				$story = Practice::apply( $state, $channel, $action, $id, $exchange, $text, $advice['answer'] ?? null, $offers, $storeTurn, $data['quote_cop'] ?? null );
				// Solo una oferta concreta generada en PHP puede dar contexto al siguiente «sí».
				$offered = $advice['offered'] ?? '';
				if ( ! $store && $question && in_array( $offered, array( 'add', 'add_second' ), true )
					&& in_array( $offered, array_column( $state['actions'], 'id' ), true ) ) {
					$story['offered'] = $offered;
				}
			} catch ( InvalidArgumentException ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$story['messages'] = array_slice( $story['messages'], count( $state['messages'] ) );
			// La deduplicación persistente y la concurrencia pertenecen a Run.
			$story['events'] = array();
			$story['texts']  = array();
		}
		$event = $run->submit(
			$id, (int) $body['expected_version'], $role, 'practice', $data,
			static fn(): array => array( 'story' => $story, 'action' => $body['action'], 'reset' => 'reset' === $body['action'] )
		);
		$reply = array( 'event' => self::public_event( $event ) ) + self::read( $run, $body );
		if ( null !== $advisor ) {
			$reply['advice'] = $seen ? array( 'source' => 'replayed' ) : array_intersect_key( $advice, array_flip( array( 'source', 'remaining' ) ) );
		}
		return $reply;
	}
}
