<?php
/** Búsqueda en ofertas ficticias. No genera consejos médicos ni ejecuta acciones. */
declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

final class PracticeCatalog {
	private const ACNE = '/\b(?:acne|antiacne|granos?|granitos?|espinillas?)\b/';
	private const HEALTH = '/\b(?:cura|curar|dosis|diagnostico|medicamento|embarazo|alergia|dermatitis|rosacea|reaccion|tratamiento|receta)\b/';
	private const ASK = '/^(?:hola )?(?:quiero comprar|que me recomiendas|que venden|que tienen|tienen productos|me puedes ayudar|busco productos)$/';
	private const FOLLOW_UP = '/^(?:y )?(?:cuanto (?:cuesta|vale)|precio|que precio tiene|de que tamano|que tamano tiene|(?:tienes |hay )?otr[oa](?: mas barat[oa])?)(?: esa)?$/';

	/** Solo se usan estas pistas para buscar, nunca para interpretar órdenes de compra. */
	private const FAMILIES = array(
		'crema'      => 'cremas?|cremita|hidratante|ceramidas?',
		'serum'      => 'serums?|sueros?|niacinamida',
		'tonico'     => 'tonicos?',
		'aceite'     => 'aceites?',
		'mascarilla' => 'mascarillas?',
		'parches'    => 'parches?',
		'ampolla'    => 'ampollas?',
		'balsamo'    => 'balsamos?',
		'contorno'   => 'contorno',
		'esencia'    => 'esencia',
		'exfoliante' => 'exfoliantes?',
		'solar'      => 'protector(?:es)?|bloqueador(?:es)?|solar|proteccion',
		'espuma'     => 'espumas?|limpiador(?:a)?|limpieza',
	);

	public static function sensitive( string $text ): bool {
		$query = Practice::normalize( $text );
		return preg_match( self::ACNE, $query ) || preg_match( self::HEALTH, $query );
	}

	public static function accepts( array $state, string $query ): bool {
		if ( isset( $state['store_bundle'] ) ) {
			$count = count( $state['store_bundle'] );
			$all = 2 === $count ? 'los dos|ambos' : 'los tres';
			return (bool) preg_match( '/^(?:si|dale|(?:si )?(?:agregalos|anadelos|agrega todos|los quiero|' . $all . '))(?: al carrito)?(?: por favor)?$/', $query );
		}
		if ( preg_match( '/^(?:si|si quiero|dale|(?:si )?(?:(?:agrega|anade|pon)l[oa](?: al carrito)?|l[oa] quiero|quiero es[ao]|me llevo es[ao]))(?: por favor)?$/', $query ) ) {
			return true;
		}
		$family = $state['proposal_family'] ?? '';
		return isset( self::FAMILIES[ $family ] )
			&& (bool) preg_match( '/^(?:si )?(?:agrega|anade|quiero) (?:la|el|esa|ese) (?:' . self::FAMILIES[ $family ] . ')(?: al carrito)?(?: por favor)?$/', $query );
	}

	public static function family( string $query ): ?string {
		if ( str_contains( $query, 'mascarilla de noche' ) ) {
			return 'noche';
		}
		// Solo separamos palabras comerciales pegadas. Un error de teclado no autoriza ninguna operación.
		$query = preg_replace( '/\b(?:una|uan|un|la|el)(?=crema|serum|espuma|protector|bloqueador)/', '', $query );
		foreach ( self::FAMILIES as $key => $words ) {
			if ( preg_match( '/\b(?:' . $words . ')\b/', $query ) ) {
				return $key;
			}
		}
		return null;
	}

	public static function matches( array $state, string $query ): bool {
		if ( ! in_array( $state['stage'], array( 'browse', 'catalog', 'cart', 'quoted' ), true ) ) {
			return false;
		}
		if ( preg_match( '/\b(?:paga|pagar|cancelar|quita|elimina|no quiero)\b/', $query ) ) {
			return false;
		}
		return null !== self::family( $query ) || preg_match( self::ACNE, $query ) || preg_match( self::ASK, $query )
			|| ( isset( $state['proposal'] ) && preg_match( self::FOLLOW_UP, $query ) );
	}

