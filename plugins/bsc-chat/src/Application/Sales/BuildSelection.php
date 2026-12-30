<?php
/**
 * Selección explícita de varias líneas, variantes y cantidades (VENTA03).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Sales\Cart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use BSC\Chat\Ports\Catalog;
use Closure;
use SensitiveParameter;
use Throwable;

/**
 * Convierte «dos limpiadores y un tónico» en una propuesta de líneas para `ConfirmSelection`, sin modelo y sin escribir.
 *
 * El texto de la clienta solo aporta cantidades y nombres sin acentos. Todo lo demás lo decide el servidor: qué oferta es,
 * si sigue pública (`Catalog::find`), su precio, su moneda, su variante y si hay existencias para la cantidad pedida
 * (`can_fulfill`, solo lectura: preguntar nunca reserva). Cada línea tiene un resultado y la propuesta solo existe si todas
 * son firmes: nunca se omite una línea, se cambia de marca ni se elige entre variantes por la clienta.
 *
 * Resultados de `build()` (`status`): `none` (no es una selección), `quote` (líneas listas para cotizar, con `total_cents` y
 * `units` calculados aquí con los precios de este momento) y `clarify` (con `reason` y un `items` por línea). Motivos de
 * aclaración, por prioridad: `too_many_lines`, `invalid_quantity` (cero, negativa, enorme o suma que excede el máximo),
 * `not_found`, `ambiguous_variant` (más de una oferta posible, también si alguna está agotada), `unavailable` (la única
 * oferta está agotada), `gone` (la oferta dejó de ser pública entre la búsqueda y la lectura exacta) e
 * `insufficient_stock`.
 *
 * Con una cotización viva, `edit()` traduce «mejor tres limpiadores» o «quita el tónico» a la propuesta de referencias que ya
 * entiende `ConfirmSelection`; cambiar una cantidad sube la versión de la cotización e invalida la aprobación anterior.
 */
final class BuildSelection {
	/** Líneas distintas que se leen de un mensaje. */
	public const MAX_LINES = 6;

	/** Candidatos que se conservan por línea. */
	public const MAX_CANDIDATES = 8;

	/** Cantidades en letras. */
	private const NUMBERS = array(
		'cero'    => 0,
		'un'      => 1,
		'uno'     => 1,
		'una'     => 1,
		'dos'     => 2,
		'tres'    => 3,
		'cuatro'  => 4,
		'cinco'   => 5,
		'seis'    => 6,
		'siete'   => 7,
		'ocho'    => 8,
		'nueve'   => 9,
		'diez'    => 10,
		'once'    => 11,
		'doce'    => 12,
		'trece'   => 13,
		'catorce' => 14,
		'quince'  => 15,
		'veinte'  => 20,
		'treinta' => 30,
		'cien'    => 100,
		'mil'     => 1000,
	);

	/** Cortesía y verbos de pedido que no describen el producto. */
	private const FILLER = '/^(?:hola|holi|buenas|buenos|dias|tardes|noches|por favor|porfa|quiero|quisiera|necesito|busco|deseo|me gustaria|voy a|puedes|podrias|comprar|llevar|pedir|cotizar|cotiza|cotizame|me llevo|llevo|compro|dame|damelo|ponme|agrega|agregame|mejor|cambia|cambiar|cambialo|cambialos|ahora|solo|solamente|que sean|a)\b\s*/';

	private const ADD = '/^(?:(?:por favor|quiero|puedes|podrias) )?(?:agrega(?:r|me)?|anade(?:me)?|anadir|suma(?:me)?|incluye(?:me)?)\s+(?:al carrito\s+)?/D';

	/** Palabras de enlace que no sirven de consulta al final de una frase. */
	private const LINKS = array( 'de', 'del', 'para', 'con', 'en', 'a', 'la', 'el', 'los', 'las', 'y' );

	/** Palabras de pregunta: una consulta de información no es una orden de compra. */
	private const QUESTION = '/\b(?:cuanto|cuanta|cuesta\w*|precio\w*|vale\w*|tienen|tiene|hay|disponib\w*|stock|envio\w*|pedido\w*|puntos?)\b/';

	/** Sustantivos corrientes que no son un producto: «un momento», «una duda» no son un pedido. */
	private const NOT_PRODUCT = array( 'momento', 'minuto', 'segundo', 'favor', 'duda', 'pregunta', 'consulta', 'problema', 'dia', 'rato', 'vez', 'cosa', 'ayuda', 'hora', 'semana', 'mes', 'ano', 'persona', 'asesor', 'asesora', 'saludo', 'gracia', 'queja', 'reclamo' );

