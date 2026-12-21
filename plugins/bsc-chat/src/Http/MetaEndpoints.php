<?php
/**
 * Alta de los endpoints públicos de Meta con la cuenta configurada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Ports\BatchAdapter;
use Closure;

/**
 * Construye el `WebhookController` de WhatsApp solo si la configuración está completa.
 *
 * Una pieza ausente deja la ruta sin registrar: no hay endpoint a medias. La configuración llega ya resuelta por el módulo (del
 * entorno y de las claves del servidor en modo supervisado; de un sustituto de prueba en simulación). Aquí solo se valida su forma
 * y nunca se copia un secreto a un mensaje de error.
 */
final class MetaEndpoints {
	/**
	 * Registra la ruta de WhatsApp.
	 *
	 * @param array{account:string,waba_id:string,app_secret:string,verify_token:string} $config Cuenta y secretos del servidor.
	 * @param BatchAdapter $adapter Adaptador de WhatsApp con su transporte.
	 * @param Closure      $receive Receptor durable de los hechos autenticados.
	 * @phpstan-param Closure(list<\BSC\Chat\Application\Data\ChannelEvent>):void $receive
	 * @return WebhookController|null El controlador registrado, o null si la configuración no está completa.
	 */
	public static function whatsapp( #[\SensitiveParameter] array $config, BatchAdapter $adapter, Closure $receive ): ?WebhookController {
		$account = $config['account'] ?? null;
		$waba    = $config['waba_id'] ?? null;
		$secret  = $config['app_secret'] ?? null;
		$verify  = $config['verify_token'] ?? null;
		if ( ! is_string( $account ) || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $account )
			|| ! is_string( $waba ) || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $waba )
			|| ! is_string( $secret ) || '' === $secret || ! is_string( $verify ) || '' === $verify ) {
			return null;
		}
		$controller = new WebhookController(
			array(
				'whatsapp' => array(
					'adapter'  => $adapter,
					'accounts' => array(
						$account => array(
							'verify_token' => $verify,
							'app_secret'   => $secret,
							'waba_id'      => $waba,
						),
					),
				),
			),
			$receive
		);
		$controller->register();
		return $controller;
	}
}
