<?php
/**
 * Política de salida de Meta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Ports\ChannelPolicy as ChannelPolicyPort;
use BSC\Chat\Ports\Clock;

/** Evalúa políticas versionadas por canal y cuenta. */
final readonly class ChannelPolicy implements ChannelPolicyPort {
	/**
	 * Recibe el reloj y las reglas de las cuentas autorizadas.
	 *
	 * @param Clock                                                                                                        $clock Reloj de evaluación.
	 * @param array<string,array<array-key,array{version:string,window_seconds:int,templates:array<string,list<string>>}>> $policies Políticas aprobadas por canal y cuenta.
	 */
	public function __construct( private Clock $clock, private array $policies ) {}

	/**
	 * Decide justo antes del envío. Los hechos y permisos deben proceder del servidor.
	 *
	 * @param string                                                                                        $channel Canal de salida.
	 * @param string                                                                                        $account Cuenta empresarial.
	 * @param string                                                                                        $sender Destinatario opaco.
	 * @param string                                                                                        $purpose Finalidad de la comunicación.
	 * @param string|null                                                                                   $template Nombre exacto de plantilla, si se solicita.
	 * @param array{channel:string,account:string,sender:string,purpose:string,granted:bool}                $grant Permiso por finalidad.
	 * @param list<array{event:\BSC\Chat\Application\Data\InboundEvent,kind:string,echo:bool,private:bool}> $events Hechos recibidos.
	 * @return array{allowed:bool,reason:string,version:?string,suggest_review:bool} Decisión sin contenido privado.
	 */
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array {
		$deny   = static fn( string $reason, ?string $version = null ): array => array(
			'allowed'        => false,
			'reason'         => $reason,
			'version'        => $version,
			'suggest_review' => true,
		);
		$policy = $this->policies[ $channel ][ $account ] ?? null;
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram' ), true ) || ! is_array( $policy )
			|| 'v1' !== ( $policy['version'] ?? null ) || ! is_int( $policy['window_seconds'] ?? null )
			|| $policy['window_seconds'] <= 0 || ! is_array( $policy['templates'] ?? null ) ) {
			return $deny( 'unknown_policy' );
		}
		$version = $policy['version'];
		if ( '' === $account || '' === $sender || ! in_array( $purpose, array( 'service', 'order', 'marketing' ), true )
			|| ( $grant['channel'] ?? null ) !== $channel || ( $grant['account'] ?? null ) !== $account
			|| ( $grant['sender'] ?? null ) !== $sender || ( $grant['purpose'] ?? null ) !== $purpose || true !== ( $grant['granted'] ?? null ) ) {
			return $deny( 'permission_missing', $version );
		}
		if ( null !== $template ) {
			$approved = $policy['templates'][ $purpose ] ?? array();
			if ( 'whatsapp' !== $channel || '' === $template || ! is_array( $approved ) || ! in_array( $template, $approved, true ) ) {
				return $deny( 'template_not_approved', $version );
			}
			return array(
				'allowed'        => true,
				'reason'         => 'template_approved',
				'version'        => $version,
				'suggest_review' => false,
			);
		}
		$now  = $this->clock->now();
		$last = null;
		foreach ( $events as $entry ) {
			$event = $entry['event'] ?? null;
			if ( ! $event instanceof InboundEvent || 'message.text' !== ( $entry['kind'] ?? null )
				|| false !== ( $entry['echo'] ?? null ) || true !== ( $entry['private'] ?? null )
				|| $channel !== $event->channel || $account !== $event->account || $sender !== $event->sender
				|| $event->occurred_at > $now ) {
				continue;
			}
			if ( null === $last || $event->occurred_at > $last ) {
				$last = $event->occurred_at;
			}
		}
		if ( null === $last || $now->getTimestamp() - $last->getTimestamp() >= $policy['window_seconds'] ) {
			return $deny( 'window_closed', $version );
		}
		return array(
			'allowed'        => true,
			'reason'         => 'window_open',
			'version'        => $version,
			'suggest_review' => false,
		);
	}

	/**
	 * Duración de la ventana de la política vigente, sin evaluar permisos ni hechos.
	 *
	 * @param string $channel Canal de salida.
	 * @param string $account Cuenta empresarial.
	 * @return int|null Segundos de ventana, o null si no hay política vigente.
	 */
	public function window_seconds( string $channel, string $account ): ?int {
		$policy = $this->policies[ $channel ][ $account ] ?? null;
		if ( ! is_array( $policy ) || 'v1' !== ( $policy['version'] ?? null ) || ! is_int( $policy['window_seconds'] ?? null ) || $policy['window_seconds'] <= 0 ) {
			return null;
		}
		return $policy['window_seconds'];
	}
}
