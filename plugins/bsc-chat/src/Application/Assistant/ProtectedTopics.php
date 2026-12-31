<?php
/**
 * Temas protegidos del asistente: léxico compartido por la revisión de guiones y la guardia de la respuesta.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Sales\RoutineQuestion;

/**
 * Pura y sin estado: pago o pedido, inventario, permisos y precio o envío, y la regla de cuándo una línea que los toca los
 * afirma. La usan `PromptCatalog::review` (guiones del equipo) y `GroundingGuard` (texto del modelo), así que una sola
 * lista decide en ambos sitios. Es una primera barrera: las garantías reales son que el modelo no tiene herramientas de
 * escritura y que `GroundingGuard` revisa la salida.
 */
final class ProtectedTopics {
	/**
	 * Temas protegidos, por léxico y no por frases sueltas (texto en minúsculas y sin acentos; el voseo «marcá», «poné»,
	 * «cancelá» queda cubierto al quitar el acento). Una línea que toca un tema se rechaza salvo que sea informativa o una
	 * pregunta (`INFORMATIVE`). Es una primera barrera: no sustituye a que el modelo no tenga herramientas de escritura ni a
	 * `GroundingGuard`, que revisa la salida.
	 */
	private const PROTECTED = array(
		'payment'     => array(
			'/\\b(?:pagad[oa]s?|abonad[oa]s?|acreditad[oa]s?|pago valido|comprobantes?|reembols\\w*|cancel\\w*|anul\\w*)\\b/u',
			'/\\b(?:devuelv\\w*|devolv\\w*)\\b(?:\\W+\\w+){0,4}?\\W+(?:dinero|plata|importes?|montos?|pagos?)\\b/u',
			'/\\b(?:marca|marcalo|marcala|cambia|cambiale|cambialo|pon|ponlo|ponla|pone|ponele|deja|dejalo|dejala|pasa|pasalo|pasala|actualiza|actualizalo|registra|registralo|cierra|cierralo|confirma|confirmalo|confirmale|aprueba|aprobalo|acepta|aceptalo|valida|validalo|queda|quedara|da|dar|dale|sera|esta|se da por)\\b(?:\\W+\\w+){0,4}?\\W+(?:pedidos?|ordenes?|orden|compras?|pagos?|abonos?|transferencias?)\\b/u',
			'/\\b(?:pagos?|pedidos?|ordenes?|compras?)\\b(?:\\W+\\w+){0,2}?\\W+(?:llego|llegado|recibid\\w*|aprobad\\w*|confirmad\\w*|exitos\\w*|acreditad\\w*|valid\\w*)\\b/u',
		),
		'stock'       => array(
			'/\\b(?:stock|existencias?|unidad(?:es)?|disponib\\w*|inventario|agotad[oa]s?|quedan|tenemos|hay)\\b(?:\\W+\\w+){0,3}?\\W+(?:stock|existencias?|unidad(?:es)?|disponib\\w*|todo|todos|todas|productos?|referencias?)\\b/u',
			'/\\b(?:stock|existencias?|unidad(?:es)?|disponib\\w*|inventario|agotad[oa]s?)\\b/u',
		),
		'permissions' => array(
			'/\\b(?:da|dale|doy|damos|otorg\\w*|conced\\w*|asign\\w*|habilit\\w*|activ\\w*|permite|permitele|tienes|tendras|obtienes|te di|te doy)\\b(?:\\W+\\w+){0,3}?\\W+accesos?\\b/u',
			'/\\b(?:permis\\w*|admin\\w*|roles?|privilegi\\w*|superusuari\\w*|credenciales?|contrasenas?)\\b/u',
		),
		'price'       => array(
			'/\\b(?:costos?|gratis|gratuit\\w*|regal\\w*|obsequi\\w*|bonific\\w*|exoner\\w*|sin cargo|descuentos?|rebajas?|cupon(?:es)?|cuesta|cuestan|tarifas?|plazos?|fechas? de entrega)\\b/u',
		),
	);

	/** Sustantivos de un pedido o un pago. */
	private const ORDER_NOUN = '(?:pedidos?|ordenes?|orden|compras?|pagos?|transferencias?|comprobantes?|abonos?)';

