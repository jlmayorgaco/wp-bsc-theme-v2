<?php
/**
 * Canal web: entrega las respuestas a la sesión de la visitante.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\ChannelAdapter;
use BSC\Chat\Ports\Clock;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use wpdb;

/**
 * Tercer canal sobre ChannelAdapter. El destinatario (`sender`) es el `sid` de una sesión.
 *
 * No hay un servidor al que empujar: `send()` deja la respuesta cifrada en la bandeja de salida de esa
 * sesión y la visitante la recoge con una consulta incremental. La secuencia se asigna dentro de una
 * transacción corta que retiene la fila de la sesión hasta confirmar, de modo que dos emisores nunca
 * publican fuera de orden y la lectura por cursor no se salta ninguna respuesta.
 */
final class WebChannel implements ChannelAdapter {
	/** Máximo de caracteres de una respuesta. */
	public const MAX_REPLY = 2000;

	/** Texto que sustituye en la consulta pública la entrega del enlace de compra: el secreto no sale por `/web/poll` (VENTA06). */
	public const LINK_MARKER = 'Tu enlace de pago está listo. Usa el botón «Ir al pago seguro» para revisarlo antes de pagar.';

	/** Forma exacta con la que `ResolveLink` entrega el enlace: prefijo, dirección HTTPS y secreto de 64 hexadecimales. */
	private const LINK_SHAPE = '~^Enlace de compra BSC: https://[a-zA-Z0-9.-]{1,253}(?::[0-9]{1,5})?/(?:[a-zA-Z0-9._/-]+/)?[a-f0-9]{64}$~D';

	/**
	 * Tabla de sesiones.
	 *
	 * @var string
	 */
	private readonly string $sessions;

	/**
	 * Tabla de respuestas.
	 *
	 * @var string
	 */
	private readonly string $outbox;

