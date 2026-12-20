<?php
/**
 * Recomendar dentro del presupuesto de la clienta (VENTA04).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Sales\RoutineQuestion;
use SensitiveParameter;

/**
 * Interpreta un tope de gasto escrito en español de Colombia y filtra con él ofertas ya leídas del catálogo. Sin modelo y sin escribir.
 *
 * La clienta solo aporta un monto y su forma («tengo 80 mil», «máximo 100.000», «entre 50 y 70 mil», «hasta 1 palo»). Todo lo demás lo
 * decide el servidor con los precios y las existencias de este momento: qué entra, qué queda cerca y si una suma cabe. El modelo nunca
 * calcula ni escribe un precio.
 *
 * `parse()` devuelve un `status`:
 * - `ok`: tope entendido, en centavos COP (`low`, `high`) y si el límite superior es estricto («menos de» excluye el límite; «hasta»,
 *   «máximo», «tengo» y un rango lo admiten).
 * - `ambiguous`: hay un monto pero no se puede fijar con seguridad (`why` = `currency` si habla de otra moneda, `unit` si es una
 *   cifra pequeña sin «mil» ni «pesos»). No se adivina: se pregunta.
 * - `none`: no hay un tope.
 *
 * El envío se lee aparte (`shipping`: `included`, `excluded` o `unknown`). Si el presupuesto lo incluye, el servidor necesita su costo
 * para restarlo; sin costo se recomienda sobre el precio del producto y se avisa (`product_only`: el envío se calcula al finalizar la
 * compra, nunca se promete un total). Si no se dijo nada, se recomienda igual y se pregunta (`ask_shipping`).
 *
 * `select()` y `combo()` reciben elementos con la forma del resultado del catálogo (`ref`, `price_cents`, `available`) y devuelven
 * referencias, nunca texto ni importes para la clienta. Un agotado nunca se recomienda. Si nada cabe, devuelve lo más cercano, dicho
 * como lo que es (supera o no llega) y con la pregunta de ampliar el tope: nunca se presenta como si cupiera. Dos artículos que caben
 * por separado pero no juntos no forman una selección.
 */
final class WithinBudget {
	public const OK            = 'ok';
	public const IMPOSSIBLE    = 'impossible';
	public const EMPTY         = 'empty';
	public const AMBIGUOUS     = 'ambiguous';
	public const NONE          = 'none';

	/** Opciones que se muestran como máximo. */
	public const SHOW = 3;

	/** Tope absurdo en pesos: por encima no es un presupuesto sino un error. */
	public const MAX_PESOS = 100000000;

	/** Combinaciones que se evalúan como máximo. */
	private const MAX_COMBOS = 2000;

	/** Multiplicador de cada unidad coloquial. */
	private const UNITS = array(
		'mil'      => 1000,
		'k'        => 1000,
		'barra'    => 1000,
		'barras'   => 1000,
		'luca'     => 1000,
		'lucas'    => 1000,
		'palo'     => 1000000,
		'palos'    => 1000000,
		'millon'   => 1000000,
		'millones' => 1000000,
	);

	/** Cifras en letras que se leen delante de una unidad. */
	private const WORDS = array(
		'un'           => 1,
		'uno'          => 1,
		'una'          => 1,
		'dos'          => 2,
		'tres'         => 3,
		'cuatro'       => 4,
		'cinco'        => 5,
		'seis'         => 6,
		'siete'        => 7,
		'ocho'         => 8,
		'nueve'        => 9,
		'diez'         => 10,
		'once'         => 11,
		'doce'         => 12,
		'trece'        => 13,
		'catorce'      => 14,
		'quince'       => 15,
		'dieciseis'    => 16,
		'diecisiete'   => 17,
		'dieciocho'    => 18,
		'diecinueve'   => 19,
		'veinte'       => 20,
		'veintiun'     => 21,
		'veintiuno'    => 21,
		'veintidos'    => 22,
		'veintitres'   => 23,
		'veinticuatro' => 24,
		'veinticinco'  => 25,
		'veintiseis'   => 26,
		'veintisiete'  => 27,
		'veintiocho'   => 28,
		'veintinueve'  => 29,
		'treinta'      => 30,
		'cuarenta'     => 40,
		'cincuenta'    => 50,
		'sesenta'      => 60,
		'setenta'      => 70,
		'ochenta'      => 80,
		'noventa'      => 90,
		'cien'         => 100,
		'ciento'       => 100,
		'doscientos'   => 200,
		'trescientos'  => 300,
		'cuatrocientos' => 400,
		'quinientos'   => 500,
		'seiscientos'  => 600,
		'setecientos'  => 700,
		'ochocientos'  => 800,
		'novecientos'  => 900,
	);

