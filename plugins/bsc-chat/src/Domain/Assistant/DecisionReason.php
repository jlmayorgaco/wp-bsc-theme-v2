<?php
/**
 * Motivos de la política de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Motivos cerrados para registrar decisiones sin texto del cliente. */
enum DecisionReason: string {
	case Greeting         = 'greeting_detected';
	case CatalogEvidence  = 'catalog_evidence_required';
	case Human            = 'human_requested';
	case Scope            = 'outside_scope';
	case Preferences      = 'preferences_required';
	case Price            = 'price_concern';
	case Comparison       = 'comparison_required';
	case Budget           = 'budget_required';
	case Pause            = 'customer_paused';
	case Decline          = 'offer_declined';
	case PurchaseEvidence = 'purchase_evidence_required';
	case Classification   = 'classification_unavailable';
}
