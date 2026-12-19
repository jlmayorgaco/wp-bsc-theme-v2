<?php
/**
 * Contrato de decisión de salida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Evalúa una salida con autorización y hechos de la conversación. */
interface ChannelPolicy {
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
	public function decide( string $channel, string $account, string $sender, string $purpose, ?string $template, array $grant, array $events ): array;

	/**
	 * Duración de la ventana de respuesta libre. Solo lectura: no cambia ninguna decisión.
	 *
	 * @param string $channel Canal de salida.
	 * @param string $account Cuenta empresarial.
	 * @return int|null Segundos de ventana, o null si no hay política vigente.
	 */
	public function window_seconds( string $channel, string $account ): ?int;
}