	/** Palabras que dan sentido de tope a un monto cercano. */
	private const CUE = '/\b(?:hasta|maximo|max|tope|presupuesto|tengo|tenemos|cuento con|dispongo de|puedo gastar|gastar|gasto|alcanza\w*|unos|alrededor de|aproximadamente|aprox|no mas de|como mucho|a lo sumo|a lo mucho|sin pasar\w* de|no pasar de|menos de|menos que|por debajo de|debajo de|menor (?:a|que)|inferior a|bajo|entre|con|de)\b/u';

	/** Palabra de tope después del monto: «150 lucas máximo». */
	private const AFTER = '/^\s*(?:como\s+)?(?:maximo|max|de tope|como mucho|a lo sumo|a lo mucho)\b/u';

	/** El tope no incluye el límite. */
	private const STRICT = '/\b(?:menos de|menos que|por debajo de|debajo de|menor (?:a|que)|inferior a|bajo)\s*(?:(?:unos|como|aprox|alrededor de)\s*)?$/u';

	/** Moneda ajena a la tienda. */
	private const FOREIGN = '/^\s*(?:de\s+)?(?:dolar\w*|usd|us\b|euros?|eur\b|mxn|libras?|soles|bolivares|reales|pesos\s+(?:mexican|argentin|chilen|dominican|uruguay)\w*)/u';

	/** Lo que sigue a una cifra y la vuelve una medida o un conteo, no un monto. */
	private const NOT_MONEY = '/^\s*(?:ml|g|gr|grs|mg|oz|cm|mm|l|kg|un|uds?|unidad\w*|pieza\w*|dia\w*|semana\w*|mes|meses|ano\w*|vez|veces|paso\w*|producto\w*|item\w*|referencia\w*|hijo\w*|persona\w*|punto\w*|pedido\w*|orden\w*|%)(?![\p{L}])/u';

	/**
	 * Lee el tope de un mensaje.
	 *
	 * @param string $text Mensaje original (o ráfaga). Con las cifras ya redactadas por la privacidad no se puede leer el monto.
	 * @return array{status:string,why:string,low:int,high:int,strict:bool,shipping:string}
	 */
	public static function parse( #[SensitiveParameter] string $text ): array {
		$none = array(
			'status'   => self::NONE,
			'why'      => '',
			'low'      => 0,
			'high'     => 0,
			'strict'   => false,
			'shipping' => 'unknown',
		);
		$norm = self::normalize( $text );
		if ( '' === $norm ) {
			return $none;
		}
		$found    = self::amounts( $norm );
		$shipping = self::shipping( $norm );
		$pick  = null;
		$why   = '';
		$count = count( $found );
		for ( $i = 0; $i < $count && null === $pick; ++$i ) {
			$one   = $found[ $i ];
			$next  = $found[ $i + 1 ] ?? null;
			$range = null !== $next && self::is_range( $norm, $one, $next );
			if ( ! $one['cue'] && ! $range ) {
				continue;
			}
			if ( $one['foreign'] || ( $range && $next['foreign'] ) ) {
				return array_merge( $none, array( 'status' => self::AMBIGUOUS, 'why' => 'currency', 'shipping' => $shipping ) );
			}
			// Un rango: «entre 50 y 70 mil» o «de 50 a 70 mil».
			if ( $range ) {
				$pair = self::pair( $one, $next );
				if ( null === $pair ) {
					$why = 'unit';
					++$i;
					continue;
				}
				$pick = array( 'low' => min( $pair ), 'high' => max( $pair ), 'strict' => false );
				continue;
			}
			if ( ! $one['evidence'] && ! $one['ends'] ) {
				continue;
			}
			if ( ! $one['evidence'] || null === $one['pesos'] || $one['pesos'] < 1000 ) {
				$why = 'unit';
				continue;
			}
			$pick = array( 'low' => 0, 'high' => $one['pesos'], 'strict' => $one['strict'] );
		}
		if ( null === $pick ) {
			return '' === $why ? array_merge( $none, array( 'shipping' => $shipping ) ) : array_merge( $none, array( 'status' => self::AMBIGUOUS, 'why' => $why, 'shipping' => $shipping ) );
		}
		if ( $pick['high'] < 1 || $pick['high'] > self::MAX_PESOS ) {
			return array_merge( $none, array( 'shipping' => $shipping ) );
		}
		return array(
			'status'   => self::OK,
			'why'      => '',
			'low'      => $pick['low'] * 100,
			'high'     => $pick['high'] * 100,
			'strict'   => $pick['strict'],
			'shipping' => $shipping,
		);
	}

