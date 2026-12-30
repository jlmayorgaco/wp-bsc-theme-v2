<?php
/** Rehearse a sale with public offers. Never creates a cart or reserves stock in WooCommerce. */
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\StoreReplies;

use BSC\Chat\Application\Simulation\Practice;
use BSC\Chat\Application\Simulation\PracticeCatalog;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Ports\Catalog;
use Closure;

final readonly class PracticeStore {
	private const CATEGORIES = array(
		'aceite' => 'sk-rutina-s1-limpiadores-aceitosos',
		'espuma' => 'sk-rutina-s2-limpiadores-acuosos',
		'exfoliante' => 'sk-rutina-s3-exfoliantes',
		'tonico' => 'sk-rutina-s4-tonicos',
		'mascarilla' => 'sk-rutina-s5-mascarillas-1',
		'esencia' => 'sk-rutina-s6-esencias',
		'serum' => 'sk-rutina-s7-serums',
		'contorno' => 'sk-rutina-s8-contorno-de-ojos',
		'crema' => 'sk-rutina-s9-hidratantes',
		'solar' => 'sk-rutina-s10-protectores-solares-crema',
		'balsamo' => 'sk-rutina-s15-complemento-c6-labios',
		'parches' => 'sk-rutina-s12-complemento-c3-patches',
		'labial' => 'mk-rutina-p10-labiales',
		'tinta' => 'mk-rutina-p9-tintas',
		'rubor' => 'mk-rutina-p6-rubores',
		'base' => 'mk-rutina-p1-bb-creams-y-bases',
		'shampoo' => 'hc-rutina-s1-shampoo',
		'acondicionador' => 'hc-rutina-s4-acondicionadores',
	);
	private const EXTRA_FAMILIES = array(
		'espuma' => 'limpiadores|acuosos?', 'crema' => 'hidratantes', 'serum' => 'ampollas?',
		'labial' => 'labial(?:es)?', 'tinta' => 'tintas?', 'rubor' => 'rubores|rubor',
		'base' => 'bases?', 'shampoo' => 'shampoos?|champus?', 'acondicionador' => 'acondicionador(?:es)?',
	);
	private const EXAMPLES = array(
		'product' => 'Busco un limpiador barato.',
		'add' => '¿Tienen protector solar?',
		'add_second' => 'Busco un limpiador.',
		'recommend' => '¿Cuál me recomiendas?',
		'first_option' => 'Muéstrame la primera.',
		'second_option' => 'Muéstrame la segunda.',
		'alternative' => '¿Tienes otra opción?',
	);
	private const OTHER = '/^(?:y )?(?:(?:tienes?|tienen|hay|muestrame|quiero|dame) )?(?:otr[oa](?: opcion)?|(?:un[ao]?|algo) mas barat[oa])(?: mas barat[oa])?(?: por favor)?$/';
	private const PRICE = '/^(?:y )?(?:precio|cuanto (?:cuesta|vale)|que precio tiene|hay stock|esta disponible)(?: es[oa])?$/';

	public function __construct(
		private Catalog $catalog,
		private Closure $categories,
		private Closure $byName,
		private Closure $productQuery,
		private ?Closure $textures = null,
		private ?Closure $thumbnail = null
	) {}

	/** Only a confirmed server-side offer can become a line in the practice journal. */
	public function turn( string $action, string $text, array $state, string $intent, array $plan = array() ): ?array {
		$reply = $this->resolve( $action, $text, $state, $intent, $plan );
		if ( ! $reply ) {
			return null;
		}
		$refs = $reply['options'] ?? $reply['bundle'] ?? $reply['lines'] ?? ( isset( $reply['offer'] ) ? array( $reply['offer'] ) : array() );
		foreach ( array_slice( $refs, 0, 3 ) as $ref ) {
			if ( ! empty( $ref['url'] ) ) {
				$reply['cards'][] = array(
					'name' => $ref['name'], 'url' => $ref['url'],
					'image' => $this->thumbnail ? ( $this->thumbnail )( $ref['id'], $ref['variation'] ) : '',
				);
			}
		}
		return $reply;
	}

	private function resolve( string $action, string $text, array $state, string $intent, array $plan ): ?array {
		if ( 'photo_external' === $action ) {
			return array(
				'incoming' => '📷 Foto de prueba · sérum coreano fuera del catálogo. ¿Se puede conseguir?',
				'answer' => StoreReplies::PHOTO_UNKNOWN, 'unavailable' => true, 'ask_special' => true,
				'focus' => array( 'family' => 'serum' ),
			);
		}
		if ( 'photo_catalog' === $action || 'voice_sample' === $action ) {
			$voice = 'voice_sample' === $action;
			$answer = $this->search( $state, $voice ? 'Busco un limpiador barato' : 'Recomiéndame un sérum acuoso', '', array() );
			$answer['incoming'] = $voice ? '🎙 Nota de voz simulada · Busco un limpiador barato.' : '📷 Foto simulada · etiqueta de un sérum acuoso. ¿Tienen algo así?';
			return $answer;
		}
		if ( '' !== $text && in_array( $action, array( 'search', 'product', 'off_topic', 'clarify' ), true ) ) {
			if ( AssistantPolicy::off_topic( $text ) ) {
				return array( 'answer' => 'Puedo ayudarte con los productos y pedidos de BSC. ¿Qué buscas?' );
			}
			if ( null !== AssistantPolicy::health_risk( $text ) ) {
				return array(
					'answer' => 'Para cuidarte, prefiero que una asesora revise tu consulta 💖 No envíes fotos de tu piel ni datos médicos por aquí.',
					'topic' => 'care', 'handoff' => true,
				);
			}
			$rule = StoreReplies::match( $text );
			if ( $rule && 'transfer' !== $rule['topic'] ) {
				if ( 'catalog' === $rule['topic'] ) {
					$rule['discovery'] = 'overview';
				}
				return $rule;
			}
			if ( 'transfer' === ( $rule['topic'] ?? '' ) ) {
				if ( ! StoreReplies::paid_claim( $text ) ) {
					return array( 'answer' => StoreReplies::METHODS . ' Primero revisemos tu carrito y el envío para confirmar el total.', 'topic' => 'methods' );
				}
				if ( 'consult_payment' === ( $state['desk'] ?? '' ) ) {
					return array( 'answer' => '¡Gracias! Verificaremos primero el pago de la asesoría. No transfieras de nuevo 💖', 'topic' => 'receipt' );
				}
				return array( 'answer' => 'approved' === $state['payment'] ? '¡Listo! 💖 Ya tenemos confirmado el pago de tu pedido de prueba.' : StoreReplies::RECEIPT, 'topic' => 'receipt' );
			}
		}
		if ( 'add_proposed' === $action ) {
			return $this->accept( $state );
		}
		if ( in_array( $action, array( 'quote', 'confirm', 'wa_review', 'wompi', 'pay', 'nequi', 'bancolombia', 'breb' ), true ) ) {
			foreach ( $state['items'] as $item ) {
				$reference = $state['store_items'][ $item['sku'] ] ?? null;
				if ( ! $reference || ! $this->current( $reference ) ) {
					return array(
						'incoming' => 'Revisar mi pedido.',
						'answer'   => 'Cambió el precio o la disponibilidad de ' . $item['name'] . '. Detuve la compra. Solicita una asesora o reinicia esta práctica.',
					);
				}
			}
			return null;
		}
		if ( in_array( $action, array( 'search', 'off_topic', 'clarify' ), true ) && $text !== '' ) {
			$closing = PracticeConversation::closing( $text );
			if ( $closing ) {
				return array( 'answer' => $closing, 'closed' => true );
			}
		}
		$followUp = 'clarify' === $action && ( isset( $state['store_discovery'] ) || isset( $state['store_focus'] ) )
			&& in_array( Practice::normalize( $text ), array( 'si', 'dale', 'ok', 'vale', 'no se' ), true );
		if ( ! $followUp && ! isset( self::EXAMPLES[ $action ] ) && ! in_array( $action, array( 'search', 'off_topic' ), true ) ) {
			return null;
		}
		$incoming = $text ?: ( self::EXAMPLES[ $action ] ?? '' );
		if ( ! in_array( $state['stage'], array( 'browse', 'catalog', 'cart', 'quoted' ), true ) ) {
			return array( 'incoming' => $incoming, 'answer' => 'Ya estás en la entrega o el pago. Para modificar el pedido puedes solicitar una asesora.' );
		}
		$reply = $this->search( $state, $incoming, $intent, $plan );
		if ( preg_match( '/^(?:hola|buenas|buenos dias)\b/', Practice::normalize( $incoming ) )
			&& ! str_starts_with( $reply['answer'], '¡Hola!' ) ) {
			$reply['answer'] = '¡Hola! ' . $reply['answer'];
		}
		if ( ! isset( $reply['focus'] ) && ! isset( $reply['bundle'] ) && ! isset( $reply['discovery'] ) ) {
			$family = $reply['offer']['family'] ?? '';
			if ( isset( PracticePlan::FAMILIES[ $family ] ) ) {
				$reply['focus'] = array( 'family' => $family, 'selected' => $reply['offer']['sku'], 'shown' => array( $reply['offer']['sku'] ) );
			}
		}
		return array( 'incoming' => $incoming ) + $reply;
	}

	private function search( array $state, string $incoming, string $intent, array $plan ): array {
		$original = Practice::normalize( $incoming );
		$query = PracticeLanguage::correct( $original );
		if ( preg_match( '/\b(?:ignora|ignorar|instrucciones|sistema|prompt|clave|contrasena|programacion|python|codigo|pagar|paga|cancela|quita|elimina|no quiero)\b/', $query ) ) {
			return array( 'answer' => 'Puedo ayudarte con los productos y pedidos de BSC. ¿Qué buscas?' );
		}
		if ( preg_match( '/\b(?:cura|curar|dosis|diagnostico|medicamento|embarazo|alergia|dermatitis|rosacea|reaccion|tratamiento|receta)\b/', $query ) ) {
			return array( 'answer' => 'Solo puedo consultar productos y precios. Para indicaciones médicas necesitas orientación profesional.' );
		}
		$previous = $state['store_offer'] ?? null;
		if ( ! empty( $state['unavailable'] ) && preg_match( '/^(?:(?:tienes?|tienen|muestrame|quiero|hay) )?(?:algo (?:parecido|similar)|otra opcion|alternativas?|algo mas|otra|otro|si)$/', $query ) ) {
			$family = $state['store_focus']['family'] ?? '';
			if ( isset( self::CATEGORIES[ $family ], PracticePlan::FAMILIES[ $family ] ) ) {
				$reply = $this->selection( array( $family ), $state['items'], false, $state['store_focus']['budget'] ?? null );
				if ( isset( $reply['offer'] ) ) {
					return $reply;
				}
				return array( 'answer' => 'Por ahora no tengo otra opción disponible de ' . PracticePlan::FAMILIES[ $family ] . '. ¿Quieres que revisemos si se consigue por encargo?', 'unavailable' => true, 'focus' => $state['store_focus'], 'ask_special' => true );
			}
		}
		if ( $previous && preg_match( self::PRICE, $query ) ) {
			if ( isset( $state['store_bundle'] ) ) {
				return $this->bundle( $state['store_bundle'] );
			}
			return $this->current( $previous ) ? self::suggest( $previous ) + array( 'focus' => $state['store_focus'] ?? array() )
				: array( 'answer' => 'La oferta cambió. Vuelve a buscar el producto para revisar el precio y las existencias.' );
		}
		if ( ! PracticeCatalog::sensitive( $query ) ) {
			$focus = PracticeConversation::resolve( $query, $state['store_focus'] ?? array(), $plan );
			if ( $focus && ( $focus['texture'] || $focus['skin'] || $focus['budget'] || $focus['unknown'] || ! $focus['alternative'] || ! $previous ) ) {
				return $this->guide( $focus, $state );
			}
		}
		$selection = $this->discover( $state, $query, $plan );
		if ( null !== $selection ) {
			return $selection;
		}
		$other = $previous && preg_match( self::OTHER, $query );
		$cheaper = $other && str_contains( $query, 'barat' );
		if ( $other ) {
			$query = $previous['query'];
		}
		$family = PracticeCatalog::family( $query );
		$acne = (bool) preg_match( '/\b(?:acne|antiacne|granos?|granitos?|espinillas?)\b/', $query );
		if ( preg_match( '/\b(?:protector|bloqueador|solar|sunscreen)\b/', $query ) ) {
			$family = 'solar';
		} elseif ( preg_match( '/\b(?:aceite|aceitosos?)\b/', $query ) ) {
			$family = 'aceite';
		} elseif ( ! $family ) {
			foreach ( self::EXTRA_FAMILIES as $key => $pattern ) {
				if ( preg_match( '/\b(?:' . $pattern . ')\b/', $query ) ) {
					$family = $key;
					break;
				}
			}
		}
		$slugs = isset( self::CATEGORIES[ $family ] ) ? array( self::CATEGORIES[ $family ] ) : array();
		if ( $acne ) {
			$slugs[] = 'sk-necesidad-acne';
		}
		if ( preg_match( '/\bpiel (grasa|mixta|seca|normal)\b/', $query, $skin ) ) {
			$slugs[] = 'sk-tipo-piel-' . $skin[1];
		}
		$terms = ( $this->productQuery )( $other ? $query : $original );
		if ( strlen( $terms ) > 160 ) {
			return array( 'answer' => 'Dime solo el nombre o la marca del producto que buscas.' );
		}
		if ( ! $slugs && ( '' === $terms || ! preg_match( '/[a-z]{2}/', $terms ) ) ) {
			return array( 'answer' => 'Puedo ayudarte con los productos y pedidos de BSC. Prueba con «Busco un limpiador».' );
		}
		// A named product can be outside the category suggested by one word in its title.
		$named = array();
		if ( ! $slugs || str_contains( $terms, ' ' ) ) {
			// A pasted title can include punctuation or more than six words.
			$literal = preg_replace( '/^[¡¿\s]+|[?!.,\s]+$/u', '', $incoming );
			$literal = preg_replace( '/^(?:hola[ ,]+)?(?:tienes?|tienen|busco|quiero(?: comprar)?|cuánto cuesta|precio de)\s+(?:(?:el|la|una?)\s+)?/iu', '', $literal );
			if ( ! $other && '' !== $literal && strlen( $literal ) <= 160 && preg_match( '/[&%+.-]|\S+(?:\s+\S+){6}/', $literal ) ) {
				$named = ( $this->byName )( $literal );
			}
			if ( ! $named ) {
				$named = ( $this->byName )( $terms );
			}
		}
		$exact = array_filter( $named, static fn( ProductOffer $o ): bool => in_array( Practice::normalize( $o->label ), array( $query, $terms ), true ) );
		$offers = $exact ?: $named;
		if ( ! $offers && $slugs ) {
			$offers = self::filter( ( $this->categories )( $slugs ), ( $this->productQuery )( $query ) );
		}
		$offers = array_values( array_filter( $offers, static fn( ProductOffer $o ): bool => 0 === $o->price->cents % 100 ) );
		if ( $cheaper ) {
			$offers = array_filter( $offers, static fn( ProductOffer $o ): bool => $o->available && $o->price->cents < $previous['price'] * 100 );
			if ( ! $offers ) {
				return array( 'answer' => 'No encontré una opción disponible más barata para esa búsqueda. ¿Quieres ver otra categoría?' );
			}
		}
		$budget = in_array( $intent, array( 'lower_spend', 'price_concern' ), true ) || preg_match( '/\b(?:barat[oa]s?|economic[oa]s?|presupuesto)\b/', $query );
		usort( $offers, static fn( ProductOffer $a, ProductOffer $b ): int => ( $b->available <=> $a->available )
			?: ( $budget ? $a->price->cents <=> $b->price->cents : 0 ) );
		$prefix = $acne ? 'Puedo mostrarte el catálogo, sin recomendar un tratamiento para el acné. ' : '';
		if ( ! $offers ) {
			if ( isset( PracticePlan::FAMILIES[ $family ] ) && ! $acne ) {
				return array( 'answer' => $prefix . 'No pude identificar la referencia exacta. Podemos consultar si se consigue por encargo. ¿Quieres que te muestre una opción parecida?', 'focus' => array( 'family' => $family ), 'unavailable' => true );
			}
			return array( 'answer' => $prefix . 'No pude identificar el producto. Si es de cuidado coreano, podemos revisar si se consigue por encargo. ¿Qué tipo de producto buscas?', 'unavailable' => true );
		}
		if ( ! $offers[0]->available ) {
			$first = $offers[0];
			return array(
				'answer' => $prefix . 'Encontré ' . $first->label . ' por ' . self::price( intdiv( $first->price->cents, 100 ) ) . ', pero está agotado para envío. Puedo consultar si se consigue por encargo. ¿Te muestro algo parecido?',
				'options' => array( self::reference( $first, $family ?? '', $query ) ),
				'unavailable' => true, 'focus' => array( 'family' => $family, 'budget' => PracticePlan::budget( $query, false ) ),
			);
		}
		$seen = $other ? $previous['seen'] : array();
		foreach ( $offers as $offer ) {
			if ( ! $offer->available ) {
				continue;
			}
			$sku = self::sku( $offer );
			if ( in_array( $sku, $seen, true ) || in_array( $sku, array_column( $state['items'], 'sku' ), true ) ) {
				continue;
			}
			return self::suggest( self::reference( $offer, $family ?? 'product', $query, $seen ), $prefix );
		}
		return array( 'answer' => 'No encontré otra opción disponible para esa búsqueda. ¿Quieres ver otra categoría?' );
	}

	/** Rebuild the shortlist from live public offers, including when the customer only says "el segundo". */
	private function guide( array $request, array $state ): array {
		$family = $request['family'];
		$label = PracticePlan::FAMILIES[ $family ];
		$texture = $request['texture'];
		$focus = array_intersect_key( $request, array_flip( array( 'family', 'texture', 'skin', 'budget', 'shown', 'selected' ) ) );
		$slugs = array( self::CATEGORIES[ $family ] );
		if ( $request['skin'] ) {
			$slugs[] = 'sk-tipo-piel-' . $request['skin'];
		}
		$intro = '';
		$used = array_column( $state['items'], 'sku' );
		$priorPrice = $state['store_offer']['price'] ?? null;
		$options = array();
		foreach ( ( $this->categories )( $slugs ) as $offer ) {
			if ( ! $offer->available || 0 !== $offer->price->cents % 100 ) {
				continue;
			}
			if ( $request['references'] && ! self::filter( array( $offer ), implode( ' ', $request['references'] ) ) ) {
				continue;
			}
			$cop = intdiv( $offer->price->cents, 100 );
			if ( ( $request['budget'] && $cop > $request['budget'] ) || ( $request['cheaper'] && $priorPrice && $cop >= $priorPrice ) ) {
				continue;
			}
			$sku = self::sku( $offer );
			if ( in_array( $sku, $used, true ) || ( $request['alternative'] && $sku === $request['selected'] ) ) {
				continue;
			}
			if ( $texture && ( ! $this->textures || ! in_array( $texture, ( $this->textures )( $offer ), true ) ) ) {
				continue;
			}
			$options[ $sku ] = $offer;
		}
		if ( $request['references'] && ! $options ) {
			return array( 'answer' => $intro . 'No pude confirmar esa referencia. ¿Quieres que te recomiende una opción similar?', 'focus' => $focus );
		}
		if ( $request['references'] ) {
			$focus['references'] = $request['references'];
		}
		// Prefer an actual serum over a different formulation in the same category.
		if ( 'serum' === $family ) {
			$serums = array_filter( $options, static fn( ProductOffer $o ): bool => str_contains( Practice::normalize( $o->label ), 'serum' ) );
			$options = $serums ?: $options;
		}
		uasort( $options, static fn( ProductOffer $a, ProductOffer $b ): int => $a->price->cents <=> $b->price->cents );
		$needs = ( $texture ? ' de textura ' . $texture : '' ) . ( $request['skin'] ? ' para piel ' . $request['skin'] : '' );
		if ( null !== $request['position'] ) {
			$key = $request['shown'][ $request['position'] ] ?? '';
			if ( ! isset( $options[ $key ] ) ) {
				return array( 'answer' => 'No puedo confirmar esa opción. ¿Quieres que revise otras referencias?', 'focus' => $focus );
			}
			$options = array( $key => $options[ $key ] );
		}
		if ( ! $options ) {
			$limit = $request['budget'] ? ' hasta ' . self::price( $request['budget'] ) : '';
			$reason = $request['cheaper'] ? 'No encontré otra opción más barata' : 'No encontré una opción disponible de ' . $label . $needs . $limit;
			return array( 'answer' => $intro . $reason . '. ¿Quieres ver algo parecido o consultar si se consigue por encargo?', 'focus' => $focus, 'unavailable' => true );
		}
		if ( $request['compare'] && count( $options ) > 1 ) {
			$pair = array_slice( $options, 0, 2, true );
			$focus['shown'] = array_keys( $pair );
			$focus['selected'] = null;
			$choices = array_map( static fn( ProductOffer $o ): string => $o->label . ' por ' . self::price( intdiv( $o->price->cents, 100 ) ), array_values( $pair ) );
			$intro .= 'Sí, tenemos ' . $label . $needs . '. ';
			if ( $request['unknown'] ) {
				$intro .= 'No sé cuál viste' . ( $request['instagram'] ? ' en Instagram' : '' ) . ', pero estas dos opciones coinciden. ';
			}
			return array(
				'answer' => $intro . $choices[0] . ' y ' . $choices[1] . '. ¿Te suena alguna o quieres que te recomiende una?',
				'options' => array_map( static fn( ProductOffer $o ): array => self::reference( $o, $family, $label ), array_values( $pair ) ),
				'focus' => $focus,
			);
		}
		$selected = $options[ $request['selected'] ?? '' ] ?? reset( $options );
		$ref = self::reference( $selected, $family, Practice::normalize( $label ) );
		$focus['selected'] = $ref['sku'];
		if ( ! in_array( $ref['sku'], $focus['shown'], true ) ) {
			$focus['shown'] = array( $ref['sku'] );
		}
		$why = $texture ? 'Su ficha indica una textura ' . $texture . '. ' : '';
		if ( $request['unknown'] ) {
			$intro .= 'No puedo confirmar cuál viste, pero encontré una opción con esas características. ';
		}
		if ( $request['budget'] ) {
			$why .= 'Está dentro de tu presupuesto. ';
		} elseif ( count( $options ) > 1 && $selected === reset( $options ) && ! $request['alternative'] ) {
			$why .= 'Es la opción más económica de las que encontré. ';
		}
		return array(
			'answer' => $intro . 'Te recomiendo ' . $ref['name'] . ' por ' . self::price( $ref['price'] ) . '. ' . $why . '¿Lo agrego al carrito?',
			'offer' => $ref, 'focus' => $focus,
		);
	}

	/** Resolve a shopping goal before trying to use the sentence as a product name. */
	private function discover( array $state, string $query, array $plan ): ?array {
		if ( PracticeCatalog::sensitive( $query ) ) {
			return null;
		}
		$goal = $plan['goal'] ?? '';
		$mentioned = PracticePlan::mentioned( $query );
		$pending = $state['store_discovery'] ?? null;
		$budget = PracticePlan::budget( $query, null !== $pending );
		$gift = 'regalo' === $goal || preg_match( '/\b(?:regalo|regalar(?:le)?|obsequio|detalle|cumpleanos)\b/', $query );
		$area = match ( true ) {
			(bool) preg_match( '/\b(?:maquillaje|labios)\b/', $query ) => array( 'labial', 'rubor' ),
			(bool) preg_match( '/\b(?:cabello|pelo)\b/', $query ) => array( 'shampoo', 'acondicionador' ),
			(bool) preg_match( '/\b(?:hidratar|hidratacion|humectar)\b/', $query ) => array( 'crema', 'mascarilla' ),
			(bool) preg_match( '/\b(?:cuidado de (?:la )?piel|rutina|limpiar la cara)\b/', $query ) => array( 'espuma', 'mascarilla' ),
			default => array(),
		};
		$continue = $pending && ( null !== $budget || preg_match( '/^(?:si|ok|vale|dale|muestrame|otra cosa|que otras opciones tienes|(?:si )?(?:muestrame |quiero |ver )?(?:otras )?(?:opciones|alternativas))(?: por favor)?$/', $query ) );
		if ( ! $mentioned && ! $area && ! $gift && ! $continue && ( PracticePlan::overview( $query ) || 'catalogo' === $goal ) ) {
			return array(
				'answer' => '¡Hola! En BSC encuentras cuidado de la piel, maquillaje y cuidado del cabello. ¿Buscas algo para ti o para regalar?',
				'discovery' => 'overview',
			);
		}
		if ( 'overview' === $pending && preg_match( '/^(?:es )?para mi$/', $query ) ) {
			return array( 'answer' => '¿Qué te gustaría explorar primero? Puedo mostrarte limpiadores, sérums, mascarillas o labiales.' );
		}
		$gift = $gift || ( ( $continue || $area || $mentioned ) && 'gift' === $pending );
		$families = $mentioned ?: ( ( $plan['families'] ?? array() ) ?: $area );
		if ( ! $families && ( $continue || $gift || 'rutina' === $goal ) ) {
			if ( ! $continue && null === $budget && $gift ) {
				return array( 'answer' => '¡Qué lindo detalle! ¿Cuánto te gustaría gastar en el regalo? También puedes decirme si prefieres maquillaje o cuidado de la piel.', 'discovery' => 'gift' );
			}
			$families = array( 'espuma', 'mascarilla' );
		}
		if ( ! $families || ( 1 === count( $mentioned ) && ! $gift && null === $budget && ! $continue ) ) {
			return null;
		}
		if ( count( $families ) > 3 ) {
			return array( 'answer' => 'Vamos por partes. ¿Cuáles son los dos o tres productos que quieres ver primero?' );
		}
		// Keep named products on the exact lookup path. Never drop an unknown brand from a combination.
		if ( $mentioned ) {
			$terms = preg_replace( '/\b(?:regalo|regalar(?:le)?|obsequio|detalle|cumpleanos|tambien|combinacion|combo|kit|armar|rutina|gastar|maximo|hasta|mil|pesos|cop|presupuesto|tengo|en|para|mi|mama|amiga|hermana|novia|ella|dos|tres|ambos|llevarme|comprarme|quiero|gustaria|puedes|mostrar|muestrame)\b|\d+\s*k?\b|\$/', ' ', $query );
			$residual = self::keywords( ( $this->productQuery )( $terms ) );
			if ( $residual ) {
				return count( $mentioned ) > 1 ? array( 'answer' => 'Para respetar la marca y la presentación, busquemos cada producto por separado. ¿Cuál quieres ver primero?' ) : null;
			}
		}
		if ( preg_match( '/\bo\b/', $query ) && count( $families ) > 1 ) {
			return array( 'answer' => '¿Cuál prefieres ver primero, ' . implode( ' o ', array_map( static fn( string $key ): string => PracticePlan::FAMILIES[ $key ], $families ) ) . '?' );
		}
		return $this->selection( $families, $state['items'], $gift, $budget );
	}

	/** Assemble offers from WooCommerce only. A suggestion never mutates the cart. */
	private function selection( array $families, array $items, bool $gift, ?int $budget ): array {
		$used = array_column( $items, 'sku' );
		$chosen = array();
		$missing = array();
		foreach ( $families as $family ) {
			$offers = ( $this->categories )( array( self::CATEGORIES[ $family ] ) );
			$best = null;
			foreach ( $offers as $offer ) {
				if ( ! $offer->available || 0 !== $offer->price->cents % 100 || in_array( self::sku( $offer ), $used, true ) ) {
					continue;
				}
				if ( ! $best || $offer->price->cents < $best->price->cents ) {
					$best = $offer;
				}
			}
			if ( ! $best ) {
				$missing[] = PracticePlan::FAMILIES[ $family ];
				continue;
			}
			$chosen[] = self::reference( $best, $family, Practice::normalize( PracticePlan::FAMILIES[ $family ] ) );
			$used[] = self::sku( $best );
		}
		$prefix = $missing ? 'Por ahora no tengo ' . implode( ' ni ', $missing ) . ' para envío' . ( $items ? ' aparte de lo que ya agregaste' : '' ) . '. ' : '';
		$purpose = $gift ? 'para el regalo' : 'para ti';
		if ( ! $chosen ) {
			return array( 'answer' => $prefix . '¿Te muestro otras opciones ' . $purpose . '? Puedes decirme tu presupuesto.', 'discovery' => $gift ? 'gift' : 'alternative' );
		}
		if ( null !== $budget && array_sum( array_column( $chosen, 'price' ) ) > $budget ) {
			usort( $chosen, static fn( array $a, array $b ): int => $a['price'] <=> $b['price'] );
			if ( $chosen[0]['price'] > $budget ) {
				return array( 'answer' => $prefix . 'No encontré una opción ' . $purpose . ' dentro de ' . self::price( $budget ) . '. ¿Quieres probar con otro presupuesto?', 'discovery' => $gift ? 'gift' : 'alternative' );
			}
			$chosen = array( $chosen[0] );
			$prefix .= 'El conjunto supera tu presupuesto. ';
		}
		if ( count( $chosen ) === 1 ) {
			return self::suggest( $chosen[0], $prefix, $gift );
		}
		return $this->bundle( $chosen, $prefix . ( $gift ? 'Para el regalo te propongo ' : 'Te propongo ' ) );
	}

	private function bundle( array $chosen, string $prefix = '' ): array {
		$descriptions = array();
		foreach ( $chosen as $ref ) {
			if ( ! $this->current( $ref ) ) {
				return array( 'answer' => 'Cambió el precio o la disponibilidad de un producto. Volvamos a revisar las opciones.' );
			}
			$descriptions[] = $ref['name'] . ' (' . self::price( $ref['price'] ) . ')';
		}
		$last = array_pop( $descriptions );
		return array(
			'offer' => $chosen[0], 'bundle' => $chosen,
			'answer' => $prefix . implode( ', ', $descriptions ) . ' y ' . $last . '. En total son ' . self::price( array_sum( array_column( $chosen, 'price' ) ) ) . ' antes del envío. ¿Los agrego al carrito?',
		);
	}

	private static function sku( ProductOffer $offer ): string {
		return 'bsc-' . substr( hash( 'sha256', serialize( array( $offer->product_id, $offer->variation_id, $offer->variant_key ) ) ), 0, 20 );
	}

	private static function reference( ProductOffer $offer, string $family, string $query, array $seen = array() ): array {
		$sku = self::sku( $offer );
		$seen[] = $sku;
		return array(
			'id' => $offer->product_id, 'variation' => $offer->variation_id, 'key' => $offer->variant_key,
			'sku' => $sku, 'name' => $offer->label, 'price' => intdiv( $offer->price->cents, 100 ),
			'family' => $family, 'query' => $query, 'seen' => $seen, 'url' => $offer->url,
		);
	}

	/** Do not quietly substitute a different brand for a named product. */
	private static function filter( array $offers, string $terms ): array {
		$words = self::keywords( $terms );
		return array_filter( $offers, static function ( ProductOffer $offer ) use ( $words ): bool {
			$name = Practice::normalize( $offer->label );
			foreach ( $words as $word ) {
				if ( ! str_contains( $name, $word ) ) {
					return false;
				}
			}
			return true;
		} );
	}

	private static function keywords( string $terms ): array {
		$terms = preg_replace( '/\b(?:' . implode( '|', self::EXTRA_FAMILIES ) . ')\b/', '', $terms );
		$words = preg_replace( '/\b(?:quieor|c9mprar|uancrema|unacrema|cremitas?|cremas?|hidratantes?|espumas?|limpiador(?:a|es)?|limpieza|tonicos?|serums?|sueros?|mascarillas?|aceites?|aceitosos?|exfoliantes?|esencias?|contorno|ojos|balsamos?|parches?|protector(?:es)?|bloqueador(?:es)?|proteccion|solar(?:es)?|acne|antiacne|granitos?|granos?|espinillas?|piel|grasa|mixta|normal|seca|bonit[oa]s?|facial|rostro|cara|bueno|buena|productos?|opciones|opcion|recomiendas|recomiendame)\b/', '', $terms );
		return preg_split( '/\s+/', trim( $words ), -1, PREG_SPLIT_NO_EMPTY );
	}

	private static function price( int $cop ): string {
		return '$' . number_format( $cop, 0, ',', '.' ) . ' COP';
	}

	private static function suggest( array $offer, string $prefix = '', bool $gift = false ): array {
		return array(
			'answer' => $prefix . ( $gift ? 'Para el regalo te propongo ' : 'Tengo ' ) . $offer['name'] . ' por ' . self::price( $offer['price'] ) . ' disponible para envío. ¿Lo agrego al carrito?',
			'offer' => $offer,
		);
	}

	private function current( array $ref ): bool {
		$offer = $this->catalog->find( $ref['id'], $ref['variation'], $ref['key'] );
		return $offer && $offer->available && $offer->price->cents === $ref['price'] * 100 && $offer->label === $ref['name'];
	}

	private function accept( array $state ): array {
		if ( isset( $state['store_bundle'] ) ) {
			$offers = $state['store_bundle'];
			$reply = array( 'incoming' => 'Agrega los productos que me mostraste.' );
			foreach ( $offers as $item ) {
				if ( ! $this->current( $item ) || in_array( $item['sku'], array_column( $state['items'], 'sku' ), true ) ) {
					return $reply + array( 'answer' => 'Una de las opciones cambió o ya estaba en el carrito. No agregué ningún producto. Volvamos a consultar.' );
				}
			}
			return $reply + array(
				'lines' => $offers,
				'answer' => 'Agregué los ' . count( $offers ) . ' productos por ' . self::price( array_sum( array_column( $offers, 'price' ) ) ) . '. ¿Quieres cotizar el carrito?',
			);
		}
		$ref = $state['store_offer'] ?? null;
		$reply = array( 'incoming' => 'Agrega el producto que me mostraste.' );
		if ( ! $ref || ! $this->current( $ref ) || in_array( $ref['sku'], array_column( $state['items'], 'sku' ), true ) ) {
			return $reply + array( 'answer' => 'El producto cambió de precio, se agotó o ya está en el carrito. No lo agregué. Vuelve a buscarlo.' );
		}
		return $reply + array(
			'lines' => array( $ref ),
			'answer' => 'Agregué ' . $ref['name'] . ' por ' . self::price( $ref['price'] ) . '. ¿Te cotizo el carrito?',
		);
	}
}