	/**
	 * Recibe el catálogo y las lecturas.
	 *
	 * @param Catalog $catalog Oferta pública exacta de este momento.
	 * @param Closure $search Candidatos por nombre, con agotados incluidos solo para mostrar.
	 * @param Closure $can_fulfill Existencias para una oferta y una cantidad, sin reservar.
	 * @phpstan-param Closure(string):list<ProductOffer> $search
	 * @phpstan-param Closure(ProductOffer,int):bool $can_fulfill
	 */
	public function __construct( private Catalog $catalog, private Closure $search, private Closure $can_fulfill ) {}

	/**
	 * Líneas que nombra un mensaje: cantidad (nula si no la dice), consultas de catálogo de la más a la menos específica y mensaje de origen.
	 *
	 * Una cantidad de más de un mensaje de una ráfaga queda en `chunk`: dentro de un mensaje las líneas iguales se suman; en uno posterior
	 * la cantidad reemplaza a la anterior. Un texto que no se entiende por completo devuelve una lista vacía.
	 *
	 * @param string $text Mensaje o ráfaga consolidada (un mensaje por línea).
	 * @return list<array{quantity:?int,explicit:bool,phrase:string,queries:list<string>,singular:string,chunk:int,remove:bool}>
	 */
	public static function requests( #[SensitiveParameter] string $text ): array {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text, 'UTF-8' ) > 600 ) {
			return array();
		}
		$out = array();
		foreach ( array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ), static fn( string $line ): bool => '' !== $line ) ) as $chunk => $line ) {
			$plain = RoutineQuestion::fold( $line );
			$plain = (string) preg_replace( '/(?<![a-z0-9])-\s?(\d)/', ' neg$1', $plain );
			$plain = trim( (string) preg_replace( '/\s+/', ' ', (string) preg_replace( '/[^a-z0-9,;+ ]+/', ' ', $plain ) ) );
			for ( $guard = 0; $guard < 6 && 1 === preg_match( self::FILLER, $plain ); ++$guard ) {
				$plain = (string) preg_replace( self::FILLER, '', $plain, 1 );
			}
			$plain = (string) preg_replace( '/^(?:(?:hacer|pedir|dame|hazme) )?(?:una )?cotizacion (?:de |para )?/', '', $plain );
			$plain = (string) preg_replace( self::ADD, '', $plain );
			$plain = trim( (string) preg_replace( '/\s+(?:por favor|porfa|gracias|al carrito)$/', '', $plain ) );
			if ( '' === $plain ) {
				continue;
			}
			// Un «sí» o un saludo suelto de una ráfaga no es una línea: la aprobación la decide `ConfirmSelection`, no este análisis.
			if ( 1 === preg_match( '/^(?:(?:si|sii+|ok|okay|vale|listo|dale|claro|gracias|hola|perfecto|bueno|bien|entonces|pues)(?: |$))+$/', $plain ) ) {
				continue;
			}
			foreach ( (array) preg_split( '/\s*(?:,|;|\+|\by\b|\be\b|\bmas\b)\s*/', $plain, -1, PREG_SPLIT_NO_EMPTY ) as $segment ) {
				$request = self::request( (string) $segment, $chunk );
				if ( null === $request ) {
					return array();
				}
				$out[] = $request;
			}
		}
		return $out;
	}

	/**
	 * Indica si el mensaje es solo una lista de cantidades y productos («dos limpiadores y un tónico»), sin verbo de compra.
	 *
	 * @param string $text Mensaje de la clienta.
	 */
	public static function is_bare_order( #[SensitiveParameter] string $text ): bool {
		if ( str_contains( $text, '?' ) || 1 === preg_match( self::QUESTION, RoutineQuestion::fold( $text ) ) ) {
			return false;
		}
		$requests = self::requests( $text );
		if ( array() === $requests || count( $requests ) > self::MAX_LINES ) {
			return false;
		}
		foreach ( $requests as $request ) {
			if ( ! $request['explicit'] || $request['remove'] || in_array( strtok( $request['singular'], ' ' ), self::NOT_PRODUCT, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Corrección explícita que empieza con «No, quiero quitar el …».
	 * La coma separa el rechazo de la propuesta anterior de la nueva instrucción.
	 */
	private static function is_removal_correction( #[SensitiveParameter] string $text ): bool {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text, 'UTF-8' ) > 180 ) {
			return false;
		}
		$plain = trim( RoutineQuestion::fold( $text ) );
		if ( 1 !== preg_match( '/^no\s*,\s*quiero\s+quitar\s+(?:el|la|los|las)\s+([a-z0-9]+(?:\s+[a-z0-9]+)*)\.?$/D', $plain, $match ) ) {
			return false;
		}
		// Una segunda orden o negación requiere aclaración.
		return 0 === preg_match( '/\b(?:no|nunca|jamas|tampoco|ni|sin|y|o|pero|quiero|quitar|quita|agrega|cambia|paga|cancela)\b/', $match[1] );
	}

	/**
	 * Un segmento: «dos limpiadores», «el tónico», «quita el tónico».
	 *
	 * @param string $segment Texto sin acentos ni signos.
	 * @param int    $chunk Mensaje de origen.
	 * @return array{quantity:?int,explicit:bool,phrase:string,queries:list<string>,singular:string,chunk:int,remove:bool}|null
	 */
	private static function request( string $segment, int $chunk ): ?array {
		$remove = false;
		if ( 1 === preg_match( '/^(?:quita|quitar|quitame|quito|elimina|eliminar|saca|sacar|borra|borrar|sin)\s+(.+)$/', $segment, $found ) ) {
			$remove  = true;
			$segment = $found[1];
		}
		$segment  = (string) preg_replace( '/^(?:el|la|los|las|mi|mis|otro|otra|otros|otras|ese|esa|esos|esas)\s+/', '', $segment );
		$quantity = null;
		if ( 1 === preg_match( '/^(?:(neg\d{1,9}|\d{1,9})|(' . implode( '|', array_keys( self::NUMBERS ) ) . '))(?:\s*x)?(?:\s+|$)(.*)$/', $segment, $found ) ) {
			$digits   = '' !== $found[1] ? $found[1] : null;
			$quantity = null !== $digits ? ( str_starts_with( $digits, 'neg' ) ? -1 * (int) substr( $digits, 3 ) : (int) $digits ) : self::NUMBERS[ $found[2] ];
			$segment  = trim( (string) preg_replace( '/^(?:unidades?|unds?|uds?|frascos?|tubos?|cajas?)\s+/', '', $found[3] ) );
			$segment  = trim( (string) preg_replace( '/^de\s+/', '', $segment ) );
		}
		// El minimizador cambia las cifras por «[número]»: el redactor y el clasificador ven una cantidad sin su valor.
		if ( null === $quantity && 1 === preg_match( '/^numero\s+(.+)$/', $segment, $masked ) ) {
			$quantity = 1;
			$segment  = $masked[1];
		}
		$tokens = array_values( array_filter( explode( ' ', $segment ), static fn( string $word ): bool => '' !== $word ) );
		if ( array() === $tokens || 1 !== preg_match( '/[a-z]{3}/', $segment ) ) {
			return null;
		}
		return array(
			'quantity' => $quantity,
			'explicit' => null !== $quantity,
			'phrase'   => implode( ' ', $tokens ),
			'queries'  => self::queries( $tokens ),
			'singular' => implode( ' ', array_map( static fn( string $word ): string => self::singular( $word ), $tokens ) ),
			'chunk'    => $chunk,
			'remove'   => $remove,
		);
	}

	/**
	 * Consultas de la más a la menos específica: la frase entera y, quitando palabras del final, solo el nombre del producto.
	 *
	 * @param list<string> $tokens Palabras de la frase.
	 * @return list<string>
	 */
	private static function queries( array $tokens ): array {
		$singular = array_map( static fn( string $word ): string => self::singular( $word ), $tokens );
		// La frase tal cual va primero: un nombre de tienda en plural («parches para imperfecciones») solo coincide así.
		$queries  = array( implode( ' ', $tokens ) );
		for ( $length = count( $singular ), $tries = 0; $length >= 1 && $tries < 4; --$length, ++$tries ) {
			$slice = array_slice( $singular, 0, $length );
			while ( array() !== $slice && in_array( end( $slice ), self::LINKS, true ) ) {
				array_pop( $slice );
			}
			$query = implode( ' ', $slice );
			if ( '' !== $query && ! in_array( $query, $queries, true ) ) {
				$queries[] = $query;
			}
		}
		return $queries;
	}

	/**
	 * Singular de una palabra de pedido («limpiadores» → «limpiador»).
	 *
	 * @param string $word Palabra sin acentos.
	 */
	private static function singular( string $word ): string {
		$length = strlen( $word );
		if ( $length <= 3 || ctype_digit( $word ) || 1 === preg_match( '/(?:is|us|ss)$/', $word ) ) {
			return $word;
		}
		if ( 1 === preg_match( '/[rlndz]es$/', $word ) ) {
			return substr( $word, 0, -2 );
		}
		return str_ends_with( $word, 's' ) ? substr( $word, 0, -1 ) : $word;
	}

	/**
	 * Propuesta del turno para `AssistCheckout`: el cambio de la cotización viva o las líneas de una compra nueva. No escribe nada.
	 *
	 * @param Cart|null $cart Cotización viva del hilo, si la hay.
	 * @param string    $text Mensaje o ráfaga consolidada.
	 * @param bool      $buying Si el clasificador entiende el mensaje como una compra (solo cuenta sin cotización viva).
	 * @return array<string,mixed>|null `array{quote:list<...>}`, `array{lines?:...,remove?:...}` o nulo si el turno sigue su flujo.
	 */
	public function proposal( ?Cart $cart, #[SensitiveParameter] string $text, bool $buying ): ?array {
		$plain = trim( RoutineQuestion::fold( $text ) );
		if ( null !== $cart && 1 === preg_match( self::ADD, $plain ) ) {
			if ( str_contains( $plain, '?' ) || ConfirmSelection::rejects( $text ) || 1 === preg_match( self::QUESTION, $plain ) ) {
				return null;
			}
			$more = $this->build( $text );
			return 'quote' === $more['status'] ? array( 'add' => $more['lines'], 'cart' => $cart->id, 'version' => $cart->version ) : null;
		}
		if ( null !== $cart ) {
			$edit = $this->edit( $cart, $text );
			return 'edit' === $edit['status'] ? $edit['proposal'] : null;
		}
		if ( ! $buying ) {
			return null;
		}
		$out = $this->build( $text );
		return 'quote' === $out['status'] ? array( 'quote' => $out['lines'] ) : null;
	}

	/** Solo una petición de compra o cotización puede abrir un carrito. */
	public static function requested( #[SensitiveParameter] string $text ): bool {
		$plain = trim( RoutineQuestion::fold( $text ) );
		if ( '' === $plain || strlen( $plain ) > 1200 || ConfirmSelection::rejects( $text )
			|| 1 === preg_match( self::QUESTION, $plain ) || 1 === preg_match( '/\b(?:cupon|descuento|si|pero|recomiend\w*|saber|ver|opinion|devolucion|reembolso|pagar|cancel\w*)\b/', $plain ) ) {
			return false;
		}
		return 1 === preg_match( self::ADD, $plain )
			|| 1 === preg_match( '/^(?:(?:hola|buenas|por favor|porfa|puedes|podrias|me)[, ]+)*(?:cotizame|cotiza|cotizar|(?:hazme |dame )?(?:una )?cotizacion|quiero|quisiera|necesito|deseo|compro|comprar|me llevo|dame|ponme)\s+/', ltrim( $plain, '¿¡' ) )
			|| self::is_bare_order( $text );
	}

	/**
	 * Arma la selección de una compra nueva. No escribe nada.
	 *
	 * @param string $text Mensaje o ráfaga consolidada.
	 * @return array<string,mixed>
	 */
	public function build( #[SensitiveParameter] string $text ): array {
		$none = array( 'status' => 'none' );
		if ( null !== AssistantPolicy::health_risk( $text ) || AssistantPolicy::denies_action( $text ) ) {
			return $none;
		}
		$requests = self::requests( $text );
		if ( array() === $requests || in_array( true, array_column( $requests, 'remove' ), true ) ) {
			return $none;
		}
		if ( count( $requests ) > self::MAX_LINES ) {
			return array(
				'status' => 'clarify',
				'reason' => 'too_many_lines',
				'items'  => array(),
			);
		}
		$items = array();
		foreach ( $requests as $index => $request ) {
			$items[ $index ] = $this->resolve( $request );
		}
		$lines = array();
		foreach ( $items as $index => $item ) {
			if ( 'ok' !== $item['status'] ) {
				continue;
			}
			$offer = $item['offer'];
			$key   = $offer->product_id . ':' . ( $offer->variation_id ?? 0 ) . ':' . ( $offer->variant_key ?? '' );
			// Dentro de un mensaje las líneas iguales se suman; en uno posterior de la ráfaga, la última cantidad manda.
			if ( isset( $lines[ $key ] ) && $lines[ $key ]['chunk'] === $requests[ $index ]['chunk'] ) {
				$lines[ $key ]['quantity'] += $item['quantity'];
			} else {
				$lines[ $key ] = array(
					'offer'    => $offer,
					'quantity' => $item['quantity'],
					'chunk'    => $requests[ $index ]['chunk'],
					'item'     => $index,
				);
			}
		}
		foreach ( $lines as $line ) {
			if ( $line['quantity'] > CartLine::MAX_QUANTITY ) {
				$items[ $line['item'] ]['status'] = 'invalid_quantity';
			} elseif ( true !== ( $this->can_fulfill )( $line['offer'], $line['quantity'] ) ) {
				$items[ $line['item'] ]['status'] = 'insufficient_stock';
			}
		}
		$statuses = array_column( $items, 'status' );
		foreach ( array( 'invalid_quantity', 'not_found', 'ambiguous_variant', 'unavailable', 'gone', 'insufficient_stock' ) as $reason ) {
			if ( in_array( $reason, $statuses, true ) ) {
				return array(
					'status' => 'clarify',
					'reason' => $reason,
					'items'  => array_values( array_map( static fn( array $item ): array => array_diff_key( $item, array( 'offer' => 1 ) ), $items ) ),
				);
			}
		}
		$total  = new Money( 0, 'COP', true );
		$units  = 0;
		$result = array();
		foreach ( $lines as $line ) {
			$offer    = $line['offer'];
			$total    = $total->plus( $offer->price->times( $line['quantity'] ) );
			$units   += $line['quantity'];
			$entry    = array(
				'product_id' => $offer->product_id,
				'quantity'   => $line['quantity'],
			);
			if ( null !== $offer->variation_id ) {
				$entry['variation_id'] = $offer->variation_id;
			}
			if ( null !== $offer->variant_key ) {
				$entry['variant_key'] = $offer->variant_key;
			}
			$result[] = $entry;
		}
		return array(
			'status'      => 'quote',
			'lines'       => $result,
			'units'       => $units,
			'total_cents' => $total->cents,
		);
	}

	/**
	 * Resultado de una línea pedida.
	 *
	 * @param array{quantity:?int,explicit:bool,phrase:string,queries:list<string>,singular:string,chunk:int,remove:bool} $request Línea.
	 * @return array{status:string,quantity:int,phrase:string,options:list<string>,offer?:ProductOffer}
	 */
	private function resolve( array $request ): array {
		$quantity = $request['quantity'] ?? 1;
		$item     = array(
			'status'   => 'not_found',
			'quantity' => $quantity,
			'phrase'   => $request['phrase'],
			'options'  => array(),
		);
		if ( $quantity < 1 || $quantity > CartLine::MAX_QUANTITY ) {
			$item['status'] = 'invalid_quantity';
			return $item;
		}
		$candidates = array();
		$whole      = true;
		foreach ( $request['queries'] as $query ) {
			try {
				$found = ( $this->search )( $query );
			} catch ( Throwable $error ) {
				unset( $error );
				$found = array();
			}
			foreach ( $found as $offer ) {
				$candidates[ $offer->product_id . ':' . ( $offer->variation_id ?? 0 ) . ':' . ( $offer->variant_key ?? '' ) ] = $offer;
			}
			if ( array() !== $candidates ) {
				// Si solo coincidió una versión recortada de lo que dijo («tónico de artemisa» sin «150 ml»), no se adivina qué quiso.
				$whole = $query === $request['phrase'] || $query === $request['singular'];
				break;
			}
		}
		$candidates = array_slice( $candidates, 0, self::MAX_CANDIDATES, true );
		if ( count( $candidates ) > 1 ) {
			// Una oferta cuyo nombre es exactamente lo que pidió no es ambigua, aunque otra la contenga.
			$exact = array_filter( $candidates, static fn( ProductOffer $offer ): bool => RoutineQuestion::fold( $offer->label ) === $request['phrase'] || RoutineQuestion::fold( $offer->label ) === implode( ' ', array_map( static fn( string $word ): string => self::singular( $word ), explode( ' ', $request['phrase'] ) ) ) );
			if ( 1 === count( $exact ) ) {
				$candidates = $exact;
			}
		}
		if ( array() === $candidates ) {
			return $item;
		}
		if ( count( $candidates ) > 1 || ! $whole ) {
			$item['status']  = 'ambiguous_variant';
			$item['options'] = array_keys( $candidates );
			return $item;
		}
		$offer = reset( $candidates );
		if ( ! $offer->available ) {
			$item['status']  = 'unavailable';
			$item['options'] = array_keys( $candidates );
			return $item;
		}
		// La lectura exacta es la autoridad: un producto oculto, en borrador o con otro precio ya no es el que se buscó.
		$fresh = $this->catalog->find( $offer->product_id, $offer->variation_id, $offer->variant_key );
		if ( null === $fresh || ! $fresh->available || $fresh->product_id !== $offer->product_id || $fresh->variation_id !== $offer->variation_id || $fresh->variant_key !== $offer->variant_key ) {
			$item['status'] = 'gone';
			return $item;
		}
		$item['status']  = 'ok';
		$item['offer']   = $fresh;
		$item['options'] = array_keys( $candidates );
		return $item;
	}

	/**
	 * Traduce un cambio de cantidades o un «quita» a la propuesta de referencias de `ConfirmSelection`. No escribe nada.
	 *
	 * Solo se entiende con cantidad explícita y cuando cada línea nombra una sola línea de la cotización. Cualquier duda devuelve `none`:
	 * el turno sigue su flujo y la cantidad no se adivina.
	 *
	 * @param Cart   $cart Cotización viva.
	 * @param string $text Mensaje o ráfaga consolidada.
	 * @return array{status:string,proposal?:array<string,list<mixed>>}
	 */
	public function edit( Cart $cart, #[SensitiveParameter] string $text ): array {
		$none = array( 'status' => 'none' );
		if ( null !== AssistantPolicy::health_risk( $text ) || 1 === preg_match( self::QUESTION, RoutineQuestion::fold( $text ) ) || str_contains( $text, '?' ) ) {
			return $none;
		}
		if ( self::is_removal_correction( $text ) ) {
			$text = (string) preg_replace( '/^\s*no\s*,\s*/iu', '', $text, 1 );
		}
		// «No quiero quitar» y cualquier otra negación no autorizan una edición.
		if ( 1 === preg_match( '/\b(?:no|nop|nunca|jamas|tampoco|ni|negativo)\b/', RoutineQuestion::fold( $text ) ) ) {
			return $none;
		}
		$requests = self::requests( $text );
		if ( array() === $requests || count( $requests ) > self::MAX_LINES ) {
			return $none;
		}
		$set    = array();
		$remove = array();
		$chunks = array();
		foreach ( $requests as $request ) {
			if ( ! $request['remove'] && ! $request['explicit'] ) {
				return $none;
			}
			$match = $this->match_line( $cart, $request['phrase'] );
			if ( null === $match ) {
				return $none;
			}
			if ( $request['remove'] ) {
				$remove[ $match ] = true;
				continue;
			}
			$quantity = (int) $request['quantity'];
			$set[ $match ] = isset( $set[ $match ] ) && ( $chunks[ $match ] ?? -1 ) === $request['chunk'] ? $set[ $match ] + $quantity : $quantity;
			$chunks[ $match ] = $request['chunk'];
		}
		if ( array() !== array_intersect_key( $set, $remove ) ) {
			return $none;
		}
		$proposal = array();
		foreach ( $set as $index => $quantity ) {
			$proposal['lines'][] = array(
				'ref'      => 'l' . ( $index + 1 ),
				'quantity' => $quantity,
			);
		}
		foreach ( array_keys( $remove ) as $index ) {
			$proposal['remove'][] = 'l' . ( $index + 1 );
		}
		return array(
			'status'   => 'edit',
			'proposal' => $proposal,
		);
	}

	/**
	 * Posición de la única línea de la cotización que nombra la frase, o nulo si no hay una sola.
	 *
	 * @param Cart   $cart Cotización viva.
	 * @param string $phrase Frase sin acentos.
	 */
	private function match_line( Cart $cart, string $phrase ): ?int {
		$words = array_values( array_filter( array_map( static fn( string $word ): string => self::singular( $word ), explode( ' ', $phrase ) ), static fn( string $word ): bool => ! in_array( $word, self::LINKS, true ) ) );
		if ( array() === $words ) {
			return null;
		}
		$found = array();
		foreach ( $cart->lines as $index => $line ) {
			$label = RoutineQuestion::fold( $line->offer->label );
			$all   = true;
			foreach ( $words as $word ) {
				$all = $all && str_contains( $label, $word );
			}
			if ( $all ) {
				$found[] = $index;
			}
		}
		return 1 === count( $found ) ? $found[0] : null;
	}
}