	/**
	 * Indica si un mensaje habla de un tope. Sirve también con las cifras redactadas por la privacidad («máximo [número]»): solo
	 * reconoce la forma, no el monto.
	 *
	 * @param string $text Mensaje, redactado o no.
	 */
	public static function mentions( #[SensitiveParameter] string $text ): bool {
		$masked = (string) preg_replace( '/\[\s*numero\s*\]|\bnumero\b/u', '7', RoutineQuestion::fold( $text ) );
		return self::NONE !== self::parse( $masked )['status'];
	}

	/**
	 * Indica si la clienta pide quitar el tope («sin límite», «olvida el presupuesto»).
	 *
	 * @param string $text Mensaje.
	 */
	public static function clears( #[SensitiveParameter] string $text ): bool {
		$t = RoutineQuestion::fold( $text );
		return 1 === preg_match( '/\b(?:sin (?:limite|tope|presupuesto)|(?:olvida\w*|borra\w*|quita\w*|cancela\w*|ignora\w*) (?:el |mi |tu |ese |este )?(?:presupuesto|tope|limite)|ya no (?:tengo|hay|quiero|uso) (?:un |el |mi )?(?:presupuesto|tope|limite)|no importa el (?:precio|presupuesto))\b/u', $t );
	}

	/**
	 * Lo que queda del mensaje sin el monto, las palabras de tope y el envío: el producto que pide.
	 *
	 * @param string $text Mensaje original.
	 */
	public static function strip( #[SensitiveParameter] string $text ): string {
		$norm   = self::normalize( $text );
		$found  = self::amounts( $norm );
		$cut    = array();
		$count  = count( $found );
		$lead   = '/(?:\b(?:mi|el|un|tu)\s+)?(?:\b(?:presupuesto|tengo|tenemos|maximo|max|tope|hasta|entre|desde|menos de|menos que|por debajo de|debajo de|menor a|menor que|inferior a|no mas de|como mucho|a lo sumo|a lo mucho|sin pasar\w* de|no pasar de|cuento con|dispongo de|puedo gastar|gastar|gasto|alcanza\w*|unos|alrededor de|aproximadamente|aprox|es|de|con|son|rango)\b\s*)+$/u';
		for ( $i = 0; $i < $count; ++$i ) {
			$one  = $found[ $i ];
			$next = $found[ $i + 1 ] ?? null;
			$span = null !== $next && self::is_range( $norm, $one, $next ) ? array( $one['start'], $next['end'] ) : null;
			if ( null === $span && ( ! $one['cue'] || ( ! $one['evidence'] && ! $one['ends'] ) ) ) {
				continue;
			}
			$span ??= array( $one['start'], $one['end'] + $one['after'] );
			if ( 1 === preg_match( $lead, substr( $norm, 0, $span[0] ), $lead_match ) ) {
				$span[0] -= strlen( $lead_match[0] );
			}
			$cut[] = $span;
			if ( null !== $next && $span[1] === $next['end'] ) {
				++$i;
			}
		}
		usort( $cut, static fn( array $a, array $b ): int => $b[0] <=> $a[0] );
		foreach ( $cut as $span ) {
			$norm = substr( $norm, 0, $span[0] ) . ' ' . substr( $norm, $span[1] );
		}
		$norm = (string) preg_replace( '/\b(?:(?:sin|no incluye\w*|incluy\w+|incluid\w+|contando|con|mas|aparte)\s+(?:el\s+|los\s+)?)?(?:envio|domicilio|flete)s?(?:\s+(?:incluid\w+|aparte|incluye\w*))?\b/u', ' ', $norm );
		$norm = (string) preg_replace( '/\b(?:recomiend\w*|recomendar\w*|sugier\w*|sugiere|opciones|que me alcance\w*|que puedo comprar|puedo comprar|mi presupuesto|presupuesto)\b/u', ' ', $norm );
		$norm = trim( (string) preg_replace( '/\s+/', ' ', $norm ) );
		for ( $guard = 0; $guard < 8; ++$guard ) {
			$before = $norm;
			$norm   = trim( (string) preg_replace( '/^(?:y|e|o|a|de|del|con|para|por|en|que|si|me|te|mi|cual|cuales)\s+|\s+(?:y|e|o|a|de|del|con|para|por|en|que|si|me|te|mi|cual|cuales)$|^(?:y|e|o|a|de|del|con|para|por|en|que|si|me|te|mi|cual|cuales)$/u', '', $norm ) );
			$norm   = (string) preg_replace( '/\b(y|e|o)\s+\1\b/u', '$1', $norm );
			if ( $before === $norm ) {
		return trim( (string) preg_replace( '/[^a-z0-9,;+ ]+/', ' ', $norm ), ' ,;+' );
			}
		}
		return trim( (string) preg_replace( '/[^a-z0-9,;+ ]+/', ' ', $norm ) );
	}

