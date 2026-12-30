<?php
/**
 * Registro cerrado de acciones internas extensibles (OPS06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Extensions;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ExtensionAction;
use BSC\Chat\Ports\ExtensionLedger;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Resuelve claves de una lista cerrada a adaptadores inyectados. Ni una URL, ni un identificador de la IA, ni el
 * cuerpo de la solicitud eligen una clase: una clave que no está en KEYS no existe, y un adaptador solo entra por el
 * constructor. No hay un método que ejecute algo arbitrario: cada acción pasa por vista previa, permiso, confirmación
 * ligada a esa vista previa, aplicación única por clave y relectura del resultado.
 */
final class ExtensionActions {
	/** Lista cerrada: clave => etiqueta y capacidad que exige la acción. */
	public const KEYS = array(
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

	/** Campos de la entrada: los únicos que llegan a un adaptador. */
	public const FIELDS = array( 'reference', 'quantity', 'option' );

	/** Segundos de vigencia de una vista previa. */
	private const TTL = 600;

	/**
	 * Adaptadores por clave. Una clave sin adaptador queda en atención manual.
	 *
	 * @var array<string,ExtensionAction>
	 */
	private array $adapters;

	/**
	 * Recibe los servicios ya construidos.
	 *
	 * @param array<string,ExtensionAction> $adapters Adaptadores por clave de KEYS. Una clave ajena a la lista se rechaza.
	 * @param ExtensionLedger|null          $ledger Libro durable de repeticiones. Sin libro, ninguna acción se habilita.
	 * @param Closure                       $secret Secreto de firma de vistas previas: () => string de al menos 32 bytes.
	 * @param Clock                         $clock Reloj.
	 * @param Closure                       $enabled Interruptor de la función: () => bool.
	 * @throws InvalidArgumentException Si un adaptador no corresponde a la lista cerrada.
	 */
	public function __construct( array $adapters, private readonly ?ExtensionLedger $ledger, private readonly Closure $secret, private readonly Clock $clock, private readonly Closure $enabled ) {
		foreach ( $adapters as $key => $adapter ) {
			if ( ! is_string( $key ) || ! isset( self::KEYS[ $key ] ) || ! $adapter instanceof ExtensionAction ) {
				throw new InvalidArgumentException( 'unknown_extension_action' );
			}
		}
		$this->adapters = $adapters;
	}

	/**
	 * Acciones que la persona puede usar, su modo y lo último hecho, aun con la función apagada.
	 *
	 * @param Actor $actor Persona autenticada con sus capacidades.
	 * @return array{enabled:bool,actions:list<array{key:string,label:string,capability:string,mode:string}>,recent:list<array{action:string,reference:string,status:string,at:int}>}
	 */
	public function catalog( Actor $actor ): array {
		$on      = $this->on();
		$actions = array();
		foreach ( self::KEYS as $key => $meta ) {
			if ( $on && in_array( $meta['capability'], $actor->capabilities, true ) ) {
				$actions[] = array(
					'key'        => $key,
					'label'      => $meta['label'],
					'capability' => $meta['capability'],
					'mode'       => $this->ready( $key ) ? 'enabled' : 'manual',
				);
			}
		}
		$recent = array();
		if ( null !== $this->ledger ) {
			foreach ( $this->ledger->recent( 20 ) as $row ) {
				$meta = self::KEYS[ $row['action'] ] ?? null;
				if ( null !== $meta && in_array( $meta['capability'], $actor->capabilities, true ) ) {
					$recent[] = $row;
				}
			}
		}
		return array(
			'enabled' => $on,
			'actions' => $actions,
			'recent'  => $recent,
		);
	}

	/**
	 * Vista previa sin efectos. Sin adaptador devuelve atención manual y ningún token.
	 *
	 * @param Actor               $actor Persona autenticada.
	 * @param string              $key Clave de la lista cerrada.
	 * @param array<string,mixed> $raw Campos recibidos.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `not_found`, `forbidden`, `unavailable`, `invalid_request` o lo que rechace el adaptador.
	 */
	public function preview( Actor $actor, string $key, array $raw ): array {
		$meta  = $this->allowed( $actor, $key );
		$base  = array(
			'action'     => $key,
			'label'      => $meta['label'],
			'permission' => array( 'capability' => $meta['capability'] ),
		);
		$input = $this->input( $raw );
		if ( ! $this->ready( $key ) ) {
			return $base + array(
				'mode'             => 'manual',
				'preview'          => null,
				'version'          => null,
				'token'            => null,
				'expires_in'       => null,
				'confirm_required' => false,
			);
		}
		$seen = $this->adapters[ $key ]->preview( $input );
		$exp  = $this->clock->now()->getTimestamp() + self::TTL;
		return $base + array(
			'mode'             => 'enabled',
			'preview'          => array(
				'rows'   => $seen['rows'],
				'effect' => $seen['effect'],
			),
			'version'          => $seen['version'],
			'token'            => $this->sign( $actor, $key, $input, $seen['version'], $exp, bin2hex( random_bytes( 4 ) ) ),
			'expires_in'       => self::TTL,
			'confirm_required' => true,
		);
	}

	/**
	 * Confirma exactamente lo que mostró la vista previa. Repetir con la misma clave recupera el resultado.
	 *
	 * @param Actor               $actor Persona autenticada.
	 * @param string              $key Clave de la lista cerrada.
	 * @param array<string,mixed> $raw Campos de la vista previa.
	 * @param int                 $version Versión que vio la vista previa.
	 * @param string              $token Firma de la vista previa.
	 * @param string              $request Clave de la solicitud (UUID).
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `not_found`, `forbidden`, `unavailable`, `invalid_request`, `conflict` o `preview_used`.
	 */
	public function confirm( Actor $actor, string $key, array $raw, int $version, string $token, string $request ): array {
		$this->allowed( $actor, $key );
		$input = $this->input( $raw );
		if ( 1 !== preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $request ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( ! $this->ready( $key ) || null === $this->ledger ) {
			throw new OperationRejected( 'conflict' );
		}
		$hash   = hash_hmac( 'sha256', $actor->id . '|' . $key . '|' . $request, $this->secret() );
		$digest = hash( 'sha256', $key . '|' . $version . '|' . self::canonical( $input ) );
		// Primero el duplicado: un reintento recupera su resultado aunque la vista previa ya haya caducado.
		$seen = $this->ledger->recall( $hash );
		if ( null !== $seen ) {
			if ( ! hash_equals( $seen['digest'], $digest ) || null === $seen['result'] ) {
				throw new OperationRejected( 'conflict' );
			}
			return array( 'replayed' => true ) + $seen['result'];
		}
		if ( ! $this->valid( $token, $actor, $key, $input, $version ) ) {
			throw new OperationRejected( 'conflict' );
		}
		$spent = hash( 'sha256', $token );
		if ( $this->ledger->token_used( $spent ) ) {
			throw new OperationRejected( 'preview_used' );
		}
		$adapter = $this->adapters[ $key ];
		if ( $adapter->preview( $input )['version'] !== $version ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( ! $this->ledger->claim( $hash, $digest, $spent ) ) {
			throw new OperationRejected( 'conflict' );
		}
		try {
			$done = $adapter->apply( $input, $version, $request );
		} catch ( OperationRejected $error ) {
			// Rechazo conocido: no hubo efecto, la clave se puede reintentar.
			$this->ledger->release( $hash );
			throw $error;
		} catch ( Throwable $error ) {
			// Resultado incierto: la reserva queda para conciliar y no se repite a ciegas.
			throw new OperationRejected( 'unavailable' );
		}
		$ok     = $this->reread( $adapter, $done['reference'] );
		$result = array(
			'action'    => $key,
			'status'    => $ok ? 'done' : 'unverified',
			'reference' => $done['reference'],
			'summary'   => $done['summary'],
			'verified'  => $ok,
		);
		$this->ledger->settle( $hash, $result );
		return array( 'replayed' => false ) + $result;
	}

	/**
	 * Forma única y sin ambigüedad de una entrada normalizada, para firmar y comparar.
	 *
	 * @param array<string,mixed> $input Entrada normalizada.
	 */
	private static function canonical( array $input ): string {
		$out = '';
		foreach ( self::FIELDS as $field ) {
			// Solo los campos presentes, con su largo: ausente, vacío, "-" y 0 son formas distintas.
			if ( array_key_exists( $field, $input ) ) {
				$value = (string) $input[ $field ];
				$out  .= $field . '=' . strlen( $value ) . ':' . $value . ';';
			}
		}
		return $out;
	}

	/** Si la función está encendida y hay secreto utilizable. */
	private function on(): bool {
		return true === ( $this->enabled )() && strlen( $this->secret() ) >= 32;
	}

	/**
	 * Si la acción tiene adaptador y hay libro donde recordarla.
	 *
	 * @param string $key Clave de la lista cerrada.
	 */
	private function ready( string $key ): bool {
		return isset( $this->adapters[ $key ] ) && null !== $this->ledger;
	}

	/** Secreto de firma; vacío si la lectura falla. */
	private function secret(): string {
		try {
			$value = ( $this->secret )();
		} catch ( Throwable $error ) {
			return '';
		}
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Resuelve la clave de la lista y comprueba función y capacidad.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $key Clave recibida.
	 * @return array{label:string,capability:string}
	 * @throws OperationRejected Si no existe, está apagada o falta capacidad.
	 */
	private function allowed( Actor $actor, string $key ): array {
		if ( ! array_key_exists( $key, self::KEYS ) ) {
			throw new OperationRejected( 'not_found' );
		}
		$meta = self::KEYS[ $key ];
		if ( ! in_array( $meta['capability'], $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
		if ( ! $this->on() ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $meta;
	}

	/**
	 * Normaliza la entrada y rechaza lo que no es de la lista de campos.
	 *
	 * @param array<string,mixed> $raw Campos recibidos.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `invalid_request`.
	 */
	private function input( array $raw ): array {
		if ( array() !== array_diff( array_keys( $raw ), self::FIELDS ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$reference = $raw['reference'] ?? null;
		if ( ! is_string( $reference ) || '' === $reference || strlen( $reference ) > 64 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $reference ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$input = array( 'reference' => $reference );
		if ( isset( $raw['quantity'] ) ) {
			if ( ! is_int( $raw['quantity'] ) || $raw['quantity'] < 0 || $raw['quantity'] > 1000 ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$input['quantity'] = $raw['quantity'];
		}
		if ( isset( $raw['option'] ) ) {
			if ( ! is_string( $raw['option'] ) || strlen( $raw['option'] ) > 40 || 1 === preg_match( '/[\x00-\x1f\x7f]/', $raw['option'] ) ) {
				throw new OperationRejected( 'invalid_request' );
			}
			$input['option'] = $raw['option'];
		}
		return $input;
	}

	/**
	 * Firma la vista previa: persona, acción, contenido, versión y vencimiento.
	 *
	 * @param Actor               $actor Persona.
	 * @param string              $key Acción.
	 * @param array<string,mixed> $input Entrada normalizada.
	 * @param int                 $version Versión vista.
	 * @param int                 $exp Vencimiento (segundos Unix).
	 * @param string              $nonce Ocho caracteres hexadecimales aleatorios: cada vista previa es única y de un solo uso.
	 */
	private function sign( Actor $actor, string $key, array $input, int $version, int $exp, string $nonce ): string {
		$mac = hash_hmac( 'sha256', $actor->id . '|' . $key . '|' . hash( 'sha256', self::canonical( $input ) ) . '|' . $version . '|' . $exp . '|' . $nonce, $this->secret() );
		return $exp . '.' . $nonce . '.' . substr( $mac, 0, 48 );
	}

	/**
	 * Comprueba que el token es de esta persona, acción, contenido y versión, y que no caducó.
	 *
	 * @param string              $token Token recibido.
	 * @param Actor               $actor Persona.
	 * @param string              $key Acción.
	 * @param array<string,mixed> $input Entrada normalizada.
	 * @param int                 $version Versión declarada.
	 */
	private function valid( string $token, Actor $actor, string $key, array $input, int $version ): bool {
		if ( 1 !== preg_match( '/^([0-9]{1,12})\.([0-9a-f]{8})\.[0-9a-f]{48}$/D', $token, $parts ) ) {
			return false;
		}
		$exp = (int) $parts[1];
		return $exp >= $this->clock->now()->getTimestamp() && hash_equals( $this->sign( $actor, $key, $input, $version, $exp, $parts[2] ), $token );
	}

	/**
	 * Relee el resultado; un fallo de la lectura cuenta como sin verificar.
	 *
	 * @param ExtensionAction $adapter Adaptador.
	 * @param string          $reference Referencia devuelta.
	 */
	private function reread( ExtensionAction $adapter, string $reference ): bool {
		try {
			return true === $adapter->verify( $reference );
		} catch ( Throwable $error ) {
			return false;
		}
	}
}
