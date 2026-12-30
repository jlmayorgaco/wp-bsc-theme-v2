<?php
/**
 * Niveles de autonomía del asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Quién emite la respuesta de una intención: una asesora o el asistente. */
enum AutonomyLevel: string {
	/** Propuesta interna que una asesora revisa y envía. */
	case Suggest = 'suggest';
	/** Sale sin asesora con una plantilla aprobada. */
	case Template = 'template';
	/** Sale sin asesora con texto redactado dentro de las guardas. */
	case Drafted = 'drafted';

	/** Orden de menor a mayor autonomía. */
	public function rank(): int {
		return match ( $this ) { // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
			self::Suggest  => 0,
			self::Template => 1,
			self::Drafted  => 2,
		};
	}

	/** Indica si la respuesta sale sin intervención de una asesora. */
	public function is_automatic(): bool {
		return self::Suggest !== $this; // phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- Falso positivo en enums.
	}
}