	/**
	 * Opciones de una línea que caben en el tope, con lo más cercano si ninguna cabe.
	 *
	 * @param list<array{ref:string,price_cents:int,available:bool}> $items Ofertas leídas del catálogo.
	 * @param array{status:string,why:string,low:int,high:int,strict:bool,shipping:string} $budget Tope de `parse()`.
	 * @param int|null $shipping_cents Costo del envío calculado por el servidor, si se conoce.
	 * @return array{status:string,why:string,refs:list<string>,nearest:?string,side:string,ask_shipping:bool,product_only:bool,window:array{low:int,high:int}}
	 */
	public function select( array $items, array $budget, ?int $shipping_cents = null ): array {
		$out = $this->gate( $budget, $shipping_cents );
		if ( null !== $out['stop'] ) {
			return array(
				'status'       => $out['stop'],
				'why'          => $out['why'],
				'refs'         => array(),
				'nearest'      => null,
				'side'         => '',
				'ask_shipping' => false,
				'product_only' => false,
				'window'       => $out['window'],
			);
		}
		$window = $out['window'];
		$open   = self::open( $items );
		$base   = array(
			'why'          => '',
			'refs'         => array(),
			'nearest'      => null,
			'side'         => '',
			'ask_shipping' => 'unknown' === $budget['shipping'],
			'product_only' => $out['product_only'],
			'window'       => $window,
		);
		if ( array() === $open ) {
			return array_merge( $base, array( 'status' => self::EMPTY, 'ask_shipping' => false ) );
		}
		$within = array_values( array_filter( $open, static fn( array $item ): bool => self::fits( $item['price_cents'], $window ) ) );
		usort( $within, static fn( array $a, array $b ): int => array( $b['price_cents'], $a['ref'] ) <=> array( $a['price_cents'], $b['ref'] ) );
		if ( array() !== $within ) {
			return array_merge( $base, array( 'status' => self::OK, 'refs' => array_slice( array_column( $within, 'ref' ), 0, self::SHOW ) ) );
		}
		$best = null;
		foreach ( $open as $item ) {
			$distance = self::distance( $item['price_cents'], $window );
			if ( null === $best || array( $distance, $item['price_cents'], $item['ref'] ) < array( $best[0], $best[1]['price_cents'], $best[1]['ref'] ) ) {
				$best = array( $distance, $item );
			}
		}
		return array_merge(
			$base,
			array(
				'status'       => self::IMPOSSIBLE,
				'nearest'      => $best[1]['ref'],
				'side'         => $best[1]['price_cents'] > $window['high'] ? 'above' : 'below',
				'ask_shipping' => false,
			)
		);
	}

