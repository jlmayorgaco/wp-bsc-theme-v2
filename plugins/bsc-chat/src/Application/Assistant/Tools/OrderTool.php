<?php
/**
 * Herramienta de lectura: estado de los pedidos de la clienta verificada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Application\Sales\OnTracking;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\TrackingLedger;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Estado de los últimos pedidos de la clienta, con cobro, preparación, despacho y entrega por separado. No escribe nada.
 *
 * La clienta se resuelve aquí, nunca desde lo que escribe ella o el modelo: la herramienta no acepta argumentos y la identidad llega
 * de `LinkThreads::recognise()` (cuenta verificada o sesión web con nonce). Un vínculo por código no identifica (CX04), así que da la
 * misma respuesta que una visitante: pide verificar la cuenta y ofrece el acceso de SALE06. Esa respuesta no depende de ningún dato
 * de pedidos y no consulta nada antes de verificar, de modo que con y sin pedidos es idéntica: ni siquiera dice si existe uno.
 *
 * Cada pedido se vuelve a comprobar contra la clienta (`customer_id` del pedido): si la lectura trae uno ajeno, se descarta. Los
 * cuatro estados salen de `OnTracking::stages()` y solo se escriben con las secciones de `order-status.md`: el código nunca redacta
 * una frase, un importe ni una fecha. Una guía solo se muestra si pasa la lista cerrada de transportadoras de `OnTracking`. Si falla
 * una lectura, un dato no es confiable o falta una plantilla, devuelve vacío y el turno pasa a una asesora.
 *
 * Modo exacto (VENTA07, `$reference`): además de la identidad verificada, el estado de un pedido solo sale si la clienta nombra su
 * número y coincide, sin más ni menos, con un pedido de su propia cuenta. El número lo extrae el servidor del mensaje original
 * de la clienta (el contexto del modelo lo trae enmascarado y la herramienta sigue sin argumentos): sirve para elegir entre los
 * pedidos de la clienta verificada, nunca para identificarla ni para que el modelo lo decida. Sin número, con un número que no es
 * suyo, ajeno, de invitada o inexistente, la respuesta es la misma sección `not_found`, sin ningún dato de otro pedido (ni
 * siquiera el último de la misma cuenta). Sin identidad verificada la respuesta es la de siempre y no depende del número escrito
 * ni lee pedidos. Apagado, conserva el comportamiento anterior (lista de los últimos pedidos, sin argumentos).
 *
 * Apagada por defecto: sin la bandera del módulo no lee identidad, pedidos ni plantillas.
 */
