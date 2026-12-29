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

	/**
	 * CAN02: registra las rutas de Meta con WhatsApp, Instagram o ambos, en un solo controlador.
	 *
	 * Un controlador por canal registraría dos veces la misma ruta, así que quien tenga dos canales usa este método. La cuenta de
	 * Instagram es la cuenta profesional (en producción, su ID numérico) y su secreto es el de la app de Instagram, distinto del de WhatsApp: una
	 * firma de un canal nunca vale en el otro. Una pieza ausente de un canal lo deja sin conexión sin afectar al otro.
	 *
	 * @param array{config:array<string,mixed>,adapter:BatchAdapter}|null $whatsapp Cuenta y adaptador de WhatsApp.
	 * @param array{config:array<string,mixed>,adapter:BatchAdapter}|null $instagram Cuenta y adaptador de Instagram.
	 * @param Closure $receive Receptor durable de los hechos autenticados.
	 * @phpstan-param Closure(list<\BSC\Chat\Application\Data\ChannelEvent>):void $receive
	 * @return WebhookController|null El controlador registrado, o null si ningún canal está completo.
	 */
	public static function connect( #[\SensitiveParameter] ?array $whatsapp, #[\SensitiveParameter] ?array $instagram, Closure $receive, ?Closure $observe = null ): ?WebhookController {
		$channels = array();
		$wa       = $whatsapp['config'] ?? null;
		if ( is_array( $wa ) && self::valid( $wa, array( 'account', 'waba_id' ) ) ) {
			$channels['whatsapp'] = array(
				'adapter'  => $whatsapp['adapter'],
				'accounts' => array(
					$wa['account'] => array(
						'verify_token' => $wa['verify_token'],
						'app_secret'   => $wa['app_secret'],
						'waba_id'      => $wa['waba_id'],
					),
				),
			);
		}
		$ig = $instagram['config'] ?? null;
		if ( is_array( $ig ) && self::valid( $ig, array( 'account' ) ) ) {
			$channels['instagram'] = array(
				'adapter'  => $instagram['adapter'],
				'accounts' => array(
					$ig['account'] => array(
						'verify_token' => $ig['verify_token'],
						'app_secret'   => $ig['app_secret'],
						'waba_id'      => null,
					),
				),
			);
		}
		if ( array() === $channels ) {
			return null;
		}
		$controller = new WebhookController( $channels, $receive, $observe );
		$controller->register();
		return $controller;
	}

	/**
	 * Comprueba la forma de la configuración de un canal sin copiar ningún valor a un mensaje.
	 *
	 * @param array<string,mixed> $config Configuración.
	 * @param list<string>        $identifiers Claves que son identificadores públicos.
	 */
	private static function valid( #[\SensitiveParameter] array $config, array $identifiers ): bool {
		foreach ( $identifiers as $key ) {
			if ( ! is_string( $config[ $key ] ?? null ) || 1 !== preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $config[ $key ] ) ) {
				return false;
			}
		}
		return is_string( $config['app_secret'] ?? null ) && '' !== $config['app_secret'] && is_string( $config['verify_token'] ?? null ) && '' !== $config['verify_token'];
	}
}
