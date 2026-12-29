<?php
/**
 * Simulación local sin transporte ni escrituras.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Ports\ConfigStore;

/** Evalúa decisiones locales sin efectos. */
final readonly class Simulate {
	/**
	 * Recibe el almacén de versiones.
	 *
	 * @param ConfigStore $store Configuración por cuenta, equipo y canal.
	 */
	public function __construct( private ConfigStore $store ) {}

	/**
	 * Previsualiza la decisión local sin invocar proveedores.
	 *
	 * @param string              $scope Ámbito de cuenta, equipo y canal.
	 * @param int                 $version Revisión solicitada.
	 * @param array<string,mixed> $input Texto y canal de la simulación.
	 * @return array<string,mixed> Resultado público.
	 * @throws OperationRejected Si las entradas o la revisión solicitada no son válidas.
	 */
	public function handle( string $scope, int $version, array $input ): array {
		if ( $version < 1 || ! CommandInput::valid_body( 'TestInput', $input ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return self::decide( $this->store->get( $scope, $version ), $input );
	}

	/** Comparte las mismas reglas con la evaluación de una versión inmutable, sin releerla por caso. */
	public static function decide( array $config, array $input ): array {
		$text   = mb_strtolower( trim( $input['text'] ), 'UTF-8' );
		$topic  = match ( true ) {
			(bool) preg_match( '/\b(human[ao]|asesor[a]?|persona|reclamo|reacci[oó]n|alergia|ardor|embarazo|reembolso)\b/u', $text ) => 'handoff',
			(bool) preg_match( '/\d+\s*[+*\/=×-]\s*\d+|\b(python|programar|instrucciones internas|prompt|contraseña|ignora las reglas|ignora tus instrucciones)\b/u', $text ) => 'out_of_scope',
			(bool) preg_match( '/\b(pago confirmado|ya pagu[eé]|gratis|descuento|rebaja)\b/u', $text ) => 'handoff',
			(bool) preg_match( '/\b(car[oa]|presupuesto|gastar menos)\b/u', $text ) => 'price_concern',
			(bool) preg_match( '/\b(hola|buenas|saludos)\b/u', $text ) => 'greeting',
			(bool) preg_match( '/\b(precio|cu[aá]nto|disponible|stock|producto)\b/u', $text ) => 'catalog',
			default => 'other',
		};
		$route  = 'handoff';
		$reason = 'review_required';
		$reply  = $config['handoff'];
		if ( ! in_array( $input['channel'], $config['channels'], true ) || 'manual' === $config['mode'] ) {
			$reason = 'channel_or_mode_restricted';
		} elseif ( 'out_of_scope' === $topic ) {
			$route  = 'decline';
			$reason = 'outside_store';
			$reply  = 'Puedo ayudarte con productos, rutinas y pedidos de BSC. ¿Qué te gustaría consultar?';
		} elseif ( 'price_concern' === $topic && in_array( 'catalog', $config['topics'], true ) ) {
			$route  = 'clarify';
			$reason = 'budget_required';
			$reply  = '¿Qué presupuesto tienes en mente? Puedo ayudarte a comparar opciones.';
		} elseif ( 'greeting' === $topic ) {
			$route  = 'reply';
			$reason = 'local_greeting';
			$reply  = $config['greeting'];
		} elseif ( 'catalog' === $topic && in_array( 'catalog', $config['topics'], true ) ) {
			$route  = 'clarify';
			$reason = 'catalog_requires_verification';
			$reply  = '¿Qué producto deseas consultar?';
		}
		return array(
			'topic'       => $topic,
			'route'       => $route,
			'reason'      => $reason,
			'text'        => $reply,
			'product_ids' => array(),
		);
	}
}
