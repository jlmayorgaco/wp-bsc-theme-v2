<?php
/**
 * Consultas de bandeja limitadas al equipo del actor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\Change;
use BSC\Chat\Application\Web\ProductCards;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Message;
use Closure;
use DomainException;
use InvalidArgumentException;

/** Proyecciones públicas de la bandeja. */
final class InboxQueries {
	/**
	 * Recibe lectores limitados a las cuentas del actor y la clave de cursores.
	 *
	 * @param Closure $threads Lee filas por equipo, actor, ID opcional y, para la lista, la página pedida (filtros, límite y clave de cursor).
	 * @param Closure $messages Lee filas por equipo, hilo, secuencia anterior, límite y modo notas.
	 * @param Closure $changes Lee cambios por equipo, cursor exclusivo, límite y permiso de notas.
	 * @param Closure $agents Lee agentes habilitados por equipo.
	 * @param string  $cursor_key Clave privada para autenticar cursores.
	 * @param Closure|null $windows SEC03: recibe `id de hilo => canal` y devuelve `id => estado de WindowStatus`. Sin él, no se proyecta ventana.
	 * @param Closure|null $owner_names SEC03: recibe IDs de responsables y devuelve `id => nombre visible`.
	 * @param Closure|null $capabilities CAN06: recibe `id de hilo => {channel, window}` y devuelve `id => matriz de ChannelPolicy::capabilities`. Sin él, no se proyectan capacidades.
	 * @throws InvalidArgumentException Si la clave no es válida.
	 */
	public function __construct(
		private Closure $threads,
		private Closure $messages,
		private Closure $changes,
		private Closure $agents,
		private string $cursor_key,
		private ?Closure $windows = null,
		private ?Closure $owner_names = null,
		private ?Closure $capabilities = null,
		private ?Closure $contact = null
	) {
		if ( strlen( $cursor_key ) < 32 ) {
			throw new InvalidArgumentException( 'invalid_cursor_key' );
		}
	}

