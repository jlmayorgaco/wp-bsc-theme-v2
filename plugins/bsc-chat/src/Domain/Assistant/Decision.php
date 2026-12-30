<?php
/**
 * Resultado cerrado de la política de intención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/**
 * Las rutas son referencias de política. La aplicación debe validar hechos
 * y permisos antes de ejecutar cualquier acción comercial.
 */
final readonly class Decision {
	/**
	 * Solo la política local selecciona el siguiente paso y su explicación.
	 *
	 * @param DecisionRoute  $route Ruta de aplicación.
	 * @param string         $message Clave de una plantilla aprobada.
	 * @param DecisionReason $reason Motivo apto para auditoría.
	 */
	private function __construct(
		public DecisionRoute $route,
		public string $message,
		public DecisionReason $reason
	) {}

	/**
	 * Selecciona referencias exclusivamente desde el vocabulario del servidor.
	 *
	 * @param Intent|null $intent Intención validada o ausencia de clasificación.
	 */
	public static function for_intent( ?Intent $intent ): self {
		return match ( $intent ) {
			Intent::Greet => new self( DecisionRoute::Greeting, 'greeting', DecisionReason::Greeting ),
			Intent::Stock => new self( DecisionRoute::Catalog, 'clarify', DecisionReason::CatalogEvidence ),
			Intent::Human => new self( DecisionRoute::Handoff, 'handoff', DecisionReason::Human ),
			Intent::Other => new self( DecisionRoute::Scope, 'scope', DecisionReason::Scope ),
			Intent::Explore => new self( DecisionRoute::Advise, 'explore', DecisionReason::Preferences ),
			Intent::PriceConcern => new self( DecisionRoute::Advise, 'price-concern', DecisionReason::Price ),
			Intent::CompareSizes => new self( DecisionRoute::Advise, 'compare-sizes', DecisionReason::Comparison ),
			Intent::LowerSpend => new self( DecisionRoute::Advise, 'lower-spend', DecisionReason::Budget ),
			Intent::Pause => new self( DecisionRoute::Pause, 'pause', DecisionReason::Pause ),
			Intent::Decline => new self( DecisionRoute::Decline, 'decline-offer', DecisionReason::Decline ),
			Intent::Buy => new self( DecisionRoute::Review, 'handoff', DecisionReason::PurchaseEvidence ),
			null => new self( DecisionRoute::Review, 'handoff', DecisionReason::Classification ),
		};
	}
}
