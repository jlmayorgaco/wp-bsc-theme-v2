<?php
/** Filtros de una conversación de catálogo. No autoriza cambios de carrito. */
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Simulation\Practice;

final class PracticeConversation {
	private const TEXTURES = array(
		'acuosa' => 'acuos[ao]s?|aquos[ao]s?|tipo agua|a base de agua|como agua|consistencia de agua',
		'ligera' => 'liger[ao]s?|livian[ao]s?',
		'gel' => 'en gel|tipo gel|textura de gel',
		'cremosa' => 'cremos[ao]s?',
	);

	/** Solo etiquetas cerradas. Los identificadores, textos, precios y la selección se quedan en el servidor. */
	public static function publicFocus( array $focus ): array {
		if ( ! isset( PracticePlan::FAMILIES[ $focus['family'] ?? '' ] ) ) {
			return array();
		}
		$public = array( 'categoria' => $focus['family'] );
		if ( isset( self::TEXTURES[ $focus['texture'] ?? '' ] ) ) {
			$public['textura'] = $focus['texture'];
		}
		if ( in_array( $focus['skin'] ?? '', array( 'grasa', 'seca', 'normal', 'mixta' ), true ) ) {
			$public['piel'] = $focus['skin'];
		}
		return $public;
	}

	public static function closing( string $text ): ?string {
		$query = Practice::normalize( $text );
		if ( preg_match( '/\b(?:me voy$|no me (?:ayudas|entiendes|sirve tu ayuda)|no (?:me )?(?:vas a |quieres )?(?:a?yudar|atiendes)|pesima atencion|que mal servicio)\b/', $query ) ) {
			return 'Siento no haberte ayudado como esperabas. Lo dejamos aquí. Si más adelante quieres hablar con alguien, escribe «asesora».';
		}
		if ( preg_match( '/^(?:(?:mmm+|bueno|ok) )?(?:no gracias|ya no|dejalo asi|no quiero nada|mejor no|adios|chao|hasta luego|gracias por todo)$/', $query ) ) {
			return 'De acuerdo, lo dejamos aquí. Gracias por escribirnos.';
		}
		return null;
	}

	/** Una nueva búsqueda o una respuesta sobre la selección anterior del mismo canal. */
	public static function resolve( string $query, array $prior, array $plan ): ?array {
		$families = PracticePlan::mentioned( $query );
		if ( count( $families ) > 1 || preg_match( '/\b(?:regalo|regalar|combo|kit|rutina)\b/', $query ) ) {
			return null;
		}
		$goal = $plan['goal'] ?? '';
		$social = (bool) preg_match( '/\b(?:instagram|insta|ig|redes|reel|historia|anuncio|video|publicacion|tiktok|facebook)\b/', $query );
		$texture = '';
		foreach ( self::TEXTURES as $label => $pattern ) {
			if ( preg_match( '/\b(?:' . $pattern . ')\b/', $query ) ) {
				$texture = $label;
				break;
			}
		}
		$texture = $texture ?: ( $plan['texture'] ?? '' );
		$recommend = 'recomendar' === $goal || preg_match( '/\b(?:recomiend\w*|recomend\w+|aconsej\w+|sugier\w+|cual (?:elegirias|elijo|escojo|me conviene|es mejor)|no (?:me )?(?:acuerdo|recuerdo|conozco|se|tengo (?:la marca|el nombre)|l[ao] tengo))\b/', $query );
		$alternative = 'alternativa' === $goal || preg_match( '/\b(?:otr[oa]|alternativa|mas barat[oa]|mas economic[oa])\b/', $query );
		$compare = 'comparar' === $goal || preg_match( '/\b(?:diferencia|compara|comparar|ambos|los dos)\b/', $query );
		$position = preg_match( '/\b(?:primer[oa]?|opcion uno|opcion 1)\b/', $query ) ? 0 :
			( preg_match( '/\b(?:segund[oa]|opcion dos|opcion 2)\b/', $query ) ? 1 : null );
		$budget = PracticePlan::budget( $query, (bool) $prior );
		$skin = preg_match( '/\b(?:piel (?:es )?|es )(grasa|mixta|seca|normal)\b|^(grasa|mixta|seca|normal)$/', $query, $match ) ? ( $match[1] ?: $match[2] ) : '';
		$answer = $recommend || $alternative || $compare || $skin || $texture || $budget || null !== $position
			|| preg_match( '/^(?:si|vale|dale|no se|no la tengo|cuanto cuesta|cuanto vale|y el precio|precio|que vale|que me dices|tienes opciones|muestrame)$/', $query );
		$family = $families[0] ?? ( $answer ? ( $prior['family'] ?? $plan['families'][0] ?? '' ) : '' );
		if ( ! isset( PracticePlan::FAMILIES[ $family ] ) ) {
			return null;
		}
		$same = ( $prior['family'] ?? null ) === $family;
		if ( ! $social && ! $texture && ! ( $same && ! $families && $answer ) && ! ( $recommend && $families ) && 'identificar' !== $goal ) {
			return null;
		}
		if ( ! $same || ( $families && ! $alternative ) ) {
			$prior = array();
		}
		return array(
			'family' => $family,
			'references' => $families ? PracticeLanguage::references( $query ) : ( $prior['references'] ?? array() ),
			'instagram' => (bool) preg_match( '/\b(?:instagram|insta|ig)\b/', $query ),
			'texture' => $texture ?: ( $prior['texture'] ?? '' ),
			'skin' => $skin ?: ( $prior['skin'] ?? '' ),
			'budget' => $budget ?? $prior['budget'] ?? null,
			'compare' => $compare || ( ( $social || 'identificar' === $goal ) && ! $recommend && ! $prior ),
			'unknown' => $social || 'identificar' === $goal,
			'alternative' => $alternative,
			'cheaper' => (bool) preg_match( '/\bmas (?:barat[ao]|economic[ao])\b/', $query ),
			'position' => $position,
			'shown' => $prior['shown'] ?? array(),
			'selected' => $prior['selected'] ?? null,
		);
	}
}
