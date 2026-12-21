<?php
/**
 * CAN05: recuperación incremental del historial de un hilo al reconectar.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use Closure;
use Throwable;

/**
 * Devuelve lo ocurrido en un hilo desde un cursor opaco, ligado a equipo, persona e hilo.
 *
 * Lee solo por `InboxQueries::history`, así que hereda la autorización vigente (un permiso retirado corta la lectura
 * con el mismo error de siempre) y nunca incluye notas privadas ni avisos internos. Cada respuesta incluye un solape
 * de secuencias por debajo del cursor para que los acuses (entregado, leído, fallido) de lo ya mostrado lleguen de nuevo;
 * quien la aplique une por secuencia y el estado de entrega nunca retrocede. Un cursor ausente, alterado, de otra
 * persona u otro hilo, o una distancia mayor que el presupuesto, produce una instantánea de lo más reciente con
 * `snapshot` y, si quedó historia intermedia fuera, `gap`. Nunca promete historial que el propio registro no conserva.
 *
 * Los acuses de mensajes antiguos no dependen del solape: el cursor lleva también la posición del registro de cambios, y los
 * mensajes cuyo estado de entrega cambió desde entonces se envían de nuevo aunque estén muy por debajo del cursor, leídos por la
 * misma lectura autorizada.
 */
final class SyncConversation {
	/** Secuencias por debajo del cursor que se envían de nuevo además de los cambios de entrega (red de seguridad). */
	public const OVERLAP = 20;
	/** Páginas de la lectura autorizada que se recorren como máximo. */
	public const MAX_PAGES = 4;
	/** Tamaño de cada página interna. */
	public const PAGE = 50;