	/**
	 * Lista por espera ascendente y después actividad descendente. La búsqueda mira el nombre visible, no el texto de los mensajes.
	 *
	 * @param Actor       $actor Actor autorizado.
	 * @param int         $limit Tamaño de página.
	 * @param string|null $cursor Cursor de página anterior.
	 * @param string|null $channel Canal.
	 * @param string|null $state Estado.
	 * @param string|null $query Texto de búsqueda.
	 * @param bool        $mine Solo hilos propios.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si un filtro es inválido.
	 */
	public function list( Actor $actor, int $limit = 25, ?string $cursor = null, ?string $channel = null, ?string $state = null, ?string $query = null, bool $mine = false ): array {
		$this->authorize( $actor, 'bsc_chat_read' );
		$this->limit( $limit );
		if ( ( null !== $channel && ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) )
			|| ( null !== $state && null === ConversationState::tryFrom( $state ) )
			|| ( null !== $query && ( '' === trim( $query ) || mb_strlen( $query ) > 128 ) ) ) {
			throw new InvalidArgumentException( 'invalid_filter' );
		}
		$scope = implode( '|', array( 'threads', $actor->team_id, $actor->id, $channel, $state, hash( 'sha256', $query ?? '' ), (int) $mine ) );
		$after = null === $cursor ? null : $this->decode( $cursor, $scope );
		$rows  = array();
		// PERF03: el lector aplica estas condiciones, el orden y el cursor en SQL y trae solo `limit + 1` hilos. Las mismas
		// reglas se repiten abajo para lectores que ignoran la página (dobles y lecturas completas): el resultado es idéntico.
		$request = array(
			'limit'   => $limit,
			'channel' => $channel,
			'state'   => $state,
			'mine'    => $mine,
			'query'   => $query,
			'assign'  => in_array( 'bsc_chat_assign', $actor->capabilities, true ),
			'after'   => $after,
		);
		foreach ( ( $this->threads )( $actor->team_id, $actor->id, null, $request ) as $row ) {
			$thread = $row['thread'];
			if ( ! $thread instanceof Conversation || $thread->team_id !== $actor->team_id
				|| ! $this->visible( $actor, $thread )
			|| ( null !== $channel && $row['channel'] !== $channel )
				|| ( null !== $state && $thread->state->value !== $state )
				|| ( $mine && $thread->owner_id !== $actor->id ) ) {
				continue;
			}
			// Solo campos públicos: el nombre visible. El texto de los mensajes no se descifra ni se busca.
			if ( null !== $query && false === mb_stripos( $row['display_name'], $query ) ) {
				continue;
			}
			$key = $this->thread_key( $thread, $row['last_at'] );
			if ( null !== $after && $this->compare( $key, $after ) <= 0 ) {
				continue;
			}
			$rows[] = array(
				'key'  => $key,
				'item' => $this->project( $row ),
			);
		}
		usort( $rows, fn( array $a, array $b ): int => $this->compare( $a['key'], $b['key'] ) );
		$page          = $this->page( $rows, $limit, $scope );
		$page['items'] = $this->enrich( $page['items'] );
		return $page;
	}

	/**
	 * Lee un hilo visible.
	 *
	 * @param Actor  $actor Actor autorizado.
	 * @param string $id ID del hilo.
	 * @return array<string,mixed>
	 * @throws DomainException Si el hilo no está disponible.
	 */
	public function get( Actor $actor, string $id, bool $detail = false ): array {
		$item = $this->enrich( array( $this->find( $actor, $id ) ) )[0];
		// Solo en el detalle de la responsable actual. Nunca en las listas, las notas o las notificaciones.
		if ( $detail && null !== $this->contact && 'web' === $item['channel'] && 'human' === $item['state']
			&& $actor->id === ( $item['owner_id'] ?? null ) && in_array( 'bsc_chat_reply', $actor->capabilities, true ) ) {
			try {
				$contact = ( $this->contact )( $id, $actor->team_id );
				if ( is_array( $contact ) ) {
					$item['callback'] = array( 'phone' => $contact['phone'], 'preference' => $contact['preference'], 'verified' => false );
				}
			} catch ( \Throwable $error ) {
				// La indisponibilidad del contacto no impide responder por web.
			}
		}
		return $item;
	}

	/**
	 * Comprobación de acceso y proyección básica, sin ventana ni nombres (la usan la paginación y los cambios).
	 *
	 * @param Actor  $actor Actor autorizado.
	 * @param string $id ID del hilo.
	 * @return array<string,mixed>
	 * @throws DomainException Si el hilo no está disponible.
	 */
	private function find( Actor $actor, string $id ): array {
		$this->authorize( $actor, 'bsc_chat_read' );
		foreach ( ( $this->threads )( $actor->team_id, $actor->id, $id ) as $row ) {
			$thread = $row['thread'];
			if ( $thread instanceof Conversation && $thread->team_id === $actor->team_id && $thread->id === $id && $this->visible( $actor, $thread ) ) {
				return $this->project( $row );
			}
		}
		throw new DomainException( 'thread_not_found' );
	}

	/**
	 * SEC03: añade responsable (id y nombre visible) y ventana de respuesta, calculados en servidor, a hilos ya autorizados.
	 *
	 * La ventana sale de la política de salida; si no se puede calcular, es `unknown` y el cliente bloquea el texto libre.
	 * La web no tiene ventana. Un fallo del cálculo nunca tumba la bandeja.
	 *
	 * @param list<array<string,mixed>> $items Hilos ya proyectados.
	 * @return list<array<string,mixed>>
	 */
	private function enrich( array $items ): array {
		if ( array() === $items ) {
			return $items;
		}
		$status = array();
		if ( null !== $this->windows ) {
			$channels = array();
			foreach ( $items as $item ) {
				$channels[ $item['id'] ] = $item['channel'];
			}
			try {
				$status = ( $this->windows )( $channels );
			} catch ( \Throwable $error ) {
				$status = array();
			}
		}
		$caps = array();
		if ( null !== $this->capabilities ) {
			$asks = array();
			foreach ( $items as $item ) {
				$view                 = null !== $this->windows ? WindowStatus::public_view( is_array( $status[ $item['id'] ] ?? null ) ? $status[ $item['id'] ] : null ) : null;
				$asks[ $item['id'] ] = array(
					'channel' => $item['channel'],
					'window'  => 'web' === $item['channel'] ? 'none' : ( null === $view ? 'unknown' : $view['state'] ),
				);
			}
			try {
				$caps = ( $this->capabilities )( $asks );
			} catch ( \Throwable $error ) {
				$caps = array();
			}
		}
		$names = array();
		if ( null !== $this->owner_names ) {
			$ids = array_values( array_unique( array_filter( array_column( $items, 'owner_id' ), 'is_int' ) ) );
			try {
				$names = $ids ? ( $this->owner_names )( $ids ) : array();
			} catch ( \Throwable $error ) {
				$names = array();
			}
		}
		foreach ( $items as $index => $item ) {
			if ( null !== $this->windows ) {
				$view = WindowStatus::public_view( is_array( $status[ $item['id'] ] ?? null ) ? $status[ $item['id'] ] : null );
				$items[ $index ]['window'] = $view;
				if ( null !== $view['until'] ) {
					$items[ $index ]['window_until'] = $view['until'];
				}
			}
			if ( null !== $this->capabilities ) {
				// Sin matriz no se promete nada: el cliente ve «unknown» y bloquea lo que depende de ella.
				$items[ $index ]['capabilities'] = self::capability_view( is_array( $caps[ $item['id'] ] ?? null ) ? $caps[ $item['id'] ] : null, $item['channel'] );
			}
			if ( null !== $this->owner_names && isset( $item['owner_id'] ) ) {
				$name                      = $names[ $item['owner_id'] ] ?? '';
				$items[ $index ]['owner'] = array(
					'id'   => $item['owner_id'],
					'name' => is_string( $name ) ? $name : '',
				);
			}
		}
		return $items;
	}

	/**
	 * CAN06: forma pública de las capacidades de un hilo. Solo códigos, textos en español y límites numéricos.
	 *
	 * @param array<string,mixed>|null $matrix Matriz de la política, o null si no se pudo calcular.
	 * @param string                   $channel Canal del hilo.
	 * @return array{state:string,channel:string,version:?string,outbound:bool,review:bool,window:string,reason:?string,formats:array<string,array<string,mixed>>}
	 */
	public static function capability_view( ?array $matrix, string $channel ): array {
		if ( null === $matrix || ! is_array( $matrix['formats'] ?? null ) ) {
			return array(
				'state'    => 'unknown',
				'channel'  => $channel,
				'version'  => null,
				'outbound' => false,
				'review'   => true,
				'window'   => 'unknown',
				'reason'   => 'unknown_policy',
				'formats'  => array(),
			);
		}
		$formats = array();
		foreach ( $matrix['formats'] as $name => $entry ) {
			if ( ! is_string( $name ) || ! is_array( $entry ) || 1 !== preg_match( '/^[a-z_]{1,24}$/D', $name ) ) {
				continue;
			}
			$limits = array();
			foreach ( is_array( $entry['limits'] ?? null ) ? $entry['limits'] : array() as $key => $value ) {
				if ( is_string( $key ) && is_int( $value ) ) {
					$limits[ $key ] = $value;
				}
			}
			$formats[ $name ] = array(
				'allowed'    => true === ( $entry['allowed'] ?? false ),
				'reason'     => is_string( $entry['reason'] ?? null ) ? $entry['reason'] : null,
				'text'       => is_string( $entry['text'] ?? null ) && 1 === preg_match( '/^.{1,240}/us', $entry['text'], $cut ) ? $cut[0] : null,
				'degrade_to' => is_string( $entry['degrade_to'] ?? null ) ? $entry['degrade_to'] : null,
				'limits'     => $limits,
			);
		}
		return array(
			'state'    => 'known',
			'channel'  => $channel,
			'version'  => is_string( $matrix['version'] ?? null ) ? $matrix['version'] : null,
			'outbound' => true === ( $matrix['outbound'] ?? false ),
			'review'   => true === ( $matrix['review'] ?? true ),
			'window'   => is_string( $matrix['window'] ?? null ) ? $matrix['window'] : 'unknown',
			'reason'   => is_string( $matrix['reason'] ?? null ) ? $matrix['reason'] : null,
			'formats'  => $formats,
		);
	}

	/**
	 * Lee mensajes del canal en orden descendente.
	 *
	 * @param Actor    $actor Actor autorizado.
	 * @param string   $id ID del hilo.
	 * @param int|null $before Secuencia exclusiva.
	 * @param int      $limit Tamaño de página.
	 * @return array<string,mixed>
	 */
	public function history( Actor $actor, string $id, ?int $before = null, int $limit = 25 ): array {
		return $this->message_page( $actor, $id, $before, $limit, false );
	}

	/**
	 * Lee notas privadas con capacidad específica.
	 *
	 * @param Actor    $actor Actor autorizado.
	 * @param string   $id ID del hilo.
	 * @param int|null $before Secuencia exclusiva.
	 * @param int      $limit Tamaño de página.
	 * @return array<string,mixed>
	 */
	public function notes( Actor $actor, string $id, ?int $before = null, int $limit = 25 ): array {
		return $this->message_page( $actor, $id, $before, $limit, true );
	}

	/**
	 * Lee cambios sin contenido de mensajes.
	 *
	 * @param Actor       $actor Actor autorizado.
	 * @param int         $limit Tamaño de página.
	 * @param string|null $cursor Cursor anterior.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el cursor es inválido.
	 */
	public function changes( Actor $actor, int $limit = 25, ?string $cursor = null ): array {
		$this->authorize( $actor, 'bsc_chat_read' );
		$this->limit( $limit );
		$scope = implode( '|', array( 'changes', $actor->team_id, $actor->id ) );
		$after = null === $cursor ? 0 : $this->decode( $cursor, $scope );
		if ( ! is_int( $after ) || $after < 0 ) {
			throw new InvalidArgumentException( 'invalid_cursor' );
		}
		$rows    = array();
		$scanned = $after;
		foreach ( ( $this->changes )( $actor->team_id, $after, $limit + 1, in_array( 'bsc_chat_notes', $actor->capabilities, true ) ) as $row ) {
			$change = $row['change'];
			$key    = $row['cursor'];
			if ( is_int( $key ) && $key > $scanned && $change instanceof Change && $change->team_id === $actor->team_id ) {
				$scanned = $key;
			}
			if ( ! $change instanceof Change || $change->team_id !== $actor->team_id || ! is_int( $key ) || $key <= $after
				|| null === $change->thread_id || ! in_array( $change->entity, array( 'thread', 'message', 'cart', 'order', 'delivery', 'note', 'remove' ), true )
				|| ( 'note' === $change->entity && ! in_array( 'bsc_chat_notes', $actor->capabilities, true ) ) ) {
				continue;
			}
			// El lector SQL incluye el responsable en la misma consulta, sin descifrar mensajes.
			if ( array_key_exists( 'owner_id', $row ) ) {
				if ( null !== $row['owner_id'] && $actor->id !== $row['owner_id'] && ! in_array( 'bsc_chat_assign', $actor->capabilities, true ) ) {
					continue;
				}
				if ( 'note' === $change->entity && $actor->id !== $row['owner_id'] ) {
					continue;
				}
			} else {
				try {
					$this->find( $actor, $change->thread_id );
				} catch ( DomainException $error ) {
					continue;
				}
			}
			$rows[] = array(
				'key'  => $key,
				'item' => array(
					'cursor'    => $this->encode( $key, $scope ),
					'thread_id' => $change->thread_id,
					'entity'    => $change->entity,
					'version'   => $change->version,
				),
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => $a['key'] <=> $b['key'] );
		// El cliente puede continuar incluso si esta página ya alcanzó el último cambio.
		$page                = $this->page( $rows, $limit, $scope );
		$last                = $page['items'] ? $page['items'][ count( $page['items'] ) - 1 ]['cursor'] : $this->encode( $after, $scope );
		$page['next_cursor'] = count( $rows ) > $limit ? $last : $this->encode( $scanned, $scope );
		return $page;
	}

	/**
	 * Lista agentes habilitados.
	 *
	 * @param Actor       $actor Actor autorizado.
	 * @param int         $limit Tamaño de página.
	 * @param string|null $cursor Cursor anterior.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si el cursor es inválido.
	 */
	public function agents( Actor $actor, int $limit = 25, ?string $cursor = null ): array {
		$this->authorize( $actor, 'bsc_chat_assign' );
		$this->limit( $limit );
		$scope = implode( '|', array( 'agents', $actor->team_id, $actor->id ) );
		$after = null === $cursor ? 0 : $this->decode( $cursor, $scope );
		if ( ! is_int( $after ) || $after < 0 ) {
			throw new InvalidArgumentException( 'invalid_cursor' );
		}
		$rows = array();
		foreach ( ( $this->agents )( $actor->team_id ) as $agent ) {
			if ( $agent['id'] > $after ) {
				$rows[] = array(
					'key'  => $agent['id'],
					'item' => array(
						'user_id'      => $agent['id'],
						'display_name' => $agent['display_name'],
					),
				);
			}
		}
		usort( $rows, static fn( array $a, array $b ): int => $a['key'] <=> $b['key'] );
		return $this->page( $rows, $limit, $scope );
	}

	/**
	 * Separa mensajes de notas antes de crear la página.
	 *
	 * @return array<string,mixed>
	 * @param Actor    $actor Agente autenticado.
	 * @param string   $id Hilo autorizado.
	 * @param int|null $before Secuencia anterior exclusiva.
	 * @param int      $limit Número máximo de entradas.
	 * @param bool     $notes Vista privada.
	 * @throws InvalidArgumentException Si la secuencia es inválida.
	 */
	private function message_page( Actor $actor, string $id, ?int $before, int $limit, bool $notes ): array {
		$this->authorize( $actor, $notes ? 'bsc_chat_notes' : 'bsc_chat_read' );
		$this->limit( $limit );
		if ( null !== $before && $before < 1 ) {
			throw new InvalidArgumentException( 'invalid_sequence' );
		}
		$this->find( $actor, $id );
		$rows = array();
		foreach ( ( $this->messages )( $actor->team_id, $id, $before, $limit + 1, $notes ) as $row ) {
			$message = $row['message'];
			if ( ! $message instanceof Message || ( null !== $before && $message->sequence_no >= $before ) ) {
				continue;
			}
			// IA31: el personal con permiso de lectura ve el estado de los adjuntos; nunca otro aviso interno.
			$attachment = ! $notes && 'event' === $message->kind ? self::attachment_notice( $message->body ) : null;
			if ( $notes ? ! $message->is_note() : ( $message->is_internal() && null === $attachment ) ) {
				continue;
			}
			$item = array(
				'id'        => $row['id'],
				'thread_id' => $id,
				'sequence'  => $message->sequence_no,
				'author'    => $message->author,
				'kind'      => $message->kind,
				'body'      => $attachment ?? self::visible_body( $message ),
				'delivery'  => $message->delivery->value,
				'at'        => $row['at'],
			);
			// CAN03: la asesora ve por qué una respuesta cancelada no salió.
			if ( 'cancelled' === $item['delivery'] && is_string( $row['cancel_reason'] ?? null ) ) {
				$item['cancel_reason'] = $row['cancel_reason'];
			}
			$rows[] = array(
				'key'  => $message->sequence_no,
				'item' => $item,
			);
		}
		usort( $rows, static fn( array $a, array $b ): int => $b['key'] <=> $a['key'] );
		$items = array_column( array_slice( $rows, 0, $limit ), 'item' );
		$page  = array( 'items' => $items );
		if ( count( $rows ) > $limit ) {
			$page['next_cursor'] = (string) $rows[ $limit - 1 ]['key'];
		}
		return $page;
	}

	/**
	 * Aviso interno de un adjunto, reducido a su texto y su marca de estado.
	 *
	 * Descarta cualquier otro aviso interno y cualquier texto con dirección; la transcripción no viaja aquí.
	 *
	 * @param string $body Texto interno guardado.
	 */
	private static function attachment_notice( string $body ): ?string {
		$mark = '/\[(?:media:(?:voice|image):[a-z]+:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?::[0-9]+)?|auto_transcript:[0-9a-f]{12}|capability:(?:blocked:[a-z_]{1,40}|voice_untranscribed:[a-z_]{1,24}|degraded:[a-z_]{1,24}:[a-z_]{1,24}))\]/';
		if ( 1 !== preg_match( $mark, $body, $found ) || 1 === preg_match( '#[a-z][a-z0-9+.-]*://|www\.#i', $body ) ) {
			return null;
		}
		$text = trim( (string) preg_replace( '/\s*\[[a-z_]+:[^\]]*\]/', '', $body ) );
		$text = mb_substr( '' === $text ? 'Adjunto' : $text, 0, 120 );
		return $text . ' ' . $found[0];
	}

	/**
	 * Limita el hilo a campos públicos.
	 *
	 * @param array<string,mixed> $row Fila de lectura.
	 * @return array<string,mixed>
	 */
	private function project( array $row ): array {
		$thread = $row['thread'];
		$item   = array(
			'id'           => $thread->id,
			'channel'      => $row['channel'],
			'state'        => $thread->state->value,
			'version'      => $thread->version,
			'display_name' => $row['display_name'],
			'last_at'      => $row['last_at'],
			'unread'       => $row['unread'],
			'verified'     => $row['verified'],
		);
		if ( null !== $thread->owner_id ) {
			$item['owner_id'] = $thread->owner_id;
			if ( null !== $thread->service_reason() ) {
				$item['reason'] = $thread->service_reason();
			}
		}
		if ( ConversationState::Waiting === $thread->state ) {
			$item['waiting_since'] = $thread->waiting_since?->format( DATE_ATOM );
			$item['reason']        = $thread->reason;
		}
		$preview = $row['preview'] ?? null;
		if ( $preview instanceof Message && ! $preview->is_internal() ) {
			preg_match( '/^.{1,200}/us', self::visible_body( $preview ), $match );
			if ( str_contains( $preview->body, 'action=bsc_routine' ) ) {
				$match = array( 'Rutina personalizada · PDF privado' );
			}
			if ( isset( $match[0] ) ) {
				$item['preview'] = $match[0];
			}
		}
		return $item;
	}

	/** Tanto la lista como el historial muestran el texto, sin la referencia privada de la tarjeta. */
	private static function visible_body( Message $message ): string {
		return 'bot' === $message->author && str_contains( $message->body, '[[producto:' )
			? ProductCards::strip( $message->body ) : $message->body;
	}

	/**
	 * Ordena primero por antigüedad en espera y luego por actividad.
	 *
	 * @return array{int,string,string}
	 * @param Conversation $thread Conversación.
	 * @param string       $last_at Última actividad UTC.
	 */
	private function thread_key( Conversation $thread, string $last_at ): array {
		return ConversationState::Waiting === $thread->state
			? array( 0, $thread->waiting_since?->format( 'U.u' ) ?? '', $thread->id )
			: array( 1, $last_at, $thread->id );
	}

	/**
	 * Compara fecha e identificador para desempatar.
	 *
	 * @param array{int,string,string} $a Primera clave.
	 * @param array{int,string,string} $b Segunda clave.
	 */
	private function compare( array $a, array $b ): int {
		if ( $a[0] !== $b[0] ) {
			return $a[0] <=> $b[0];
		}
		$order = 0 === $a[0] ? strcmp( $a[1], $b[1] ) : strcmp( $b[1], $a[1] );
		return 0 !== $order ? $order : strcmp( $a[2], $b[2] );
	}

	/**
	 * Emite el cursor únicamente si hay filas adicionales.
	 *
	 * @param list<array<string,mixed>> $rows Filas ordenadas.
	 * @return array<string,mixed>
	 * @param int                       $limit Tamaño de página.
	 * @param string                    $scope Contexto firmado.
	 */
	private function page( array $rows, int $limit, string $scope ): array {
		$page = array( 'items' => array_column( array_slice( $rows, 0, $limit ), 'item' ) );
		if ( count( $rows ) > $limit ) {
			$page['next_cursor'] = $this->encode( $rows[ $limit - 1 ]['key'], $scope );
		}
		return $page;
	}

	/**
	 * Firma la posición para un único actor y combinación de filtros.
	 *
	 * @param int|array{int,string,string} $key Posición del último elemento.
	 * @param string                       $scope Ámbito del cursor.
	 */
	private function encode( int|array $key, string $scope ): string {
		$data = is_int( $key ) ? (string) $key : bin2hex( implode( '|', $key ) );
		return $data . '.' . hash_hmac( 'sha256', $scope . ':' . $data, $this->cursor_key );
	}

	/**
	 * Verifica la firma antes de interpretar la clave de orden.
	 *
	 * @param string $cursor Posición recibida.
	 * @param string $scope Combinación esperada de actor y filtros.
	 * @return int|array{int,string,string}
	 * @throws InvalidArgumentException Si la posición está alterada o no pertenece al actor.
	 */
	private function decode( string $cursor, string $scope ): int|array {
		$parts = explode( '.', $cursor, 2 );
		if ( strlen( $cursor ) > 512 || 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', $scope . ':' . $parts[0], $this->cursor_key ), $parts[1] ) ) {
			throw new InvalidArgumentException( 'invalid_cursor' );
		}
		if ( ! str_starts_with( $scope, 'threads|' ) ) {
			return (int) $parts[0];
		}
		$values = explode( '|', (string) hex2bin( $parts[0] ), 3 );
		if ( 3 !== count( $values ) ) {
			throw new InvalidArgumentException( 'invalid_cursor' );
		}
		return array( (int) $values[0], $values[1], $values[2] );
	}

	/**
	 * Aplica el máximo acordado por página.
	 *
	 * @param int $limit Tamaño solicitado.
	 * @throws InvalidArgumentException Si el tamaño está fuera del rango.
	 */
	private function limit( int $limit ): void {
		if ( $limit < 1 || $limit > 50 ) {
			throw new InvalidArgumentException( 'invalid_limit' );
		}
	}

	/**
	 * Replica la restricción de lectura por responsable de TeamPolicy.
	 *
	 * @param Actor        $actor Actor autorizado por el adaptador.
	 * @param Conversation $thread Hilo del equipo.
	 */
	private function visible( Actor $actor, Conversation $thread ): bool {
		return null === $thread->owner_id || $thread->owner_id === $actor->id
			|| in_array( 'bsc_chat_assign', $actor->capabilities, true );
	}

	/**
	 * Exige una capacidad concedida para el equipo.
	 *
	 * @param Actor  $actor Agente de la sesión.
	 * @param string $capability Permiso de la consulta.
	 * @throws DomainException Si falta el permiso.
	 */
	private function authorize( Actor $actor, string $capability ): void {
		if ( ! in_array( $capability, $actor->capabilities, true ) ) {
			throw new DomainException( 'forbidden' );
		}
	}
}
