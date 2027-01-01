<?php
/**
 * Aviso al equipo cuando una conversación espera atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use Closure;
use Throwable;

/**
 * Avisa a quien está en turno por push y, si no llega o no está activo, por correo.
 *
 * El aviso es un envío al equipo: solo lleva canal y motivo, nunca texto, nombre,
 * teléfono ni identificador del hilo. Nada de lo que falle aquí se propaga: atender
 * la conversación no depende del servicio de avisos.
 */
final readonly class NotifyTeam {
	/** Motivos permitidos y su texto para el equipo. */
	private const REASONS = array(
		'waiting'       => 'Una clienta espera respuesta.',
		'transfer'      => 'Te traspasaron una conversación.',
		// VT15: un envío del chat superó su plazo estimado sin acuse. Sin datos de la clienta ni del pedido.
		'late_delivery' => 'Un envío superó su plazo estimado.',
	);

	/** Etiqueta visible de cada canal. */
	private const CHANNELS = array(
		'whatsapp'  => 'WhatsApp',
		'instagram' => 'Instagram',
		'web'       => 'Chat web',
	);

	/**
	 * Recibe las fuentes y los transportes como funciones; Module las conecta.
	 *
	 * @param Closure $on_duty Personas en turno: (cuenta, equipo, canal) => list<int>.
	 * @param Closure $preferences Preferencias de una persona: (usuario) => array{enabled:bool,push:bool,mail:bool}.
	 * @param Closure $claim Reclama un aviso de forma atómica: (clave) => bool; falso si ya existía.
	 * @param Closure $release Libera un reclamo cuando no salió ningún aviso: (clave) => void.
	 * @param Closure $push Envía push: (usuario, carga) => bool.
	 * @param Closure $mail Envía correo: (usuario, asunto, cuerpo) => bool.
	 */
	public function __construct(
		private Closure $on_duty,
		private Closure $preferences,
		private Closure $claim,
		private Closure $release,
		private Closure $push,
		private Closure $mail
	) {}

	/**
	 * Avisa una vez por persona, hilo y motivo.
	 *
	 * @param int    $account Cuenta autorizada.
	 * @param int    $team Equipo autorizado.
	 * @param string $channel Canal del hilo.
	 * @param string $thread Hilo; solo sirve para no repetir y no sale en el aviso.
	 * @param string $reason Motivo: waiting, transfer o late_delivery.
	 * @return array{notified:int,push:int,mail:int,muted:int,duplicate:int,failed:int}
	 * @throws OperationRejected Si el ámbito, el canal o el motivo no son válidos.
	 */
	public function notify( int $account, int $team, string $channel, string $thread, string $reason ): array {
		if ( $account < 1 || $team < 1 || ! isset( self::CHANNELS[ $channel ] ) || ! isset( self::REASONS[ $reason ] ) || '' === $thread || strlen( $thread ) > 200 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$result = array(
			'notified'  => 0,
			'push'      => 0,
			'mail'      => 0,
			'muted'     => 0,
			'duplicate' => 0,
			'failed'    => 0,
		);
		try {
			$users = ( $this->on_duty )( $account, $team, $channel );
		} catch ( Throwable ) {
			return $result;
		}
		if ( ! is_array( $users ) ) {
			return $result;
		}
		$scope   = hash( 'sha256', implode( '|', array( $account, $team, $channel, $thread, $reason ) ) );
		$payload = array(
			'channel' => $channel,
			'reason'  => $reason,
			'title'   => 'late_delivery' === $reason ? 'Envío retrasado' : 'Chat en espera',
			'body'    => self::CHANNELS[ $channel ] . ': ' . self::REASONS[ $reason ],
			'tag'     => substr( $scope, 0, 32 ),
		);
		list( $ids, $invalid ) = self::ids( $users );
		$result['failed']     += $invalid;
		foreach ( $ids as $user ) {
			$this->to_user( $user, $scope, $payload, $result );
		}
		return $result;
	}

	/**
	 * Si el aviso no llegó a nadie y tampoco consta como ya enviado o silenciado: no hay destinatarias o todo falló.
	 * Quien registra avisos únicos debe reintentar en ese caso.
	 *
	 * @param array{notified:int,muted:int,duplicate:int} $result Resultado de `notify`.
	 */
	public static function reached_nobody( array $result ): bool {
		return 0 === $result['notified'] && 0 === $result['muted'] && 0 === $result['duplicate'];
	}

	/**
	 * Entrega a una persona sin dejar escapar ningún fallo.
	 *
	 * @param int                  $user Usuario en turno.
	 * @param string               $scope Huella del hilo y motivo.
	 * @param array<string,string> $payload Carga del aviso.
	 * @param array<string,int>    $result Contadores acumulados.
	 */
	private function to_user( int $user, string $scope, array $payload, array &$result ): void {
		try {
			$prefs = ( $this->preferences )( $user );
			$push  = is_array( $prefs ) && true === ( $prefs['enabled'] ?? false ) && true === ( $prefs['push'] ?? false );
			$mail  = is_array( $prefs ) && true === ( $prefs['enabled'] ?? false ) && true === ( $prefs['mail'] ?? false );
			if ( ! $push && ! $mail ) {
				++$result['muted'];
				return;
			}
			$key = 'adm12:' . substr( hash( 'sha256', $scope . '|' . $user ), 0, 40 );
			if ( true !== ( $this->claim )( $key ) ) {
				++$result['duplicate'];
				return;
			}
		} catch ( Throwable ) {
			++$result['failed'];
			return;
		}
		$by = $this->deliver( $user, $push, $mail, $payload );
		if ( null === $by ) {
			// Nadie recibió el aviso: se libera para que el siguiente mensaje reintente.
			self::attempt( fn(): bool => null === ( $this->release )( $key ) );
			++$result['failed'];
			return;
		}
		++$result['notified'];
		++$result[ $by ];
	}

	/**
	 * Intenta push y, si no llegó, correo.
	 *
	 * @param int                  $user Usuario.
	 * @param bool                 $push Si su preferencia admite push.
	 * @param bool                 $mail Si su preferencia admite correo.
	 * @param array<string,string> $payload Carga del aviso.
	 * @return 'push'|'mail'|null Medio que entregó, o nulo.
	 */
	private function deliver( int $user, bool $push, bool $mail, array $payload ): ?string {
		if ( $push && self::attempt( fn(): bool => ( $this->push )( $user, $payload ) ) ) {
			return 'push';
		}
		if ( $mail && self::attempt( fn(): bool => ( $this->mail )( $user, $payload['title'], $payload['body'] ) ) ) {
			return 'mail';
		}
		return null;
	}

	/**
	 * Normaliza ids a enteros positivos sin repetir; lo demás se cuenta aparte.
	 *
	 * @param array<mixed> $values Ids tal como los entrega la fuente.
	 * @return array{list<int>,int} Ids válidos y cantidad de inválidos.
	 */
	private static function ids( array $values ): array {
		$ids = array();
		$bad = 0;
		foreach ( $values as $value ) {
			if ( is_int( $value ) && $value > 0 ) {
				$ids[ $value ] = $value;
			} elseif ( is_string( $value ) && strlen( $value ) <= 18 && ctype_digit( $value ) && (int) $value > 0 ) {
				$ids[ (int) $value ] = (int) $value;
			} else {
				++$bad;
			}
		}
		return array( array_values( $ids ), $bad );
	}

	/**
	 * Ejecuta un transporte y trata cualquier excepción como «no entregado».
	 *
	 * @param Closure $call Envío que devuelve verdadero si entregó.
	 */
	private static function attempt( Closure $call ): bool {
		try {
			return true === $call();
		} catch ( Throwable ) {
			return false;
		}
	}
}