	/**
	 * Una selección de varias líneas (cada una con su cantidad) cuya suma cabe en el tope. Elige la que mejor lo aprovecha.
	 *
	 * Si ninguna suma cabe devuelve la más cercana y `ask_expand`: no se arma sin permiso de la clienta para ampliar el tope.
	 * `each_fits` dice si cada línea cabría sola, que es el caso de «cada uno es barato pero juntos se pasan».
	 *
	 * @param list<array{qty:int,items:list<array{ref:string,price_cents:int,available:bool}>}> $lines Líneas pedidas.
	 * @param array{status:string,why:string,low:int,high:int,strict:bool,shipping:string}      $budget Tope de `parse()`.
	 * @param int|null $shipping_cents Costo del envío calculado por el servidor, si se conoce.
	 * @return array{status:string,why:string,picks:list<string>,ask_expand:bool,each_fits:bool,side:string,ask_shipping:bool,product_only:bool,window:array{low:int,high:int}}
	 */
	public function combo( array $lines, array $budget, ?int $shipping_cents = null ): array {
		$out  = $this->gate( $budget, $shipping_cents );
		$base = array(
			'why'          => '',
			'picks'        => array(),
			'ask_expand'   => false,
			'each_fits'    => false,
			'side'         => '',
			'ask_shipping' => false,
			'product_only' => $out['product_only'] ?? false,
			'window'       => $out['window'],
		);
		if ( null !== $out['stop'] ) {
			return array_merge( $base, array( 'status' => $out['stop'], 'why' => $out['why'] ) );
		}
		$window = $out['window'];
		$sets   = array();
		$total  = 1;
		foreach ( $lines as $line ) {
			$open = self::open( $line['items'] );
			if ( array() === $open || $line['qty'] < 1 ) {
				return array_merge( $base, array( 'status' => self::EMPTY ) );
			}
			$sets[] = array( $line['qty'], $open );
			$total *= count( $open );
			if ( $total > self::MAX_COMBOS ) {
				return array_merge( $base, array( 'status' => self::EMPTY ) );
			}
		}
		if ( array() === $sets ) {
			return array_merge( $base, array( 'status' => self::EMPTY ) );
		}
		$ask  = 'unknown' === $budget['shipping'];
		$best = null;
		$near = null;
		foreach ( self::product( $sets ) as $choice ) {
			$sum = 0;
			foreach ( $choice as $index => $item ) {
				$sum += $sets[ $index ][0] * $item['price_cents'];
			}
			$refs = array_column( $choice, 'ref' );
			if ( self::fits( $sum, $window ) ) {
				if ( null === $best || $sum > $best[0] || ( $sum === $best[0] && $refs < $best[1] ) ) {
					$best = array( $sum, $refs );
				}
				continue;
			}
			$distance = self::distance( $sum, $window );
			if ( null === $near || array( $distance, $sum, $refs ) < array( $near[0], $near[1], $near[2] ) ) {
				$near = array( $distance, $sum, $refs );
			}
		}
		if ( null !== $best ) {
			return array_merge( $base, array( 'status' => self::OK, 'picks' => $best[1], 'ask_shipping' => $ask ) );
		}
		// Ninguna suma cabe: ¿cada línea cabría sola? (la de menor precio de cada una, con su cantidad).
		$each = true;
		foreach ( $sets as $set ) {
			$each = $each && min( array_column( $set[1], 'price_cents' ) ) * $set[0] <= $window['high'];
		}
		return array_merge(
			$base,
			array(
				'status'     => self::IMPOSSIBLE,
				'picks'      => $near[2],
				'ask_expand' => true,
				'each_fits'  => $each,
				'side'       => $near[1] > $window['high'] ? 'above' : 'below',
			)
		);
	}

	/**
	 * Revisa el tope y calcula la ventana de precios que admite, ya sin el envío.
	 *
	 * @param array{status:string,why:string,low:int,high:int,strict:bool,shipping:string} $budget Tope de `parse()`.
	 * @param int|null $shipping_cents Costo del envío, si se conoce.
	 * @return array{stop:?string,why:string,window:array{low:int,high:int}}
	 */
	private function gate( array $budget, ?int $shipping_cents ): array {
		$empty = array(
			'low'  => 0,
			'high' => 0,
		);
		if ( self::AMBIGUOUS === $budget['status'] ) {
			return array( 'stop' => self::AMBIGUOUS, 'why' => $budget['why'], 'window' => $empty );
		}
		if ( self::OK !== $budget['status'] || $budget['high'] < 1 ) {
			return array( 'stop' => self::NONE, 'why' => '', 'window' => $empty );
		}
		$ship = 0;
		$only = false;
		if ( 'included' === $budget['shipping'] ) {
			if ( null === $shipping_cents || $shipping_cents < 0 ) {
				// El servidor no conoce el costo del envío: se recomienda sobre el precio del producto y se dice (sin prometer un total).
				$only = true;
			} else {
				$ship = $shipping_cents;
			}
		}
		$high = $budget['high'] - $ship - ( $budget['strict'] ? 1 : 0 );
		$low  = max( 0, $budget['low'] - $ship );
		// Con el envío incluido, si solo el envío ya consume el tope no queda nada que recomendar.
		return array(
			'stop'         => null,
			'why'          => '',
			'window'       => array( 'low' => $low, 'high' => max( 0, $high ) ),
			'product_only' => $only,
		);
	}