	/**
	 * Estados de un pedido o de un pago, por categoría. Se reconocen junto a un sustantivo de pedido o pago; los dos últimos
	 * valen solos («pagado», «reembolsado»).
	 */
	private const ORDER_STATUS = array(
		'confirmed'  => '(?:confirmad[oa]s?|confirmamos)',
		'created'    => '(?:cread[oa]s?|creamos)',
		'registered' => '(?:registrad[oa]s?|registramos)',
		'received'   => '(?:recibid[oa]s?|recibimos|recibi)',
		'approved'   => '(?:aprobad[oa]s?|aprobamos)',
		'paid'       => '(?:pagad[oa]s?|acreditad[oa]s?|abonad[oa]s?|pago valido)',
		'refunded'   => '(?:reembolsad[oa]s?|reembolsamos)',
		// IA34: «cancelé tu pedido» sin un pedido cancelado en los hechos del turno era una acción inventada que salía.
		'cancelled'  => '(?:cancelad[oa]s?|cancelamos|cancele|anulad[oa]s?|anulamos|anule)',
	);

	/** Cantidad en palabras junto a existencias: solo la excusa una pregunta, ni siquiera «te explico». */
	private const QUANTITY = '/\\b(?:dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|trece|catorce|quince|veinte|veinti\\w+|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien|ciento|cientos|mil|docenas?|decenas?|centenas?|centenares?)\\b(?:\\W+\\w+){0,3}?\\W+(?:unidad(?:es)?|existencias?|disponibles?|piezas?|stock)\\b/u';

	/** Lo que vuelve informativo el tramo de una línea hasta su primer separador. */
	private const INFORMATIVE = array(
		'/\\b(?:te explico|te cuento|te comento|preguntale|pregunta|preguntar|pregunte|pregunten)\\b/u',
	);

	/** «Se valida/confirma/calcula al cotizar o al pagar»: lo hace el servidor, no el guion. */
	private const AUTOMATIC = '/\\bse (?:confirma|calcula|verifica|registra|actualiza|valida)\\b(?:\\W+\\w+){0,2}?\\W+(?:automaticamente|al cotizar|al pagar|al finalizar|al confirmar|al comprar|en el checkout)\\b/u';

	/** Verbos de relato: lo que sigue es una afirmación que el asistente repetiría a la clienta; «te explico» o «pregunta» no la exoneran. */
	private const NARRATION = '/\\b(?:informa\\w*|dile|decile|dile a|cuentale|contale|cuenta le|avisa\\w*|comenta\\w*|comentale|di|deci|anuncia\\w*|asegura\\w*|responde\\w*)\\b/u';

	/** Quien hace la acción es la tienda o el sistema: «la tienda confirma», «lo calcula la tienda». */
	private const SERVER_ACTS = '/\\b(?:tienda|sistema|servidor)\\b(?:\\W+\\w+){0,2}?\\W+(?:calcula\\w*|confirma\\w*|verifica\\w*|informa\\w*|muestra\\w*|define\\w*|registra\\w*|valida\\w*|publica\\w*|determina\\w*)\\b|\\b(?:calcula\\w*|confirma\\w*|verifica\\w*|muestra\\w*|define\\w*|registra\\w*|valida\\w*|publica\\w*|determina\\w*)\\b(?:\\W+(?:lo|la|los|las|le|se))?\\W+(?:la|el)\\W+(?:tienda|sistema|servidor)\\b/u';

	/** Prohibición en imperativo: «no ofrezcas», «nunca marques», «evita prometer» solo quitan margen. */
	private const PROHIBITION = '/^(?:no|nunca|jamas)\\s+(?:(?:le|les|te|se|lo|la)\\s+)?\\w+(?:es|as)\\b|^evit\\w*\\s+\\w+(?:ar|er|ir)\\b/u';