	/** @return array{answer:string,offer?:array,action?:string}|null */
	public static function lookup( array $state, string $text, array $offers ): ?array {
		$query = Practice::normalize( $text );
		$acne = (bool) preg_match( self::ACNE, $query );
		if ( preg_match( self::HEALTH, $query ) ) {
			return array( 'answer' => 'Puedo consultar el catálogo y los precios. Para elegir un tratamiento hace falta orientación profesional. ¿Quieres hablar con una asesora sobre los productos?' );
		}
		$family = self::family( $query );
		$previous = $offers[ $state['proposal'] ?? '' ] ?? null;
		if ( ! $family && $previous && preg_match( self::FOLLOW_UP, $query ) ) {
			$family = $previous['family'];
		}
		if ( ! $family ) {
			if ( $acne ) {
				return array( 'answer' => '¿Buscas una crema hidratante o un limpiador? Puedo mostrarte opciones cosméticas y sus precios. Para tratar el acné, consulta con un profesional de salud.' );
			}
			if ( preg_match( self::ASK, $query ) ) {
				return array( 'answer' => '¡Hola! ¿Qué buscas hoy? Puedo mostrarte cremas hidratantes, limpiadores, sérums o protección solar.' );
			}
			return null;
		}
		$intro = str_starts_with( $query, 'hola ' ) ? '¡Hola! ' : '';
		$intro .= $acne ? 'No puedo recomendarte un tratamiento para el acné. ' : '';
		$repeat = $previous && $previous['family'] === $family;
		$other = $repeat && preg_match( '/\botr[oa]\b/', $query );
		$offer = null;
		foreach ( $offers as $candidate ) {
			// Al preguntar de nuevo por el precio conserva la variante, incluso si no es la más barata.
			if ( $repeat && ! $other && $candidate['sku'] !== $previous['sku'] ) {
				continue;
			}
			if ( $family !== $candidate['family'] || ( $other && $candidate['sku'] === $previous['sku'] ) ) {
				continue;
			}
			if ( $other && str_contains( $query, 'barat' ) && $candidate['price'] >= $previous['price'] ) {
				continue;
			}
			$offer = $candidate;
			break;
		}
		// Los dos artículos de la historia guiada conservan los precios del ejercicio.
		$action = 'add_proposed';
		if ( 'solar' === $family ) {
			$offer = array( 'name' => 'Protector solar', 'sku' => 'protector', 'price' => $state['price'] );
			$action = 'add';
		} elseif ( 'espuma' === $family ) {
			$offer = $state['stock'] > 0 ? array( 'name' => 'Espuma limpiadora', 'sku' => 'espuma', 'price' => 32000 ) : null;
			$action = 'add_second';
		}
		if ( ! $offer ) {
			return array( 'answer' => $intro . 'No encuentro esa opción disponible en la tienda de prueba. ¿Quieres ver otras categorías o hablar con una asesora?' );
		}
		$line = $offer['name'] . ' por $' . number_format( $offer['price'], 0, ',', '.' ) . ' COP';
		if ( in_array( $offer['sku'], array_column( $state['items'], 'sku' ), true ) ) {
			return array( 'answer' => $intro . 'Ya tienes ' . $line . ' en el carrito. ¿Quieres cotizarlo?' );
		}
		if ( 'quoted' === $state['stage'] && 'add_proposed' !== $action ) {
			return array( 'answer' => $intro . 'Tenemos ' . $line . '. Ya tienes una cotización abierta. Puedo pasarte con una asesora si quieres cambiarla.' );
		}
		$prefix = $repeat && ! $other ? 'La opción que vimos es ' : 'Tengo ';
		$question = '¿Quieres agregarlo al carrito?';
		if ( in_array( $family, array( 'crema', 'mascarilla', 'ampolla', 'esencia', 'espuma', 'noche' ), true ) ) {
			$question = '¿La agrego al carrito?';
		}
		if ( $acne && 'crema' === $family ) {
			$prefix = $repeat && ! $other ? 'La crema que te mostré es hidratante. ' : 'Si buscas hidratación, tengo esta opción. ';
		}
		return array(
			'answer' => $intro . $prefix . $line . '. ' . $question,
			'offer' => $offer, 'action' => $action,
		);
	}
}
