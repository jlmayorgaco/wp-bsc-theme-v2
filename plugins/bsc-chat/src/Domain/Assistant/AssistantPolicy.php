<?php
/**
 * Prioridades locales de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Política pura para retirar consentimiento y detener la venta. */
final class AssistantPolicy {
	/**
	 * Detecta una solicitud expresa de baja, incluso durante una toma humana.
	 *
	 * @param SafeContext|string $context Mensaje local, incluso si no se autoriza enviarlo al clasificador.
	 */
	public function is_opt_out( #[\SensitiveParameter] SafeContext|string $context ): bool {
		return 1 === preg_match(
			'/^[¡!\s]*(?:baja|stop)\b(?=[.!\s,]*(?:por favor|gracias|$|\d))|\b(?:cancelar (?:mi |la )?suscripci[oó]n|(?:dame|darme|dar|solicito|quiero) (?:de )?baja|no (?:quiero|deseo|me env[ií]en|me manden) (?:recibir )?(?:m[aá]s )?(?:publicidad|promociones|mensajes|recordatorios)|dejen de (?:escribirme|enviarme mensajes))\b/iu',
			$context instanceof SafeContext ? $context->text : $context
		);
	}

	/**
	 * Identifica consultas que requieren atención humana inmediata.
	 *
	 * @param SafeContext $context Texto autorizado del turno.
	 */
	public function local( SafeContext $context ): ?Intent {
		$pattern = '/\b(?:asesor(?:a|es|as)?|humano|humana|persona real|hablar con (?:una |alguien del )?(?:persona|equipo|alguien)|reclam[oa]|queja|reembolso|devoluci[oó]n|irritaci[oó]n|alergia|reacci[oó]n|me arde|me irrit[oó]|no (?:me )?(?:lleg[oó]|yeg[oó])|no he recibido|pedido perdido|sarpullido|ros[aá]cea|embarazad[ao]|embarazo|dermat[oó]logo|dermat[oó]loga|medicamento|tratamiento m[eé]dico|lactancia|me quem[oó])\b/iu';
		return 1 === preg_match( $pattern, $context->text ) ? Intent::Human : null;
	}
}