	/**
	 * Ofertas comprables: con precio entero positivo y existencias.
	 *
	 * @param list<array{ref:string,price_cents:int,available:bool}> $items Ofertas.
	 * @return list<array{ref:string,price_cents:int,available:bool}>
	 */
	private static function open( array $items ): array {
		$seen = array();
		$out  = array();
		foreach ( $items as $item ) {
			if ( is_int( $item['price_cents'] ?? null ) && $item['price_cents'] > 0 && true === ( $item['available'] ?? null ) && is_string( $item['ref'] ?? null ) && ! isset( $seen[ $item['ref'] ] ) ) {
				$seen[ $item['ref'] ] = true;
				$out[]                = $item;
			}
		}
		return $out;
	}

	/**
	 * Si un precio está dentro de la ventana.
	 *
	 * @param int                         $cents Precio o suma.
	 * @param array{low:int,high:int} $window Ventana.
	 */
	private static function fits( int $cents, array $window ): bool {
		return $window['high'] > 0 && $cents <= $window['high'] && $cents >= $window['low'];
	}

	/**
	 * Distancia de un precio a la ventana.
	 *
	 * @param int                     $cents Precio o suma.
	 * @param array{low:int,high:int} $window Ventana.
	 */
	private static function distance( int $cents, array $window ): int {
		return $cents > $window['high'] ? $cents - $window['high'] : max( 0, $window['low'] - $cents );
	}

	/**
	 * Producto cartesiano de las ofertas de cada línea.
	 *
	 * @param list<array{0:int,1:list<array{ref:string,price_cents:int,available:bool}>}> $sets Líneas.
	 * @return list<list<array{ref:string,price_cents:int,available:bool}>>
	 */
	private static function product( array $sets ): array {
		$rows = array( array() );
		foreach ( $sets as $set ) {
			$next = array();
			foreach ( $rows as $row ) {
				foreach ( $set[1] as $item ) {
					$next[] = array_merge( $row, array( $item ) );
				}
			}
			$rows = $next;
		}
		return $rows;
	}

