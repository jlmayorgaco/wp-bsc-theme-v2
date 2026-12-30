<?php
/** Solicitudes de clientas sobre compras ya realizadas. */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use SensitiveParameter;

final class OrderRequest {
	/** Ofrecer el alta solo por iniciativa de la invitada y para un único pedido. */
	public static function guest_profile( #[SensitiveParameter] string $message ): ?int {
		return preg_match( '/^(?:quiero )?crear (?:mi |un )?perfil (?:para |de )?(?:el )?pedido #?([1-9][0-9]{0,12})[.!]?$/iuD', trim( $message ), $match )
			? (int) $match[1] : null;
	}

	/** El texto nunca verifica una cuenta, acredita un pago ni autoriza cambios en WooCommerce. */
	public static function intent( #[SensitiveParameter] string $message ): string {
		$text = trim( RoutineQuestion::fold( $message ) );
		if ( '' === $text || strlen( $text ) > 800 || null !== AssistantPolicy::health_risk( $message )
			|| AssistantPolicy::denies_action( $message ) || preg_match( '/\b(no|nunca|tampoco|ni|reclamo|estafa|fraude)\b/', $text ) ) {
			return '';
		}
		if ( preg_match( '/\b(?:cancel\w*|anul\w*|devol\w*|reembolso)\b/', $text ) && preg_match( '/\b(?:pedido|orden|compra)\b/', $text ) ) {
			return 'review';
		}
		if ( preg_match( '/\b(?:cambi\w*|modific\w*|actualiz\w*|corrig\w*|corregir|ajust\w*)\b/', $text ) ) {
			if ( preg_match( '/\bdireccion\b/', $text ) ) {
				return 'address';
			}
			if ( preg_match( '/\b(?:pedido|orden|compra)\b/', $text ) ) {
				return 'review';
			}
		}
		if ( preg_match( '/\b(?:link|enlace)\b/', $text ) && preg_match( '/\b(?:pago|pagar|wompi)\b/', $text )
			&& preg_match( '/\b(?:reenv\w*|envi\w*|mand\w*|pas\w*|dame|necesito|quiero|otra vez|de nuevo|nuevamente)\b/', $text ) ) {
			return 'paylink';
		}
		if ( preg_match( '/\b(?:guia (?:de (?:envio|rastreo|seguimiento|mi pedido)|del pedido)|numero de (?:la )?(?:guia|rastreo)|seguimiento de mi pedido|como va mi pedido|donde (?:esta|va) mi pedido)\b/u', $text )
			|| preg_match( '/(?:^|\b(?:la|mi) )guia(?: por favor)?[?!. ]*$/uD', $text ) ) {
			return 'tracking';
		}
		if ( preg_match( '/^(?:¿)?(?:(?:ya )?(?:estoy registrad[ao]|tengo (?:una )?cuenta|soy client[ea](?: registrad[ao])?)|reconoces mi cuenta)[?!. ]*$/D', $text ) ) {
			return 'account';
		}
		if ( preg_match( '/^(?:¿)?(?:(?:como |donde )?(?:uso|aplico|aplicar|aplica|pongo|ingreso)|tengo) (?:el |un |mi )?(?:cupon|codigo de descuento)(?: [a-z0-9_-]{1,64})?[?!. ]*$/D', $text ) ) {
			return 'coupon';
		}
		return '';
	}

	/** Solo un número explícito. La dirección que sigue al pedido puede contener otros números. */
	public static function number( #[SensitiveParameter] string $message ): int {
		$plain = RoutineQuestion::fold( $message );
		if ( 1 !== preg_match_all( '/\b(?:pedido|orden)\s*(?:numero|no\.?|n[°º])?\s*#?\s*([1-9][0-9]{0,8})\b(?![-\/]\d)/u', $plain, $matches )
			|| preg_match( '/\d\s*(?:y|o|,|\/)\s*#?\s*\d/', $plain ) ) {
			return 0;
		}
		return (int) $matches[1][0];
	}

	public static function address( #[SensitiveParameter] string $message ): string {
		if ( 1 === preg_match( '/direcci[oó]n(?:\s+d[eo]l?\s+(?:mi\s+)?(?:pedido|orden)\s*#?\s*\d+)?\s*(?::|\ba\b|\bpor\b|\bes\b|\bnueva\b:?)\s*(.{8,})$/iu', trim( $message ), $found ) ) {
			return trim( $found[1] );
		}
		return '';
	}
}
