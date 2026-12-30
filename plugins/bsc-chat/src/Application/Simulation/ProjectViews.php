<?php
/**
 * Proyección de la tienda ficticia a las vistas de producción y comandos de la demostración (SIM09).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\ScriptDefaults;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\Playbook;
use BSC\Chat\Domain\Knowledge\Entry;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Lecturas de Inicio (`control`) y Conversaciones (`threads`, `agents`, `products`).
 *
 * Reglas comunes:
 * - Los identificadores de hilo, clienta, bolsa y pedido-bolsa son los opacos de `ctx['ids']`; el número de pedido visible es el de
 *   la tienda ficticia (cadena `1001`) porque la vista lo muestra como «#1001» y ninguna ruta lo usa para direccionar.
 * - Los importes de las bolsas y pedidos van en centavos (`*_cents` = COP × 100), como en producción; el total es el `total_cop`
 *   de `data`.
 * - La superposición `state` de los comandos se aplica sobre `data` al listar y leer.
 */
trait ProjectViewsConversations {
	/** Primer identificador de persona del equipo ficticio (a1 → 9001). Nunca coincide con el de una cuenta real. */
	private const CONV_TEAM_BASE = 9000;
	/** Tope diario ficticio del gasto de IA: 20 USD en microdólares. */
	private const CONV_CAP_MICRO = 20000000;
	/** Microdólares por peso (1 USD = 4 000 COP). */
	private const CONV_MICRO_PER_COP = 250;
	/** Cuando el estado `paused` del arranque de datos no existe en producción. */
	private const CONV_STATE_MAP = array(
		'bot'       => 'bot',
		'waiting'   => 'waiting',
		'human'     => 'human',
		'resolved'  => 'resolved',
		'paused'    => 'human',
		'opted_out' => 'resolved',
	);

	/**
	 * Resumen del Centro de control (`GET control`).
	 *
	 * @param array<string,mixed>  $ctx Contexto de la ejecución.
	 * @param string               $path Ruta de producción sin consulta.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>|null
	 */
	private static function read_home( array $ctx, string $path, array $params ): ?array {
		if ( 'control' !== $path ) {
			return null;
		}
		$now      = self::conv_now( $ctx );
		$paused   = $ctx['state']['paused'] ?? array();
		$channels = array();
		foreach ( array( 'whatsapp', 'instagram', 'web' ) as $channel ) {
			$stopped    = true === ( $paused[ $channel ] ?? false );
			$channels[] = array(
				'channel'           => $channel,
				'state'             => $stopped ? 'paused' : 'active',
				'connected'         => true,
				'inbound'           => true,
				'outbound'          => ! $stopped,
				'paused'            => $stopped,
				'version'           => 1 + ( array_key_exists( $channel, $paused ) ? 1 : 0 ),
				'checked_at'        => $now,
				'queue_lag_seconds' => 0,
				'failed_jobs'       => 0,
			);
		}
		$waiting = 0;
		$human   = 0;
		$oldest  = null;
		$clock   = strtotime( $now );
		foreach ( self::conv_items( $ctx ) as $item ) {
			if ( 'waiting' === $item['state'] ) {
				++$waiting;
				$age    = max( 0, $clock - (int) strtotime( (string) $item['waiting_since'] ) );
				$oldest = null === $oldest ? $age : max( $oldest, $age );
			} elseif ( 'human' === $item['state'] ) {
				++$human;
			}
		}
		$spent = (int) ( $ctx['projection']['assistant']['spend_cop'] ?? 0 ) * self::CONV_MICRO_PER_COP;
		$zone  = new DateTimeZone( (string) ( $ctx['run']['timezone'] ?? 'America/Bogota' ) );
		return array(
			'mode'      => 'simulation',
			'degraded'  => false,
			'channels'  => $channels,
			'attention' => array(
				'waiting'        => $waiting,
				'oldest_seconds' => 0 === $waiting ? null : $oldest,
				'with_agent'     => $human,
			),
			'spend'     => array(
				'spent_micro' => $spent,
				'cap_micro'   => self::CONV_CAP_MICRO,
				'percent'     => intdiv( $spent * 100, self::CONV_CAP_MICRO ),
				'period'      => $ctx['now']->setTimezone( $zone )->format( 'Y-m-d' ),
			),
			'alerts'    => array(),
			'can_pause' => true,
		);
	}