	/**
	 * Texto sin acentos, con las cifras en letras vueltas dígitos y los espacios colapsados.
	 *
	 * @param string $text Mensaje original.
	 */
	private static function normalize( #[SensitiveParameter] string $text ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) || mb_strlen( $text, 'UTF-8' ) > 600 ) {
			return '';
		}
		$t = RoutineQuestion::fold( $text );
		$t = (string) preg_replace( '/[^\p{L}\p{N}$.,\- ]+/u', ' ', $t );
		$t = trim( (string) preg_replace( '/\s+/u', ' ', $t ) );
		$t = (string) preg_replace( '/\b(?:medio|media)\s+(palo|millon)\b/u', '500 mil', $t );
		$t = (string) preg_replace( '/\b(?:un|1)\s+(?:palo|millon)\s+y\s+medio\b/u', '1500 mil', $t );
		$t = (string) preg_replace_callback(
			'/\b((?:[a-z]+\s+){0,3}[a-z]+)\s+(mil|barras?|palos?|lucas?|millon(?:es)?)\b/u',
			static function ( array $m ): string {
				$words = explode( ' ', $m[1] );
				for ( $take = min( 4, count( $words ) ); $take >= 1; --$take ) {
					$value = self::words_to_int( array_slice( $words, -$take ) );
					if ( null !== $value ) {
						return trim( implode( ' ', array_slice( $words, 0, count( $words ) - $take ) ) . ' ' . $value . ' ' . $m[2] );
					}
				}
				return $m[0];
			},
			$t
		);
		return $t;
	}

	/**
	 * Valor de una cifra escrita en letras («treinta y cinco», «ciento veinte»), o nulo si no lo es.
	 *
	 * @param list<string> $words Palabras.
	 */
	private static function words_to_int( array $words ): ?int {
		$sum   = 0;
		$class = 4;
		$tens  = false;
		$glue  = false;
		foreach ( $words as $word ) {
			if ( 'y' === $word ) {
				if ( ! $tens || $glue ) {
					return null;
				}
				$glue = true;
				continue;
			}
			if ( ! isset( self::WORDS[ $word ] ) ) {
				return null;
			}
			$value = self::WORDS[ $word ];
			$level = $value >= 100 ? 3 : ( $value >= 10 ? 2 : 1 );
			// Las cifras bajan de centenas a decenas y unidades; entre una decena redonda y una unidad va «y».
			if ( $level >= $class || ( $tens && ! $glue ) || ( $glue && 1 !== $level ) ) {
				return null;
			}
			$class = $level;
			$sum  += $value;
			$tens  = 2 === $level && $value >= 20 && 0 === $value % 10;
			$glue  = false;
		}
		return $sum > 0 && ! $glue ? $sum : null;
	}

	/**
	 * Montos de un texto normalizado, con su posición, su unidad y si están cerca de una palabra de tope.
	 *
	 * @param string $norm Texto de `normalize()`.
	 * @return list<array{start:int,end:int,pesos:?int,unit:int,evidence:bool,ends:bool,foreign:bool,cue:bool,after:int,strict:bool,raw:float}>
	 */
	private static function amounts( string $norm ): array {
		$found = preg_match_all(
			'/(?<![\p{L}\d.,])(\$)?\s*(\d{1,3}(?:[.,]\d{3})+|\d+(?:[.,]\d{1,2})?)(?!\d)\s*(mil|k|barras?|lucas?|palos?|millones|millon)?(?![\p{L}\d])(\s*(?:pesos|cop)(?!\s+(?:mexican|argentin|chilen|dominican|uruguay))(?:\s+colombianos)?\b)?/u',
			$norm,
			$all,
			PREG_SET_ORDER | PREG_OFFSET_CAPTURE
		);
		if ( ! $found ) {
			return array();
		}
		$out = array();
		foreach ( $all as $match ) {
			$start  = (int) $match[0][1];
			$whole  = (string) $match[0][0];
			$end    = $start + strlen( $whole );
			$digits = (string) $match[2][0];
			$unit   = isset( $match[3] ) && '' !== $match[3][0] ? self::UNITS[ $match[3][0] ] ?? self::UNITS[ rtrim( $match[3][0], 's' ) ] ?? 0 : 0;
			$dollar = isset( $match[1] ) && '' !== $match[1][0];
			$pesos_word = isset( $match[4] ) && '' !== $match[4][0];
			$raw    = self::number( $digits );
			$tail   = substr( $norm, $end );
			$head   = substr( $norm, max( 0, $start - 40 ), min( 40, $start ) );
			if ( null === $raw || 1 === preg_match( self::NOT_MONEY, $tail ) || 1 === preg_match( '/(?:\b(?:pedido|orden|sku)|#)\s*$/u', $head ) ) {
				continue;
			}
			$pesos = (int) round( $raw * ( $unit > 0 ? $unit : 1 ) );
			$thousands = 1 === preg_match( '/^\d{1,3}(?:[.,]\d{3})+$/', $digits );
			// Es un monto si dice una unidad, un signo o «pesos», o si es una cifra de miles.
			$evidence = $unit > 0 || $dollar || $pesos_word || $pesos >= 1000 || $thousands;
			$ends     = '' === trim( $tail ) || 1 === preg_match( '/^\s*[,.]?\s*(?:por favor|porfa|gracias)?\s*$/u', $tail );
			$context  = substr( $norm, max( 0, $start - 45 ), min( 45, $start ) );
			$prior    = (string) preg_replace( '/^.*\b(?:y|pero|ademas)\b\s+(?=\S)/u', '', $context );
			$out[]    = array(
				'start'    => $start,
				'end'      => $end,
				'pesos'    => $pesos > 0 ? $pesos : null,
				'unit'     => $unit,
				'evidence' => $evidence,
				'ends'     => $ends && 1 === preg_match( '/\b(?:presupuesto|tengo|tenemos|maximo|max|tope|hasta|gastar|gasto|cuento con|dispongo de)\b[^\d]*$/u', $context ),
				'foreign'  => 1 === preg_match( self::FOREIGN, $tail ) || 1 === preg_match( '/(?:\busd|\bus|\beur|\bmxn|[€£])\s*\$?\s*$/u', $head ),
				'cue'      => ( 1 === preg_match( self::CUE, $prior ) && self::cue_ok( $prior, $evidence, $unit > 0 || $dollar || $pesos_word || $thousands ) ) || ( $evidence && 1 === preg_match( self::AFTER, $tail ) ),
				'after'    => 1 === preg_match( self::AFTER, $tail, $trail ) ? strlen( $trail[0] ) : 0,
				'strict'   => 1 === preg_match( self::STRICT, $context ),
				'raw'      => $raw,
			);
		}
		return $out;
	}

	/**
	 * Las palabras flojas («con», «de») solo cuentan como tope con un monto que se ve como tal.
	 *
	 * @param string $prior Palabras antes del monto.
	 * @param bool   $evidence Si el monto lleva unidad, signo o miles.
	 * @param bool   $explicit Si el monto es explícito (no una cifra suelta).
	 */
	private static function cue_ok( string $prior, bool $evidence, bool $explicit ): bool {
		$strong = '/\b(?:hasta|maximo|max|tope|presupuesto|tengo|tenemos|cuento con|dispongo de|puedo gastar|gastar|gasto|alcanza\w*|unos|alrededor de|aproximadamente|aprox|no mas de|como mucho|a lo sumo|a lo mucho|sin pasar\w* de|no pasar de|menos de|menos que|por debajo de|debajo de|menor (?:a|que)|inferior a|bajo|entre)\b/u';
		return 1 === preg_match( $strong, $prior ) || ( $evidence && $explicit );
	}

	/**
	 * Número de una cifra escrita con puntos o comas.
	 *
	 * @param string $digits Cifra tal como se escribió: «80.000» son miles; «1,5» son decimales.
	 */
	private static function number( string $digits ): ?float {
		if ( 1 === preg_match( '/^\d{1,3}(?:[.,]\d{3})+$/', $digits ) ) {
			return (float) str_replace( array( '.', ',' ), '', $digits );
		}
		$value = (float) str_replace( ',', '.', $digits );
		return $value > 0 ? $value : null;
	}

	/**
	 * Si dos montos seguidos son los extremos de un rango.
	 *
	 * @param string               $norm Texto normalizado.
	 * @param array<string,mixed>  $a Primer monto.
	 * @param array<string,mixed>  $b Segundo monto.
	 */
	private static function is_range( string $norm, array $a, array $b ): bool {
		$between = substr( $norm, $a['end'], $b['start'] - $a['end'] );
		$head    = substr( $norm, max( 0, $a['start'] - 20 ), min( 20, $a['start'] ) );
		if ( 1 !== preg_match( '/^\s*(?:y|a|e|-|hasta|y hasta)\s*\$?\s*$/u', $between ) ) {
			return false;
		}
		// «Entre» ya dice que es un rango, aunque falte la unidad (se pregunta). Con «de» o un guion hace falta que alguno se vea como monto.
		return 1 === preg_match( '/\bentre\s*\$?\s*$/u', $head )
			|| ( ( $a['evidence'] || $b['evidence'] ) && ( 1 === preg_match( '/\b(?:de|desde|rango)\s*\$?\s*$/u', $head ) || 1 === preg_match( '/^\s*-\s*$/', $between ) ) );
	}

	/**
	 * Los dos extremos de un rango en pesos. Una cifra suelta toma la unidad de la otra («50 y 70 mil»).
	 *
	 * @param array<string,mixed> $a Primer monto.
	 * @param array<string,mixed> $b Segundo monto.
	 * @return array{0:int,1:int}|null
	 */
	private static function pair( array $a, array $b ): ?array {
		$unit = max( (int) $a['unit'], (int) $b['unit'] );
		$out  = array();
		foreach ( array( $a, $b ) as $one ) {
			$value = (int) round( (float) $one['raw'] * ( $one['unit'] > 0 ? $one['unit'] : ( ( $one['raw'] < 1000 && $unit > 0 ) ? $unit : 1 ) ) );
			if ( $value < 1000 ) {
				return null;
			}
			$out[] = $value;
		}
		return array( $out[0], $out[1] );
	}

	/**
	 * Cómo trata el presupuesto el envío: `included`, `excluded` o `unknown`.
	 *
	 * @param string $norm Texto normalizado.
	 */
	private static function shipping( string $norm ): string {
		if ( 1 === preg_match( '/\bgratis\b/u', $norm ) && 1 === preg_match( '/\benvio\w*\b/u', $norm ) ) {
			return 'unknown';
		}
		if ( 1 === preg_match( '/\b(?:sin|no incluye\w*|no incluyas|no incluid\w+|aparte|mas el|sin contar|sin el)\s+(?:el |los )?(?:envio|domicilio|flete)s?\b|\b(?:envio|domicilio|flete)s?\s+(?:aparte|no incluid\w+|por aparte|mas)\b/u', $norm ) ) {
			return 'excluded';
		}
		if ( 1 === preg_match( '/\b(?:con|incluy\w+|incluid\w+|incluye\w*|contando|ya con|todo)\s+(?:el |los |incluido el )?(?:envio|domicilio|flete)s?\b|\b(?:envio|domicilio|flete)s?\s+(?:incluid\w+|incluye\w*|y todo)\b/u', $norm ) ) {
			return 'included';
		}
		return 'unknown';
	}
}
