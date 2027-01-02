<?php
/**
 * Lecturas bloqueantes para clasificar un eco del canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\NativeEcho;
use BSC\Chat\Infrastructure\Security\Encryption;
use Closure;
use DateTimeZone;
use RuntimeException;
use Throwable;
use wpdb;

/** Nunca crea identidades ni hilos: un eco no abre conversaciones. */
final class NativeEchoStore {
	/**
	 * Huella del ID del proveedor.
	 *
	 * @var Closure(string,string,string):string
	 */
	private Closure $key;

	/**
	 * Recibe las dependencias.
	 *
	 * @param wpdb       $db Conexión de la transacción.
	 * @param UnitOfWork $work Unidad de trabajo.
	 * @param Encryption $crypto Cifrado.
	 * @param ChatStore  $chat Hilos.
	 * @param callable   $key Huella: canal, cuenta e ID del proveedor a hexadecimal.
	 * @phpstan-param callable(string,string,string):string $key
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		private readonly Encryption $crypto,
		private readonly ChatStore $chat,
		callable $key
	) {
		$this->key = Closure::fromCallable( $key );
	}

	/**
	 * Bloquea identidad e hilo, en el mismo orden que la entrada de la clienta.
	 *
	 * @param ChannelEvent $item Eco: el remitente del hecho es el destinatario de la respuesta.
	 * @param int          $team Equipo de la cuenta.
	 */
	public function lock( ChannelEvent $item, int $team ): ?Conversation {
		$this->work->connection_id();
		$event   = $item->event;
		$account = bin2hex( $this->crypto->fingerprint( $event->account, 'account:' . $event->channel ) );
		$subject = bin2hex( $this->crypto->fingerprint( $event->sender, 'subject:' . $event->channel . ':' . $account ) );
		$p       = $this->db->prefix . 'bsc_chat_';
		$rows    = $this->rows( $this->db->prepare( "SELECT id FROM `{$p}identities` WHERE channel=%s AND account_key=UNHEX(%s) AND subject_key=UNHEX(%s) FOR UPDATE", $event->channel, $account, $subject ) );
		if ( ! isset( $rows[0]['id'] ) ) {
			return null;
		}
		$rows = $this->rows( $this->db->prepare( "SELECT id FROM `{$p}threads` WHERE identity_id=%s AND team_id=%d FOR UPDATE", $rows[0]['id'], $team ) );
		return isset( $rows[0]['id'] ) ? $this->chat->get( (string) $rows[0]['id'], $team ) : null;
	}

	/**
	 * Con el hilo bloqueado, dice si el ID del eco ya es nuestro, qué envíos siguen sin ID y si un enlace explica una plantilla.
	 *
	 * @param ChannelEvent $item Eco.
	 * @param Conversation $thread Hilo bloqueado.
	 * @return array{known:bool,open:list<array{author:string,kind:string,body:string,delivery:string}>,card:bool}
	 */
	public function evidence( ChannelEvent $item, Conversation $thread ): array {
		$messages = $this->db->prefix . 'bsc_chat_messages';
		$key      = ( $this->key )( $item->event->channel, $item->event->account, $item->event->message_id );
		$known    = array() !== $this->rows( $this->db->prepare( "SELECT id FROM `{$messages}` WHERE provider_key=UNHEX(%s) FOR UPDATE", $key ) );
		$open     = array();
		foreach ( $this->rows( $this->db->prepare( "SELECT id,author,kind,delivery,body_cipher FROM `{$messages}` WHERE thread_id=%s AND provider_key IS NULL AND author IN ('agent','bot') AND delivery IN ('in_flight','uncertain') ORDER BY sequence_no DESC LIMIT 20 FOR UPDATE", $thread->id ) ) as $row ) {
			$kind = (string) $row['kind'];
			try {
				$body = $this->crypto->decrypt( (string) $row['body_cipher'], 'message:' . $thread->id . ':' . $row['id'] );
			} catch ( Throwable $error ) {
				// Sin contenido legible no hay comparación posible.
				$kind = 'unknown';
				$body = '';
			}
			$delivery = (string) $row['delivery'];
			$open[]   = array(
				'author'   => (string) $row['author'],
				'kind'     => $kind,
				'body'     => $body,
				// Sin un trabajo que lo esté enviando, «in_flight» es un resto abandonado: no prueba que el eco sea propio.
				'delivery' => 'in_flight' === $delivery && ! $this->sending( $thread->id, (string) $row['id'] ) ? 'uncertain' : $delivery,
			);
		}
		return array(
			'known' => $known,
			'open'  => $open,
			'card'  => 'template' === ( $item->metadata['attachment_type'] ?? null ) && $this->card( $item, $thread ),
		);
	}

