<?php
/**
 * Conciliación de acuses de entrega de WhatsApp con los mensajes enviados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use RuntimeException;
use ValueError;
use wpdb;

/**
 * Aplica `sent`, `delivered`, `read` y `failed` al mensaje que lleva el ID del proveedor.
 *
 * - El estado nunca retrocede (`Delivery::apply_receipt`): un `delivered` tardío no pisa un `read`.
 * - Un envío incierto (timeout, 5xx) no guarda el ID del proveedor. Si el acuse trae la referencia `biz_opaque_callback_data` (el ID
 *   del trabajo de envío), se concilia por ella: el mensaje recibe su ID y el estado del acuse.
 * - Un acuse que llega antes de que el envío guarde el ID del proveedor no encuentra mensaje: se aparca por su huella y se aplica
 *   cuando el mensaje ya la tiene (`drain`). Lo aparcado caduca a las 24 h y no pasa de 200 entradas. El almacén es una fila de
 *   `options` leída y escrita bajo un bloqueo de la unidad de trabajo, así que dos webhooks simultáneos no se pisan.
 * - Aplicar dos veces el mismo acuse no cambia nada.
 */
final class Receipts {
	/** Opción con los acuses aparcados. */
	private const OPTION = 'bsc_chat_pending_receipts';

	/** Acuses aparcados como máximo. */
	private const PARK_MAX = 200;

	/** Segundos que se espera a que el mensaje guarde su ID de proveedor. */
	private const PARK_TTL = 86400;

	/** Acuse de proveedor por clase de hecho. */
	private const KINDS = array(
		'status.sent'      => 'accepted',
		'status.delivered' => 'delivered',
		'status.read'      => 'read',
		'status.failed'    => 'failed',
		// CAN02: el eco de Instagram es la copia de un mensaje saliente que Meta ya aceptó.
		'message.echo'     => 'accepted',
	);

	/** Orden de los acuses para quedarse con el más avanzado de los aparcados. */
	private const RANK = array(
		'accepted'  => 1,
		'delivered' => 2,
		'read'      => 3,
		'failed'    => 0,
	);

	/**
	 * Huella de correlación del ID del proveedor.
	 *
	 * @var Closure(string,string,string):string
	 */
	private Closure $key;

	/**
	 * Aviso de un mensaje que cambió de estado.
	 *
	 * @var Closure(int,int,string,string):void
	 */
	private Closure $changed;

	/**
	 * CAN02: busca el envío incierto que un eco de Instagram confirma (canal, cuenta, destinatario, texto) y devuelve su ID o null.
	 *
	 * @var Closure(string,string,string,string):?string|null
	 */
	private ?Closure $echo;

