<?php
/**
 * Rutas de la política de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Rutas de política, sin efectos comerciales propios. */
enum DecisionRoute: string {
	case Greeting = 'greeting';
	case Catalog  = 'catalog';
	case Handoff  = 'handoff';
	case Scope    = 'scope';
	case Advise   = 'advise';
	case Pause    = 'pause';
	case Decline  = 'decline';
	case Review   = 'review';
}