	/**
	 * Recibe el lector autorizado y la llave de firma de cursores.
	 *
	 * @param InboxQueries $queries Proyecciones autorizadas.
	 * @param string       $key Llave de firma (la misma de los demás cursores).
	 * @param Closure|null $deliveries Recibe equipo, hilo y último cambio recuperado (o null) y devuelve `head`, `sequences` y `truncated`.
	 */
	public function __construct( private readonly InboxQueries $queries, #[\SensitiveParameter] private readonly string $key, private readonly ?Closure $deliveries = null ) {}

	/**
	 * Recupera lo posterior al cursor.
	 *
	 * @param Actor       $actor Persona autorizada.
	 * @param string      $thread Hilo.
	 * @param string|null $cursor Cursor opaco anterior; null o vacío pide instantánea.
	 * @return array<string,mixed> `items` ascendentes, `cursor`, `snapshot`, `gap`.
	 */
	public function handle( Actor $actor, string $thread, ?string $cursor ): array {
		$state    = null === $cursor || '' === $cursor || 'start' === $cursor ? null : $this->decode( $cursor, $actor, $thread );
		$after    = null === $state ? null : $state[0];
		$floor    = null === $after ? 0 : max( 0, $after - self::OVERLAP );
		// El punto del registro se toma antes de leer mensajes: lo que cambie durante la lectura se repite en la próxima, nunca se pierde.
		$changes  = $this->delivery_changes( $actor, $thread, null === $state ? null : $state[1] );
		$found    = array();
		$before   = null;
		$reached  = false;
		$complete = false;
		$pages    = null === $after ? 1 : self::MAX_PAGES;
		for ( $page = 0; $page < $pages; ++$page ) {
			$result = $this->queries->history( $actor, $thread, $before, self::PAGE );
			foreach ( $result['items'] as $item ) {
				if ( $item['sequence'] > $floor ) {
					$found[ $item['sequence'] ] = $item;
				} else {
					$reached = true;
				}
			}
			if ( ! isset( $result['next_cursor'] ) ) {
				$complete = true;
				break;
			}
			if ( $reached ) {
				break;
			}
			$before = (int) $result['next_cursor'];
		}
		// Cambios de entrega de mensajes por debajo del piso: se leen por la lectura autorizada, uno a uno por secuencia.
		if ( null !== $after && ! $changes['truncated'] ) {
			foreach ( $changes['sequences'] as $sequence ) {
				if ( $sequence > $floor || isset( $found[ $sequence ] ) ) {
					continue;
				}
				$one = $this->queries->history( $actor, $thread, $sequence + 1, 1 )['items'][0] ?? null;
				if ( is_array( $one ) && $sequence === $one['sequence'] ) {
					$found[ $sequence ] = $one;
				}
			}
		}
		ksort( $found );
		$items = array_values( $found );
		$head  = null === $after ? 0 : $after;
		foreach ( $items as $item ) {
			$head = max( $head, $item['sequence'] );
		}
		// Con cursor válido, alcanzar el piso o el inicio del hilo garantiza que no falta nada. Sin él, o sin alcanzarlo, hay instantánea.
		$linked   = null !== $after && ! $changes['truncated'] && ( $reached || $complete );
		$response = array(
			'items'    => $items,
			'cursor'   => $this->encode( $head, $changes['head'], $actor, $thread ),
			'snapshot' => ! $linked,
		);
		if ( ! $linked && ! $complete ) {
			// Lo anterior a lo devuelto se pagina con la lectura de siempre; solo es un hueco si había un cursor que no se pudo enlazar.
			$response['next_cursor'] = (string) ( array() === $items ? 1 : $items[0]['sequence'] );
			if ( null !== $cursor && '' !== $cursor && 'start' !== $cursor ) {
				$response['gap'] = true;
			}
		}
		return $response;
	}

	/**
	 * Firma la secuencia con equipo, persona e hilo.
	 *
	 * @param int    $sequence Última secuencia visible.
	 * @param int    $change Último cambio del registro ya recuperado.
	 * @param Actor  $actor Persona.
	 * @param string $thread Hilo.
	 */
	private function encode( int $sequence, int $change, Actor $actor, string $thread ): string {
		$data = $sequence . '.' . $change;
		return $data . '.' . hash_hmac( 'sha256', $this->scope( $actor, $thread ) . ':' . $data, $this->key );
	}

	/**
	 * Cambios de entrega desde el punto dado. Sin lector, o si falla, no hay cambios y el solape de secuencias es el respaldo.
	 *
	 * @param Actor    $actor Persona.
	 * @param string   $thread Hilo.
	 * @param int|null $after Último cambio recuperado.
	 * @return array{head:int,sequences:list<int>,truncated:bool}
	 */
	private function delivery_changes( Actor $actor, string $thread, ?int $after ): array {
		$none = array(
			'head'      => $after ?? 0,
			'sequences' => array(),
			'truncated' => false,
		);
		if ( null === $this->deliveries ) {
			return $none;
		}
		try {
			$result = ( $this->deliveries )( $actor->team_id, $thread, $after );
		} catch ( Throwable $error ) {
			return $none;
		}
		return is_array( $result ) && is_int( $result['head'] ?? null ) && is_array( $result['sequences'] ?? null ) ? array(
			'head'      => $result['head'],
			'sequences' => array_values( array_filter( $result['sequences'], 'is_int' ) ),
			'truncated' => true === ( $result['truncated'] ?? false ),
		) : $none;
	}

	/**
	 * Lee la secuencia de un cursor propio. Un cursor ajeno o alterado se trata como ausente.
	 *
	 * @param string $cursor Cursor recibido.
	 * @param Actor  $actor Persona.
	 * @param string $thread Hilo.
	 */
	private function decode( string $cursor, Actor $actor, string $thread ): ?array {
		$parts = explode( '.', $cursor, 3 );
		if ( strlen( $cursor ) > 200 || 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) || strlen( $parts[0] ) > 12 || strlen( $parts[1] ) > 18
			|| ! hash_equals( hash_hmac( 'sha256', $this->scope( $actor, $thread ) . ':' . $parts[0] . '.' . $parts[1], $this->key ), $parts[2] ) ) {
			return null;
		}
		return array( (int) $parts[0], (int) $parts[1] );
	}

	/**
	 * Ámbito del cursor.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $thread Hilo.
	 */
	private function scope( Actor $actor, string $thread ): string {
		return implode( '|', array( 'sync', $actor->team_id, $actor->id, $thread ) );
	}
}
