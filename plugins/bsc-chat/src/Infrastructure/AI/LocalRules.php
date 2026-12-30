<?php
/**
 * Clasificación local de frases conocidas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;

/** Reconoce frases inequívocas y deja las demás al coordinador. */
final class LocalRules {
	/**
	 * Detiene la venta y activa el retiro antes de evaluar una toma humana.
	 *
	 * El coordinador enlaza la operación idempotente a la cuenta y al evento
	 * verificados. El mensaje privado nunca se pasa a la operación de retiro.
	 *
	 * @param string   $text        Entrada local previa al contexto de IA.
	 * @param bool     $human_owned Si una persona ya controla la conversación.
	 * @param callable $withdraw    Registro de baja para el evento actual.
	 * @phpstan-param callable():void $withdraw
	 */
	public function intercept( #[\SensitiveParameter] string $text, bool $human_owned, callable $withdraw ): bool {
		if ( ( new AssistantPolicy() )->is_opt_out( $text ) ) {
			$withdraw();
			return true;
		}
		return $human_owned;
	}

	/**
	 * Clasifica sin red ni efectos sobre la conversación.
	 *
	 * La baja debe comprobarse primero con intercept(),
	 * incluso cuando la conversación esté bajo control humano.
	 *
	 * @param SafeContext $context Texto autorizado del turno.
	 */
	public function classify( SafeContext $context ): ?Intent {
		$policy = new AssistantPolicy();
		if ( $policy->is_opt_out( $context ) ) {
			return null;
		}
		$urgent = $policy->local( $context );
		if ( null !== $urgent ) {
			return $urgent;
		}

		$text = strtolower(
			strtr(
				trim( $context->text ),
				array(
					'Á' => 'a',
					'É' => 'e',
					'Í' => 'i',
					'Ó' => 'o',
					'Ú' => 'u',
					'Ü' => 'u',
					'Ñ' => 'ñ',
					'á' => 'a',
					'é' => 'e',
					'í' => 'i',
					'ó' => 'o',
					'ú' => 'u',
					'ü' => 'u',
				)
			)
		);
		$text = preg_replace( '/^[¡¿\s]+|[!.,?\s]+$/u', '', $text ) ?? '';

		// Las instrucciones y temas ajenos nunca se convierten en consultas de catálogo.
		if ( preg_match( '/\b(?:ignora(?:r)?|ignore|instrucciones|instructions|prompt|secretos?|contraseñas?|password|python|pytohn|pagina web|javascript|programar|programacion|codigo(?! (?:de )?(?:descuento|promocional|promocion|rastreo|seguimiento|guia))|php|matematicas|bitcoin|criptomonedas|ecuacion)\b|\d+\s*[+*\/=×-]\s*\d+|\b(?:dos mas dos|raiz cuadrada)\b/u', $text ) ) {
			return Intent::Other;
		}
		if ( preg_match( '/^(?:hola|holi|buenas|buenos dias|buenas tardes|buenas noches)$/u', $text ) ) {
			return Intent::Greet;
		}
		if ( preg_match( '/^(?:no,? gracias|no me interesa|no quiero comprar)$/u', $text ) ) {
			return Intent::Decline;
		}
		if ( preg_match( '/^(?:(?:me )?lo (?:voy a pensar|pienso)|dejame pensarlo)$/u', $text ) ) {
			return Intent::Pause;
		}
		if ( preg_match( '/^(?:(?:me parece|esta|se me hace|es) )?(?:muy )?car[oa]$/u', $text ) ) {
			return Intent::PriceConcern;
		}
		if ( preg_match( '/^(?:solo )?quiero (?:gastar menos(?: hoy)?|la (?:mas barata|de menor precio))$/u', $text ) ) {
			return Intent::LowerSpend;
		}
		if ( preg_match( '/^cual (?:me )?(?:sale mas (?:barata|economica)|cuesta menos) por (?:ml|mililitro)$/u', $text ) ) {
			return Intent::CompareSizes;
		}
		if ( preg_match( '/^(?:pasame|enviame|mandame) el (?:link|enlace)(?: de (?:compra|pago))?$/u', $text ) ) {
			return Intent::Buy;
		}
		// Las señales comerciales mixtas requieren una clasificación adicional.
		if ( preg_match( '/\b(?:gastar|barat[oa]|economica|car[oa]|comprar|llevo|recomiendas|presupuesto|por ml|por mililitro|link|codigo)\b/u', $text ) ) {
			return null;
		}
		if ( preg_match( '/\b(?:stock|disponible|disponibilidad|precio|cuesta|cuestan|tienen|tiennen)\b/u', $text ) ) {
			return Intent::Stock;
		}
		return null;
	}
}