	/**
	 * Dice si un texto del bot con enlace explica una plantilla: lo está enviando un trabajo vigente, o el proveedor lo aceptó a
	 * menos de `NativeEcho::TEMPLATE_MARGIN` de la hora del eco. La tarjeta sale de un mensaje así y su ID no se guarda.
	 *
	 * @param ChannelEvent $item Eco de plantilla.
	 * @param Conversation $thread Hilo bloqueado.
	 */
	private function card( ChannelEvent $item, Conversation $thread ): bool {
		$messages = $this->db->prefix . 'bsc_chat_messages';
		$at       = $item->event->occurred_at->setTimezone( new DateTimeZone( 'UTC' ) );
		$margin   = NativeEcho::TEMPLATE_MARGIN;
		$rows     = $this->rows(
			$this->db->prepare(
				"SELECT id,delivery,body_cipher FROM `{$messages}` WHERE thread_id=%s AND author='bot' AND kind='text' AND (delivery='in_flight' OR (delivery IN ('accepted','delivered','read') AND sent_at BETWEEN %s AND %s)) ORDER BY sequence_no DESC LIMIT 20 FOR UPDATE",
				$thread->id,
				$at->modify( "-{$margin} seconds" )->format( 'Y-m-d H:i:s.u' ),
				$at->modify( "+{$margin} seconds" )->format( 'Y-m-d H:i:s.u' )
			)
		);
		foreach ( $rows as $row ) {
			if ( 'in_flight' === $row['delivery'] && ! $this->sending( $thread->id, (string) $row['id'] ) ) {
				continue;
			}
			try {
				$body = $this->crypto->decrypt( (string) $row['body_cipher'], 'message:' . $thread->id . ':' . $row['id'] );
			} catch ( Throwable $error ) {
				continue;
			}
			if ( str_contains( $body, 'https://' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Dice si un trabajo sigue enviando el mensaje, con la reserva vigente. Lee sin bloquear y con el hilo ya tomado: `start`
	 * toma el trabajo antes que el hilo, y bloquearlo aquí crearía un interbloqueo.
	 *
	 * @param string $thread Hilo bloqueado.
	 * @param string $message Mensaje en `in_flight`.
	 */
	private function sending( string $thread, string $message ): bool {
		$jobs = $this->db->prefix . 'bsc_chat_jobs';
		return array() !== $this->rows( $this->db->prepare( "SELECT id FROM `{$jobs}` WHERE thread_id=%s AND ref_id=%s AND kind='message.send' AND state='in_flight' AND lease_until>UTC_TIMESTAMP(6)", $thread, $message ) );
	}

	/**
	 * Lee filas y no confunde un error con «no hay nada».
	 *
	 * @param string $sql Consulta preparada.
	 * @return list<array<string,mixed>>
	 * @throws RuntimeException Si falla la lectura.
	 */
	private function rows( string $sql ): array {
		$rows = $this->db->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) || '' !== $this->db->last_error ) {
			throw new RuntimeException( 'native_echo_read_failed' );
		}
		return array_values( $rows );
	}
}