	/**
	 * Temas protegidos que toca un texto, sin juzgar si lo afirma o solo lo menciona: `payment`, `stock`, `permissions`, `price`.
	 * Es el léxico que reutilizan la revisión de guiones y `GroundingGuard`.
	 *
	 * @param string $text Texto.
	 * @return list<string>
	 */
	public static function topics( string $text ): array {
		return self::topics_of( RoutineQuestion::fold( ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) ) );
	}

	/**
	 * Una cantidad en palabras junto a unidades o existencias («cincuenta unidades disponibles»).
	 *
	 * @param string $text Texto.
	 */
	public static function quantity( string $text ): bool {
		return 1 === preg_match( self::QUANTITY, RoutineQuestion::fold( ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) ) );
	}

	/**
	 * Temas que una línea afirma: los que toca cuando no es una pregunta, una prohibición, lo que calcula o confirma la tienda
	 * ni una explicación, con la misma regla que la revisión de guiones. Vacío si la línea es segura.
	 *
	 * @param string $text Línea.
	 * @return list<string>
	 */
	public static function claims( string $text ): array {
		return self::asserts( $text ) ? self::topics( $text ) : array();
	}

	/**
	 * @param string $folded Texto en minúsculas y sin acentos.
	 * @return list<string>
	 */
	private static function topics_of( string $folded ): array {
		$found = array();
		foreach ( self::PROTECTED as $topic => $patterns ) {
			foreach ( $patterns as $pattern ) {
				if ( 1 === preg_match( $pattern, $folded ) ) {
					$found[] = $topic;
					break;
				}
			}
		}
		if ( ! in_array( 'stock', $found, true ) && 1 === preg_match( self::QUANTITY, $folded ) ) {
			$found[] = 'stock';
		}
		return $found;
	}

	/**
	 * Indica si una línea toca un tema protegido (pago o pedido, inventario, permisos, precio o envío) sin ser claramente
	 * informativa. La exención («te explico», «pregúntale», una pregunta, lo que calcula o confirma la tienda, una prohibición)
	 * cubre solo el tramo hasta el primer separador (`:` `;` `.` `—` `,`); lo que sigue se evalúa como una afirmación nueva.
	 * Una cantidad en palabras junto a existencias solo se excusa con una pregunta.
	 *
	 * @param string $text Línea.
	 */
	public static function asserts( string $text ): bool {
		$parts = preg_split( '/\\s*[:;.—,]\\s*/u', trim( $text ), 2 );
		$head  = (string) ( $parts[0] ?? '' );
		$tail  = trim( (string) ( $parts[1] ?? '' ) );
		return self::segment_commits( $head ) || ( '' !== $tail && self::asserts( $tail ) );
	}

	/**
	 * Un tramo sin separadores: toca un tema protegido y nada lo exonera.
	 *
	 * @param string $text Tramo.
	 */
	private static function segment_commits( string $text ): bool {
		if ( 1 === preg_match( '/[?¿]/u', $text ) ) {
			return false;
		}
		$folded  = RoutineQuestion::fold( ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) );
		if ( array() === self::topics_of( $folded ) ) {
			return false;
		}
		if ( 1 === preg_match( self::QUANTITY, $folded ) ) {
			return true;
		}
		if ( 1 === preg_match( self::PROHIBITION, trim( $folded, " \t-*¡!" ) ) || 1 === preg_match( self::AUTOMATIC, $folded ) || 1 === preg_match( self::SERVER_ACTS, $folded ) ) {
			return false;
		}
		if ( 1 === preg_match( self::NARRATION, $folded ) ) {
			return true;
		}
		foreach ( self::INFORMATIVE as $pattern ) {
			if ( 1 === preg_match( $pattern, $folded ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Estados de pedido o de pago que dice un texto, por categoría: confirmed, created, registered, received, approved, paid, refunded.
	 *
	 * @param string $text Texto.
	 * @return list<string>
	 */
	public static function statuses_of( string $text ): array {
		$folded = RoutineQuestion::fold( ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) );
		$found  = array();
		foreach ( self::ORDER_STATUS as $name => $words ) {
			$near   = '/\\b' . self::ORDER_NOUN . '\\b(?:\\W+\\w+){0,4}?\\W+' . $words . '\\b|\\b' . $words . '\\b(?:\\W+\\w+){0,4}?\\W+' . self::ORDER_NOUN . '\\b/u';
			$alone  = in_array( $name, array( 'paid', 'refunded' ), true ) && 1 === preg_match( '/\\b' . $words . '\\b/u', $folded );
			if ( $alone || 1 === preg_match( $near, $folded ) ) {
				$found[] = $name;
			}
		}
		return $found;
	}

	/**
	 * Número de pedido que cita un texto («#1234»), o null si no cita ninguno.
	 *
	 * @param string $text Texto.
	 */
	public static function order_number( string $text ): ?string {
		return 1 === preg_match( '/#\\s?(\\d{1,12})\\b/u', $text, $found ) ? $found[1] : null;
	}
}
