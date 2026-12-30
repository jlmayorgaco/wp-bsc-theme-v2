<?php
/**
 * Evidencia de contacto del aviso de cupos de talleres.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Outreach\Consent;
use BSC\Chat\Ports\ConsentStore;
use BSC\Chat\Ports\ContactFacts;
use Closure;
use Throwable;

/**
 * Lee, con lo que ya guarda el servidor, si se puede avisar de un cupo a una persona por un canal.
 *
 * La persona llega como el alias `thread:<hilo>` que pone la lista de espera: de ahí salen la identidad, el canal y la cuenta. Nada
 * viene del modelo ni del cliente.
 *
 * Reglas, por canal:
 * - WhatsApp e Instagram: autorizada solo si la clienta pidió el aviso en ese hilo (evidencia propia, vigente) y no tiene una baja de
 *   marketing vigente en el historial de consentimientos (BAJA01). La baja gana siempre. La ventana de 24 h y la plantilla las
 *   decide la política de salida al entregar, no esta lectura.
 * - Web: autorizada con la petición vigente (su consentimiento explícito). Que la sesión siga viva lo decide la ventana al entregar
 *   (`session_expired`), para que el motivo quede claro. La web no guarda consentimientos: no hay baja.
 * - Cualquier dato que no se pueda leer cierra: nada autorizado, y `withdrawn` verdadero si el historial falla (ante la duda, no).
 * - La compra posterior no se mide aquí: la lista de espera se cierra al confirmarse la reserva del taller.
 */
final class WorkshopContactFacts implements ContactFacts {
	/** Vigencia de la petición, igual que la espera. */
	private const TTL = 45 * 86400;

	/**
	 * Recibe los almacenes que ya existen.
	 *
	 * @param ConsentStore $consents Historial de permisos por identidad y finalidad.
	 * @param Closure      $identity `fn(string $thread): ?array{identity_id:string,channel:string,account:string,sender:string}` leído del servidor.
	 * @param Closure      $requested `fn(string $thread): bool` la clienta pidió el aviso y sigue vigente.
	 * @param Closure      $open_issue `fn(string $thread): bool` incidencia abierta o hilo con una asesora.
	 */
	public function __construct(
		private readonly ConsentStore $consents,
		private readonly Closure $identity,
		private readonly Closure $requested,
		private readonly Closure $open_issue
	) {}

	/**
	 * Vigencia en segundos de la petición, para quien la guarda.
	 */
	public static function ttl(): int {
		return self::TTL;
	}

	/**
	 * Lee permiso, baja, compra e incidencia.
	 *
	 * @param string              $purpose Motivo comercial.
	 * @param string              $person Clave seudónima de la persona.
	 * @param string              $channel Canal que quiere contactar.
	 * @param array<string,mixed> $subject Correo, cuenta, instante, pedido y alias.
	 * @return array<string,bool>
	 */
	public function facts( string $purpose, string $person, string $channel, array $subject ): array {
		$closed = array(
			'authorized' => false,
			'withdrawn'  => false,
			'purchased'  => false,
			'issue_open' => false,
		);
		$thread = null;
		foreach ( (array) ( $subject['aliases'] ?? array() ) as $alias ) {
			if ( is_string( $alias ) && str_starts_with( $alias, 'thread:' ) ) {
				$thread = substr( $alias, 7 );
				break;
			}
		}
		if ( ! is_string( $thread ) || '' === $thread ) {
			return $closed;
		}
		try {
			$who = ( $this->identity )( $thread );
			if ( ! is_array( $who ) || $who['channel'] !== $channel ) {
				return $closed;
			}
			$issue     = true === ( $this->open_issue )( $thread );
			$requested = true === ( $this->requested )( $thread );
			if ( 'web' === $channel ) {
				return array(
					'authorized' => $requested,
					'withdrawn'  => false,
					'purchased'  => false,
					'issue_open' => $issue,
				);
			}
			if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ) {
				return $closed;
			}
			$withdrawn = $this->withdrawn( $thread, $who );
			return array(
				'authorized' => $requested && ! $withdrawn,
				'withdrawn'  => $withdrawn,
				'purchased'  => false,
				'issue_open' => $issue,
			);
		} catch ( Throwable ) {
			// Sin poder leer el historial no se avisa: la baja podría estar vigente.
			return array(
				'authorized' => false,
				'withdrawn'  => true,
				'purchased'  => false,
				'issue_open' => false,
			) ;
		}
	}

	/**
	 * Si la última decisión de marketing de la identidad es una baja.
	 *
	 * @param string              $thread Hilo.
	 * @param array<string,mixed> $who Identidad del hilo.
	 */
	private function withdrawn( string $thread, array $who ): bool {
		$decisions = $this->consents->list(
			array(
				'thread_id'   => $thread,
				'identity_id' => $who['identity_id'],
				'account'     => $who['account'],
				'channel'     => $who['channel'],
				'team'        => (int) ( $who['team'] ?? 1 ),
			)
		);
		foreach ( $decisions as $decision ) {
			if ( $decision instanceof Consent && 'marketing' === $decision->purpose && 'withdrawn' === $decision->state ) {
				return true;
			}
		}
		return false;
	}
}