final readonly class OrderTool {
	public const NAME = 'order';

	/** Pedidos que viajan al redactor, el más reciente primero. */
	private const MAX_ORDERS = 3;

	/** Pedidos que se miran como máximo para completar esa cifra (los ajenos o ocultos no cuentan). */
	private const MAX_READS = 10;

	/** Largo máximo del enlace de verificación. */
	private const MAX_URL = 300;

	/** Estados que la clienta no ve nunca. */
	private const HIDDEN = array( 'trash', 'draft', 'auto-draft', 'checkout-draft' );

	/** Todos los marcadores de `order-status.md`: cada sección usa algunos y el resto se pasa vacío. */
	private const MARKERS = array( 'order', 'tracking', 'url' );

	/**
	 * Recibe las lecturas como funciones y el libro del pedido como puerto.
	 *
	 * @param Closure        $enabled Interruptor del módulo, se lee en cada llamada: `fn(): bool`. Apagado por defecto.
	 * @param Closure        $customer Clienta verificada del hilo: `fn(): ?int` (`LinkThreads::recognise`). Cualquier otra cosa equivale a no verificada.
	 * @param Closure        $orders `fn( int $customer ): list<int>` con los pedidos de WooCommerce de esa clienta, el más reciente primero (`wc_get_orders` con `customer_id`).
	 * @param TrackingLedger $ledger Lectura del pedido por el CRUD de WooCommerce (`Infrastructure\Store\Tracking`).
	 * @param Closure        $access `fn(): ?string` con el enlace HTTPS de verificación de SALE06.
	 * @param ReplyComposer  $copy Plantillas aprobadas.
	 * @param Closure|null   $reference Modo exacto: `fn(): string` con el número que la clienta nombra en su mensaje, o vacío. Se lee en cada
	 *                               llamada y solo después de verificar la identidad. Nulo conserva el comportamiento anterior.
	 * @phpstan-param Closure():bool $enabled
	 * @phpstan-param Closure():mixed $customer
	 * @phpstan-param Closure(int):mixed $orders
	 * @phpstan-param Closure():mixed $access
	 */
	public function __construct(
		private Closure $enabled,
		private Closure $customer,
		private Closure $orders,
		private TrackingLedger $ledger,
		private Closure $access,
		private ReplyComposer $copy,
		private ?Closure $reference = null
	) {}

	/**
	 * Responde según la identidad verificada. No admite argumentos.
	 *
	 * @param array<string,string> $args Siempre vacío: la identidad nunca viene de lo que se escribe.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws InvalidArgumentException `tool_args` si llega cualquier argumento.
	 */
	public function run( array $args ): array {
		if ( array() !== $args ) {
			throw new InvalidArgumentException( 'tool_args' );
		}
		try {
			if ( true !== ( $this->enabled )() ) {
				return self::nothing();
			}
			$customer = $this->resolve_customer();
			if ( null === $customer ) {
				return $this->login();
			}
			return null === $this->reference ? $this->account( $customer ) : $this->exact_order( $customer, $this->typed() );
		} catch ( Throwable ) {
			// Sin dato confiable o sin plantilla no se inventa nada: la asesora toma el turno.
			return self::nothing();
		}
	}

	/** Número escrito por la clienta según el servidor. Un error o un valor que no es texto equivale a «sin número». */
	private function typed(): string {
		try {
			$typed = ( $this->reference )();
		} catch ( Throwable ) {
			return '';
		}
		return is_string( $typed ) ? $typed : '';
	}

	/**
	 * Número de pedido escrito por la clienta, normalizado, o vacío si no tiene forma de número. Un número solo de dígitos pierde los
	 * ceros a la izquierda; uno con letras se compara sin distinguir mayúsculas.
	 *
	 * @param string $value Valor escrito.
	 */
	private static function normalise( #[\SensitiveParameter] string $value ): string {
		$value = ltrim( trim( $value ), '#' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{1,20}$/D', $value ) ) {
			return '';
		}
		return ctype_digit( $value ) ? ltrim( $value, '0' ) : strtoupper( $value );
	}

	/**
	 * Respuesta del modo exacto: el pedido que lleva ese número en la cuenta verificada, o `not_found`.
	 *
	 * Los candidatos son los pedidos de la clienta y, si el número es numérico, el pedido con ese identificador (en WooCommerce el
	 * número suele coincidir con él y así se alcanza un pedido antiguo). Ningún candidato cuenta por sí solo: debe ser de la
	 * clienta, no estar oculto y llevar exactamente el número pedido. Ajeno, inexistente y sin número dan la misma respuesta.
	 *
	 * @param int    $customer Clienta verificada.
	 * @param string $typed Número escrito por la clienta.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws RuntimeException Si falta la plantilla o falla la lista de pedidos.
	 */
	private function exact_order( int $customer, #[\SensitiveParameter] string $typed ): array {
		$ref = self::normalise( $typed );
		if ( '' !== $ref ) {
			$ids = ( $this->orders )( $customer );
			if ( ! is_array( $ids ) ) {
				throw new RuntimeException( 'orders_invalid' );
			}
			$candidates = ctype_digit( $ref ) && strlen( $ref ) <= 9 ? array( (int) $ref ) : array();
			foreach ( array_slice( $ids, 0, self::MAX_READS ) as $id ) {
				$candidates[] = $id;
			}
			$seen = array();
			foreach ( $candidates as $id ) {
				if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$order       = $this->ledger->order( $id );
				if ( null === $order || $order['customer_id'] !== $customer || in_array( $order['status'], self::HIDDEN, true ) ) {
					continue;
				}
				if ( $ref === self::normalise( (string) $order['number'] ) ) {
					return self::found( array( self::item( 'o1', $this->describe( $id, $order ), null, self::fact( $id, $order ) ) ) );
				}
			}
		}
		return self::found( array( self::item( 'n1', self::pick( $this->sections( array() ), 'not_found' ), null ) ) );
	}

	/**
	 * Clienta verificada o nulo. Cualquier valor que no sea un entero mayor que cero, o un error, es «no verificada».
	 */
	private function resolve_customer(): ?int {
		try {
			$customer = ( $this->customer )();
		} catch ( Throwable ) {
			return null;
		}
		return is_int( $customer ) && $customer >= 1 ? $customer : null;
	}

	/**
	 * Respuesta sin identidad: pide verificar y ofrece el acceso. No lee ningún dato de pedidos.
	 *
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws RuntimeException Si falta la plantilla.
	 */
	private function login(): array {
		$texts = $this->sections( array() );
		return self::found( array( self::item( 'l1', self::pick( $texts, 'login' ), $this->safe_access() ) ) );
	}

	/**
	 * Respuesta de la clienta verificada.
	 *
	 * @param int $customer Clienta verificada.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws RuntimeException Si falta la plantilla o falla la lista de pedidos.
	 */
	private function account( int $customer ): array {
		$ids = ( $this->orders )( $customer );
		if ( ! is_array( $ids ) ) {
			throw new RuntimeException( 'orders_invalid' );
		}
		$items = array();
		$seen  = array();
		$reads = 0;
		foreach ( $ids as $id ) {
			if ( count( $items ) >= self::MAX_ORDERS || $reads >= self::MAX_READS ) {
				break;
			}
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			++$reads;
			$order = $this->ledger->order( $id );
			// Segunda barrera: el pedido debe ser de la clienta, sea cual sea lo que haya devuelto la lectura.
			if ( null === $order || $order['customer_id'] !== $customer || in_array( $order['status'], self::HIDDEN, true ) ) {
				continue;
			}
			$items[] = self::item( 'o' . ( count( $items ) + 1 ), $this->describe( $id, $order ), null, self::fact( $id, $order ) );
		}
		if ( array() === $items ) {
			return self::found( array( self::item( 'n1', self::pick( $this->sections( array() ), 'none' ), null ) ) );
		}
		return self::found( $items );
	}

	/**
	 * Texto de un pedido: encabezado y una línea por cada estado que aplica.
	 *
	 * @param int                 $id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @throws RuntimeException Si falta una sección.
	 */
	private function describe( int $id, array $order ): string {
		$number = (string) $order['number'];
		$mark   = '#' . ( 1 === preg_match( '/^[A-Za-z0-9-]{1,20}$/D', $number ) ? $number : (string) $id );
		$guide  = $this->guide( $order );
		$texts  = $this->sections(
			array(
				'order'    => $mark,
				'tracking' => null === $guide ? '' : $guide['name'] . ', guía ' . $guide['code'] . "\n" . $guide['url'],
			)
		);
		$lines  = array( self::pick( $texts, 'head' ) );
		$status = (string) $order['status'];
		if ( 'cancelled' === $status ) {
			$lines[] = self::pick( $texts, 'cancelled' );
			return implode( "\n", $lines );
		}
		if ( 'refunded' === $status ) {
			$lines[] = self::pick( $texts, 'closed' );
			return implode( "\n", $lines );
		}
		$stages  = OnTracking::stages( $order );
		$lines[] = self::pick( $texts, 'paid' === $stages['charge'] ? 'charge_paid' : 'charge_unpaid' );
		$lines[] = self::pick(
			$texts,
			match ( $stages['preparation'] ) {
				'in_progress' => 'prep_in_progress',
				'done'        => 'prep_done',
				default       => 'prep_pending',
			}
		);
		if ( 'pickup' === $order['kind'] ) {
			$lines[] = self::pick( $texts, 'pickup' );
		} elseif ( 'ship' === $order['kind'] ) {
			$lines[] = self::pick( $texts, 'dispatched' === $stages['dispatch'] && null !== $guide ? 'dispatch_sent' : 'dispatch_none' );
			$lines[] = self::pick( $texts, 'confirmed' === $stages['delivery'] ? 'delivery_confirmed' : 'delivery_unconfirmed' );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Guía válida del pedido (código con forma de guía y transportadora de la lista cerrada), o nulo.
	 *
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{name:string,code:string,url:string}|null
	 */
	private function guide( array $order ): ?array {
		$code    = OnTracking::code( (string) $order['code'] );
		$carrier = OnTracking::carrier( (string) $order['link'] );
		if ( 'ship' !== $order['kind'] || '' === $code || null === $carrier ) {
			return null;
		}
		return array(
			'name' => $carrier['name'],
			'code' => $code,
			'url'  => $carrier['url'],
		);
	}

	/**
	 * Secciones de `order-status.md` ya con los marcadores puestos por la plantilla.
	 *
	 * @param array<string,string> $values Valores de los marcadores que usa el pedido.
	 * @return array<string,string> Texto por nombre de sección.
	 * @throws RuntimeException Si la plantilla no produce secciones.
	 */
	private function sections( array $values ): array {
		$text  = $this->copy->render( 'order-status', array_merge( array_fill_keys( self::MARKERS, '' ), $values ) );
		$parts = preg_split( '/^@@[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		if ( array() === $out ) {
			throw new RuntimeException( 'section_missing' );
		}
		return $out;
	}

	/**
	 * Texto de una sección.
	 *
	 * @param array<string,string> $texts Secciones.
	 * @param string               $name Nombre.
	 * @throws RuntimeException Si no existe o está vacía.
	 */
	private static function pick( array $texts, string $name ): string {
		if ( ! isset( $texts[ $name ] ) || '' === $texts[ $name ] ) {
			throw new RuntimeException( 'section_missing' );
		}
		return $texts[ $name ];
	}

	/**
	 * Enlace de verificación, solo si es HTTPS, corto y sin caracteres de control ni marcado.
	 */
	private function safe_access(): ?string {
		try {
			$url = ( $this->access )();
		} catch ( Throwable ) {
			return null;
		}
		return is_string( $url ) && strlen( $url ) <= self::MAX_URL && 1 === preg_match( '#^https://[^\s<>"\'`{}\\\\\x00-\x1F\x7F]+$#D', $url ) ? $url : null;
	}

	/**
	 * Ítem con la forma común de las herramientas de lectura.
	 *
	 * @param string      $ref Referencia dentro de la herramienta.
	 * @param string      $text Texto de la plantilla.
	 * @param string|null $url Enlace público, si lo hay.
	 * @param array{number:string,state:list<string>}|null $fact Número y estado del pedido que dice el servidor; nulo si el ítem no es de un pedido.
	 * @return array<string,mixed>
	 */
	private static function item( string $ref, string $text, ?string $url, ?array $fact = null ): array {
		return array(
			'ref'         => $ref,
			'kind'        => 'order',
			'label'       => 'Pedido',
			'price_cents' => null,
			'available'   => null,
			'text'        => $text,
			'source'      => null,
			'url'         => $url,
			'entry_id'    => null,
			// Hechos estructurados del servidor: `GroundingGuard` compara con ellos lo que el modelo afirme de un pedido o un pago.
			'order_number' => null === $fact ? null : $fact['number'],
			'order_state' => null === $fact ? null : $fact['state'],
		);
	}

	/**
	 * Número y estado de un pedido, leídos del libro del servidor y no del texto de la plantilla. Un pedido vigente existe, está
	 * creado, registrado y recibido; solo si el cobro figura pagado está además pagado, aprobado y confirmado; cancelado y
	 * reembolsado son sus propios estados.
	 *
	 * @param int                 $id Pedido.
	 * @param array<string,mixed> $order Lectura del pedido.
	 * @return array{number:string,state:list<string>}
	 */
	private static function fact( int $id, array $order ): array {
		$number = self::normalise( (string) $order['number'] );
		$status = (string) $order['status'];
		if ( 'cancelled' === $status ) {
			$state = array( 'cancelled' );
		} elseif ( 'refunded' === $status ) {
			$state = array( 'refunded' );
		} else {
			$state = array( 'created', 'registered', 'received' );
			if ( 'paid' === OnTracking::stages( $order )['charge'] ) {
				$state = array_merge( $state, array( 'paid', 'approved', 'confirmed' ) );
			}
		}
		return array(
			'number' => '' === $number ? (string) $id : $number,
			'state'  => $state,
		);
	}

	/**
	 * Resultado con contenido.
	 *
	 * @param list<array<string,mixed>> $items Ítems.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 */
	private static function found( array $items ): array {
		return array(
			'tool'       => self::NAME,
			'empty'      => false,
			'confidence' => 1.0,
			'items'      => $items,
		);
	}

	/**
	 * Resultado sin contenido: el redactor se abstiene.
	 *
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 */
	private static function nothing(): array {
		return array(
			'tool'       => self::NAME,
			'empty'      => true,
			'confidence' => 0.0,
			'items'      => array(),
		);
	}
}
