<?php
/**
 * Resumen del traspaso Web a WhatsApp, como aviso interno del hilo (CAN04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Ports\ConversationStore;
use DomainException;
use InvalidArgumentException;

/**
 * Deja en el hilo de WhatsApp una línea del sistema, interna (`event` + `Delivery::Internal`), con el asunto y las líneas de la bolsa que la
 * clienta traía en la web. La ven en la bandeja las personas con permiso de lectura, como los avisos de IA31, y no se entrega nunca a la
 * clienta: la entrega solo recoge mensajes con salida pendiente y un `event` interno no la tiene. El texto sale de un resumen ya limpio por
 * `ContinueOnWhatsApp::summarize`; se limpia otra vez aquí.
 */
final class RecordHandoffSummary {
	/** Marca estable del aviso. */
	public const MARK = '[web_handoff]';

	/**
	 * Recibe el historial.
	 *
	 * @param ConversationStore $store Historial condicional por versión.
	 */
	public function __construct( private readonly ConversationStore $store ) {}

	/**
	 * Texto del aviso para el equipo.
	 *
	 * @param array<string,mixed> $summary Resumen entregado por `claim_summary`.
	 */
	public static function describe( array $summary ): string {
		$clean = ContinueOnWhatsApp::summarize( is_array( $summary['items'] ?? null ) ? $summary['items'] : array(), is_string( $summary['subject'] ?? null ) ? $summary['subject'] : null );
		if ( null === $clean ) {
			return '';
		}
		$lines = array();
		foreach ( $clean['items'] as $item ) {
			$lines[] = $item['qty'] . ' × ' . ( '' === $item['label'] ? 'producto' : $item['label'] ) . ' (#' . $item['id'] . ')';
		}
		return 'Continuidad desde la web · Asunto: ' . ( $clean['subject'] ?? 'sin asunto' ) . ' · Bolsa: ' . ( array() === $lines ? 'vacía' : implode( '; ', $lines ) ) . ' · No se envió nada a la clienta ' . self::MARK;
	}

	/**
	 * Guarda el aviso en el hilo de WhatsApp. Reintenta una vez si otra escritura se adelantó.
	 *
	 * @param string              $thread_id Hilo de WhatsApp.
	 * @param int                 $team Equipo.
	 * @param array<string,mixed> $summary Resumen entregado por `claim_summary`.
	 * @return bool Verdadero si quedó guardado.
	 */
	public function record( string $thread_id, int $team, array $summary ): bool {
		$text = self::describe( $summary );
		if ( '' === $text ) {
			return false;
		}
		for ( $attempt = 0; $attempt < 2; ++$attempt ) {
			try {
				$thread = $this->store->get( $thread_id, $team );
				if ( null === $thread ) {
					return false;
				}
				$this->store->append( $thread_id, $team, new Message( $thread->sequence_no + 1, 'system', 'event', $text, Delivery::Internal ), $thread->version );
				return true;
			} catch ( DomainException $error ) {
				unset( $error ); // Versión o secuencia vencida: se relee y se intenta otra vez.
			} catch ( InvalidArgumentException $error ) {
				return false; // Identificador que no es de un hilo.
			}
		}
		return false;
	}
}