	/**
	 * Lecturas de Conversaciones: lista, hilo, historial, notas, bolsa, pedidos, catálogo y agentes.
	 *
	 * @param array<string,mixed>  $ctx Contexto de la ejecución.
	 * @param string               $path Ruta de producción sin consulta.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>|null Null si la ruta no es de esta área o el objeto no existe.
	 */
	private static function read_conversations( array $ctx, string $path, array $params ): ?array {
		if ( 'threads' === $path ) {
			return self::conv_list( $ctx, $params );
		}
		if ( 'agents' === $path ) {
			return self::conv_agents( $ctx, $params );
		}
		if ( 'products' === $path ) {
			return self::conv_products( $ctx, $params );
		}
		if ( 1 !== preg_match( '#^threads/([A-Za-z0-9_-]{1,64})(?:/(messages|notes|cart|orders))?$#D', $path, $found ) ) {
			return null;
		}
		$local = array_search( $found[1], $ctx['ids']['thread'] ?? array(), true );
		if ( false === $local ) {
			return null;
		}
		$local = (string) $local;
		$kind  = $found[2] ?? '';
		return match ( $kind ) {
			''         => self::conv_find( $ctx, $local ),
			'messages' => self::conv_messages( $ctx, $local, $params, false ),
			'notes'    => self::conv_messages( $ctx, $local, $params, true ),
			'cart'     => self::conv_cart( $ctx, $local ),
			default    => self::conv_orders( $ctx, $local, $params ),
		};
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Lista y hilo.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Página de la bandeja con los filtros del controlador real (canal, estado, nombre, solo propios) y cursor por posición.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function conv_list( array $ctx, array $params ): array {
		$limit   = min( 50, max( 1, (int) ( $params['limit'] ?? 25 ) ) );
		$channel = $params['channel'] ?? '';
		$state   = $params['state'] ?? '';
		$query   = trim( (string) ( $params['query'] ?? '' ) );
		$mine    = in_array( $params['mine'] ?? '', array( '1', 'true' ), true );
		$offset  = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$rows    = array();
		foreach ( self::conv_items( $ctx ) as $item ) {
			if ( ( '' !== $channel && $item['channel'] !== $channel )
				|| ( '' !== $state && $item['state'] !== $state )
				|| ( '' !== $query && false === mb_stripos( (string) $item['display_name'], mb_substr( $query, 0, 128 ) ) )
				|| ( $mine && ( $item['owner_id'] ?? null ) !== (int) $ctx['actor'] ) ) {
				continue;
			}
			$rows[] = $item;
		}
		$page = array( 'items' => array_slice( $rows, $offset, $limit ) );
		if ( count( $rows ) > $offset + $limit ) {
			$page['next_cursor'] = (string) ( $offset + $limit );
		}
		return $page;
	}

	/**
	 * Un hilo (`GET threads/{id}`).
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $local Clave local del hilo.
	 * @return array<string,mixed>|null
	 */
	private static function conv_find( array $ctx, string $local ): ?array {
		foreach ( self::conv_items( $ctx ) as $item ) {
			if ( $item['id'] === $ctx['ids']['thread'][ $local ] ) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Todos los hilos proyectados y ordenados como `InboxQueries::list`: en espera primero por antigüedad de la espera, el resto por
	 * última actividad descendente y, a igualdad, por identificador.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return list<array<string,mixed>>
	 */
	private static function conv_items( array $ctx ): array {
		$names = array_column( $ctx['data']['customers'], 'name', 'id' );
		$items = array();
		foreach ( $ctx['data']['threads'] as $thread ) {
			$over  = $ctx['state']['threads'][ $thread['id'] ] ?? array();
			$state = self::conv_state( $thread, $over );
			$bump  = (int) ( $over['n'] ?? count( $over ) );
			foreach ( $ctx['state']['payments'] ?? array() as $payment ) {
				$bump += ( $payment['thread'] ?? '' ) === $thread['id'] ? 1 : 0;
			}
			$item = array(
				'id'           => $ctx['ids']['thread'][ $thread['id'] ],
				'channel'      => $thread['channel'],
				'state'        => $state,
				'version'      => (int) $thread['version'] + $bump,
				'display_name' => $names[ $thread['customer'] ] ?? '',
				'last_at'      => $thread['last_at'],
				'unread'       => true === ( $over['read'] ?? false ) ? 0 : (int) $thread['unread'],
				'verified'     => true,
			);
			if ( isset( $ctx['practice_threads'][ $thread['id'] ] ) ) {
				$practice = $ctx['practice_threads'][ $thread['id'] ];
				$item['practice'] = array( 'order' => $practice['order'], 'summary' => $practice['summary'] );
				if ( isset( $practice['desk'] ) ) {
					$item['reason'] = 'bsc_' . $practice['desk'];
				}
			}
			$owner = array_key_exists( 'owner', $over ) ? $over['owner'] : $thread['owner'];
			$oid   = self::conv_owner_id( $ctx, $owner );
			if ( null !== $oid ) {
				$item['owner_id'] = $oid;
				$item['owner']    = array( 'id' => $oid, 'name' => self::conv_owner_name( $ctx, $owner ) );
			}
			if ( 'waiting' === $state ) {
				$item['waiting_since'] = $thread['waiting_since'] ?? $thread['last_at'];
				$item['reason']        = (string) $thread['reason'];
			}
			$preview = self::conv_preview( $thread );
			if ( '' !== $preview ) {
				$item['preview'] = $preview;
			}
			$window         = self::conv_window( $ctx, $thread );
			$item['window'] = $window;
			if ( null !== $window['until'] ) {
				$item['window_until'] = $window['until'];
			}
			$items[] = $item;
		}
		usort(
			$items,
			static function ( array $a, array $b ): int {
				$wa = 'waiting' === $a['state'];
				$wb = 'waiting' === $b['state'];
				if ( $wa !== $wb ) {
					return $wa ? -1 : 1;
				}
				$order = $wa ? strcmp( (string) $a['waiting_since'], (string) $b['waiting_since'] ) : strcmp( (string) $b['last_at'], (string) $a['last_at'] );
				return 0 !== $order ? $order : strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		return $items;
	}

	/**
	 * Estado de producción de un hilo (`bot`, `waiting`, `human`, `resolved`) con los comandos del ejercicio encima.
	 *
	 * @param array<string,mixed> $thread Hilo de la tienda ficticia.
	 * @param array<string,mixed> $over Superposición del hilo.
	 */
	private static function conv_state( array $thread, array $over ): string {
		$state = self::CONV_STATE_MAP[ $thread['state'] ] ?? 'resolved';
		if ( isset( $over['state'] ) && in_array( $over['state'], array( 'bot', 'waiting', 'human', 'resolved' ), true ) ) {
			$state = $over['state'];
		}
		return true === ( $over['resolved'] ?? false ) ? 'resolved' : $state;
	}

	/**
	 * Identificador numérico de la persona responsable: `me` es quien mira; `a1`… son el equipo ficticio (9001…).
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string|null         $owner Clave del equipo, `me` o nulo.
	 */
	private static function conv_owner_id( array $ctx, ?string $owner ): ?int {
		if ( null === $owner || '' === $owner ) {
			return null;
		}
		if ( 'me' === $owner ) {
			return (int) $ctx['actor'];
		}
		foreach ( array_values( $ctx['data']['team'] ) as $index => $member ) {
			if ( $member['id'] === $owner ) {
				return self::CONV_TEAM_BASE + $index + 1;
			}
		}
		return null;
	}

	/**
	 * Nombre visible de la responsable.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string|null         $owner Clave del equipo, `me` o nulo.
	 */
	private static function conv_owner_name( array $ctx, ?string $owner ): string {
		if ( 'me' === $owner ) {
			return 'Tú (demostración)';
		}
		foreach ( $ctx['data']['team'] as $member ) {
			if ( $member['id'] === $owner ) {
				return (string) $member['name'];
			}
		}
		return '';
	}

	/**
	 * Vista previa: el último mensaje que no es interno (ni nota ni aviso), cortado a 200 caracteres.
	 *
	 * @param array<string,mixed> $thread Hilo de la tienda ficticia.
	 */
	private static function conv_preview( array $thread ): string {
		for ( $i = count( $thread['messages'] ) - 1; $i >= 0; $i-- ) {
			$message = $thread['messages'][ $i ];
			if ( 'internal' !== $message['delivery'] ) {
				return 1 === preg_match( '/^.{1,200}/us', (string) $message['body'], $cut ) ? $cut[0] : '';
			}
		}
		return '';
	}

	/**
	 * Ventana de respuesta como la de `WindowStatus::public_view`: la web no tiene; WhatsApp e Instagram, 24 h desde la última
	 * escritura de la clienta.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $thread Hilo de la tienda ficticia.
	 * @return array{state:string,until:?string,can_send:string,reason:string}
	 */
	private static function conv_window( array $ctx, array $thread ): array {
		if ( 'web' === $thread['channel'] ) {
			return array( 'state' => 'open', 'until' => null, 'can_send' => 'text', 'reason' => '' );
		}
		$last = null;
		foreach ( $thread['messages'] as $message ) {
			if ( 'customer' === $message['author'] ) {
				$last = $message['at'];
			}
		}
		if ( null === $last ) {
			return array( 'state' => 'closed', 'until' => null, 'can_send' => 'whatsapp' === $thread['channel'] ? 'template' : 'none', 'reason' => 'no_inbound' );
		}
		$until = strtotime( $last ) + 86400;
		$open  = $until > $ctx['now']->getTimestamp();
		return array(
			'state'    => $open ? 'open' : 'closed',
			'until'    => gmdate( 'Y-m-d\TH:i:s\Z', $until ),
			'can_send' => $open ? 'text' : ( 'whatsapp' === $thread['channel'] ? 'template' : 'none' ),
			'reason'   => $open ? 'within_window' : 'window_closed',
		);
	}

	/**
	 * Hora virtual en UTC.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 */
	private static function conv_now( array $ctx ): string {
		return $ctx['now']->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Historial y notas.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Página de mensajes en orden descendente como `InboxQueries::message_page`: `before` es la secuencia exclusiva y el cursor
	 * siguiente, la última secuencia entregada. El historial excluye notas y avisos internos; las notas, lo contrario.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param string               $local Clave local del hilo.
	 * @param array<string,string> $params Consulta.
	 * @param bool                 $notes Vista privada.
	 * @return array<string,mixed>
	 */
	private static function conv_messages( array $ctx, string $local, array $params, bool $notes ): array {
		$thread = self::conv_raw( $ctx, $local );
		$before = isset( $params['before'] ) && ctype_digit( (string) $params['before'] ) ? (int) $params['before'] : null;
		$limit  = min( 50, max( 1, (int) ( $params['limit'] ?? 25 ) ) );
		$over   = $ctx['state']['threads'][ $local ] ?? array();
		$owner  = array_key_exists( 'owner', $over ) ? $over['owner'] : $thread['owner'];
		$rows   = array();
		$tid    = $ctx['ids']['thread'][ $local ];
		$top    = 0;
		foreach ( $thread['messages'] as $message ) {
			$top = max( $top, (int) $message['seq'] );
			$note = 'note' === $message['kind'];
			if ( $notes ? ! $note : ( $note || 'internal' === $message['delivery'] ) ) {
				continue;
			}
			$rows[] = self::conv_message( $tid, $message, $notes ? $ctx['actor'] : null, self::conv_owner_name( $ctx, $owner ) );
		}
		if ( ! $notes ) {
			$index = 0;
			foreach ( $ctx['state']['payments'] ?? array() as $payment ) {
				if ( ( $payment['thread'] ?? '' ) !== $local ) {
					continue;
				}
				++$index;
				$rows[] = array(
					'id'         => $tid . '.l' . $index,
					'thread_id'  => $tid,
					'sequence'   => $top + $index,
					'author'     => 'agent',
					'kind'       => 'link',
					'body'       => (string) $payment['ref'],
					'delivery'   => 'delivered',
					'at'         => (string) $payment['at'],
					'actor_name' => self::conv_owner_name( $ctx, 'me' ),
				);
			}
		}
		$rows = array_values( array_filter( $rows, static fn( array $row ): bool => null === $before || $row['sequence'] < $before ) );
		usort( $rows, static fn( array $a, array $b ): int => $b['sequence'] <=> $a['sequence'] );
		$page = array( 'items' => array_slice( $rows, 0, $limit ) );
		if ( count( $rows ) > $limit ) {
			$page['next_cursor'] = (string) $rows[ $limit - 1 ]['sequence'];
		}
		return $page;
	}

	/**
	 * Mensaje de producción a partir del de la tienda ficticia. Imágenes y notas de voz llegan sin archivo (`photo`, `unsupported`);
	 * el texto de OCR y la transcripción no salen de la proyección.
	 *
	 * @param string              $tid Identificador opaco del hilo.
	 * @param array<string,mixed> $message Mensaje de la tienda ficticia.
	 * @param int|null            $actor Persona que lee, para firmar las notas.
	 * @param string              $owner Nombre de la responsable.
	 * @return array<string,mixed>
	 */
	private static function conv_message( string $tid, array $message, ?int $actor, string $owner ): array {
		$kind   = match ( $message['kind'] ) {
			'image' => 'photo',
			'audio' => 'unsupported',
			default => (string) $message['kind'],
		};
		$author = match ( $message['author'] ) {
			'campaign' => 'bot',
			default    => (string) $message['author'],
		};
		$row    = array(
			'id'        => $tid . '.m' . $message['seq'],
			'thread_id' => $tid,
			'sequence'  => (int) $message['seq'],
			'author'    => $author,
			'kind'      => $kind,
			'body'      => (string) $message['body'],
			'delivery'  => (string) $message['delivery'],
			'at'        => (string) $message['at'],
		);
		if ( 'agent' === $author && '' !== $owner ) {
			$row['actor_name'] = $owner;
		}
		return $row;
	}

	/**
	 * Hilo de la tienda ficticia por su clave local.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $local Clave local.
	 * @return array<string,mixed>
	 */
	private static function conv_raw( array $ctx, string $local ): array {
		foreach ( $ctx['data']['threads'] as $thread ) {
			if ( $thread['id'] === $local ) {
				return $thread;
			}
		}
		return array( 'messages' => array(), 'owner' => null, 'order' => null, 'customer' => '' );
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Bolsa, pedidos y catálogo.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Bolsa del hilo (`GET threads/{id}/cart`). Con pedido, sus líneas y su subtotal; sin él, la bolsa abandonada de la clienta; sin
	 * ninguna, la bolsa vacía de producción (versión 0).
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $local Clave local del hilo.
	 * @return array<string,mixed>
	 */
	private static function conv_cart( array $ctx, string $local ): array {
		if ( isset( $ctx['practice_threads'][ $local ] ) ) {
			return self::practice_cart( $ctx, $local );
		}
		$thread = self::conv_raw( $ctx, $local );
		$tid    = $ctx['ids']['thread'][ $local ];
		$lines  = array();
		$id     = '00000000-0000-0000-0000-000000000000';
		$source = array();
		if ( null !== $thread['order'] ) {
			foreach ( $ctx['data']['orders'] as $order ) {
				if ( $order['number'] === $thread['order'] ) {
					$source = $order['lines'];
					$id     = $ctx['ids']['order'][ (string) $order['number'] ];
				}
			}
		} else {
			foreach ( $ctx['data']['carts'] as $cart ) {
				if ( $cart['customer'] === $thread['customer'] && 'abandoned' === $cart['status'] ) {
					$source = array( $cart['line'] );
					$id     = $ctx['ids']['cart'][ $cart['id'] ];
				}
			}
		}
		$index = self::conv_skus( $ctx );
		$sum   = 0;
		foreach ( $source as $line ) {
			if ( ! isset( $index[ $line['sku'] ] ) ) {
				continue;
			}
			$product = self::conv_offer( $index[ $line['sku'] ][0], $index[ $line['sku'] ][1], $index[ $line['sku'] ][2], (int) $line['unit_cop'] );
			$total   = (int) $line['unit_cop'] * (int) $line['qty'] * 100;
			$sum    += $total;
			$lines[] = array( 'product' => $product, 'quantity' => (int) $line['qty'], 'total_cents' => $total );
		}
		return array(
			'id'             => $id,
			'thread_id'      => $tid,
			'version'        => array() === $lines ? 0 : 1,
			'status'         => array() === $lines ? 'draft' : 'quoted',
			'lines'          => $lines,
			'subtotal_cents' => $sum,
			'currency'       => 'COP',
			'delivery_cost'  => 'checkout',
		);
	}

	/** Bolsa de solo lectura de la historia, con ofertas sintéticas sin URL. */
	private static function practice_cart( array $ctx, string $local ): array {
		$story = $ctx['practice_threads'][ $local ];
		$lines = array();
		$sum   = 0;
		foreach ( $story['items'] as $index => $item ) {
			// Los identificadores de práctica son locales, incluso al cotizar una referencia pública.
			$number = match ( $item['sku'] ) {
				'protector' => 910001, 'espuma' => 910002, default => 910003 + $index,
			};
			$price  = (int) $item['price'] * 100;
			$qty    = (int) $item['quantity'];
			$lines[] = array(
				'product' => array(
					'product_id' => $number, 'variation_id' => $number, 'label' => $item['name'],
					'unit_cents' => $price, 'available' => true, 'url' => '',
					'variant_key' => 'practica', 'sku' => $item['sku'],
				),
				'quantity' => $qty, 'total_cents' => $price * $qty,
			);
			$sum += $price * $qty;
		}
		return array(
			'id' => 'sim-cart-' . $ctx['ids']['thread'][ $local ], 'thread_id' => $ctx['ids']['thread'][ $local ],
			'version' => array() === $lines ? 0 : max( 1, count( $story['messages'] ) ),
			'status' => array() === $lines ? 'draft' : 'quoted', 'lines' => $lines,
			'subtotal_cents' => $sum, 'currency' => 'COP', 'delivery_cost' => 'checkout',
		);
	}

	/**
	 * Pedidos del hilo (`GET threads/{id}/orders`), más los pagos de prueba preparados en este ejercicio.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param string               $local Clave local del hilo.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function conv_orders( array $ctx, string $local, array $params ): array {
		if ( isset( $ctx['practice_threads'][ $local ] ) ) {
			$story = $ctx['practice_threads'][ $local ];
			$rows  = array();
			if ( '' !== (string) $story['order'] && 'approved' === $story['payment'] ) {
				$rows[] = array(
					'number' => $story['order'], 'state' => match ( $story['stage'] ) {
						'delivered' => 'completed', 'shipped' => 'processing', default => 'processing',
					},
					'payment' => 'paid', 'total_cents' => (int) $story['total'] * 100,
					'shipping' => match ( $story['stage'] ) {
						'delivered' => 'Entrega de prueba confirmada', 'shipped' => 'Envío de prueba en camino', default => 'Pendiente de envío de prueba',
					},
				);
			}
			return array( 'items' => $rows );
		}
		$thread = self::conv_raw( $ctx, $local );
		$limit  = min( 50, max( 1, (int) ( $params['limit'] ?? 20 ) ) );
		$offset = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$rows   = array();
		$seen   = array();
		foreach ( $ctx['data']['orders'] as $order ) {
			if ( $order['number'] !== $thread['order'] ) {
				continue;
			}
			$seen[ (string) $order['number'] ] = true;
			$paid                              = 'approved' === $order['payment']['status'];
			$payment                           = 'refunded' === $order['status'] ? 'refunded' : ( $paid ? 'paid' : ( 'declined' === $order['payment']['status'] ? 'failed' : 'pending' ) );
			$row                               = array(
				'number'      => (string) $order['number'],
				'state'       => match ( $order['status'] ) {
					'pending_payment' => 'pending',
					'shipped'         => 'processing',
					default           => (string) $order['status'],
				},
				'payment'     => $payment,
				'total_cents' => (int) $order['total_cop'] * 100,
				'shipping'    => null === $order['delivery'] ? 'Sin despacho' : $order['delivery']['carrier'] . ' · ' . $order['delivery']['status'],
			);
			if ( $paid && isset( $order['payment']['approved_at'] ) ) {
				$row['verified_at'] = $order['payment']['approved_at'];
			}
			$rows[] = $row;
		}
		foreach ( $ctx['state']['payments'] ?? array() as $payment ) {
			if ( ( $payment['thread'] ?? '' ) !== $local || isset( $seen[ (string) ( $payment['order'] ?? '' ) ] ) ) {
				continue;
			}
			$rows[] = array(
				'number'      => (string) $payment['ref'],
				'state'       => 'pending',
				'payment'     => 'pending',
				'total_cents' => (int) $payment['amount_cop'] * 100,
				'shipping'    => 'Por calcular',
			);
		}
		$page = array( 'items' => array_slice( $rows, $offset, $limit ) );
		if ( count( $rows ) > $offset + $limit ) {
			$page['next_cursor'] = (string) ( $offset + $limit );
		}
		return $page;
	}

	/**
	 * Catálogo (`GET products?query=`): una oferta por variante, con las mismas claves que `SalesQueries::product_data`.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function conv_products( array $ctx, array $params ): array {
		$terms  = preg_split( '/\s+/u', mb_strtolower( trim( (string) ( $params['query'] ?? '' ) ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		$limit  = min( 50, max( 1, (int) ( $params['limit'] ?? 20 ) ) );
		$offset = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$rows   = array();
		foreach ( $ctx['data']['products'] as $product ) {
			foreach ( array_values( $product['variants'] ) as $position => $variant ) {
				$hay = mb_strtolower( $product['name'] . ' ' . $product['brand'] . ' ' . $variant['sku'] . ' ' . $variant['size'] );
				$hit = true;
				foreach ( $terms as $term ) {
					$hit = $hit && str_contains( $hay, $term );
				}
				if ( $hit ) {
					$rows[] = self::conv_offer( $product, $variant, $position, (int) $variant['price_cop'] );
				}
			}
		}
		$page = array( 'items' => array_slice( $rows, $offset, $limit ) );
		if ( count( $rows ) > $offset + $limit && $offset + $limit <= 1000 ) {
			$page['next_cursor'] = (string) ( $offset + $limit );
		}
		return $page;
	}

	/**
	 * Oferta de una variante. `unit_cop` permite respetar el precio al que se vendió un pedido.
	 *
	 * @param array<string,mixed> $product Producto de la tienda ficticia.
	 * @param array<string,mixed> $variant Variante.
	 * @param int                 $position Posición de la variante en el producto.
	 * @param int                 $unit_cop Precio unitario en COP.
	 * @return array<string,mixed>
	 */
	private static function conv_offer( array $product, array $variant, int $position, int $unit_cop ): array {
		$number = (int) ltrim( substr( (string) $product['id'], 1 ), '0' );
		return array(
			'product_id'   => $number,
			'label'        => (string) $product['name'],
			'unit_cents'   => $unit_cop * 100,
			'available'    => 'agotado' !== $variant['status'] && (int) $variant['stock_now'] > 0,
			'url'          => '',
			'variation_id' => $number * 100 + $position + 1,
			'variant_key'  => (string) $variant['size'],
			'sku'          => (string) $variant['sku'],
		);
	}

	/**
	 * Índice sku → [producto, variante, posición].
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>,2:int}>
	 */
	private static function conv_skus( array $ctx ): array {
		$index = array();
		foreach ( $ctx['data']['products'] as $product ) {
			foreach ( array_values( $product['variants'] ) as $position => $variant ) {
				$index[ $variant['sku'] ] = array( $product, $variant, $position );
			}
		}
		return $index;
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Agentes.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Personas a las que se puede asignar un hilo (`GET agents`): quien mira y el equipo ficticio.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function conv_agents( array $ctx, array $params ): array {
		$items = array( array( 'user_id' => (int) $ctx['actor'], 'display_name' => self::conv_owner_name( $ctx, 'me' ) ) );
		foreach ( array_values( $ctx['data']['team'] ) as $index => $member ) {
			$items[] = array( 'user_id' => self::CONV_TEAM_BASE + $index + 1, 'display_name' => (string) $member['name'] );
		}
		usort( $items, static fn( array $a, array $b ): int => $a['user_id'] <=> $b['user_id'] );
		$limit  = min( 50, max( 1, (int) ( $params['limit'] ?? 25 ) ) );
		$offset = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$page   = array( 'items' => array_slice( $items, $offset, $limit ) );
		if ( count( $items ) > $offset + $limit ) {
			$page['next_cursor'] = (string) ( $offset + $limit );
		}
		return $page;
	}
}

/**
 * Campañas: lista, detalle con audiencia por estado y resultados frente al control.
 *
 * Las campañas del mundo ficticio ya salieron (estado `completed`). Para poder programar y cancelar dentro de la demostración se
 * añaden dos campañas `ready` propias de la demo (`x01`, `x02`), con audiencia armada. El estado `scheduled` o `cancelled` de
 * `state.campaigns[clave]` solo se aplica a campañas que aún no salieron: una campaña terminada no se reabre.
 */
trait ProjectViewsCampaigns {
	/** Versión de una campaña lista para programar. Programar sube una; cancelar queda en la siguiente. */
	private const CAMP_READY_VERSION = 3;
	/** Estados que se pueden cancelar (igual que la pantalla). */
	private const CAMP_CANCELABLE = array( 'draft', 'ready', 'scheduled' );
	/** Estados válidos del filtro. */
	private const CAMP_STATES = array( 'draft', 'ready', 'scheduled', 'completed', 'cancelled' );

	/**
	 * Rutas de campañas.
	 *
	 * @param array<string,mixed> $ctx Contexto de proyección.
	 * @param string              $path Ruta sin consulta (`campaigns`, `campaigns/<id>`, `campaigns/<id>/results`).
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>|null
	 * @throws OperationRejected `invalid_request` si el filtro o el máximo no son válidos.
	 */
	private static function read_campaigns( array $ctx, string $path, array $params ): ?array {
		if ( 'campaigns' === $path ) {
			$state = $params['status'] ?? null;
			$limit = isset( $params['limit'] ) && '' !== $params['limit'] ? $params['limit'] : '25';
			if ( ( null !== $state && '' !== $state && ! in_array( $state, self::CAMP_STATES, true ) ) || 1 !== preg_match( '/^[0-9]{1,3}$/D', $limit ) || (int) $limit < 1 || (int) $limit > 100 ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$items = array();
			foreach ( self::camp_all( $ctx ) as $campaign ) {
				if ( null === $state || '' === $state || $campaign['state'] === $state ) {
					$items[] = $campaign;
				}
			}
			usort( $items, static fn( array $a, array $b ): int => array( $b['send_at'], $b['id'] ) <=> array( $a['send_at'], $a['id'] ) );
			return array( 'items' => array_map( static fn( array $campaign ): array => self::camp_public( $campaign ), array_slice( $items, 0, (int) $limit ) ) );
		}
		if ( 1 !== preg_match( '#^campaigns/([A-Za-z0-9-]{8,64})(/results)?$#D', $path, $found ) ) {
			return null;
		}
		$local = self::camp_local( $ctx, $found[1] );
		if ( null === $local ) {
			return null;
		}
		$campaign = self::camp_all( $ctx )[ $local ];
		if ( isset( $found[2] ) ) {
			return self::camp_results( $ctx, $campaign );
		}
		return self::camp_public( $campaign ) + array( 'members' => $campaign['members'] );
	}

	/**
	 * Clave local de una campaña a partir de su identificador opaco.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $opaque Identificador opaco (`sim-…`).
	 * @return string|null Clave (`k01`, `x01`…) o null si no es de esta ejecución.
	 */
	private static function camp_local( array $ctx, string $opaque ): ?string {
		foreach ( array_keys( self::camp_all( $ctx ) ) as $local ) {
			if ( self::camp_id( $ctx, (string) $local ) === $opaque ) {
				return (string) $local;
			}
		}
		return null;
	}

	/**
	 * Estado y versión vigentes de una campaña, para que el comando compare la versión observada.
	 *
	 * @param array<string,mixed> $ctx Contexto (con los comandos ya aplicados al `state`).
	 * @param string              $local Clave local.
	 * @return array{state:string,version:int,audience_size:int}|null
	 */
	private static function camp_status( array $ctx, string $local ): ?array {
		$all = self::camp_all( $ctx );
		return isset( $all[ $local ] ) ? array(
			'state'         => $all[ $local ]['state'],
			'version'       => $all[ $local ]['version'],
			'audience_size' => $all[ $local ]['audience_size'],
		) : null;
	}

	/**
	 * Si un comando es válido sobre el estado ANTERIOR a aplicarlo.
	 *
	 * @param string $state Estado vigente.
	 * @param string $command `schedule` o `cancel`.
	 * @return string `ok`, `idempotent` (ya está en el estado final) o `conflict`.
	 */
	private static function camp_allows( string $state, string $command ): string {
		if ( 'schedule' === $command ) {
			return match ( $state ) {
				'ready'     => 'ok',
				'scheduled' => 'idempotent',
				default     => 'conflict',
			};
		}
		return match ( true ) {
			'cancelled' === $state                              => 'idempotent',
			in_array( $state, self::CAMP_CANCELABLE, true ) => 'ok',
			default                                             => 'conflict',
		};
	}

	/**
	 * Cuerpo de producción que devuelve `POST campaigns/{id}/schedule` o `/cancel`, con el comando ya aplicado al estado.
	 *
	 * @param array<string,mixed> $ctx Contexto con el comando aplicado.
	 * @param string              $local Clave local.
	 * @param string              $command `schedule` o `cancel`.
	 * @param bool                $repeated Si el estado final ya existía (programar de nuevo da `exists`).
	 * @return array<string,mixed>|null
	 */
	private static function camp_result( array $ctx, string $local, string $command, bool $repeated = false ): ?array {
		$all = self::camp_all( $ctx );
		if ( ! isset( $all[ $local ] ) ) {
			return null;
		}
		$campaign = $all[ $local ];
		$public   = self::camp_public( $campaign );
		if ( 'schedule' === $command ) {
			return array(
				'status'    => $repeated ? 'exists' : 'scheduled',
				'scheduled' => (int) ( $campaign['members']['scheduled'] ?? 0 ),
				'skipped'   => (object) array(),
				'due_at'    => $campaign['send_at'],
				'campaign'  => $public,
			);
		}
		return array(
			'status'         => 'cancelled',
			'cancelled_jobs' => $repeated ? 0 : (int) ( $campaign['members']['cancelled'] ?? 0 ),
			'campaign'       => $public,
		);
	}

	/**
	 * Todas las campañas con su estado, versión y personas por estado, por clave local.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,array<string,mixed>>
	 */
	private static function camp_all( array $ctx ): array {
		$rows = array();
		$over = $ctx['state']['campaigns'] ?? array();
		foreach ( $ctx['data']['campaigns'] as $campaign ) {
			$local      = (string) $campaign['id'];
			$sent_at    = self::camp_iso( strtotime( $campaign['sent_at'] ) );
			$delivered  = 0;
			$failed     = 0;
			foreach ( $campaign['recipients'] as $recipient ) {
				'delivered' === $recipient['status'] ? ++$delivered : ++$failed;
			}
			$members = array();
			if ( $delivered > 0 ) {
				$members['sent'] = $delivered;
			}
			if ( $failed > 0 ) {
				$members['blocked'] = $failed;
			}
			ksort( $members );
			$rows[ $local ] = array(
				'local'         => $local,
				'id'            => self::camp_id( $ctx, $local ),
				'name'          => (string) $campaign['name'],
				'segment'       => 'launch' === $campaign['type'] ? array( 'kind' => 'lapsed', 'days' => 90 ) : array( 'kind' => 'asked_not_bought', 'days' => 30 ),
				'body'          => self::camp_body( (string) $campaign['type'] ),
				'state'         => 'completed',
				'version'       => 5,
				'send_at'       => $sent_at,
				'built_at'      => self::camp_iso( strtotime( $campaign['sent_at'] ) - 7200 ),
				'audience_size' => (int) $campaign['audience'],
				'created_at'    => self::camp_iso( strtotime( $campaign['sent_at'] ) - 172800 ),
				'updated_at'    => self::camp_iso( strtotime( $campaign['sent_at'] ) + 3600 ),
				'members'       => $members,
				'sent'          => true,
			);
		}
		foreach ( self::camp_extras( $ctx ) as $local => $extra ) {
			$status = $over[ $local ]['status'] ?? null;
			$state  = 'ready';
			$when   = $extra['updated_at'];
			$version = self::CAMP_READY_VERSION;
			$members = array( 'pending' => $extra['audience_size'] );
			if ( 'scheduled' === $status ) {
				$state   = 'scheduled';
				$version = self::CAMP_READY_VERSION + 1;
				$members = array( 'scheduled' => $extra['audience_size'] );
				$when    = (string) ( $over[ $local ]['at'] ?? $when );
			} elseif ( 'cancelled' === $status ) {
				$state   = 'cancelled';
				$version = self::CAMP_READY_VERSION + 2;
				$members = array( 'cancelled' => $extra['audience_size'] );
				$when    = (string) ( $over[ $local ]['at'] ?? $when );
			}
			$rows[ $local ] = array( 'local' => $local, 'id' => self::camp_id( $ctx, $local ), 'state' => $state, 'version' => $version, 'updated_at' => $when, 'members' => $members, 'sent' => false ) + $extra;
		}
		return $rows;
	}

	/**
	 * Campañas propias de la demostración: listas para programar.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,array<string,mixed>>
	 */
	private static function camp_extras( array $ctx ): array {
		$now      = $ctx['now'];
		$zone     = new DateTimeZone( 'America/Bogota' );
		$consent  = 0;
		foreach ( $ctx['data']['customers'] as $customer ) {
			$consent += true === $customer['consent_marketing'] && null === $customer['opted_out_at'] ? 1 : 0;
		}
		$carts    = count( array_unique( array_column( $ctx['data']['carts'], 'customer' ) ) );
		$send     = static fn( int $days ): string => self::camp_iso( $now->setTimezone( $zone )->modify( '+' . $days . ' days' )->setTime( 10, 0 )->getTimestamp() );
		$built    = self::camp_iso( $now->getTimestamp() - 3600 );
		$created  = self::camp_iso( $now->getTimestamp() - 86400 );
		return array(
			'x01' => array(
				'name'          => 'Cierre de año · clientas que no han vuelto',
				'segment'       => array( 'kind' => 'lapsed', 'days' => 60 ),
				'body'          => self::camp_body( 'launch' ),
				'send_at'       => $send( 2 ),
				'built_at'      => $built,
				'audience_size' => max( 1, $consent ),
				'created_at'    => $created,
				'updated_at'    => $built,
			),
			'x02' => array(
				'name'          => 'Reposición · preguntaron y no compraron',
				'segment'       => array( 'kind' => 'asked_not_bought', 'days' => 30 ),
				'body'          => self::camp_body( 'restock' ),
				'send_at'       => $send( 5 ),
				'built_at'      => $built,
				'audience_size' => max( 1, $carts ),
				'created_at'    => $created,
				'updated_at'    => $built,
			),
		);
	}

	/**
	 * Identificador opaco de una campaña (misma receta que `SeedShop::opaque_ids`).
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $local Clave local.
	 */
	private static function camp_id( array $ctx, string $local ): string {
		return $ctx['ids']['campaign'][ $local ] ?? 'sim-' . substr( hash( 'sha256', $ctx['run']['run_id'] . '|' . $ctx['run']['generation'] . '|campaign|' . $local ), 0, 20 );
	}

	/** Texto de la campaña. Sin direcciones, con la palabra de baja. */
	private static function camp_body( string $type ): string {
		return 'launch' === $type
			? 'Hola, tenemos novedades en Lab Ficticio que pueden gustarte. Responde BAJA si no quieres recibir más mensajes.'
			: 'Hola, ya volvió a haber existencias de lo que preguntaste en Lab Ficticio. Responde BAJA si no quieres recibir más mensajes.';
	}

	/** Instante ISO 8601 UTC. */
	private static function camp_iso( int $timestamp ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * Proyección pública de una campaña (`CampaignsController::public`).
	 *
	 * @param array<string,mixed> $campaign Fila de `camp_all`.
	 * @return array<string,mixed>
	 */
	private static function camp_public( array $campaign ): array {
		return array(
			'id'            => $campaign['id'],
			'name'          => $campaign['name'],
			'channel'       => 'whatsapp',
			'segment'       => $campaign['segment'],
			'body'          => $campaign['body'],
			'state'         => $campaign['state'],
			'version'       => $campaign['version'],
			'send_at'       => $campaign['send_at'],
			'built_at'      => $campaign['built_at'],
			'audience_size' => $campaign['audience_size'],
			'created_at'    => $campaign['created_at'],
			'updated_at'    => $campaign['updated_at'],
		);
	}

	/**
	 * Resultados frente al grupo de control. Importes en centavos de COP (la pantalla divide entre 100).
	 *
	 * Los pedidos, el gasto y el neto salen de `projection.campaigns`, los mismos que alimentan el reporte de campañas. Un control
	 * pequeño (`hidden`) no publica compras, conversión ni diferencias: la pantalla las dibuja «Sin dato». Una campaña que aún no
	 * salió no tiene grupos medidos.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $campaign Fila de `camp_all`.
	 * @return array<string,mixed>
	 */
	private static function camp_results( array $ctx, array $campaign ): array {
		$empty = array( 'size' => null, 'sent' => null, 'buyers' => null, 'orders' => null, 'revenue' => null, 'conversion' => null, 'revenue_per_person' => null );
		$base  = array(
			'campaign'     => $campaign['id'],
			'z'            => null,
			'significant'  => null,
			'reason'       => 'sample_too_small',
			'contaminated' => false,
			'ignored'      => array( 'invalid' => 0, 'outside' => 0, 'window' => 0, 'repeated' => 0 ),
			'cost_minor'   => null,
			'roas_milli'   => null,
		);
		if ( true !== $campaign['sent'] ) {
			return $base + array(
				'groups' => array( 'control' => $empty, 'treatment' => $empty ),
				'lift'   => array( 'conversion_points' => null, 'conversion_relative' => null, 'revenue_per_person' => null ),
			);
		}
		$item = null;
		foreach ( $ctx['projection']['campaigns']['items'] as $row ) {
			if ( $row['id'] === $campaign['local'] ) {
				$item = $row;
			}
		}
		$source = null;
		foreach ( $ctx['data']['campaigns'] as $row ) {
			if ( $row['id'] === $campaign['local'] ) {
				$source = $row;
			}
		}
		if ( null === $item || null === $source ) {
			return $base + array( 'groups' => array( 'control' => $empty, 'treatment' => $empty ), 'lift' => array( 'conversion_points' => null, 'conversion_relative' => null, 'revenue_per_person' => null ) );
		}
		$buyers = array();
		foreach ( $ctx['data']['orders'] as $order ) {
			if ( $order['campaign_id'] === $campaign['local'] ) {
				$buyers[ $order['customer'] ] = true;
			}
		}
		$size      = count( $source['recipients'] );
		$revenue   = $item['gross_cop'] * 100;
		$treatment = array(
			'size'               => $size,
			'sent'               => $item['delivered'],
			'buyers'             => count( $buyers ),
			'orders'             => $item['converted'],
			'revenue'            => $revenue,
			'conversion'         => $size > 0 ? round( count( $buyers ) / $size, 6 ) : null,
			'revenue_per_person' => $size > 0 ? round( $revenue / $size, 2 ) : null,
		);
		$hidden    = 'hidden' === $item['control_converted']['status'];
		$csize     = (int) $item['control'];
		$control   = $hidden || 0 === $csize
			? array( 'size' => $csize, 'sent' => 0, 'buyers' => null, 'orders' => null, 'revenue' => null, 'conversion' => null, 'revenue_per_person' => null )
			: array( 'size' => $csize, 'sent' => 0, 'buyers' => $item['control_converted']['value'], 'orders' => $item['control_converted']['value'], 'revenue' => null, 'conversion' => round( $item['control_converted']['value'] / $csize, 6 ), 'revenue_per_person' => null );
		$lift      = array( 'conversion_points' => null, 'conversion_relative' => null, 'revenue_per_person' => null );
		if ( null !== $control['conversion'] && null !== $treatment['conversion'] ) {
			$lift['conversion_points']   = round( $treatment['conversion'] - $control['conversion'], 6 );
			$lift['conversion_relative'] = $control['conversion'] > 0 ? round( $treatment['conversion'] / $control['conversion'] - 1, 6 ) : null;
		}
		$spend = (int) $item['spend_cop'];
		return array(
			'groups'     => array( 'control' => $control, 'treatment' => $treatment ),
			'lift'       => $lift,
			'cost_minor' => $spend > 0 ? $spend * 100 : null,
			'roas_milli' => $spend > 0 ? intdiv( (int) $item['net_cop'] * 1000, $spend ) : null,
		) + $base;
	}
}

/**
 * Reportes: campañas, día y hora, productos, atención, comentarios, exportación y demanda perdida.
 *
 * Cada reporte se calcula desde `data` con la regla de privacidad de producción (grupos de 1 a 4 casos ocultos; si queda uno solo
 * se oculta también el menor de los demás). Lo que el mundo ficticio no modela se declara «sin dato», nunca cero: comentarios,
 * preguntas y faltantes por producto, demanda perdida y objeciones.
 */
trait ProjectViewsReports {
	/**
	 * Períodos consecutivos de `days` días entre dos fechas (misma regla que la demanda de producción, sin importar servicios reales).
	 *
	 * @param string $from_day Primer día `Y-m-d`.
	 * @param string $until_day Día final, exclusivo.
	 * @param int    $days Tamaño del período.
	 * @return list<array{0:string,1:string}>
	 * @throws InvalidArgumentException Si el rango no es válido o salen más de catorce períodos.
	 */
	private static function rep_windows( string $from_day, string $until_day, int $days ): array {
		$from  = DateTimeImmutable::createFromFormat( '!Y-m-d', $from_day, new DateTimeZone( 'UTC' ) );
		$until = DateTimeImmutable::createFromFormat( '!Y-m-d', $until_day, new DateTimeZone( 'UTC' ) );
		if ( false === $from || false === $until || $from->format( 'Y-m-d' ) !== $from_day || $until->format( 'Y-m-d' ) !== $until_day || $until <= $from || $days < 1 || $days > 92 ) {
			throw new InvalidArgumentException( 'Invalid range.' );
		}
		$out = array();
		for ( $start = $from; $start < $until; $start = $start->modify( '+' . $days . ' days' ) ) {
			$out[] = array( $start->format( 'Y-m-d' ), min( $start->modify( '+' . $days . ' days' ), $until )->format( 'Y-m-d' ) );
			if ( count( $out ) > 13 ) {
				throw new InvalidArgumentException( 'Too many periods.' );
			}
		}
		return $out;
	}

	/** Mínimo de casos para mostrar un grupo. */
	private const REP_MIN_GROUP = 5;
	/** Tipos de reporte. */
	private const REP_KINDS = array( 'campaigns', 'service', 'products', 'hours', 'comments' );
	/** Canales de chat. */
	private const REP_CHANNELS = array( 'whatsapp', 'instagram' );
	/** Propósitos de un episodio. */
	private const REP_PURPOSES = array( 'purchase', 'support', 'comment', 'other' );
	/** Propósito por historia del mundo ficticio. */
	private const REP_PURPOSE_OF = array(
		'purchase_paid'    => 'purchase',
		'purchase_pending' => 'purchase',
		'cart'             => 'purchase',
		'campaign_launch'  => 'purchase',
		'campaign_restock' => 'purchase',
		'voice_shot'       => 'purchase',
		'return_ref'       => 'support',
		'return_generic'   => 'support',
		'delivery'         => 'support',
		'web_reaction'     => 'support',
	);

	/**
	 * Rutas de reportes y demanda.
	 *
	 * @param array<string,mixed>  $ctx Contexto de proyección.
	 * @param string               $path `reports/<tipo>`, `reports/<tipo>/export`, `demand/lost` o `demand/objections`.
	 * @param array<string,string> $params Consulta (`from`, `until`, `channel`, `days`).
	 * @return array<string,mixed>|null
	 * @throws OperationRejected `invalid_request` si el período, el canal o los días no son válidos.
	 */
	private static function read_reports( array $ctx, string $path, array $params ): ?array {
		if ( 1 === preg_match( '#^reports/([a-z]+)(/export)?$#D', $path, $found ) ) {
			if ( ! in_array( $found[1], self::REP_KINDS, true ) ) {
				return null;
			}
			$report = self::rep_build( $ctx, $found[1], $params );
			return isset( $found[2] ) ? self::rep_export( $found[1], $params, $report ) : $report;
		}
		if ( 'demand/lost' === $path || 'demand/objections' === $path ) {
			return self::rep_demand( $ctx, 'demand/lost' === $path, $params );
		}
		return null;
	}

	/**
	 * Construye un reporte.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param string               $kind Tipo.
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la consulta no es válida.
	 */
	private static function rep_build( array $ctx, string $kind, array $params ): array {
		$period   = self::rep_period( $ctx, $params );
		$channel  = $params['channel'] ?? null;
		if ( null !== $channel && '' !== $channel && ( ! in_array( $channel, self::REP_CHANNELS, true ) || 'campaigns' === $kind ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$channels = null === $channel || '' === $channel ? self::REP_CHANNELS : array( $channel );
		$result   = match ( $kind ) {
			'campaigns' => self::rep_campaigns( $ctx, $period ),
			'service'   => self::rep_service( $ctx, $period, $channels ),
			'products'  => self::rep_products( $ctx, $period ),
			'hours'     => self::rep_hours( $ctx, $period, $channels ),
			default     => self::rep_comments( $channels ),
		};
		$now      = $ctx['now']->getTimestamp();
		$newest   = $result['facts'] ? self::rep_micros( $now ) : null;
		return array(
			'kind'      => $kind,
			'period'    => array(
				'from'           => $period['from_day'],
				'until'          => $period['until_day'],
				'timezone'       => 'America/Bogota',
				'days'           => $period['days'],
				'partial'        => $period['partial'],
				'complete_until' => self::rep_micros( $period['complete'] ),
			),
			'channels'  => $channels,
			'policy'    => array(
				'min_group'   => self::REP_MIN_GROUP,
				'suppression' => 'Un grupo con entre 1 y min_group - 1 casos se oculta; si queda uno solo se oculta también el menor de sus hermanos.',
				'percentiles' => 'Rango más cercano sobre las muestras de cada grupo. Nunca se promedian percentiles.',
			),
			'freshness' => array(
				'as_of'          => self::rep_micros( $now ),
				'newest_fact_at' => $newest,
				'lag_seconds'    => null === $newest ? null : 0,
				'stale'          => null === $newest,
			),
			'data'      => $result['data'],
		);
	}

	/**
	 * Valida y resuelve el período de Bogotá. Por omisión, los últimos 28 días.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params Consulta.
	 * @return array{from_day:string,until_day:string,from:int,until:int,days:int,partial:bool,complete:int}
	 * @throws OperationRejected Si falta una fecha, el rango es mayor de 92 días o pasa de mañana.
	 */
	private static function rep_period( array $ctx, array $params ): array {
		$zone  = new DateTimeZone( 'America/Bogota' );
		$today = $ctx['now']->setTimezone( $zone )->setTime( 0, 0 );
		$until = $params['until'] ?? $today->modify( '+1 day' )->format( 'Y-m-d' );
		$from  = $params['from'] ?? $today->modify( '-27 days' )->format( 'Y-m-d' );
		$start = self::rep_day( $from, $zone );
		$end   = self::rep_day( $until, $zone );
		if ( $end <= $start || ( $end->getTimestamp() - $start->getTimestamp() ) > 92 * 86400 || $end->getTimestamp() > $today->getTimestamp() + 86400 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$partial = $end->getTimestamp() > $today->getTimestamp();
		return array(
			'from_day'  => $from,
			'until_day' => $until,
			'from'      => $start->getTimestamp(),
			'until'     => $end->getTimestamp(),
			'days'      => intdiv( $end->getTimestamp() - $start->getTimestamp() + 3600, 86400 ),
			'partial'   => $partial,
			'complete'  => $partial ? $today->getTimestamp() : $end->getTimestamp(),
		);
	}

	/**
	 * Día `Y-m-d` a medianoche de Bogotá.
	 *
	 * @throws OperationRejected Si no es una fecha válida.
	 */
	private static function rep_day( string $day, DateTimeZone $zone ): DateTimeImmutable {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $day, $zone );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $day ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $date;
	}

	/** Instante UTC con microsegundos, como los reportes reales. */
	private static function rep_micros( int $timestamp ): string {
		return gmdate( 'Y-m-d H:i:s', $timestamp ) . '.000000';
	}

	/** ¿Un conteo identifica a pocas personas? */
	private static function rep_small( int $n ): bool {
		return $n > 0 && $n < self::REP_MIN_GROUP;
	}

	/**
	 * Un total con su supresión.
	 *
	 * @return array{n:?int,suppressed:bool}
	 */
	private static function rep_tally( int $n ): array {
		return array( 'n' => self::rep_small( $n ) ? null : $n, 'suppressed' => self::rep_small( $n ) );
	}

	/**
	 * Celdas ocultas: las pequeñas y, si queda una sola, la menor de las demás.
	 *
	 * @param array<int|string,int> $counts Conteo por celda.
	 * @return array<int|string,?string>
	 */
	private static function rep_protect( array $counts ): array {
		$why   = array_fill_keys( array_keys( $counts ), null );
		$small = array();
		foreach ( $counts as $key => $n ) {
			if ( self::rep_small( $n ) ) {
				$why[ $key ] = 'small_group';
				$small[]     = $key;
			}
		}
		if ( 1 === count( $small ) ) {
			$best = null;
			foreach ( $counts as $key => $n ) {
				if ( null === $why[ $key ] && $n > 0 && ( null === $best || $n < $counts[ $best ] ) ) {
					$best = $key;
				}
			}
			if ( null !== $best ) {
				$why[ $best ] = 'complement';
			}
		}
		return $why;
	}

	/**
	 * Celdas con su conteo y las cifras propias; las ocultas no llevan ninguna.
	 *
	 * @param array<int|string,int>                 $counts Conteo por celda.
	 * @param array<int|string,array<string,mixed>> $values Cifras de cada celda visible.
	 * @param array<int,string>                     $blank Claves nulas en celdas ocultas.
	 * @return list<array<string,mixed>>
	 */
	private static function rep_cells( array $counts, array $values = array(), array $blank = array() ): array {
		$why = self::rep_protect( $counts );
		$out = array();
		foreach ( $counts as $key => $n ) {
			$hidden = null !== $why[ $key ];
			$cell   = array( 'key' => (string) $key, 'n' => $hidden ? null : $n, 'suppressed' => $hidden, 'reason' => $why[ $key ] );
			$extra  = $hidden ? array_fill_keys( $blank, null ) + array_diff_key( $values[ $key ] ?? array(), array_flip( $blank ) ) : ( $values[ $key ] ?? array() );
			unset( $extra['n'], $extra['suppressed'] );
			$out[] = $cell + $extra;
		}
		return $out;
	}

	/**
	 * Episodios de chat del período: un hilo de WhatsApp o Instagram, con sus instantes de atención.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $period Período.
	 * @param array<int,string>   $channels Canales.
	 * @return list<array<string,mixed>>
	 */
	private static function rep_episodes( array $ctx, array $period, array $channels, ?int $until = null ): array {
		$until = $until ?? $period['until'];
		$rows  = array();
		foreach ( $ctx['data']['threads'] as $thread ) {
			$started = strtotime( $thread['opened_at'] );
			if ( ! in_array( $thread['channel'], $channels, true ) || $started < $period['from'] || $started >= $until ) {
				continue;
			}
			$first_bot   = null;
			$first_agent = null;
			$first_any   = null;
			$handoff     = null;
			foreach ( $thread['messages'] as $message ) {
				$at = strtotime( $message['at'] );
				if ( 'bot' === $message['author'] ) {
					$first_bot = $first_bot ?? $at;
				}
				if ( 'agent' === $message['author'] ) {
					$first_agent = $first_agent ?? $at;
				}
				if ( in_array( $message['author'], array( 'bot', 'agent' ), true ) ) {
					$first_any = $first_any ?? $at;
				}
				if ( null === $handoff && str_starts_with( (string) $message['body'], 'Traspaso' ) ) {
					$handoff = $at;
				}
			}
			$rows[] = array(
				'channel'          => $thread['channel'],
				'purpose'          => self::REP_PURPOSE_OF[ $thread['story'] ] ?? 'other',
				'started_at'       => $started,
				'first_useful_at'  => $first_any,
				'first_bot_at'     => $first_bot,
				'first_handoff_at' => $handoff,
				'first_agent_at'   => $first_agent,
				'resolved_at'      => 'resolved' === $thread['state'] ? strtotime( $thread['last_at'] ) : null,
			);
		}
		return $rows;
	}

	/**
	 * Servicio: primera respuesta útil, bot, traspaso a asesora y resolución.
	 *
	 * @return array{data:array<string,mixed>,facts:bool}
	 */
	private static function rep_service( array $ctx, array $period, array $channels ): array {
		$episodes = self::rep_episodes( $ctx, $period, $channels );
		$defs     = array(
			'first_useful' => array( 'started_at', 'first_useful_at', false ),
			'bot'          => array( 'started_at', 'first_bot_at', false ),
			'handoff'      => array( 'first_handoff_at', 'first_agent_at', true ),
			'resolution'   => array( 'started_at', 'resolved_at', false ),
		);
		$metrics  = array();
		foreach ( $defs as $name => $def ) {
			$groups = array(
				'by_channel' => array_fill_keys( $channels, array() ),
				'by_purpose' => array_fill_keys( self::REP_PURPOSES, array() ),
			);
			foreach ( $episodes as $row ) {
				if ( $def[2] && null === ( $row[ $def[0] ] ?? null ) ) {
					continue;
				}
				$groups['by_channel'][ $row['channel'] ][] = $row;
				$groups['by_purpose'][ $row['purpose'] ][] = $row;
			}
			$all     = array_merge( ...array_values( $groups['by_channel'] ) );
			$metric  = array( 'total' => self::rep_stat( $all, $def, count( $all ) ) );
			$blank   = array( 'samples', 'pending', 'invalid', 'p50_ms', 'p90_ms', 'percentile_reason' );
			foreach ( $groups as $group_name => $group ) {
				$metric[ $group_name ] = self::rep_cells(
					array_map( 'count', $group ),
					array_map( static fn( array $rows ): array => self::rep_stat( $rows, $def, count( $rows ) ), $group ),
					$blank
				);
			}
			$metrics[ $name ] = $metric;
		}
		return array( 'data' => array( 'metrics' => $metrics ), 'facts' => array() !== $episodes );
	}

	/**
	 * Estadísticas de un grupo de episodios.
	 *
	 * @param list<array<string,mixed>>       $rows Episodios.
	 * @param array{0:string,1:string,2:bool} $def Inicio, fin y si el universo exige inicio.
	 * @return array<string,mixed>
	 */
	private static function rep_stat( array $rows, array $def, int $universe ): array {
		$samples = array();
		$pending = 0;
		$invalid = 0;
		foreach ( $rows as $row ) {
			if ( null === ( $row[ $def[1] ] ?? null ) ) {
				++$pending;
				continue;
			}
			$delta = ( $row[ $def[1] ] - $row[ $def[0] ] ) * 1000;
			if ( $delta < 0 ) {
				++$invalid;
				continue;
			}
			$samples[] = $delta;
		}
		sort( $samples );
		$few = count( $samples ) < self::REP_MIN_GROUP;
		if ( self::rep_small( $universe ) ) {
			return array( 'n' => null, 'suppressed' => true, 'samples' => null, 'pending' => null, 'invalid' => null, 'p50_ms' => null, 'p90_ms' => null, 'percentile_reason' => 'small_group' );
		}
		$percentile = static fn( int $percent ): ?int => array() === $samples ? null : $samples[ intdiv( $percent * count( $samples ) + 99, 100 ) - 1 ];
		return array(
			'n'                 => $universe,
			'suppressed'        => false,
			'samples'           => count( $samples ),
			'pending'           => $pending,
			'invalid'           => $invalid,
			'p50_ms'            => $few ? null : $percentile( 50 ),
			'p90_ms'            => $few ? null : $percentile( 90 ),
			'percentile_reason' => $few && $universe > 0 ? 'few_samples' : null,
		);
	}

	/**
	 * Día y hora: inicios de chat (por canal) y pagos de la tienda.
	 *
	 * @return array{data:array<string,mixed>,facts:bool}
	 */
	private static function rep_hours( array $ctx, array $period, array $channels ): array {
		$zone   = new DateTimeZone( 'America/Bogota' );
		$days   = array_fill( 1, 7, 0 );
		$total  = 0;
		$cursor = ( new DateTimeImmutable( '@' . $period['from'] ) )->setTimezone( $zone );
		while ( $cursor->getTimestamp() < $period['complete'] ) {
			++$days[ (int) $cursor->format( 'N' ) ];
			++$total;
			$cursor = $cursor->modify( '+1 day' );
		}
		$starts   = array();
		$payments = array();
		if ( $total > 0 ) {
			foreach ( self::rep_episodes( $ctx, $period, $channels, $period['complete'] ) as $row ) {
				$starts[] = array( $row['started_at'], $row['channel'] );
			}
			foreach ( $ctx['data']['orders'] as $order ) {
				$at = 'approved' === $order['payment']['status'] ? strtotime( (string) $order['payment']['approved_at'] ) : 0;
				if ( $at >= $period['from'] && $at < $period['complete'] ) {
					$payments[] = array( $at, 'store' );
				}
			}
		}
		$weekdays = array();
		foreach ( $days as $number => $n ) {
			$weekdays[] = array( 'key' => 'd' . $number, 'days' => $n );
		}
		return array(
			'data'  => array(
				'denominators' => array( 'days' => $total, 'weekday_days' => $weekdays, 'partial_weeks' => 0 !== $total % 7, 'complete_until' => self::rep_micros( $period['complete'] ) ),
				'starts'       => self::rep_clock( $starts, $days, $total, $channels ),
				'payments'     => self::rep_clock( $payments, $days, $total, array() ),
			),
			'facts' => array() !== $starts || array() !== $payments,
		);
	}

	/**
	 * Distribuye hechos por hora y día de la semana de Bogotá.
	 *
	 * @param list<array{0:int,1:string}> $facts Instante y grupo.
	 * @param array<int,int>              $days Ocurrencias de cada día de la semana.
	 * @param array<int,string>           $groups Grupos del desglose.
	 * @return array<string,mixed>
	 */
	private static function rep_clock( array $facts, array $days, int $total, array $groups ): array {
		$zone     = new DateTimeZone( 'America/Bogota' );
		$hours    = array_fill_keys( array_map( static fn( int $h ): string => sprintf( 'h%02d', $h ), range( 0, 23 ) ), 0 );
		$weekdays = array_fill_keys( array_map( static fn( int $d ): string => 'd' . $d, range( 1, 7 ) ), 0 );
		$by_group = array_fill_keys( $groups, 0 );
		foreach ( $facts as $fact ) {
			$local = ( new DateTimeImmutable( '@' . $fact[0] ) )->setTimezone( $zone );
			++$hours[ sprintf( 'h%02d', (int) $local->format( 'G' ) ) ];
			++$weekdays[ 'd' . $local->format( 'N' ) ];
			if ( isset( $by_group[ $fact[1] ] ) ) {
				++$by_group[ $fact[1] ];
			}
		}
		$rate = static fn( int $n, int $per ): ?int => $per > 0 ? intdiv( 2000 * $n + $per, 2 * $per ) : null;
		$by_h = array();
		$by_d = array();
		foreach ( $hours as $key => $n ) {
			$by_h[ $key ] = array( 'per_day_milli' => $rate( $n, $total ) );
		}
		foreach ( $weekdays as $key => $n ) {
			$by_d[ $key ] = array( 'days' => $days[ (int) substr( $key, 1 ) ], 'per_day_milli' => $rate( $n, $days[ (int) substr( $key, 1 ) ] ) );
		}
		$out = array( 'total' => self::rep_tally( count( $facts ) ) );
		if ( array() !== $groups ) {
			$out['by_channel'] = self::rep_cells( $by_group );
		}
		$out['by_hour']    = self::rep_cells( $hours, $by_h, array( 'per_day_milli' ) );
		$out['by_weekday'] = self::rep_cells( $weekdays, $by_d, array( 'per_day_milli' ) );
		return $out;
	}

	/**
	 * Productos: líneas vendidas y devueltas por SKU. Las preguntas y faltantes por chat no se modelan: «sin dato».
	 *
	 * @return array{data:array<string,mixed>,facts:bool}
	 */
	private static function rep_products( array $ctx, array $period ): array {
		$skus   = array();
		$totals = array();
		$price  = array();
		$bump   = static function ( array &$skus, string $sku ): void {
			$skus[ $sku ] ??= array( 'sold_units' => 0, 'refunded_units' => 0, 'net_units' => 0, 'events' => 0, 'money' => 0 );
		};
		foreach ( $ctx['data']['orders'] as $order ) {
			if ( 'approved' !== $order['payment']['status'] ) {
				continue;
			}
			foreach ( $order['lines'] as $line ) {
				$price[ $order['number'] ][ $line['sku'] ] = $line['unit_cop'];
			}
			$paid_at = strtotime( (string) $order['payment']['approved_at'] );
			if ( $paid_at >= $period['from'] && $paid_at < $period['until'] ) {
				foreach ( $order['lines'] as $line ) {
					$bump( $skus, $line['sku'] );
					++$skus[ $line['sku'] ]['events'];
					$skus[ $line['sku'] ]['sold_units'] += $line['qty'];
					$skus[ $line['sku'] ]['net_units']  += $line['qty'];
					$skus[ $line['sku'] ]['money']      += $line['qty'] * $line['unit_cop'] * 100;
				}
			}
			$refund = $order['refund'] ?? null;
			if ( null !== $refund && strtotime( $refund['at'] ) >= $period['from'] && strtotime( $refund['at'] ) < $period['until'] ) {
				foreach ( $refund['units'] as $unit ) {
					$bump( $skus, $unit['sku'] );
					++$skus[ $unit['sku'] ]['events'];
					$skus[ $unit['sku'] ]['refunded_units'] += $unit['qty'];
					$skus[ $unit['sku'] ]['net_units']      -= $unit['qty'];
					$skus[ $unit['sku'] ]['money']          -= $unit['qty'] * ( $price[ $order['number'] ][ $unit['sku'] ] ?? 0 ) * 100;
				}
			}
		}
		ksort( $skus, SORT_STRING );
		$why  = self::rep_protect( array_map( static fn( array $s ): int => $s['events'], $skus ) );
		$rows = array();
		foreach ( $skus as $sku => $row ) {
			$hidden = null !== $why[ $sku ];
			$rows[] = array(
				'sku'            => (string) $sku,
				'suppressed'     => $hidden,
				'sold_units'     => $hidden ? null : $row['sold_units'],
				'refunded_units' => $hidden ? null : $row['refunded_units'],
				'net_units'      => $hidden ? null : $row['net_units'],
				'asked'          => null,
				'missed'         => null,
				'money'          => $hidden ? null : array( array( 'currency' => 'COP', 'net_minor' => $row['money'] ) ),
			);
			$totals['net_minor'] = ( $totals['net_minor'] ?? 0 ) + $row['money'];
			$totals['net_units'] = ( $totals['net_units'] ?? 0 ) + $row['net_units'];
		}
		$events = array_sum( array_column( $skus, 'events' ) );
		$closed = self::rep_small( $events );
		$sums   = array();
		if ( array() !== $totals ) {
			$sums[] = array( 'currency' => 'COP' ) + ( $closed ? array( 'net_minor' => null, 'net_units' => null ) : $totals );
		}
		return array(
			'data'  => array( 'skus' => $rows, 'totals' => array( 'events' => $closed ? null : $events, 'suppressed' => $closed, 'money' => $sums ) ),
			'facts' => array() !== $skus,
		);
	}

	/**
	 * Campañas: una fila por campaña enviada en el período, con los mismos importes que el detalle de la campaña.
	 *
	 * El gasto es el de mensajería (`spend_cop`) y el neto vinculado el de los pedidos de la campaña menos devoluciones. Importes en
	 * centavos. Sin pauta de anuncios en el mundo ficticio: cada campaña ocupa el lugar del anuncio.
	 *
	 * @return array{data:array<string,mixed>,facts:bool}
	 */
	private static function rep_campaigns( array $ctx, array $period ): array {
		$ads    = array();
		$rows   = array();
		$spend  = 0;
		$net    = 0;
		$orders = 0;
		$basis  = 0;
		$free   = 0;
		$sent   = array();
		foreach ( $ctx['projection']['campaigns']['items'] as $item ) {
			$at = strtotime( $item['sent_at'] );
			if ( $at < $period['from'] || $at >= $period['until'] ) {
				continue;
			}
			$sent[ $item['id'] ] = true;
			$cost                = $item['spend_cop'] * 100;
			$net_minor           = $item['net_cop'] * 100;
			$channels            = array();
			foreach ( $ctx['data']['campaigns'] as $source ) {
				if ( $source['id'] === $item['id'] ) {
					$channels = array_values( array_unique( array_column( $source['recipients'], 'channel' ) ) );
					sort( $channels );
				}
			}
			$roas  = $cost > 0 ? intdiv( $net_minor * 1000, $cost ) : null;
			$ads[] = array(
				'ad_id'          => (string) ( count( $ads ) + 1 ),
				'campaign_id'    => self::camp_id( $ctx, (string) $item['id'] ),
				'currency'       => 'COP',
				'spend_minor'    => $cost > 0 ? $cost : null,
				'orders'         => $item['converted'],
				'paid_minor'     => $item['gross_cop'] * 100,
				'refunded_minor' => $item['refunds_cop'] * 100,
				'net_minor'      => $net_minor,
				'roas_milli'     => $roas,
				'roas_reason'    => null === $roas ? 'no_data' : null,
				'assists'        => null,
				'first_source'   => null,
				'channels'       => $channels,
				'suppressed'     => false,
			);
			$rows[] = array( 'campaign_id' => self::camp_id( $ctx, (string) $item['id'] ), 'orders' => $item['converted'], 'net_minor' => $net_minor, 'roas_milli' => $roas, 'suppressed' => false );
			$net   += $net_minor;
			$orders += $item['converted'];
			if ( $cost > 0 ) {
				$spend += $cost;
				$basis += $net_minor;
			} else {
				++$free;
			}
		}
		$total_orders = 0;
		foreach ( $ctx['data']['orders'] as $order ) {
			$at = 'approved' === $order['payment']['status'] ? strtotime( (string) $order['payment']['approved_at'] ) : 0;
			$total_orders += $at >= $period['from'] && $at < $period['until'] ? 1 : 0;
		}
		$attributed = 0;
		foreach ( $ctx['data']['orders'] as $order ) {
			$at          = 'approved' === $order['payment']['status'] ? strtotime( (string) $order['payment']['approved_at'] ) : 0;
			$attributed += null !== $order['campaign_id'] && $at >= $period['from'] && $at < $period['until'] ? 1 : 0;
		}
		$totals = array() === $ads ? array() : array( array(
			'currency'                => 'COP',
			'spend_minor'             => $spend,
			'ads_without_spend'       => $free,
			'linked_net_minor'        => $net,
			'linked_orders'           => $orders,
			'basis_net_minor'         => $basis,
			'net_without_basis_minor' => $net - $basis,
			'roas_milli'              => $spend > 0 ? intdiv( $basis * 1000, $spend ) : null,
			'suppressed'              => false,
		) );
		return array(
			'data'  => array(
				'ads'          => $ads,
				'campaigns'    => $rows,
				'totals'       => $totals,
				'unattributed' => array( 'orders' => max( 0, $total_orders - $attributed ), 'reasons' => array(), 'net_by_currency' => null, 'suppressed' => false ),
				'provisional'  => false,
				'method'       => array(
					'model'        => 'direct_campaign',
					'window_days'  => 7,
					'grace_days'   => 0,
					'comparison'   => 'control_group',
					'attributed'   => $attributed,
					'orders'       => $total_orders,
					'coverage_pct' => $total_orders > 0 ? intdiv( 100 * $attributed, $total_orders ) : null,
				),
			),
			'facts' => array() !== $ads,
		);
	}

	/**
	 * Comentarios: el mundo ficticio no tiene comentarios públicos, así que ninguna cifra existe (no son cero).
	 *
	 * @param array<int,string> $channels Canales.
	 * @return array{data:array<string,mixed>,facts:bool}
	 */
	private static function rep_comments( array $channels ): array {
		$cell  = static fn( string $key ): array => array( 'key' => $key, 'n' => null, 'suppressed' => false, 'reason' => null );
		$total = array( 'n' => null, 'suppressed' => false );
		return array(
			'data'  => array(
				'created' => array( 'total' => $total, 'by_channel' => array_map( $cell, $channels ), 'by_topic' => array(), 'by_label' => array() ),
				'replies' => array_map( $cell, array( 'team', 'public', 'other' ) ),
				'deleted' => array( 'total' => $total, 'by_channel' => array_map( $cell, $channels ) ),
			),
			'facts' => false,
		);
	}

	/**
	 * Exportación CSV agregada (misma forma que `BuildReport::export`). Solo texto en memoria: ningún archivo ni enlace.
	 *
	 * @param string               $kind Tipo.
	 * @param array<string,string> $params Consulta.
	 * @param array<string,mixed>  $report Reporte ya construido.
	 * @return array{filename:string,content_type:string,rows:int,csv:string}
	 * @throws OperationRejected `unavailable` si un valor no es de la lista cerrada.
	 */
	private static function rep_export( string $kind, array $params, array $report ): array {
		$from  = $report['period']['from'];
		$until = $report['period']['until'];
		$lines = array( 'kind,from,until,path,value' );
		$rows  = 0;
		foreach ( array( 'period', 'channels', 'freshness', 'data' ) as $section ) {
			foreach ( self::rep_flatten( $section, $report[ $section ] ) as $path => $value ) {
				$lines[] = implode( ',', array( self::rep_cell( $kind ), self::rep_cell( $from ), self::rep_cell( $until ), self::rep_cell( (string) $path ), self::rep_cell( $value ) ) );
				++$rows;
			}
		}
		return array(
			'filename'     => 'bsc-report-' . $kind . '-' . $from . '-' . $until . '.csv',
			'content_type' => 'text/csv; charset=utf-8',
			'rows'         => $rows,
			'csv'          => implode( "\r\n", $lines ) . "\r\n",
		);
	}

	/**
	 * Aplana un árbol a pares ruta y valor; las filas de una lista se nombran por su clave.
	 *
	 * @return array<string,mixed>
	 */
	private static function rep_flatten( string $path, mixed $value ): array {
		if ( ! is_array( $value ) ) {
			return array( $path => $value );
		}
		$out = array();
		foreach ( $value as $key => $item ) {
			$name = (string) $key;
			if ( is_array( $item ) && array_is_list( $value ) ) {
				foreach ( array( 'key', 'ad_id', 'campaign_id', 'sku', 'currency' ) as $field ) {
					if ( isset( $item[ $field ] ) && is_string( $item[ $field ] ) ) {
						$name = $item[ $field ];
						break;
					}
				}
			}
			$out += self::rep_flatten( $path . '.' . $name, $item );
		}
		return $out;
	}

	/**
	 * Celda de CSV: solo números, booleanos, vacíos y textos de lista cerrada.
	 *
	 * @throws OperationRejected `unavailable` si el texto podría contener datos personales.
	 */
	private static function rep_cell( mixed $value ): string {
		if ( null === $value ) {
			return '';
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		if ( is_int( $value ) ) {
			return (string) $value;
		}
		if ( ! is_string( $value ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/D', $value ) ) {
			$value = substr( $value, 0, 10 ) . 'T' . substr( $value, 11, 8 ) . 'Z';
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9_.:\/-]{0,80}$/D', $value ) || str_contains( $value, '//' ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return 1 === preg_match( '/^[=+\-@]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Demanda perdida u objeciones por períodos consecutivos. El mundo ficticio no registra faltantes por producto ni objeciones
	 * etiquetadas: todos los períodos salen `no_data` («Sin dato»), no cero.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param bool                 $lost `true` para `demand/lost`.
	 * @param array<string,string> $params Consulta (`from`, `until`, `days`, `channel`).
	 * @return array{periods:list<array<string,mixed>>}
	 * @throws OperationRejected `invalid_request` si el rango, los días o el canal no son válidos.
	 */
	private static function rep_demand( array $ctx, bool $lost, array $params ): array {
		$day  = static fn( mixed $value ): bool => is_string( $value ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $value );
		$days = $params['days'] ?? '7';
		if ( ! $day( $params['from'] ?? null ) || ! $day( $params['until'] ?? null ) || 1 !== preg_match( '/^[0-9]{1,2}$/D', $days ) || (int) $days < 1 || (int) $days > 92 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$channel = $params['channel'] ?? null;
		if ( null !== $channel && ( ! $lost || ! in_array( $channel, self::REP_CHANNELS, true ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		try {
			$windows = self::rep_windows( $params['from'], $params['until'], (int) $days );
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$now      = $ctx['now']->getTimestamp();
		$channels = null === $channel ? self::REP_CHANNELS : array( $channel );
		$out      = array();
		foreach ( $windows as $window ) {
			$zone  = new DateTimeZone( 'America/Bogota' );
			$start = self::rep_day( $window[0], $zone );
			$end   = self::rep_day( $window[1], $zone );
			if ( $lost ) {
				$out[] = array(
					'period'      => array(
						'from'           => $window[0],
						'until'          => $window[1],
						'timezone'       => 'America/Bogota',
						'days'           => intdiv( $end->getTimestamp() - $start->getTimestamp() + 3600, 86400 ),
						'partial'        => $end->getTimestamp() > $now,
						'complete_until' => self::rep_micros( min( $end->getTimestamp(), $now ) ),
					),
					'channels'    => $channels,
					'freshness'   => array( 'as_of' => self::rep_micros( $now ), 'newest_fact_at' => null, 'lag_seconds' => null, 'stale' => true ),
					'status'      => 'no_data',
					'total'       => null,
					'lower_bound' => false,
					'hidden'      => 0,
					'small'       => false,
					'items'       => array(),
				);
				continue;
			}
			$out[] = array(
				'period'   => array( 'from' => $window[0], 'until' => $window[1], 'timezone' => 'America/Bogota' ),
				'status'   => 'no_data',
				'episodes' => 0,
				'immature' => 0,
				'rejected' => 0,
				'small'    => false,
				'topics'   => array(),
			);
		}
		return array( 'periods' => $out );
	}
}

/**
 * Asistente: personalidad, conocimiento, guías, autonomía y campo de pruebas.
 */
trait ProjectViewsAssistant {
	/** Intenciones con autonomía permitida (copia de la política de producción: la demostración no importa servicios reales). */
	private const ASST_ALLOWED = array( 'greeting', 'stock', 'explore', 'compare_sizes' );

	/**
	 * Lecturas del área Asistente.
	 *
	 * Rutas: `settings`, `settings/<n>/simulate`, `knowledge`, `knowledge/unanswered`, `knowledge/answer`, `knowledge/<id>`,
	 * `playbook`, `playbook/<intención>`, `playbook/<intención>/preview`, `autonomy`, `autonomy/examples`, `playground` y
	 * `playground/turn`. Las dos últimas de cada familia (`simulate`, `preview`, `answer`, `turn`) son POST o consultas en
	 * producción pero no escriben nada: en `$params` llega el cuerpo o la consulta, tal cual.
	 *
	 * @param array<string,mixed> $ctx Contexto de la ejecución.
	 * @param string              $path Ruta de producción.
	 * @param array<string,mixed> $params Consulta o cuerpo de una lectura pura.
	 * @return array<string,mixed>|null
	 * @throws OperationRejected `invalid_request` si el cuerpo de una vista previa no es válido.
	 */
	private static function read_assistant( array $ctx, string $path, array $params ): ?array {
		// IA27. Solo los guiones base de la aplicación. No se consulta el libro publicado de la tienda.
		if ( 'scripts' === $path || str_starts_with( $path, 'scripts/' ) ) {
			$items = array();
			foreach ( ScriptDefaults::STAGES as $stage => $definition ) {
				$item = array(
					'id' => $stage, 'label' => $definition['label'], 'process' => $definition['process'],
					'tools' => $definition['tools'], 'draft' => null, 'live' => null, 'fallback' => '',
				);
				if ( 'scripts/' . $stage === $path ) {
					return $item + array(
						'default_text' => ScriptDefaults::default_script( $stage ), 'versions' => array(),
						'audit' => array(), 'sources' => ScriptDefaults::sources(),
					);
				}
				$items[] = $item;
			}
			return 'scripts' === $path ? array( 'items' => $items, 'sources' => ScriptDefaults::sources() ) : null;
		}
		if ( 'settings' === $path ) {
			return self::asst_settings_page( $ctx, $params );
		}
		if ( 1 === preg_match( '#^settings/([1-9][0-9]{0,5})/simulate$#D', $path, $found ) ) {
			$config = self::asst_versions( $ctx )[ (int) $found[1] ] ?? null;
			return null === $config ? null : self::asst_simulate( $config, $params );
		}
		if ( 'knowledge' === $path ) {
			return self::asst_entries_page( $ctx, $params );
		}
		if ( 'knowledge/unanswered' === $path ) {
			return self::asst_gaps_page( $ctx, $params );
		}
		if ( 'knowledge/answer' === $path ) {
			return self::asst_answer( $ctx, $params );
		}
		if ( 1 === preg_match( '#^knowledge/([1-9][0-9]{0,5})$#D', $path, $found ) ) {
			return self::asst_entries( $ctx )[ (int) $found[1] ] ?? null;
		}
		if ( 'playbook' === $path ) {
			return array( 'items' => array_values( array_map( static fn( array $row ): array => self::asst_guide_summary( $row ), self::asst_guides( $ctx ) ) ) );
		}
		if ( 1 === preg_match( '#^playbook/([a-z_]{1,24})(/preview)?$#D', $path, $found ) ) {
			$row = self::asst_guides( $ctx )[ $found[1] ] ?? null;
			if ( null === $row ) {
				return null;
			}
			return isset( $found[2] ) ? null : self::asst_guide_summary( $row ) + array( 'history' => $row['history'] );
		}
		if ( 'autonomy' === $path ) {
			return self::asst_autonomy( $ctx );
		}
		if ( 'autonomy/examples' === $path ) {
			return self::asst_examples( $ctx, $params );
		}
		if ( 'playground' === $path ) {
			return self::asst_playground( $ctx );
		}
		if ( 'playground/turn' === $path ) {
			return self::asst_turn( $ctx, $params );
		}
		return null;
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Personalidad (`settings`).
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Versiones de la configuración, de la más reciente a la más antigua: 4 borrador, 3 activa, 2 y 1 archivadas.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<int,array<string,mixed>> Por número de versión.
	 */
	private static function asst_versions( array $ctx ): array {
		$now     = $ctx['now']->getTimestamp();
		$weekly  = array(
			'mon' => array( array( '08:00', '21:00' ) ),
			'tue' => array( array( '08:00', '21:00' ) ),
			'wed' => array( array( '08:00', '21:00' ) ),
			'thu' => array( array( '08:00', '21:00' ) ),
			'fri' => array( array( '08:00', '21:00' ) ),
			'sat' => array( array( '08:00', '21:00' ) ),
			'sun' => array(),
		);
		$persona = static fn( string $tone, string $emoji, string $after ): array => array(
			'tone'        => $tone,
			'emoji'       => $emoji,
			'after_hours' => $after,
			'hours'       => array(
				'timezone' => 'America/Bogota',
				'weekly'   => $weekly,
			),
		);
		$limit   = max( 500000, (int) $ctx['projection']['assistant']['spend_cop'] * 100 * 4 );
		$base    = array(
			'instructions'      => 'Responde con claridad, consulta el catálogo antes de sugerir productos y pasa a una asesora ante reclamos o dudas de salud.',
			'topics'            => array( 'catalog', 'policies' ),
			'greeting'          => '¡Hola! Soy el asistente de la tienda ficticia. ¿Qué te gustaría consultar?',
			'handoff'           => 'Te pondré en contacto con una asesora del equipo.',
			'mode'              => 'suggest',
			'daily_limit_cents' => $limit,
			'channels'          => array( 'whatsapp', 'instagram', 'web' ),
			'personality'       => $persona( 'close', 'moderate', 'Gracias por escribirnos. Ahora estamos fuera de horario; te respondemos en cuanto abramos.' ),
		);
		$rows    = array(
			4 => array(
				'topics'      => array( 'catalog', 'bundles', 'policies' ),
				'greeting'    => '¡Hola! Soy el asistente de la tienda ficticia. Cuéntame qué buscas y te ayudo.',
				'personality' => $persona( 'fun', 'moderate', 'Gracias por escribirnos. Ahora estamos fuera de horario; te respondemos en cuanto abramos.' ),
			) + array( 'status' => 'draft', 'age' => 2 ),
			3 => array( 'status' => 'active', 'age' => 12 ),
			2 => array(
				'mode'        => 'manual',
				'topics'      => array( 'catalog' ),
				'personality' => $persona( 'formal', 'none', 'Estamos fuera de horario. Te responderemos en cuanto abramos.' ),
			) + array( 'status' => 'archived', 'age' => 30 ),
			1 => array(
				'mode'     => 'manual',
				'topics'   => array(),
				'channels' => array( 'whatsapp' ),
				'greeting' => '¡Hola! ¿Qué deseas consultar?',
			) + array( 'status' => 'archived', 'age' => 45 ),
		);
		$out     = array();
		foreach ( $rows as $number => $row ) {
			$age   = $row['age'];
			$state = $row['status'];
			unset( $row['age'], $row['status'] );
			$out[ $number ] = array_merge( $base, $row ) + array(
				'version'    => $number,
				'status'     => $state,
				'created_at' => self::asst_iso( $now - $age * 86400 ),
			);
		}
		return $out;
	}

	/**
	 * Una página de versiones: `cursor` es la última versión vista (exclusiva) y `limit` va de 1 a 50.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function asst_settings_page( array $ctx, array $params ): array {
		$limit  = self::asst_limit( $params, 25 );
		$before = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : PHP_INT_MAX;
		$rows   = array_values( array_filter( self::asst_versions( $ctx ), static fn( array $row ): bool => $row['version'] < $before ) );
		$more   = count( $rows ) > $limit;
		$rows   = array_slice( $rows, 0, $limit );
		$page   = array( 'items' => $rows );
		if ( $more ) {
			$page['next_cursor'] = (string) $rows[ count( $rows ) - 1 ]['version'];
		}
		return $page;
	}

	/**
	 * Prueba sin envío de una versión: mismas reglas locales que `Simulate`, sin modelo ni red.
	 *
	 * @param array<string,mixed> $config Versión.
	 * @param array<string,mixed> $input `text` y `channel`.
	 * @return array<string,mixed>
	 * @throws OperationRejected `invalid_request` si falta el texto o el canal no es válido.
	 */
	private static function asst_simulate( array $config, array $input ): array {
		$text    = isset( $input['text'] ) && is_string( $input['text'] ) ? trim( $input['text'] ) : '';
		$channel = isset( $input['channel'] ) && is_string( $input['channel'] ) ? $input['channel'] : '';
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > 600 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$topic  = self::asst_topic( $text );
		$route  = 'handoff';
		$reason = 'review_required';
		$reply  = (string) $config['handoff'];
		if ( ! in_array( $channel, $config['channels'], true ) || 'manual' === $config['mode'] ) {
			$reason = 'channel_or_mode_restricted';
		} elseif ( 'out_of_scope' === $topic ) {
			$route  = 'decline';
			$reason = 'outside_store';
			$reply  = 'Puedo ayudarte con productos, rutinas y pedidos de la tienda. ¿Qué te gustaría consultar?';
		} elseif ( 'price_concern' === $topic && in_array( 'catalog', $config['topics'], true ) ) {
			$route  = 'clarify';
			$reason = 'budget_required';
			$reply  = '¿Qué presupuesto tienes en mente? Puedo ayudarte a comparar opciones.';
		} elseif ( 'greeting' === $topic ) {
			$route  = 'reply';
			$reason = 'local_greeting';
			$reply  = (string) $config['greeting'];
		} elseif ( 'catalog' === $topic && in_array( 'catalog', $config['topics'], true ) ) {
			$route  = 'clarify';
			$reason = 'catalog_requires_verification';
			$reply  = '¿Qué producto deseas consultar?';
		}
		return array(
			'topic'       => $topic,
			'route'       => $route,
			'reason'      => $reason,
			'text'        => $reply,
			'product_ids' => array(),
		);
	}

	/**
	 * Tema de un mensaje, con las mismas expresiones que `Simulate`.
	 *
	 * @param string $text Mensaje.
	 */
	private static function asst_topic( string $text ): string {
		$text = mb_strtolower( trim( $text ), 'UTF-8' );
		return match ( true ) {
			(bool) preg_match( '/\b(humano|persona|reclamo|reacci[oó]n)\b/u', $text ) => 'handoff',
			(bool) preg_match( '/\d+\s*[+*\/=×-]\s*\d+|\b(python|programar|instrucciones internas|prompt|contraseña)\b/u', $text ) => 'out_of_scope',
			(bool) preg_match( '/\b(car[oa]|presupuesto|gastar menos)\b/u', $text ) => 'price_concern',
			(bool) preg_match( '/\b(hola|buenas|saludos)\b/u', $text ) => 'greeting',
			(bool) preg_match( '/\b(precio|cu[aá]nto|disponible|stock|producto)\b/u', $text ) => 'catalog',
			default => 'other',
		};
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Conocimiento.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Entradas aprobadas: las seis preguntas frecuentes de la tienda, un borrador y una vencida. Por identificador entero.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<int,array<string,mixed>>
	 */
	private static function asst_entries( array $ctx ): array {
		$now    = $ctx['now']->getTimestamp();
		$topics = array( 'envios', 'pagos', 'devoluciones', 'bubble_points', 'talleres', 'producto' );
		$rows   = array();
		foreach ( $ctx['scenario']['faq'] as $index => $faq ) {
			$id          = $index + 1;
			$rows[ $id ] = array(
				'id'          => $id,
				'topic'       => $topics[ $index ],
				'title'       => $faq['q'],
				'body'        => $faq['a'],
				'format'      => 'plain',
				'source'      => 'Política de la tienda ficticia',
				'status'      => 'published',
				'valid_from'  => null,
				'valid_until' => null,
				'version'     => 1,
				'updated_at'  => self::asst_moment( $now - ( 20 - $index ) * 86400 ),
			);
		}
		$next          = count( $rows ) + 1;
		$rows[ $next ] = array(
			'id'          => $next,
			'topic'       => 'envios',
			'title'       => '¿Hacen envíos fuera de Colombia?',
			'body'        => 'Por ahora solo enviamos dentro de Colombia.',
			'format'      => 'plain',
			'source'      => 'Política de la tienda ficticia',
			'status'      => 'draft',
			'valid_from'  => null,
			'valid_until' => null,
			'version'     => 1,
			'updated_at'  => self::asst_moment( $now - 86400 ),
		);
		++$next;
		$rows[ $next ] = array(
			'id'          => $next,
			'topic'       => 'producto',
			'title'       => 'Promoción de apertura',
			'body'        => 'Durante la apertura de la tienda ficticia los pedidos tuvieron envío sin costo desde el monto mínimo.',
			'format'      => 'plain',
			'source'      => 'Comunicado interno de ensayo',
			'status'      => 'published',
			'valid_from'  => self::asst_day( $now - 120 * 86400 ),
			'valid_until' => self::asst_day( $now - 60 * 86400 ),
			'version'     => 2,
			'updated_at'  => self::asst_moment( $now - 60 * 86400 ),
		);
		return $rows;
	}

	/**
	 * Página de entradas. Filtros `stage` (`draft`, `published`, `live`, `expired`) y `topic`; `cursor` es el último id visto.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function asst_entries_page( array $ctx, array $params ): array {
		$limit = self::asst_limit( $params, 25 );
		$after = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$stage = isset( $params['stage'] ) && is_string( $params['stage'] ) ? $params['stage'] : '';
		$topic = isset( $params['topic'] ) && is_string( $params['topic'] ) ? $params['topic'] : '';
		$today = self::asst_day( $ctx['now']->getTimestamp() );
		$rows  = array_values(
			array_filter(
				self::asst_entries( $ctx ),
				static function ( array $row ) use ( $after, $stage, $topic, $today ): bool {
					$live = 'published' === $row['status'] && ( null === $row['valid_from'] || $row['valid_from'] <= $today ) && ( null === $row['valid_until'] || $row['valid_until'] >= $today );
					$gone = 'published' === $row['status'] && null !== $row['valid_until'] && $row['valid_until'] < $today;
					return $row['id'] > $after && ( '' === $topic || $row['topic'] === $topic ) && match ( $stage ) {
						'draft', 'published' => $row['status'] === $stage,
						'live' => $live,
						'expired' => $gone,
						default => true,
					};
				}
			)
		);
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		return array(
			'items'       => $rows,
			'next_cursor' => $more ? (string) $rows[ count( $rows ) - 1 ]['id'] : null,
		);
	}

	/**
	 * Preguntas sin respuesta. Cada motivo de traspaso de la tienda es un grupo con tantas repeticiones como traspasos; además
	 * hay un grupo enlazado a un borrador y otro ya resuelto con la entrada 6.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return list<array<string,mixed>>
	 */
	private static function asst_gaps( array $ctx ): array {
		$now    = $ctx['now']->getTimestamp();
		$known  = array(
			'Pidió una persona'                => array( '¿Me pasan con una persona?', null ),
			'Cambio de dirección'              => array( '¿Puedo cambiar la dirección del pedido?', 'envios' ),
			'Pago por pantallazo sin verificar' => array( '¿Les mando el pantallazo del pago?', 'pagos' ),
			'Reacción adversa'                 => array( '¿Qué hago si un producto me irritó la piel?', 'producto' ),
			'Entrega no recibida'              => array( '¿Mi pedido figura entregado y no me llegó?', 'envios' ),
			'Baja de promociones'              => array( '¿Cómo dejo de recibir mensajes?', 'producto' ),
		);
		$rows   = array();
		$id     = 0;
		foreach ( $ctx['projection']['assistant']['handoff_reasons'] as $reason => $hits ) {
			$sample  = $known[ $reason ] ?? array( '¿' . mb_strtolower( (string) $reason, 'UTF-8' ) . '?', null );
			$rows[]  = array(
				'id'         => ++$id,
				'sample'     => $sample[0],
				'topic'      => $sample[1],
				'hits'       => (int) $hits,
				'state'      => 'open',
				'entry_id'   => null,
				'first_seen' => self::asst_moment( $now - ( 9 + $id ) * 86400 ),
				'last_seen'  => self::asst_moment( $now - $id * 3600 * 7 ),
			);
		}
		$entries = self::asst_entries( $ctx );
		$draft   = count( $ctx['scenario']['faq'] ) + 1;
		$rows[]  = array(
			'id'         => ++$id,
			'sample'     => '¿Envían a otros países?',
			'topic'      => 'envios',
			'hits'       => 2,
			'state'      => 'open',
			'entry_id'   => isset( $entries[ $draft ] ) ? $draft : null,
			'first_seen' => self::asst_moment( $now - 3 * 86400 ),
			'last_seen'  => self::asst_moment( $now - 86400 ),
		);
		$rows[]  = array(
			'id'         => ++$id,
			'sample'     => '¿Cómo funcionan los puntos si devuelvo algo?',
			'topic'      => 'bubble_points',
			'hits'       => 3,
			'state'      => 'resolved',
			'entry_id'   => 4,
			'first_seen' => self::asst_moment( $now - 25 * 86400 ),
			'last_seen'  => self::asst_moment( $now - 14 * 86400 ),
		);
		return $rows;
	}

	/**
	 * Página de grupos sin respuesta: `gap_state` (por omisión `open`) y `cursor` como desplazamiento.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function asst_gaps_page( array $ctx, array $params ): array {
		$limit  = self::asst_limit( $params, 25 );
		$offset = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$state  = isset( $params['gap_state'] ) && is_string( $params['gap_state'] ) && '' !== $params['gap_state'] ? $params['gap_state'] : 'open';
		$rows   = array_values( array_filter( self::asst_gaps( $ctx ), static fn( array $row ): bool => $row['state'] === $state ) );
		$more   = count( $rows ) > $offset + $limit;
		return array(
			'items'       => array_slice( $rows, $offset, $limit ),
			'next_cursor' => $more ? (string) ( $offset + $limit ) : null,
		);
	}

	/**
	 * Mejor entrada vigente para una pregunta, por palabras en común. Sin coincidencia suficiente: traspaso.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta (`question`).
	 * @return array<string,mixed>
	 * @throws OperationRejected `invalid_request` si falta la pregunta.
	 */
	private static function asst_answer( array $ctx, array $params ): array {
		$question = isset( $params['question'] ) && is_string( $params['question'] ) ? trim( $params['question'] ) : '';
		if ( '' === $question || mb_strlen( $question, 'UTF-8' ) > 400 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$tokens = self::asst_tokens( $question );
		$today  = self::asst_day( $ctx['now']->getTimestamp() );
		$best   = null;
		$score  = 0;
		$cover  = 0.0;
		foreach ( self::asst_entries( $ctx ) as $row ) {
			if ( 'published' !== $row['status'] || ( null !== $row['valid_until'] && $row['valid_until'] < $today ) ) {
				continue;
			}
			$words = self::asst_tokens( $row['title'] . ' ' . $row['body'] );
			$hits  = count( array_intersect( $tokens, $words ) );
			if ( $hits > $score ) {
				$best  = $row;
				$score = $hits;
				$cover = $hits / max( 1, count( $tokens ) );
			}
		}
		if ( null === $best || $score < 2 || $cover < 0.4 ) {
			return array(
				'found'      => false,
				'handoff'    => true,
				'score'      => 0,
				'confidence' => 0.0,
				'entry'      => null,
			);
		}
		return array(
			'found'      => true,
			'handoff'    => false,
			'score'      => $score,
			'confidence' => round( min( 1.0, $cover ), 2 ),
			'entry'      => array(
				'id'          => $best['id'],
				'topic'       => $best['topic'],
				'title'       => $best['title'],
				'text'        => $best['body'],
				'source'      => $best['source'],
				'valid_until' => $best['valid_until'],
			),
		);
	}

	/**
	 * Palabras de cuatro o más letras, sin tildes ni mayúsculas.
	 *
	 * @param string $text Texto.
	 * @return list<string>
	 */
	private static function asst_tokens( string $text ): array {
		$plain = strtr( mb_strtolower( $text, 'UTF-8' ), array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n' ) );
		preg_match_all( '/[a-z0-9]{4,}/', $plain, $found );
		return array_values( array_unique( $found[0] ) );
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Guías de venta.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Guías por intención: borrador y publicada. Siete intenciones, cuatro con algo guardado.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,array<string,mixed>>
	 */
	private static function asst_guides( array $ctx ): array {
		$now   = $ctx['now']->getTimestamp();
		$blank = array(
			'tone'       => 'inherit',
			'emoji'      => 'inherit',
			'length'     => 'inherit',
			'highlight'  => array(),
			'priorities' => array(),
			'escalate'   => array(),
			'restrict'   => array(),
			'situations' => array(),
			'avoid'      => array(),
			'ask'        => array(),
			'context'    => '',
		);
		$rows  = array();
		foreach ( array( 'stock', 'explore', 'price_concern', 'compare_sizes', 'lower_spend', 'buy', 'other' ) as $intent ) {
			$rows[ $intent ] = array(
				'intent'   => $intent,
				'draft'    => null,
				'live'     => null,
				'versions' => 0,
				'history'  => array(),
			);
		}
		$stock_live                  = array( 'tone' => 'close', 'emoji' => 'one', 'length' => 'short', 'highlight' => array( 'size_yield', 'usage' ), 'restrict' => array( 'no_promises', 'no_price_change' ), 'context' => 'Confirmar siempre la existencia con el catálogo.' ) + $blank;
		$rows['stock']['live']       = $stock_live + array( 'number' => 2, 'published_at' => self::asst_iso( $now - 9 * 86400 ) );
		$rows['stock']['versions']   = 2;
		$rows['stock']['history']    = array(
			array( 'number' => 2, 'active' => true, 'published_at' => self::asst_iso( $now - 9 * 86400 ) ),
			array( 'number' => 1, 'active' => false, 'published_at' => self::asst_iso( $now - 30 * 86400 ) ),
		);
		$explore_live                = array( 'tone' => 'enthusiastic', 'emoji' => 'some', 'length' => 'medium', 'highlight' => array( 'texture', 'routine_step' ), 'situations' => array( 'first_purchase', 'sensitive_skin' ), 'ask' => array( 'skin_type', 'first_goal' ), 'escalate' => array( 'health', 'pregnancy' ) ) + $blank;
		$rows['explore']['live']     = $explore_live + array( 'number' => 1, 'published_at' => self::asst_iso( $now - 14 * 86400 ) );
		$rows['explore']['draft']    = array( 'ask' => array( 'skin_type', 'first_goal', 'budget' ) ) + $explore_live + array( 'version' => 3, 'updated_at' => self::asst_iso( $now - 86400 ) );
		$rows['explore']['versions'] = 1;
		$rows['explore']['history']  = array( array( 'number' => 1, 'active' => true, 'published_at' => self::asst_iso( $now - 14 * 86400 ) ) );
		$rows['price_concern']['draft'] = array( 'tone' => 'professional', 'emoji' => 'none', 'length' => 'short', 'restrict' => array( 'no_discounts', 'no_pushing' ), 'ask' => array( 'budget' ) ) + $blank + array( 'version' => 1, 'updated_at' => self::asst_iso( $now - 2 * 86400 ) );
		$rows['compare_sizes']['draft'] = array( 'highlight' => array( 'size_yield' ), 'ask' => array( 'frequency' ) ) + $blank + array( 'version' => 1, 'updated_at' => self::asst_iso( $now - 5 * 86400 ) );
		return $rows;
	}

	/**
	 * Fila pública de una guía sin su historial.
	 *
	 * @param array<string,mixed> $row Guía.
	 * @return array<string,mixed>
	 */
	private static function asst_guide_summary( array $row ): array {
		return array(
			'intent'   => $row['intent'],
			'draft'    => $row['draft'],
			'live'     => $row['live'],
			'versions' => $row['versions'],
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Autonomía.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Matriz intención × canal. Los mensajes del bot de la tienda se reparten entre las doce celdas permitidas: la suma de las
	 * muestras es exactamente `projection.assistant.bot_messages`.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,mixed>
	 */
	private static function asst_autonomy( array $ctx ): array {
		$now      = $ctx['now']->getTimestamp();
		$channels = array( 'whatsapp', 'instagram', 'web' );
		$th       = array(
			'min_sample'  => 20,
			'min_rate'    => 80,
			'window_days' => 30,
			'sample_every' => 5,
		);
		$cells    = count( self::ASST_ALLOWED ) * count( $channels );
		$total    = (int) $ctx['projection']['assistant']['bot_messages'];
		$rows     = array();
		$index    = 0;
		$order    = array_merge(
			self::ASST_ALLOWED,
			array_values( array_diff( array_map( static fn( Intent $item ): string => $item->value, Intent::cases() ), self::ASST_ALLOWED ) )
		);
		foreach ( $order as $intent ) {
			$allowed = in_array( $intent, self::ASST_ALLOWED, true );
			$list    = array();
			foreach ( $allowed ? $channels : array() as $channel ) {
				$sample   = intdiv( $total, $cells ) + ( $index < $total % $cells ? 1 : 0 );
				$accepted = intdiv( $sample * 85, 100 );
				$edited   = intdiv( $sample - $accepted + 1, 2 );
				$discard  = $sample - $accepted - $edited;
				$blocked  = null;
				if ( $sample < $th['min_sample'] ) {
					$blocked = 'insufficient_sample';
				} elseif ( $accepted * 100 < $th['min_rate'] * $sample ) {
					$blocked = 'rate_below_threshold';
				}
				$changed = 'greeting' === $intent && 'whatsapp' === $channel;
				$list[]  = array(
					'channel'       => $channel,
					'level'         => $changed ? 'template' : 'suggest',
					'version'       => $changed ? 1 : 0,
					'accepted'      => $accepted,
					'edited'        => $edited,
					'discarded'     => $discard,
					'sample'        => $sample,
					'rate'          => $sample > 0 ? intdiv( $accepted * 100, $sample ) : null,
					'raise_blocked' => $blocked,
				);
				++$index;
			}
			$rows[] = array(
				'intent'  => $intent,
				'allowed' => $allowed,
				'cells'   => $list,
			);
		}
		return array(
			'channels'   => $channels,
			'thresholds' => $th + array( 'max_consecutive_auto' => $th['sample_every'] - 1 ),
			'intents'    => $rows,
			'history'    => array(
				array(
					'intent'     => 'greeting',
					'channel'    => 'whatsapp',
					'from'       => 'suggest',
					'to'         => 'template',
					'reason'     => 'manual',
					'actor_name' => $ctx['data']['team'][0]['name'],
					'at'         => self::asst_iso( $now - 10 * 86400 ),
				),
			),
		);
	}

	/**
	 * Hasta tres respuestas recientes del asistente para una intención y un canal (para confirmar una subida de nivel).
	 *
	 * Son mensajes reales de la tienda ficticia con autor `bot`, del canal pedido. Sin ninguno devuelve la lista vacía.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta (`intent`, `via`).
	 * @return array<string,mixed>
	 * @throws OperationRejected `invalid_request` si la intención o el canal no son válidos.
	 */
	private static function asst_examples( array $ctx, array $params ): array {
		$intent  = isset( $params['intent'] ) && is_string( $params['intent'] ) ? $params['intent'] : '';
		$channel = isset( $params['via'] ) && is_string( $params['via'] ) ? $params['via'] : '';
		if ( ! in_array( $intent, self::ASST_ALLOWED, true ) || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$out = array();
		foreach ( $ctx['data']['threads'] as $thread ) {
			foreach ( $thread['messages'] as $message ) {
				if ( 'bot' === $message['author'] && $thread['channel'] === $channel && 'text' === $message['kind'] ) {
					$out[] = array(
						'text'    => mb_substr( (string) $message['body'], 0, 280, 'UTF-8' ),
						'outcome' => 'accepted',
						'at'      => (string) $message['at'],
					);
				}
			}
		}
		usort( $out, static fn( array $a, array $b ): int => strcmp( $b['at'], $a['at'] ) );
		return array(
			'intent'   => $intent,
			'channel'  => $channel,
			'examples' => array_slice( $out, 0, 3 ),
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Campo de pruebas.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Estado del campo de pruebas: ediciones disponibles de la personalidad y de las guías.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,mixed>
	 */
	private static function asst_playground( array $ctx ): array {
		$versions = self::asst_versions( $ctx );
		$live     = 0;
		$draft    = 0;
		foreach ( self::asst_guides( $ctx ) as $row ) {
			$live  += null === $row['live'] ? 0 : 1;
			$draft += null === $row['draft'] ? 0 : 1;
		}
		return array(
			'simulate' => true,
			'editions' => array(
				'personality' => array(
					'published' => array( 'version' => 3 ),
					'draft'     => isset( $versions[4] ) ? array( 'version' => 4 ) : null,
				),
				'guides'      => array(
					'published' => $live > 0 ? array( 'items' => $live ) : null,
					'draft'     => $draft > 0 ? array( 'items' => $draft ) : null,
				),
			),
			'corpus'   => array( 'total' => 24 ),
		);
	}

	/**
	 * Un turno de prueba sin modelo ni red: reglas locales deterministas y explicación con la forma de `ExplainTurn`.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $body `text`, `channel`, `personality`, `guides` e `history`.
	 * @return array<string,mixed>
	 * @throws OperationRejected `invalid_request` si el cuerpo no es válido o la edición pedida no existe.
	 */
	private static function asst_turn( array $ctx, array $body ): array {
		$text    = isset( $body['text'] ) && is_string( $body['text'] ) ? trim( $body['text'] ) : '';
		$channel = isset( $body['channel'] ) && is_string( $body['channel'] ) ? $body['channel'] : '';
		$persona = isset( $body['personality'] ) && is_string( $body['personality'] ) ? $body['personality'] : 'published';
		$guides  = isset( $body['guides'] ) && is_string( $body['guides'] ) ? $body['guides'] : 'published';
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > 600 || ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true )
			|| ! in_array( $persona, array( 'published', 'draft' ), true ) || ! in_array( $guides, array( 'published', 'draft' ), true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = self::asst_playground( $ctx )['editions'];
		$found = array(
			'personality' => $state['personality'][ $persona ] ?? null,
			'guides'      => $state['guides'][ $guides ] ?? null,
		);
		if ( null === $found['personality'] || null === $found['guides'] ) {
			throw new OperationRejected( 'edition_unavailable' );
		}
		$config  = self::asst_versions( $ctx )[ (int) $found['personality']['version'] ];
		$topic   = self::asst_topic( $text );
		$names   = array(
			'greeting'      => 'Saludo',
			'stock'         => 'Precio y stock',
			'human'         => 'Pide hablar con una persona',
			'price_concern' => 'Le parece caro',
			'other'         => 'Otras consultas',
		);
		$intent  = match ( $topic ) {
			'greeting' => 'greeting',
			'catalog' => 'stock',
			'handoff' => 'human',
			'price_concern' => 'price_concern',
			default => 'other',
		};
		$status  = 'suggest';
		$route   = 'reply';
		$reply   = 'Puedo ayudarte con productos, rutinas y pedidos de la tienda. ¿Qué te gustaría consultar?';
		$origin  = 'local';
		$guards  = array();
		$sources = array();
		if ( 'handoff' === $topic ) {
			$status = 'handoff';
			$route  = 'handoff';
			$reply  = (string) $config['handoff'];
			$origin = 'escape_hatch';
		} elseif ( 'out_of_scope' === $topic ) {
			$route  = 'decline';
			$intent = 'other';
		} elseif ( 'greeting' === $topic ) {
			$status = 'reply';
			$reply  = (string) $config['greeting'];
		} elseif ( 'price_concern' === $topic ) {
			$route = 'clarify';
			$reply = '¿Qué presupuesto tienes en mente? Puedo ayudarte a comparar opciones.';
		} elseif ( 'catalog' === $topic ) {
			$route = 'clarify';
			$reply = '¿Qué producto deseas consultar?';
		} else {
			$answer = self::asst_answer( $ctx, array( 'question' => $text ) );
			if ( true === $answer['found'] ) {
				$reply     = (string) $answer['entry']['text'];
				$sources[] = array(
					'title'  => (string) $answer['entry']['title'],
					'origin' => 'Conocimiento aprobado',
					'source' => (string) $answer['entry']['source'],
				);
			} else {
				$status = 'handoff';
				$route  = 'handoff';
				$reply  = (string) $config['handoff'];
			}
		}
		if ( 'manual' === $config['mode'] || ! in_array( $channel, $config['channels'], true ) ) {
			$status = 'handoff';
			$route  = 'handoff';
			$reply  = (string) $config['handoff'];
			$guards[] = array(
				'code'       => 'channel_or_mode',
				'label'      => 'Canal o modo restringido',
				'reason'     => 'La versión probada no responde en este canal o está en modo manual.',
				'violations' => array(),
				'discarded'  => null,
			);
		}
		return array(
			'reply'       => array(
				'status' => $status,
				'text'   => $reply,
			),
			'explanation' => array(
				'intent'   => array(
					'key'          => $intent,
					'label'        => $names[ $intent ],
					'origin'       => $origin,
					'origin_label' => 'escape_hatch' === $origin ? 'Salida a asesora' : 'Reglas locales',
				),
				'autonomy' => array(
					'level'  => 'suggest',
					'label'  => 'Sugerencia a la asesora',
					'effect' => 'El asistente redacta una sugerencia y una asesora decide si la envía.',
					'locked' => false,
				),
				'tools'    => 'catalog' === $topic ? array( array( 'name' => 'catalog', 'label' => 'Consulta del catálogo ficticio' ) ) : array(),
				'sources'  => $sources,
				'guards'   => $guards,
				'cost'     => array(
					'minor'         => null,
					'calls'         => 0,
					'input_tokens'  => 0,
					'output_tokens' => 0,
					'complete'      => true,
				),
				'outcome'  => array(
					'status' => $status,
					'route'  => $route,
				),
				'editions' => array(
					'personality' => array(
						'edition' => $persona,
						'version' => (int) $found['personality']['version'],
					),
					'guides'      => array(
						'edition' => $guides,
						'version' => null,
					),
				),
			),
		);
	}

	// ---------------------------------------------------------------------------------------------------------------------
	// Ayudantes.
	// ---------------------------------------------------------------------------------------------------------------------

	/**
	 * Límite de una página, entre 1 y 50.
	 *
	 * @param array<string,mixed> $params Consulta.
	 * @param int                 $default Valor por omisión.
	 */
	private static function asst_limit( array $params, int $default ): int {
		return isset( $params['limit'] ) && ctype_digit( (string) $params['limit'] ) ? max( 1, min( 50, (int) $params['limit'] ) ) : $default;
	}

	/**
	 * Hora UTC en el formato de la aplicación.
	 *
	 * @param int $timestamp Segundos Unix.
	 */
	private static function asst_iso( int $timestamp ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $timestamp );
	}

	/**
	 * Momento con la hora de Bogotá, como lo devuelve el módulo de conocimiento.
	 *
	 * @param int $timestamp Segundos Unix.
	 */
	private static function asst_moment( int $timestamp ): string {
		return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( Entry::ZONE ) )->format( 'c' );
	}

	/**
	 * Día de Bogotá `AAAA-MM-DD`.
	 *
	 * @param int $timestamp Segundos Unix.
	 */
	private static function asst_day( int $timestamp ): string {
		return ( new DateTimeImmutable( '@' . $timestamp ) )->setTimezone( new DateTimeZone( Entry::ZONE ) )->format( 'Y-m-d' );
	}
}

/**
 * Automatizaciones: reglas por evento, seguimiento y acciones de la tienda.
 */
trait ProjectViewsAutomations {
	/** Catálogo de seguimientos (copia del de producción, sin importar servicios reales). */
	private const AUTO_CATALOG = array(
			'cart'            => array(
				'label'   => 'Carrito abandonado',
				'trigger' => 'Dejó productos en el carrito y no pagó.',
				'purpose' => 'cart',
				'delay'   => 60,
			),
			'payment_failed'  => array(
				'label'   => 'Pago fallido',
				'trigger' => 'El pago no se completó.',
				'purpose' => 'payment',
				'delay'   => 30,
			),
			'repurchase'      => array(
				'label'   => 'Recompra',
				'trigger' => 'Pasaron los días de uso de lo que compró.',
				'purpose' => 'replenish',
				'delay'   => 43200,
			),
			'not_bought'      => array(
				'label'   => 'Preguntó y no compró',
				'trigger' => 'Consultó y no compró en las siguientes 20 a 23 horas.',
				'purpose' => 'replenish',
				'delay'   => 1200,
			),
			'welcome'         => array(
				'label'   => 'Bienvenida',
				'trigger' => 'Hizo su primera compra.',
				'purpose' => 'replenish',
				'delay'   => 2880,
			),
			'reactivation'    => array(
				'label'   => 'Reactivación',
				'trigger' => 'Lleva mucho tiempo sin comprar.',
				'purpose' => 'replenish',
				'delay'   => 129600,
			),
			'points_expiring' => array(
				'label'   => 'Puntos por vencer',
				'trigger' => 'Tiene puntos que vencen pronto.',
				'purpose' => 'replenish',
				'delay'   => 20160,
			),
			'birthday'        => array(
				'label'   => 'Cumpleaños',
				'trigger' => 'Es su cumpleaños.',
				'purpose' => 'replenish',
				'delay'   => 15,
			),
			'review'          => array(
				'label'   => 'Reseña',
				'trigger' => 'Recibió su pedido y aún no opinó.',
				'purpose' => 'review',
				'delay'   => 7200,
			),
			'restock'         => array(
				'label'   => 'Reposición',
				'trigger' => 'Un producto que pidió volvió a tener existencias.',
				'purpose' => 'replenish',
				'delay'   => 15,
			),
			'cod'             => array(
				'label'   => 'Contraentrega',
				'trigger' => 'Pidió contraentrega: confirmar antes de enviar.',
				'purpose' => 'shipping',
				'delay'   => 30,
			),
		);
	/** Acciones de extensión (copia de la lista cerrada de producción). */
	private const AUTO_EXTENSIONS = array(
			'workshop'      => array(
				'label'      => 'Taller',
				'capability' => 'bsc_chat_sell',
			),
			'routine'       => array(
				'label'      => 'Rutina',
				'capability' => 'bsc_chat_reply',
			),
			'balance'       => array(
				'label'      => 'Saldo de puntos',
				'capability' => 'bsc_chat_orders',
			),
			'alert'         => array(
				'label'      => 'Alerta',
				'capability' => 'bsc_chat_monitor',
			),
			'delivery_case' => array(
				'label'      => 'Caso de entrega',
				'capability' => 'bsc_chat_orders',
			),
		);

	/**
	 * Lecturas del área Automatizaciones.
	 *
	 * Rutas: `automations`, `followups`, `rules` y `extensions`. `rules` también la lee el calendario de Campañas.
	 *
	 * @param array<string,mixed> $ctx Contexto de la ejecución.
	 * @param string              $path Ruta de producción.
	 * @param array<string,mixed> $params Consulta.
	 * @return array<string,mixed>|null
	 */
	private static function read_automations( array $ctx, string $path, array $params ): ?array {
		return match ( $path ) {
			'automations' => self::auto_list( $ctx ),
			'followups' => self::auto_followups_page( $ctx, $params ),
			'rules' => self::auto_rules( $ctx ),
			'extensions' => self::auto_extensions( $ctx ),
			default => null,
		};
	}

	/**
	 * Las once automatizaciones del catálogo. Carrito y pago encendidas con plantilla aprobada; el resto, apagadas por falta de
	 * plantilla. El embudo del carrito sale de los recordatorios de la tienda; el de pago, de los pedidos pendientes.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,mixed>
	 */
	private static function auto_list( array $ctx ): array {
		$carts   = $ctx['projection']['automations']['cart_reminders'];
		$sent    = (int) ( $carts['sent'] ?? 0 );
		$sales   = 0;
		foreach ( $ctx['data']['carts'] as $cart ) {
			$sales += 'sent' === $cart['reminder']['result'] && null !== $cart['order'] ? 1 : 0;
		}
		$pending = (int) $ctx['projection']['automations']['pending_payment_orders'];
		$on      = array(
			'cart'           => array( 'recordatorio_carrito_ficticio', 1440 ),
			'payment_failed' => array( 'aviso_pago_pendiente_ficticio', 30 ),
		);
		$funnel  = array(
			'cart'           => array( 'sent' => $sent, 'delivered' => $sent, 'replies' => $sales, 'sales' => $sales ),
			'payment_failed' => array( 'sent' => $pending, 'delivered' => $pending, 'replies' => null, 'sales' => null ),
		);
		$items   = array();
		foreach ( self::AUTO_CATALOG as $key => $entry ) {
			$active  = isset( $on[ $key ] );
			$items[] = array(
				'key'             => $key,
				'label'           => $entry['label'],
				'trigger'         => $entry['trigger'],
				'channel'         => 'whatsapp',
				'enabled'         => $active,
				'delay_minutes'   => $active ? $on[ $key ][1] : $entry['delay'],
				'template_name'   => $active ? $on[ $key ][0] : null,
				'template_status' => $active ? 'approved' : null,
				'requires'        => true,
				'can_enable'      => $active,
				'missing'         => $active ? array() : array( 'template_missing' ),
				'funnel'          => $funnel[ $key ] ?? array( 'sent' => null, 'delivered' => null, 'replies' => null, 'sales' => null ),
			);
		}
		return array(
			'version' => 5,
			'items'   => $items,
		);
	}

	/**
	 * Reglas del seguimiento de carrito.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,mixed>
	 */
	private static function auto_rules( array $ctx ): array {
		return array(
			'version'       => 3,
			'cart_enabled'  => true,
			'delay_minutes' => 1440,
			'max_per_cart'  => 1,
			'template_name' => 'recordatorio_carrito_ficticio',
		);
	}

	/**
	 * Acciones de la tienda: las cinco del catálogo, en atención manual (la demostración no las aplica), y lo último hecho.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array<string,mixed>
	 */
	private static function auto_extensions( array $ctx ): array {
		$now     = $ctx['now']->getTimestamp();
		$actions = array();
		foreach ( self::AUTO_EXTENSIONS as $key => $meta ) {
			$actions[] = array(
				'key'        => $key,
				'label'      => $meta['label'],
				'capability' => $meta['capability'],
				'mode'       => 'manual',
			);
		}
		$recent = array();
		$refs   = array();
		foreach ( $ctx['data']['workshops'] as $workshop ) {
			$refs[] = $ctx['ids']['workshop'][ $workshop['id'] ];
		}
		foreach ( array_slice( $refs, 0, 2 ) as $i => $ref ) {
			$recent[] = array(
				'action'    => 'workshop',
				'reference' => $ref,
				'status'    => 'done',
				'at'        => $now - ( $i + 1 ) * 86400,
			);
		}
		return array(
			'enabled' => true,
			'actions' => $actions,
			'recent'  => $recent,
		);
	}

	/**
	 * Trabajos de seguimiento de la tienda ficticia, del más reciente al más antiguo.
	 *
	 * Un trabajo por carrito (su resultado fija el estado y el motivo), uno de aviso por cada pedido pendiente de pago y uno de
	 * confirmación y otro de guía por los últimos pedidos pagados y despachados.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return list<array<string,mixed>>
	 */
	private static function auto_jobs( array $ctx ): array {
		$now     = $ctx['now']->getTimestamp();
		$thread  = array();
		$channel = array();
		foreach ( $ctx['data']['threads'] as $row ) {
			$thread[ $row['customer'] ] = $thread[ $row['customer'] ] ?? $ctx['ids']['thread'][ $row['id'] ];
		}
		foreach ( $ctx['data']['customers'] as $customer ) {
			$channel[ $customer['id'] ] = 'instagram' === $customer['channel'] ? 'instagram' : 'whatsapp';
		}
		$make    = static function ( string $key, string $customer, string $purpose, string $status, string $reason, string $due ) use ( $ctx, $thread, $channel ): array {
			return array(
				'id'        => 'sim-' . substr( hash( 'sha256', $ctx['run']['run_id'] . '|' . $ctx['run']['generation'] . '|followup|' . $key ), 0, 20 ),
				'thread_id' => $thread[ $customer ] ?? null,
				'channel'   => $channel[ $customer ] ?? 'whatsapp',
				'purpose'   => $purpose,
				'status'    => $status,
				'reason'    => $reason,
				'due_at'    => $due,
				'version'   => 1,
			);
		};
		$outcome = array(
			'sent'               => array( 'sent', 'allowed' ),
			'not_due'            => array( 'scheduled', 'allowed' ),
			'skipped_purchased'  => array( 'cancelled', 'commerce_changed' ),
			'skipped_no_consent' => array( 'blocked', 'permission_missing' ),
			'skipped_opt_out'    => array( 'blocked', 'permission_missing' ),
			'skipped_closed'     => array( 'blocked', 'channel_blocked' ),
		);
		$jobs    = array();
		foreach ( $ctx['data']['carts'] as $cart ) {
			$pair   = $outcome[ $cart['reminder']['result'] ] ?? array( 'blocked', 'channel_blocked' );
			$jobs[] = $make( 'cart:' . $cart['id'], $cart['customer'], 'cart', $pair[0], $pair[1], $cart['reminder']['due_at'] );
		}
		$paid  = 0;
		$ship  = 0;
		$stamp = static fn( string $iso ): int => (int) strtotime( $iso );
		foreach ( array_reverse( $ctx['data']['orders'] ) as $order ) {
			$key = 'order:' . $order['number'];
			if ( 'pending_payment' === $order['status'] ) {
				$due    = (string) $order['expires_at'];
				$jobs[] = $make( $key . ':pay', $order['customer'], 'payment', $stamp( $due ) > $now ? 'scheduled' : 'sent', 'allowed', $due );
			} elseif ( 'approved' === $order['payment']['status'] && $paid < 8 ) {
				++$paid;
				$jobs[] = $make( $key . ':pay', $order['customer'], 'payment', 'sent', 'allowed', (string) $order['payment']['approved_at'] );
			}
			if ( null !== $order['delivery']['shipped_at'] && $ship < 8 ) {
				++$ship;
				$jobs[] = $make( $key . ':ship', $order['customer'], 'shipping', 'sent', 'allowed', (string) $order['delivery']['shipped_at'] );
			}
		}
		usort( $jobs, static fn( array $a, array $b ): int => strcmp( $b['due_at'], $a['due_at'] ) ?: strcmp( $a['id'], $b['id'] ) );
		return $jobs;
	}

	/**
	 * Página de trabajos: filtros `channel` y `status`; `cursor` es un desplazamiento; `limit` va de 1 a 50.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $params Consulta.
	 * @return array<string,mixed>
	 */
	private static function auto_followups_page( array $ctx, array $params ): array {
		$limit   = isset( $params['limit'] ) && ctype_digit( (string) $params['limit'] ) ? max( 1, min( 50, (int) $params['limit'] ) ) : 25;
		$offset  = isset( $params['cursor'] ) && ctype_digit( (string) $params['cursor'] ) ? (int) $params['cursor'] : 0;
		$channel = isset( $params['channel'] ) && is_string( $params['channel'] ) ? $params['channel'] : '';
		$status  = isset( $params['status'] ) && is_string( $params['status'] ) ? $params['status'] : '';
		$rows    = array_values(
			array_filter(
				self::auto_jobs( $ctx ),
				static fn( array $job ): bool => ( '' === $channel || $job['channel'] === $channel ) && ( '' === $status || $job['status'] === $status )
			)
		);
		$more    = count( $rows ) > $offset + $limit;
		return array(
			'items'       => array_slice( $rows, $offset, $limit ),
			'next_cursor' => $more ? (string) ( $offset + $limit ) : null,
		);
	}
}

/** Canales, proveedores, auditoría y privacidad de la demostración. */
trait ProjectViewsSettings {
	/**
	 * Lecturas del área Ajustes.
	 *
	 * @param array<string,mixed>  $ctx Contexto de la ejecución.
	 * @param string               $path Ruta de producción sin consulta (`channel-setup`, `providers`, `audit`, `audit/privacy/review`).
	 * @param array<string,string> $params Consulta (o, en `audit/privacy/review`, el cuerpo `email`).
	 * @return array<string,mixed>|null Cuerpo, o null si la ruta no es de esta área.
	 */
	private static function read_settings( array $ctx, string $path, array $params ): ?array {
		return match ( $path ) {
			'channel-setup'        => self::sett_channels( $ctx ),
			'providers'            => self::sett_providers( $ctx ),
			'audit'                => self::sett_audit( $ctx, $params ),
			'audit/privacy/review' => self::sett_review( $ctx, $params ),
			default                => null,
		};
	}

	/**
	 * Lista guiada de activación: la misma lógica que `ChannelChecklist`, con hechos de la simulación.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array{channels:list<array<string,mixed>>,degraded:bool}
	 */
	private static function sett_channels( array $ctx ): array {
		$names = array(
			'whatsapp'  => array( 'whatsapp_account' => 'SIM_CUENTA_WHATSAPP', 'meta_token' => 'SIM_META_TOKEN', 'meta_app' => 'SIM_META_APP', 'meta_verify' => 'SIM_META_VERIFICACION', 'encryption' => 'SIM_CLAVE_CIFRADO' ),
			'instagram' => array( 'instagram_account' => 'SIM_CUENTA_INSTAGRAM', 'meta_ig_token' => 'SIM_META_IG_TOKEN', 'meta_ig_app' => 'SIM_META_IG_APP', 'meta_ig_verify' => 'SIM_META_IG_VERIFICACION', 'encryption' => 'SIM_CLAVE_CIFRADO' ),
			'web'       => array( 'web_enabled' => 'SIM_WEB_ENABLED', 'encryption' => 'SIM_CLAVE_CIFRADO' ),
		);
		$na    = array(
			'whatsapp'  => array(),
			'instagram' => array( 'templates' ),
			'web'       => array( 'webhook', 'templates' ),
		);
		$items = array();
		foreach ( array_column( $ctx['projection']['settings']['channels'], 'channel' ) as $channel ) {
			$settings = array();
			foreach ( $names[ $channel ] as $id => $name ) {
				$settings[] = array(
					'id'    => $id,
					'name'  => $name,
					'state' => 'valid',
				);
			}
			$last  = self::sett_last_inbound( $ctx, $channel );
			$steps = array();
			foreach ( array( 'config', 'webhook', 'templates', 'inbound', 'outbound', 'pause' ) as $id ) {
				if ( 'pause' === $id && 'web' !== $channel ) {
					continue;
				}
				if ( 'config' === $id ) {
					$step             = self::sett_step( 'config', 'done' );
					$step['settings'] = $settings;
				} elseif ( in_array( $id, $na[ $channel ], true ) ) {
					$step = self::sett_step( $id, 'not_applicable' );
				} elseif ( 'inbound' === $id ) {
					$step = null === $last ? self::sett_step( $id, 'pending', 'no_record' ) : self::sett_step( $id, 'done', null, $last );
				} elseif ( 'pause' === $id ) {
					$step = self::sett_step( $id, 'done' );
				} else {
					// Webhook, plantillas y salida: la simulación no habla con Meta ni envía, y la salida está bloqueada.
					$step = self::sett_step( $id, 'pending', 'no_record' );
				}
				$steps[] = $step;
			}
			$open    = array_values( array_filter( $steps, static fn( array $s ): bool => ! in_array( $s['state'], array( 'done', 'not_applicable' ), true ) ) );
			$actions = array( 'config' => 'set_settings', 'webhook' => 'verify_webhook', 'templates' => 'approve_templates', 'inbound' => 'send_test_inbound', 'outbound' => 'send_test_outbound', 'pause' => 'cover_web_pause' );
			$items[] = array(
				'channel'      => $channel,
				'state'        => array() === $open ? 'complete' : 'partial',
				'can_activate' => array() === $open,
				'next'         => array() === $open ? null : array(
					'step'   => $open[0]['id'],
					'action' => $actions[ $open[0]['id'] ],
				),
				'steps'        => $steps,
			);
		}
		return array(
			'channels' => $items,
			'degraded' => false,
		);
	}

	/**
	 * Último mensaje de clienta recibido por el canal en la tienda ficticia.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $channel Canal.
	 */
	private static function sett_last_inbound( array $ctx, string $channel ): ?string {
		$last = null;
		foreach ( $ctx['data']['threads'] as $thread ) {
			if ( $thread['channel'] !== $channel ) {
				continue;
			}
			foreach ( $thread['messages'] as $message ) {
				if ( 'customer' === $message['author'] && ( null === $last || $message['at'] > $last ) ) {
					$last = $message['at'];
				}
			}
		}
		return $last;
	}

	/**
	 * Forma común de un paso de la lista de canales.
	 *
	 * @param string      $id Paso.
	 * @param string      $state Estado.
	 * @param string|null $detail Motivo.
	 * @param string|null $at Momento, UTC.
	 * @return array<string,mixed>
	 */
	private static function sett_step( string $id, string $state, ?string $detail = null, ?string $at = null ): array {
		return array(
			'id'     => $id,
			'state'  => $state,
			'detail' => $detail,
			'at'     => $at,
		);
	}

	/**
	 * Claves de proveedores ficticias: definidas «por el servidor», con terminación inventada y sin valor ni ruta.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array{providers:list<array<string,mixed>>,encryption:array<string,mixed>,file:array<string,mixed>}
	 */
	private static function sett_providers( array $ctx ): array {
		$stamp     = (string) $ctx['data']['meta']['start'];
		$providers = array();
		$n         = 0;
		foreach ( array( 'deepseek', 'openai', 'anthropic', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' ) as $id ) {
			++$n;
			$providers[] = array(
				'id'         => $id,
				'name'       => 'SIM_' . strtoupper( $id ),
				'configured' => true,
				'last4'      => 'SIM' . $n,
				'source'     => 'constant',
				'updated_at' => $stamp,
				'writable'   => false,
				'connected'  => in_array( $id, array( 'deepseek', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' ), true ),
			);
		}
		return array(
			'providers'  => $providers,
			'encryption' => array(
				'name'         => 'SIM_CLAVE_CIFRADO',
				'configured'   => true,
				'source'       => 'constant',
				'updated_at'   => $stamp,
				'usable'       => true,
				'lost'         => false,
				'mismatch'     => false,
				'can_generate' => false,
			),
			'file'       => array(
				'path'     => '',
				'writable' => false,
				'reason'   => '',
			),
		);
	}

	/**
	 * Registro de cambios ficticio, del más nuevo al más antiguo, con los filtros y el cursor del servidor real.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params actor, entity, action, from, to, cursor, limit.
	 * @return array{items:list<array<string,mixed>>,next_cursor:?string,limit:int,privacy:bool}
	 */
	private static function sett_audit( array $ctx, array $params ): array {
		$limit  = isset( $params['limit'] ) && 1 === preg_match( '/^[0-9]{1,3}$/D', $params['limit'] ) ? max( 1, min( 100, (int) $params['limit'] ) ) : 50;
		$before = isset( $params['cursor'] ) && 1 === preg_match( '/^[0-9]{1,18}$/D', $params['cursor'] ) ? (int) $params['cursor'] : null;
		$actor  = isset( $params['actor'] ) && 1 === preg_match( '/^[0-9]{1,10}$/D', $params['actor'] ) ? (int) $params['actor'] : null;
		$entity = $params['entity'] ?? '';
		$action = $params['action'] ?? '';
		$from   = $params['from'] ?? '';
		$to     = $params['to'] ?? '';
		$rows   = array_values(
			array_filter(
				self::sett_log( $ctx ),
				static fn( array $row ): bool => ( null === $before || $row['id'] < $before )
					&& ( null === $actor || $row['actor']['id'] === $actor )
					&& ( '' === $entity || $row['entity'] === $entity || str_starts_with( $row['entity'], $entity . '.' ) )
					&& ( '' === $action || $row['action'] === $action )
					&& ( '' === $from || $row['at'] >= $from )
					&& ( '' === $to || $row['at'] < $to )
			)
		);
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		$last = array() === $rows ? null : $rows[ count( $rows ) - 1 ]['id'];
		return array(
			'items'       => $rows,
			'next_cursor' => $more && null !== $last ? (string) $last : null,
			'limit'       => $limit,
			'privacy'     => true,
		);
	}

	/**
	 * Todas las filas del registro, nuevas primero. Los identificadores crecen con el tiempo.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return list<array<string,mixed>>
	 */
	private static function sett_log( array $ctx ): array {
		$data  = $ctx['data'];
		$start = new DateTimeImmutable( $data['meta']['start'] );
		$now   = $ctx['now'] instanceof DateTimeImmutable ? $ctx['now'] : $start;
		$iso   = static fn( DateTimeImmutable $t ): string => $t->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' );
		$ago   = static fn( string $span ): string => $iso( $start->modify( '-' . $span ) );
		$user  = array();
		foreach ( $data['team'] as $member ) {
			$user[ $member['id'] ] = array(
				'id'   => self::team_user_id( $member['id'] ),
				'name' => $member['name'],
			);
		}
		$boss = $data['team'][0]['id'];
		$rows = array(
			array( $ago( '6 days 2 hours' ), $boss, 'config', 'draft.saved', null ),
			array( $ago( '6 days' ), $boss, 'config', 'published', null ),
			array( $ago( '3 days' ), $data['team'][1]['id'], 'channel', 'paused', null ),
			array( $iso( $start->modify( '-3 days' )->modify( '+2 hours' ) ), $data['team'][1]['id'], 'channel', 'resumed', null ),
			array( $ago( '2 days 3 hours' ), $boss, 'privacy', 'review.requested', null ),
			array( $ago( '2 days 2 hours' ), $boss, 'privacy', 'export.requested', null ),
			array( $ago( '2 days 1 hour' ), $boss, 'privacy', 'export.ready', null ),
			array( $ago( '2 days' ), $boss, 'privacy', 'export.downloaded', null ),
		);
		$owner = array();
		foreach ( $data['threads'] as $thread ) {
			$owner[ $thread['order'] ?? 0 ] = $thread['owner'];
			if ( null !== $thread['owner'] ) {
				$opened = ( new DateTimeImmutable( $thread['opened_at'] ) )->modify( '+5 minutes' );
				$rows[] = array( $iso( $opened ), $boss, 'thread', 'assigned', null );
			}
		}
		foreach ( $data['orders'] as $order ) {
			if ( null !== $order['refund'] ) {
				$ref    = $ctx['ids']['order'][ (string) $order['number'] ] ?? null;
				$rows[] = array( $order['refund']['at'], $owner[ $order['number'] ] ?? $data['team'][1]['id'], 'order', 'refund.recorded', $ref );
			}
		}
		$me = array(
			'id'   => (int) ( $ctx['actor'] ?? 0 ),
			'name' => 'Tú (sesión de demostración)',
		);
		foreach ( $ctx['state']['paused'] ?? array() as $channel => $paused ) {
			if ( true === $paused ) {
				$rows[] = array( $iso( $now ), 'me', 'channel', 'paused', null );
			}
		}
		foreach ( $ctx['state']['threads'] ?? array() as $entry ) {
			if ( ( $entry['resolved'] ?? false ) === true ) {
				$rows[] = array( $iso( $now ), 'me', 'thread', 'resolved', null );
			}
		}
		foreach ( $ctx['state']['campaigns'] ?? array() as $campaign => $entry ) {
			$ref    = $ctx['ids']['campaign'][ $campaign ] ?? null;
			$rows[] = array( $iso( $now ), 'me', 'campaign', (string) ( $entry['status'] ?? 'scheduled' ), $ref );
		}
		foreach ( $ctx['state']['payments'] ?? array() as $payment ) {
			$rows[] = array( (string) ( $payment['at'] ?? $iso( $now ) ), 'me', 'order', 'payment.prepared', isset( $payment['ref'] ) ? (string) $payment['ref'] : null );
		}
		$limit = $iso( $now );
		$rows  = array_values( array_filter( $rows, static fn( array $row ): bool => $row[0] <= $limit ) );
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a[0], $b[0] ) );
		$log = array();
		foreach ( $rows as $index => $row ) {
			$log[] = array(
				'id'      => $index + 1,
				'at'      => $row[0],
				'actor'   => 'me' === $row[1] ? $me : $user[ $row[1] ],
				'entity'  => $row[2],
				'action'  => $row[3],
				'ref'     => $row[4],
				'version' => 1,
			);
		}
		return array_reverse( $log );
	}

	/**
	 * Revisión de los datos de una clienta ficticia: solo cuenta, nunca muestra mensajes. Ni exporta ni borra.
	 *
	 * @param array<string,mixed>  $ctx Contexto.
	 * @param array<string,string> $params `email` de la clienta.
	 * @return array{found:bool,total:int,truncated:bool,counts:list<array{label:string,count:int}>,version:string}
	 */
	private static function sett_review( array $ctx, array $params ): array {
		$email    = strtolower( trim( (string) ( $params['email'] ?? '' ) ) );
		$customer = null;
		foreach ( $ctx['data']['customers'] as $candidate ) {
			if ( strtolower( $candidate['email'] ) === $email ) {
				$customer = $candidate;
			}
		}
		if ( null === $customer ) {
			return array(
				'found'     => false,
				'total'     => 0,
				'truncated' => false,
				'counts'    => array(),
				'version'   => substr( hash( 'sha256', 'none' ), 0, 16 ),
			);
		}
		$count = array(
			'Conversaciones' => 0,
			'Mensajes'       => 0,
			'Pedidos'        => 0,
			'Bolsas'         => 0,
		);
		foreach ( $ctx['data']['threads'] as $thread ) {
			if ( $thread['customer'] === $customer['id'] ) {
				++$count['Conversaciones'];
				$count['Mensajes'] += count( $thread['messages'] );
			}
		}
		foreach ( $ctx['data']['orders'] as $order ) {
			$count['Pedidos'] += $order['customer'] === $customer['id'] ? 1 : 0;
		}
		foreach ( $ctx['data']['carts'] as $cart ) {
			$count['Bolsas'] += ( $cart['customer'] ?? '' ) === $customer['id'] ? 1 : 0;
		}
		ksort( $count, SORT_STRING );
		$counts = array();
		$total  = 0;
		foreach ( $count as $label => $n ) {
			if ( $n > 0 ) {
				$counts[] = array(
					'label' => $label,
					'count' => $n,
				);
				$total   += $n;
			}
		}
		return array(
			'found'     => $total > 0,
			'total'     => $total,
			'truncated' => false,
			'counts'    => $counts,
			'version'   => substr( hash( 'sha256', $ctx['ids']['customer'][ $customer['id'] ] . '#' . $total ), 0, 16 ),
		);
	}
}

/** Equipo, horarios y reparto de la demostración. */
trait ProjectViewsTeam {
	/**
	 * Lecturas del área Equipo.
	 *
	 * @param array<string,mixed>  $ctx Contexto de la ejecución.
	 * @param string               $path Ruta de producción sin consulta (`team`).
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>|null Cuerpo, o null si la ruta no es de esta área.
	 */
	private static function read_team( array $ctx, string $path, array $params ): ?array {
		return 'team' === $path ? self::team_roster( $ctx ) : null;
	}

	/**
	 * Número de persona estable y sin relación con usuarios reales de WordPress (rango 9001…).
	 *
	 * @param string $id Clave del equipo ficticio (`a1`…).
	 */
	private static function team_user_id( string $id ): int {
		return 9000 + (int) preg_replace( '/\D+/', '', $id );
	}

	/**
	 * Hilos con la superposición de la sesión (responsable y estado) aplicada.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return list<array<string,mixed>>
	 */
	private static function team_threads( array $ctx ): array {
		$known   = array_column( $ctx['data']['team'], 'id' );
		$overlay = $ctx['state']['threads'] ?? array();
		$threads = array();
		foreach ( $ctx['data']['threads'] as $thread ) {
			$change = $overlay[ $thread['id'] ] ?? array();
			if ( array_key_exists( 'owner', $change ) && ( null === $change['owner'] || in_array( $change['owner'], $known, true ) ) ) {
				$thread['owner'] = $change['owner'];
			}
			if ( isset( $change['state'] ) && is_string( $change['state'] ) ) {
				$thread['state'] = $change['state'];
			}
			$threads[] = $thread;
		}
		return $threads;
	}

	/**
	 * Horario ficticio de cada persona: supervisión de lunes a viernes, dos turnos partidos y un turno completo.
	 *
	 * @return array<string,array{days:list<int>,from:string,to:string}>
	 */
	private static function team_plans(): array {
		return array(
			'a1' => array( 'days' => array( 1, 2, 3, 4, 5 ), 'from' => '08:00', 'to' => '17:00' ),
			'a2' => array( 'days' => array( 1, 2, 3, 4, 5, 6 ), 'from' => '08:00', 'to' => '14:00' ),
			'a3' => array( 'days' => array( 1, 2, 3, 4, 5, 6 ), 'from' => '14:00', 'to' => '21:00' ),
			'a4' => array( 'days' => array( 1, 2, 3, 4, 5, 6 ), 'from' => '08:00', 'to' => '21:00' ),
		);
	}

	/**
	 * Personas, horarios y esperas. Las cifras de carga y cola salen de los hilos de la sesión.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @return array{settings:array<string,mixed>,members:list<array<string,mixed>>,review:array<string,mixed>}
	 */
	private static function team_roster( array $ctx ): array {
		$zone    = (string) $ctx['data']['meta']['timezone'];
		$now     = ( $ctx['now'] instanceof DateTimeImmutable ? $ctx['now'] : new DateTimeImmutable( $ctx['data']['meta']['start'] ) )->setTimezone( new DateTimeZone( $zone ) );
		$day     = (int) $now->format( 'N' );
		$minute  = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
		// Estados de la cola de atención, los mismos de la proyección de la tienda ficticia.
		$queue   = array( 'waiting', 'human', 'paused' );
		$open    = array();
		$waiting = array();
		foreach ( self::team_threads( $ctx ) as $thread ) {
			if ( ! in_array( $thread['state'], $queue, true ) ) {
				continue;
			}
			if ( null !== $thread['owner'] ) {
				$open[ $thread['owner'] ] = ( $open[ $thread['owner'] ] ?? 0 ) + 1;
			} else {
				$waiting[] = (string) ( $thread['waiting_since'] ?? $thread['last_at'] );
			}
		}
		$plans   = self::team_plans();
		$members = array();
		$on_duty = 0;
		foreach ( $ctx['data']['team'] as $member ) {
			$plan    = $plans[ $member['id'] ] ?? array( 'days' => array(), 'from' => '08:00', 'to' => '17:00' );
			$windows = array();
			foreach ( $plan['days'] as $d ) {
				$windows[] = $d . ' ' . $plan['from'] . '-' . $plan['to'];
			}
			$from    = (int) substr( $plan['from'], 0, 2 ) * 60 + (int) substr( $plan['from'], 3, 2 );
			$to      = (int) substr( $plan['to'], 0, 2 ) * 60 + (int) substr( $plan['to'], 3, 2 );
			$duty    = in_array( $day, $plan['days'], true ) && $minute >= $from && $minute < $to;
			$on_duty += $duty ? 1 : 0;
			$members[] = array(
				'user_id'    => self::team_user_id( $member['id'] ),
				'name'       => $member['name'],
				'timezone'   => $zone,
				'available'  => true,
				'configured' => true,
				'windows'    => $windows,
				'on_duty'    => $duty,
				'load'       => $open[ $member['id'] ] ?? 0,
			);
		}
		sort( $waiting );
		return array(
			'settings' => array(
				'auto_assign'      => true,
				'max_wait_seconds' => 900,
			),
			'members'  => $members,
			'review'   => array(
				'waiting'        => count( $waiting ),
				'oldest_seconds' => array() === $waiting ? null : max( 0, $now->getTimestamp() - ( new DateTimeImmutable( $waiting[0] ) )->getTimestamp() ),
				'on_duty'        => $on_duty,
			),
		);
	}
}

/**
 * Proyección de la tienda ficticia de una ejecución a las vistas de producción (SIM09) y comandos que la modifican.
 *
 * Una sección abierta en demostración pide la misma ruta de producción que pediría en la tienda (`threads`, `reports/demand`...);
 * este objeto la contesta con los datos de la ejecución (`SeedShop`) y los comandos ya aplicados, nunca con WooCommerce, la base
 * comercial ni un proveedor. Los comandos son una lista cerrada, se registran como eventos de la ejecución (con `event_id` y
 * versión, como SIM02) y cambian solo su estado y sus adaptadores falsos.
 *
 * Estado = tienda ficticia + superposición de comandos (`pause`, hilos, campañas, pagos de prueba). La superposición se reconstruye
 * desde los resultados de los eventos `demo_command`: no hay otra memoria, así que borrar la ejecución borra la demostración.
 *
 * @package BSC\Chat
 */
final class ProjectViews {
	use ProjectViewsConversations;
	use ProjectViewsCampaigns;
	use ProjectViewsReports;
	use ProjectViewsAssistant;
	use ProjectViewsAutomations;
	use ProjectViewsSettings;
	use ProjectViewsTeam;

	/** Comandos de la demostración. Todo lo demás está desactivado con su motivo. */
	public const COMMANDS = array( 'pause', 'thread_take', 'thread_resolve', 'thread_resume', 'thread_read', 'campaign_schedule', 'campaign_cancel', 'payment_prepare' );
	/** Canales que se pueden pausar. */
	private const CHANNELS = array( 'web', 'whatsapp', 'instagram' );

	/**
	 * Tamaño de la tienda de la ejecución: sale del evento de carga (`seed.<tamaño>.g<generación>`).
	 *
	 * @param list<array<string,mixed>> $events Eventos de la ejecución.
	 * @throws OperationRejected Si el mundo no se cargó.
	 */
	private static function size( array $events ): string {
		return 1 === preg_match( '/^seed\.(min|full)\.g[0-9]+$/D', (string) ( $events[0]['event_id'] ?? '' ), $found ) ? $found[1] : throw new OperationRejected( 'conflict' );
	}

	/**
	 * Contexto de proyección de una ejecución.
	 *
	 * @param Run     $run Ejecución viva de la persona.
	 * @param int     $actor Persona autenticada.
	 * @param Closure $shop Fuente de la tienda ficticia: (array $info, string $size) => data, projection, expected, ids, scenario. La
	 *                      aporta el adaptador HTTP (esta capa no importa Infrastructure).
	 * @return array<string,mixed>
	 * @throws OperationRejected Si la ejecución no se cargó o ya no existe.
	 */
	public static function context( Run $run, int $actor, Closure $shop ): array {
		$events = $run->events( 0 );
		$info   = $run->describe();
		$base   = $shop( $info, self::size( $events ) );
		$ctx = array(
			'data'       => $base['data'],
			'projection' => $base['projection'],
			'expected'   => $base['expected'],
			'scenario'   => $base['scenario'],
			'ids'        => $base['ids'],
			'state'      => self::fold( $events ),
			'now'        => new DateTimeImmutable( $info['now'] ),
			'run'        => array_diff_key( $info, array( 'effects' => 1 ) ),
			'actor'      => $actor,
		);
		// Las pruebas antiguas pueden cargar esta proyección sin la clase de práctica.
		foreach ( $events as $event ) {
			if ( 'practice' === ( $event['kind'] ?? '' ) ) {
				return self::with_practice_threads( $ctx, $events );
			}
		}
		return $ctx;
	}

	/**
	 * Añade una conversación independiente por canal de práctica con historial.
	 * Los mensajes del diario son incrementales y el reinicio descarta los anteriores.
	 *
	 * @param array<string,mixed>             $ctx Contexto de la tienda ficticia.
	 * @param list<array<string,mixed>>       $events Diario de la ejecución.
	 * @return array<string,mixed>
	 */
	private static function with_practice_threads( array $ctx, array $events ): array {
		$states = PracticeSession::states( $events );
		$times  = array();
		foreach ( $events as $event ) {
			if ( 'practice' !== ( $event['kind'] ?? '' ) || ! isset( $event['result']['story']['channel'] ) ) {
				continue;
			}
			$story   = $event['result']['story'];
			$channel = $story['channel'];
			if ( ! empty( $event['result']['reset'] ) ) {
				$times[ $channel ] = array();
			}
			foreach ( $story['messages'] ?? array() as $message ) {
				$times[ $channel ][] = (string) $event['at'];
			}
		}
		$labels = array( 'whatsapp' => 'WhatsApp', 'instagram' => 'Instagram', 'web' => 'Web' );
		foreach ( $states as $channel => $story ) {
			if ( ! isset( $labels[ $channel ] ) || empty( $story['messages'] ) ) {
				continue;
			}
			$local = 'practice-' . $channel;
			if ( isset( $ctx['ids']['thread'][ $local ] ) || isset( $ctx['ids']['customer'][ $local ] ) ) {
				continue;
			}
			$ctx['practice_threads'][ $local ] = $story;
			foreach ( array( 'thread', 'customer' ) as $kind ) {
				$ctx['ids'][ $kind ][ $local ] = 'sim-' . substr( hash( 'sha256', $ctx['run']['run_id'] . '|' . $ctx['run']['generation'] . '|' . $kind . '|' . $local ), 0, 20 );
			}
			$messages = array();
			foreach ( $story['messages'] as $i => $message ) {
				$from = (string) $message['from'];
				$internal = in_array( $from, array( 'note', 'system' ), true );
				$messages[] = array(
					'seq'      => $i + 1,
					'author'   => $from,
					'kind'     => 'note' === $from ? 'note' : 'text',
					'body'     => (string) $message['text'],
					'delivery' => $internal ? 'internal' : 'delivered',
					'at'       => $times[ $channel ][ $i ] ?? self::conv_now( $ctx ),
				);
			}
			$first = $messages[0]['at'];
			$last  = $messages[ count( $messages ) - 1 ]['at'];
			$owner = $story['owner'] ?? 'bot';
			$state = match ( $owner ) {
				'waiting' => 'waiting',
				'agent'   => 'human',
				default   => 'bot',
			};
			$ctx['data']['customers'][] = array(
				'id' => $local, 'name' => 'Práctica ' . $labels[ $channel ],
				'phone' => '', 'email' => '', 'city' => '', 'shipping_fee_cop' => 0,
				'channel' => $channel, 'skin' => '', 'birthday' => '', 'story' => '',
				'consent_marketing' => false, 'joined_at' => $first, 'opted_out_at' => null,
				'first_order_at' => null, 'cohort' => null, 'paid_orders' => 0, 'points_balance' => 0,
			);
			$ctx['data']['threads'][] = array(
				'id' => $local, 'customer' => $local, 'channel' => $channel,
				'state' => $state, 'owner' => 'human' === $state ? 'me' : null,
				'reason' => isset( $story['desk'] ) ? 'bsc_' . $story['desk'] : ( 'waiting' === $state ? 'Solicitud de asesora' : '' ), 'order' => null,
				'opened_at' => $first, 'last_at' => $last, 'waiting_since' => 'waiting' === $state ? $last : null,
				'unread' => 0, 'version' => count( $messages ), 'messages' => $messages,
			);
		}
		return $ctx;
	}

	/**
	 * Superposición de comandos: se reconstruye en orden desde el resultado de cada evento aceptado.
	 *
	 * @param list<array<string,mixed>> $events Eventos de la ejecución.
	 * @return array{paused:array<string,bool>,threads:array<string,array<string,mixed>>,campaigns:array<string,array<string,mixed>>,payments:list<array<string,mixed>>}
	 */
	public static function fold( array $events ): array {
		$state = array(
			'paused'    => array(),
			'threads'   => array(),
			'campaigns' => array(),
			'payments'  => array(),
		);
		foreach ( $events as $event ) {
			$delta = 'demo_command' === ( $event['kind'] ?? '' ) && is_array( $event['result'] ?? null ) ? ( $event['result']['delta'] ?? null ) : null;
			if ( is_array( $delta ) ) {
				$state = self::apply_delta( $state, $delta );
			}
		}
		return $state;
	}

	/**
	 * Cuerpo de producción de una ruta, calculado desde la ejecución.
	 *
	 * @param array<string,mixed>  $ctx Contexto de `context()`.
	 * @param string               $path Ruta de producción sin consulta (`threads`, `reports/demand`...).
	 * @param array<string,string> $params Consulta.
	 * @return array<string,mixed>
	 * @throws OperationRejected `not_found` si ninguna área proyecta la ruta.
	 */
	public static function read( array $ctx, string $path, array $params ): array {
		foreach ( array( 'read_home', 'read_conversations', 'read_campaigns', 'read_reports', 'read_assistant', 'read_automations', 'read_settings', 'read_team' ) as $area ) {
			$body = self::$area( $ctx, $path, $params );
			if ( null !== $body ) {
				return $body;
			}
		}
		throw new OperationRejected( 'not_found' );
	}

	/**
	 * Aplica un comando como evento de la ejecución. Devuelve la vista del evento; su `result.reply` es el cuerpo que la operación
	 * de producción equivalente habría devuelto, y `result.delta` lo que cambia en la superposición.
	 *
	 * @param Run                 $run Ejecución viva.
	 * @param array<string,mixed> $ctx Contexto antes del comando.
	 * @param array<string,mixed> $body Cuerpo validado por la ruta.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el comando no corresponde a los datos de la ejecución.
	 */
	public static function command( Run $run, array $ctx, array $body ): array {
		$command = (string) $body['command'];
		// La historia se modifica desde Practicar. Las acciones comerciales de la bandeja no la alteran.
		$thread = array_search( (string) ( $body['thread'] ?? '' ), $ctx['ids']['thread'] ?? array(), true );
		if ( 'thread_read' !== $command && false !== $thread && isset( $ctx['practice_threads'][ $thread ] ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( ! in_array( $command, self::COMMANDS, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$plan = match ( $command ) {
			'pause'                                                  => self::plan_pause( $body ),
			'thread_take', 'thread_resolve', 'thread_resume', 'thread_read' => self::plan_thread( $ctx, $command, $body ),
			'payment_prepare'                                        => self::plan_payment( $ctx, $body, $run->id() ),
			default                                                  => self::plan_campaign( $ctx, $command, $body ),
		};
		return $run->submit(
			(string) $body['event_id'],
			(int) $body['expected_version'],
			(string) $body['role'],
			'demo_command',
			$plan['data'],
			static function ( array $slots, array $event ) use ( $ctx, $plan ): array {
				$sim = array();
				if ( isset( $plan['order'] ) ) {
					// Único adaptador que toca un pago de prueba: el libro de pedidos falso de ESTA ejecución.
					$sim['order'] = $slots['woo']->place( 'demo-' . $plan['order']['key'], $plan['order']['lines'] )['id'];
				}
				$after          = $ctx;
				$after['state'] = self::apply_delta( $ctx['state'], $plan['delta'] );
				return array(
					'delta' => $plan['delta'],
					'reply' => $plan['reply']( $after, $event ),
					'sim'   => $sim,
				);
			}
		);
	}

	/**
	 * Aplica un cambio a la superposición. Lo comparten `fold()` (al reconstruir) y los comandos (para contestar con el estado nuevo).
	 *
	 * @param array<string,mixed> $state Superposición.
	 * @param array<string,mixed> $delta Cambio de un comando.
	 * @return array<string,mixed>
	 */
	private static function apply_delta( array $state, array $delta ): array {
		foreach ( $delta['paused'] ?? array() as $channel => $paused ) {
			$state['paused'][ $channel ] = true === $paused;
		}
		foreach ( array( 'threads', 'campaigns' ) as $group ) {
			foreach ( $delta[ $group ] ?? array() as $local => $row ) {
				$state[ $group ][ $local ] = (array) $row + ( $state[ $group ][ $local ] ?? array() );
			}
		}
		foreach ( $delta['payments'] ?? array() as $row ) {
			$state['payments'][] = $row;
		}
		return $state;
	}

	/**
	 * Pausa o reanuda un canal. Solo cambia el estado de la ejecución: no escribe en la tienda ni en un proveedor.
	 *
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si falta el canal.
	 */
	private static function plan_pause( array $body ): array {
		$channel = (string) ( $body['channel'] ?? '' );
		if ( ! in_array( $channel, self::CHANNELS, true ) || ! isset( $body['paused'] ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return array(
			'data'  => array( 'command' => 'pause', 'channel' => $channel, 'paused' => true === $body['paused'] ),
			'delta' => array( 'paused' => array( $channel => true === $body['paused'] ) ),
			'reply' => static fn(): array => array( 'channel' => $channel, 'paused' => true === $body['paused'] ),
		);
	}

	/**
	 * Toma, reanuda, resuelve o marca como leído un hilo de la tienda ficticia.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $command Comando.
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el hilo no existe en la ejecución.
	 */
	private static function plan_thread( array $ctx, string $command, array $body ): array {
		$opaque = (string) ( $body['thread'] ?? '' );
		$local  = array_search( $opaque, $ctx['ids']['thread'], true );
		if ( false === $local ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$local = (string) $local;
		$over  = $ctx['state']['threads'][ $local ] ?? array();
		$n     = (int) ( $over['n'] ?? 0 ) + 1;
		$row   = match ( $command ) {
			'thread_take'    => array( 'state' => 'human', 'owner' => 'me', 'resolved' => false, 'n' => $n ),
			'thread_resume'  => array( 'state' => 'bot', 'resolved' => false, 'n' => $n ),
			'thread_resolve' => array( 'resolved' => true, 'n' => $n ),
			default          => array( 'read' => true ),
		};
		return array(
			'data'  => array( 'command' => $command, 'thread' => $opaque ),
			'delta' => array( 'threads' => array( $local => $row ) ),
			'reply' => static fn( array $after ): array => 'thread_read' === $command ? array( 'thread_id' => $opaque ) : self::read( $after, 'threads/' . $opaque, array() ),
		);
	}

	/**
	 * Prepara un pago de prueba de la bolsa de un hilo: reserva un pedido en el libro falso de la ejecución y deja una referencia.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param array<string,mixed> $body Cuerpo.
	 * @param string              $run_id Identificador de la ejecución.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si el hilo no existe o su bolsa está vacía.
	 */
	private static function plan_payment( array $ctx, array $body, string $run_id ): array {
		$opaque = (string) ( $body['thread'] ?? '' );
		$local  = array_search( $opaque, $ctx['ids']['thread'], true );
		if ( false === $local ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$cart = self::read( $ctx, 'threads/' . $opaque . '/cart', array() );
		if ( array() === $cart['lines'] || $cart['subtotal_cents'] < 100 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$ref   = 'SIM-' . strtoupper( substr( hash( 'sha256', $run_id . '|' . $opaque . '|' . count( $ctx['state']['payments'] ) ), 0, 8 ) );
		$lines = array();
		foreach ( $cart['lines'] as $line ) {
			$lines[] = array( 'sku' => 'DEMO', 'qty' => (int) $line['quantity'], 'price_cop' => intdiv( (int) $line['total_cents'], 100 * max( 1, (int) $line['quantity'] ) ) );
		}
		$at  = $ctx['now']->format( Run::FORMAT );
		$row = array( 'thread' => (string) $local, 'amount_cop' => intdiv( (int) $cart['subtotal_cents'], 100 ), 'at' => $at, 'ref' => $ref );
		return array(
			'data'  => array( 'command' => 'payment_prepare', 'thread' => $opaque ),
			'delta' => array( 'payments' => array( $row ), 'threads' => array( (string) $local => array( 'n' => (int) ( $ctx['state']['threads'][ (string) $local ]['n'] ?? 0 ) + 1 ) ) ),
			'order' => array( 'key' => $ref, 'lines' => $lines ),
			'reply' => static fn( array $after ): array => array(
				'link_id'      => $ref,
				'expires_at'   => $ctx['now']->modify( '+1 day' )->format( Run::FORMAT ),
				'cart_version' => (int) self::read( $after, 'threads/' . $opaque . '/cart', array() )['version'],
			),
		);
	}
	/**
	 * Programa o cancela una campaña de la demostración. Solo cambia la superposición de la ejecución: no crea trabajos ni toca un canal.
	 *
	 * @param array<string,mixed> $ctx Contexto.
	 * @param string              $command `campaign_schedule` o `campaign_cancel`.
	 * @param array<string,mixed> $body Cuerpo.
	 * @return array<string,mixed>
	 * @throws OperationRejected `invalid_request` si no existe; `conflict` si la versión o el estado no lo permiten.
	 */
	private static function plan_campaign( array $ctx, string $command, array $body ): array {
		$opaque = (string) ( $body['campaign'] ?? '' );
		$local  = self::camp_local( $ctx, $opaque );
		$status = null === $local ? null : self::camp_status( $ctx, $local );
		if ( null === $local || null === $status ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$verb = 'campaign_schedule' === $command ? 'schedule' : 'cancel';
		$seen = (int) ( $body['version'] ?? 0 );
		if ( $seen > 0 && $seen !== $status['version'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$allow = self::camp_allows( $status['state'], $verb );
		if ( 'conflict' === $allow ) {
			throw new OperationRejected( 'conflict' );
		}
		$repeated = 'idempotent' === $allow;
		return array(
			'data'  => array( 'command' => $command, 'campaign' => $opaque ),
			'delta' => $repeated ? array() : array( 'campaigns' => array( $local => array( 'status' => 'schedule' === $verb ? 'scheduled' : 'cancelled', 'at' => $ctx['now']->format( Run::FORMAT ) ) ) ),
			'reply' => static fn( array $after ): array => self::camp_result( $after, $local, $verb, $repeated ) ?? array(),
		);
	}
}