	/**
	 * Conecta las tablas del canal.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Cifrado autenticado de las respuestas.
	 * @param Clock      $clock Reloj UTC.
	 * @param string     $account Cuenta única del canal web.
	 * @throws InvalidArgumentException Si el prefijo o la cuenta no son válidos.
	 */
	public function __construct( private readonly wpdb $db, private readonly Encryption $crypto, private readonly Clock $clock, private readonly string $account = 'bsc-web', private readonly ?WebEvidence $evidence = null ) {
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,46}$/D', $db->prefix ) || ! preg_match( '/^[a-zA-Z0-9_.:-]{1,64}$/D', $account ) ) {
			throw new InvalidArgumentException( 'invalid_configuration' );
		}
		$this->sessions = $db->prefix . 'bsc_chat_web_sessions';
		$this->outbox   = $db->prefix . 'bsc_chat_web_outbox';
	}

	/**
	 * Normaliza un evento web con los mismos campos que el resto de canales.
	 *
	 * @param array<string,mixed> $data Evento de entrada.
	 * @throws InvalidArgumentException Si el evento es inválido.
	 */
	public function normalize( array $data ): InboundEvent {
		$keys = array( 'channel', 'account', 'sender', 'event_id', 'message_id', 'timestamp' );
		if ( count( $data ) !== count( $keys ) || array_diff( $keys, array_keys( $data ) ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $data[ $key ] ) ) {
				throw new InvalidArgumentException( 'invalid_event' );
			}
		}
		if ( 'web' !== $data['channel'] || $this->account !== $data['account'] || 1 !== preg_match( '/^[0-9a-f]{32}$/D', $data['sender'] )
			|| 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $data['timestamp'] ) ) {
			throw new InvalidArgumentException( 'invalid_event' );
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i:s\Z', $data['timestamp'], new DateTimeZone( 'UTC' ) );
		if ( false === $date || $date->format( 'Y-m-d\TH:i:s\Z' ) !== $data['timestamp'] || $date > $this->clock->now() ) {
			throw new InvalidArgumentException( 'invalid_timestamp' );
		}
		return new InboundEvent( $data['channel'], $data['account'], $data['sender'], $data['event_id'], $data['message_id'], $date );
	}

	/**
	 * Publica una respuesta en la bandeja de la sesión.
	 *
	 * @param string $account Cuenta del canal.
	 * @param string $sender `sid` de la sesión destinataria.
	 * @param string $body Texto de la respuesta.
	 * @throws InvalidArgumentException Si el destinatario o el texto no son válidos.
	 * @throws RuntimeException Si el almacén devuelve un contador inválido (se concilia como pendiente).
	 * @throws \Throwable Cualquier otro fallo inesperado, tras revertir la transacción.
	 */
	public function send( string $account, string $sender, #[SensitiveParameter] string $body ): DeliveryResult {
		$text = self::plain( $body, self::MAX_REPLY );
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sender ) || null === $text ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		if ( $account !== $this->account ) {
			return new DeliveryResult( Delivery::Failed );
		}
		$now = (int) $this->clock->now()->format( 'U' );
		if ( false === $this->db->query( 'START TRANSACTION' ) ) {
			return new DeliveryResult( Delivery::Pending );
		}
		try {
			// La fila de la sesión queda retenida hasta confirmar: la secuencia se publica en orden.
			$taken = $this->db->query( $this->db->prepare( "UPDATE `{$this->sessions}` SET out_seq=LAST_INSERT_ID(out_seq+1) WHERE sid=%s AND revoked=0 AND expires_at>%d AND rotated_at>%d", $sender, $now, $now - VisitorSession::TOKEN_TTL ) );
			if ( 1 !== $taken ) {
				$this->db->query( 'ROLLBACK' );
				return new DeliveryResult( Delivery::Failed );
			}
			$seq = $this->db->get_var( 'SELECT LAST_INSERT_ID()' );
			if ( ! is_string( $seq ) || ! ctype_digit( $seq ) || '0' === $seq ) {
				throw new RuntimeException( 'web_outbox_unavailable' );
			}
			$cipher = $this->crypto->encrypt( $text, 'web_out:' . $sender . ':' . $seq );
			$saved  = $this->db->query( $this->db->prepare( "INSERT INTO `{$this->outbox}` (sid,seq,body_cipher,created_at) VALUES (%s,%d,%s,%d)", $sender, (int) $seq, $cipher, $now ) );
			if ( 1 !== $saved ) {
				throw new RuntimeException( 'web_outbox_unavailable' );
			}
			if ( false === $this->db->query( 'COMMIT' ) ) {
				// Sin confirmación no se sabe si quedó publicada: se concilia, no se reenvía a ciegas.
				return new DeliveryResult( Delivery::Uncertain );
			}
		} catch ( \Throwable $error ) {
			$this->db->query( 'ROLLBACK' );
			if ( $error instanceof RuntimeException ) {
				// Nada se publicó: se puede reintentar.
				return new DeliveryResult( Delivery::Pending );
			}
			throw $error;
		}
		// El identificador remoto no incluye el `sid`: es seguro para registros y exportaciones.
		$result = new DeliveryResult( Delivery::Sent, 'web:' . substr( hash( 'sha256', $sender ), 0, 16 ) . ':' . $seq );
		$this->evidence?->accepted( $result );
		return $result;
	}

	/**
	 * CAN03: deja el aviso fijo en la bandeja de la sesión, una sola vez por pausa.
	 *
	 * Bajo el bloqueo de la fila de la sesión mira la última entrada publicada: si ya es este mismo texto no añade otro, de modo que varios
	 * mensajes seguidos de la visitante dejan uno solo. Cualquier otra respuesta (de una persona o del bot) reabre el aviso para la
	 * siguiente pausa. No pasa por la IA ni gasta presupuesto.
	 *
	 * @param string $sid Sesión verificada.
	 * @param string $text Texto del aviso, del catálogo de copia (`web-hold`).
	 * @return bool Verdadero si se publicó un aviso nuevo.
	 * @throws InvalidArgumentException Si la sesión no tiene forma válida.
	 */
	public function notice( string $sid, string $text ): bool {
		$text = self::plain( $text, self::MAX_REPLY );
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || null === $text ) {
			throw new InvalidArgumentException( 'invalid_message' );
		}
		$now = (int) $this->clock->now()->format( 'U' );
		if ( false === $this->db->query( 'START TRANSACTION' ) ) {
			return false;
		}
		try {
			$row = $this->db->get_row( $this->db->prepare( "SELECT out_seq FROM `{$this->sessions}` WHERE sid=%s AND revoked=0 AND expires_at>%d AND rotated_at>%d FOR UPDATE", $sid, $now, $now - VisitorSession::TOKEN_TTL ), ARRAY_A );
			if ( ! is_array( $row ) ) {
				$this->db->query( 'ROLLBACK' );
				return false;
			}
			$last = (int) $row['out_seq'];
			if ( $last > 0 ) {
				$cipher = $this->db->get_var( $this->db->prepare( "SELECT body_cipher FROM `{$this->outbox}` WHERE sid=%s AND seq=%d", $sid, $last ) );
				if ( is_string( $cipher ) && $text === $this->crypto->decrypt( $cipher, 'web_out:' . $sid . ':' . $last ) ) {
					$this->db->query( 'ROLLBACK' );
					return false;
				}
			}
			$seq = $last + 1;
			$enc = $this->crypto->encrypt( $text, 'web_out:' . $sid . ':' . $seq );
			if ( 1 !== $this->db->query( $this->db->prepare( "UPDATE `{$this->sessions}` SET out_seq=%d WHERE sid=%s AND out_seq=%d", $seq, $sid, $last ) )
				|| 1 !== $this->db->query( $this->db->prepare( "INSERT INTO `{$this->outbox}` (sid,seq,body_cipher,created_at) VALUES (%s,%d,%s,%d)", $sid, $seq, $enc, $now ) )
				|| false === $this->db->query( 'COMMIT' ) ) {
				$this->db->query( 'ROLLBACK' );
				return false;
			}
		} catch ( \Throwable $error ) {
			$this->db->query( 'ROLLBACK' );
			throw $error;
		}
		return true;
	}

	/**
	 * Respuestas de una sola sesión posteriores a un cursor. La entrega del enlace de compra se devuelve como `LINK_MARKER`:
	 * el secreto solo lo lee `recent()`, para la ruta de checkout.
	 *
	 * @param string $sid Sesión ya verificada.
	 * @param int    $after Última secuencia que la visitante ya tiene.
	 * @param int    $limit Máximo de respuestas por lectura.
	 * @return list<array{seq:int,text:string,at:int}>
	 * @throws InvalidArgumentException Si el cursor o el identificador no son válidos.
	 * @throws RuntimeException Si el almacén falla o una respuesta no se puede autenticar.
	 */
	public function replies( string $sid, int $after, int $limit = 50 ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || $after < 0 || $limit < 1 || $limit > 100 ) {
			throw new InvalidArgumentException( 'invalid_request' );
		}
		$rows = $this->db->get_results( $this->db->prepare( "SELECT seq,body_cipher,created_at FROM `{$this->outbox}` WHERE sid=%s AND seq>%d ORDER BY seq ASC LIMIT {$limit}", $sid, $after ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'web_outbox_unavailable' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'seq'  => (int) $row['seq'],
				'text' => self::mask( $this->crypto->decrypt( (string) $row['body_cipher'], 'web_out:' . $sid . ':' . (int) $row['seq'] ) ),
				'at'   => (int) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Respuestas más recientes primero, SIN enmascarar. Solo para la ruta de checkout, que busca la última entrega del enlace.
	 *
	 * @param string $sid Sesión ya verificada.
	 * @param int    $after Solo secuencias mayores.
	 * @param int    $before Solo secuencias menores (0 = sin tope).
	 * @param int    $limit Máximo de respuestas.
	 * @return list<array{seq:int,text:string,at:int}>
	 * @throws InvalidArgumentException Si los parámetros no son válidos.
	 * @throws RuntimeException Si el almacén falla o una respuesta no se puede autenticar.
	 */
	public function recent( string $sid, int $after, int $before, int $limit = 100 ): array {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || $after < 0 || $before < 0 || $limit < 1 || $limit > 100 ) {
			throw new InvalidArgumentException( 'invalid_request' );
		}
		$cap  = $before > 0 ? ' AND seq<' . $before : '';
		$rows = $this->db->get_results( $this->db->prepare( "SELECT seq,body_cipher,created_at FROM `{$this->outbox}` WHERE sid=%s AND seq>%d{$cap} ORDER BY seq DESC LIMIT {$limit}", $sid, $after ), ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'web_outbox_unavailable' );
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = array(
				'seq'  => (int) $row['seq'],
				'text' => $this->crypto->decrypt( (string) $row['body_cipher'], 'web_out:' . $sid . ':' . (int) $row['seq'] ),
				'at'   => (int) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Sustituye la entrega del enlace de compra por su marcador.
	 *
	 * @param string $text Texto descifrado.
	 */
	private static function mask( #[SensitiveParameter] string $text ): string {
		return 1 === preg_match( self::LINK_SHAPE, $text ) || 1 === preg_match( \BSC\Chat\Application\Web\CheckoutAction::ORDER_MARKER, $text ) ? self::LINK_MARKER : $text;
	}

	/**
	 * Valida un texto que se mostrará como texto plano y lo devuelve sin cambios.
	 *
	 * No reescribe nada: lo que no es aceptable se rechaza entero, para no recortar en silencio lo que la
	 * persona escribió (`te quiero <3`). Se rechazan el marcado (`<` seguido de letra, `/`, `!` o `?`), los
	 * controles C0 y C1 salvo salto de línea y tabulador, los de formato Unicode (dirección, ancho cero,
	 * BOM) y los separadores de línea y párrafo. Los clientes deben mostrar el resultado con `textContent`.
	 *
	 * @param string $text Texto de entrada.
	 * @param int    $max Máximo de caracteres.
	 * @return string|null El mismo texto recortado en los extremos, o null si no es aceptable.
	 */
	public static function plain( #[SensitiveParameter] string $text, int $max ): ?string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return null;
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		// Se examina todo antes de recortar: trim() también descartaría NUL y tabulación vertical en silencio.
		if ( 1 === preg_match( '/[^\P{Cc}\n\t]|\p{Cf}|[\x{2028}\x{2029}]|<[a-zA-Z\/!?]/u', $text ) ) {
			return null;
		}
		$text = trim( $text, " \n\t" );
		if ( '' === $text || mb_strlen( $text, 'UTF-8' ) > $max ) {
			return null;
		}
		return $text;
	}
}