	/**
	 * Recibe las dependencias.
	 *
	 * @param wpdb       $db Conexión compartida con la unidad de trabajo.
	 * @param UnitOfWork $work Unidad de trabajo.
	 * @param callable   $key Huella: canal, cuenta e ID del proveedor a hexadecimal.
	 * @param callable   $changed Aviso: equipo, versión del hilo, hilo y mensaje.
	 * @param callable   $now Segundos UNIX actuales.
	 * @phpstan-param callable(string,string,string):string $key
	 * @phpstan-param callable(int,int,string,string):void $changed
	 * @phpstan-param callable():int $now
	 * @throws InvalidArgumentException Si el prefijo no es válido.
	 */
	public function __construct(
		private readonly wpdb $db,
		private readonly UnitOfWork $work,
		callable $key,
		callable $changed,
		private readonly mixed $now,
		?callable $echo = null
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,46}$/D', $db->prefix ) || ! is_callable( $now ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
		$this->key     = Closure::fromCallable( $key );
		$this->changed = Closure::fromCallable( $changed );
		$this->echo    = null === $echo ? null : Closure::fromCallable( $echo );
	}

	/**
	 * Procesa un hecho de estado. Los demás se ignoran.
	 *
	 * @param ChannelEvent $item Hecho del canal.
	 * @return bool El hecho era un acuse reconocido.
	 */
	public function record( ChannelEvent $item ): bool {
		$value = self::KINDS[ $item->kind ] ?? null;
		$echo  = 'message.echo' === $item->kind;
		if ( null === $value || ! in_array( $item->event->channel, array( 'whatsapp', 'instagram' ), true ) || ( $echo && 'instagram' !== $item->event->channel ) ) {
			return false;
		}
		$key = ( $this->key )( $item->event->channel, $item->event->account, $item->event->message_id );
		$receipt = Delivery::from( $value );
		if ( $echo ) {
			// Un eco nunca se aparca: si no confirma un envío conocido, es una respuesta desde la aplicación nativa y no hay nada que aplicar.
			if ( ! $this->apply_key( $key, $receipt ) ) {
				$this->reconcile_echo( $item, $key, $receipt );
			}
			return true;
		}
		if ( ! $this->apply_key( $key, $receipt ) && ! $this->reconcile_job( $item->metadata['callback'] ?? null, $key, $receipt ) ) {
			$this->park( $key, $value );
		}
		return true;
	}

	/** Aplica los acuses aparcados cuyo mensaje ya tiene su ID de proveedor y descarta los caducados. */
	public function drain(): int {
		if ( array() === $this->load() ) {
			return 0;
		}
		return $this->work->run_or_join(
			function (): int {
				$this->work->lock( 'receipts' );
				$parked = $this->load();
				if ( array() === $parked ) {
					return 0;
				}
				$now     = (int) ( $this->now )();
				$applied = 0;
				foreach ( $parked as $key => $entry ) {
					$value = $entry['r'] ?? null;
					if ( $now - (int) ( $entry['at'] ?? 0 ) > self::PARK_TTL || ! is_string( $value ) || null === Delivery::tryFrom( $value ) ) {
						unset( $parked[ $key ] );
						continue;
					}
					if ( $this->apply_key( (string) $key, Delivery::from( $value ) ) ) {
						unset( $parked[ $key ] );
						++$applied;
					}
				}
				$this->save( $parked );
				return $applied;
			}
		);
	}

	/**
	 * Aplica un acuse al mensaje con esa huella.
	 *
	 * @param string   $key Huella del ID de proveedor.
	 * @param Delivery $receipt Acuse recibido.
	 * @return bool Había mensaje con esa huella.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function apply_key( string $key, Delivery $receipt ): bool {
		return $this->work->run_or_join(
			function () use ( $key, $receipt ): bool {
				$m   = $this->db->prefix . 'bsc_chat_messages';
				$t   = $this->db->prefix . 'bsc_chat_threads';
				$row = $this->db->get_row( $this->db->prepare( "SELECT id,thread_id,delivery FROM `{$m}` WHERE provider_key=UNHEX(%s) FOR UPDATE", $key ), ARRAY_A );
				if ( ! is_array( $row ) ) {
					return false;
				}
				try {
					$next = Delivery::apply_receipt( Delivery::from( (string) $row['delivery'] ), $receipt );
				} catch ( DomainException | ValueError $error ) {
					// Mensaje interno, cancelado o aún sin estado externo: el acuse no le corresponde. Está resuelto.
					return true;
				}
				if ( $next->value === $row['delivery'] ) {
					return true;
				}
				$conn    = $this->work->connection_id();
				$updated = $this->db->query( $this->db->prepare( "UPDATE `{$m}` SET delivery=%s WHERE id=%s AND delivery=%s AND CONNECTION_ID()={$conn}", $next->value, $row['id'], $row['delivery'] ) );
				if ( false === $updated ) {
					throw new RuntimeException( 'receipt_write_failed' );
				}
				$thread = $this->db->get_row( $this->db->prepare( "SELECT team_id,version FROM `{$t}` WHERE id=%s", $row['thread_id'] ), ARRAY_A );
				if ( is_array( $thread ) ) {
					( $this->changed )( (int) $thread['team_id'], (int) $thread['version'], (string) $row['thread_id'], (string) $row['id'] );
				}
				return true;
			}
		);
	}

	/**
	 * Concilia un acuse con un envío incierto por la referencia del trabajo.
	 *
	 * @param mixed    $job_id Referencia `biz_opaque_callback_data` del acuse.
	 * @param string   $key Huella del ID del proveedor que trae el acuse.
	 * @param Delivery $receipt Acuse recibido.
	 * @return bool Había un envío sin ID de proveedor con esa referencia.
	 */
	private function reconcile_job( mixed $job_id, string $key, Delivery $receipt ): bool {
		if ( ! is_string( $job_id ) || 1 !== preg_match( '/^[0-9a-f-]{36}$/D', $job_id ) ) {
			return false;
		}
		return $this->work->run_or_join(
			function () use ( $job_id, $key, $receipt ): bool {
				$p   = $this->db->prefix . 'bsc_chat_';
				$ref = $this->db->get_var( $this->db->prepare( "SELECT ref_id FROM `{$p}jobs` WHERE id=%s AND kind='message.send'", $job_id ) );
				if ( ! is_string( $ref ) || '' === $ref ) {
					return false;
				}
				$row = $this->db->get_row( $this->db->prepare( "SELECT id,thread_id,delivery FROM `{$p}messages` WHERE id=%s AND provider_key IS NULL FOR UPDATE", $ref ), ARRAY_A );
				if ( ! is_array( $row ) ) {
					return false;
				}
				try {
					$next = Delivery::apply_receipt( Delivery::from( (string) $row['delivery'] ), $receipt );
				} catch ( DomainException | ValueError $error ) {
					return false;
				}
				$conn    = $this->work->connection_id();
				$updated = $this->db->query( $this->db->prepare( "UPDATE `{$p}messages` SET provider_key=UNHEX(%s),delivery=%s WHERE id=%s AND provider_key IS NULL AND delivery=%s AND CONNECTION_ID()={$conn}", $key, $next->value, $row['id'], $row['delivery'] ) );
				if ( 1 !== $updated ) {
					throw new RuntimeException( 'receipt_write_failed' );
				}
				$this->announce( (string) $row['thread_id'], (string) $row['id'] );
				return true;
			}
		);
	}

	/**
	 * Un eco con el mid y el texto de un único envío incierto del mismo destinatario lo confirma y le da su ID de proveedor.
	 *
	 * @param ChannelEvent $item Eco de Instagram.
	 * @param string       $key Huella del mid del eco.
	 * @param Delivery     $receipt Acuse.
	 */
	private function reconcile_echo( ChannelEvent $item, string $key, Delivery $receipt ): void {
		$text = $item->metadata['echo_text'] ?? null;
		if ( null === $this->echo || ! is_string( $text ) || '' === trim( $text ) ) {
			return;
		}
		$id = ( $this->echo )( $item->event->channel, $item->event->account, $item->event->sender, trim( $text ) );
		if ( null === $id ) {
			return;
		}
		$this->work->run_or_join(
			function () use ( $id, $key, $receipt ): void {
				$p   = $this->db->prefix . 'bsc_chat_';
				$row = $this->db->get_row( $this->db->prepare( "SELECT id,thread_id,delivery FROM `{$p}messages` WHERE id=%s AND provider_key IS NULL AND delivery='uncertain' FOR UPDATE", $id ), ARRAY_A );
				if ( ! is_array( $row ) ) {
					return;
				}
				$conn    = $this->work->connection_id();
				$updated = $this->db->query( $this->db->prepare( "UPDATE `{$p}messages` SET provider_key=UNHEX(%s),delivery=%s WHERE id=%s AND provider_key IS NULL AND delivery='uncertain' AND CONNECTION_ID()={$conn}", $key, $receipt->value, $row['id'] ) );
				if ( 1 !== $updated ) {
					throw new RuntimeException( 'receipt_write_failed' );
				}
				$this->announce( (string) $row['thread_id'], (string) $row['id'] );
			}
		);
	}

	/**
	 * Avisa del cambio de un mensaje.
	 *
	 * @param string $thread_id Hilo.
	 * @param string $message Mensaje.
	 */
	private function announce( string $thread_id, string $message ): void {
		$t   = $this->db->prefix . 'bsc_chat_threads';
		$row = $this->db->get_row( $this->db->prepare( "SELECT team_id,version FROM `{$t}` WHERE id=%s", $thread_id ), ARRAY_A );
		if ( is_array( $row ) ) {
			( $this->changed )( (int) $row['team_id'], (int) $row['version'], $thread_id, $message );
		}
	}

	/**
	 * Aparca un acuse sin mensaje, conservando el más avanzado por huella.
	 *
	 * La lectura, la mezcla y la escritura van bajo el mismo bloqueo: dos webhooks simultáneos se turnan y ninguno pierde su acuse.
	 *
	 * @param string $key Huella.
	 * @param string $value Valor del acuse.
	 */
	private function park( string $key, string $value ): void {
		$this->work->run_or_join(
			function () use ( $key, $value ): void {
				$this->work->lock( 'receipts' );
				$parked = $this->load();
				$best   = $parked[ $key ]['r'] ?? null;
				if ( is_string( $best ) && ( self::RANK[ $best ] ?? -1 ) >= self::RANK[ $value ] ) {
					$value = $best;
				}
				$parked[ $key ] = array(
					'r'  => $value,
					'at' => (int) ( $this->now )(),
				);
				if ( count( $parked ) > self::PARK_MAX ) {
					uasort( $parked, static fn( array $a, array $b ): int => $a['at'] <=> $b['at'] );
					$parked = array_slice( $parked, -self::PARK_MAX, null, true );
				}
				$this->save( $parked );
			}
		);
	}

	/**
	 * Lee lo aparcado de la base, nunca de la caché de opciones.
	 *
	 * @return array<string,array{r:string,at:int}>
	 */
	private function load(): array {
		$raw  = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM `{$this->db->options}` WHERE option_name=%s", self::OPTION ) );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Guarda lo aparcado en la misma conexión que el bloqueo.
	 *
	 * @param array<string,array{r:string,at:int}> $parked Acuses aparcados.
	 * @throws RuntimeException Si falla la escritura.
	 */
	private function save( array $parked ): void {
		$conn = $this->work->connection_id();
		$json = json_encode( $parked, JSON_THROW_ON_ERROR );
		$ok   = $this->db->query( $this->db->prepare( "INSERT INTO `{$this->db->options}` (option_name,option_value,autoload) SELECT %s,%s,'no' WHERE CONNECTION_ID()={$conn} ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)", self::OPTION, $json ) );
		if ( false === $ok ) {
			throw new RuntimeException( 'receipt_park_failed' );
		}
	}
}
