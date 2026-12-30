<?php
/**
 * Herramienta de lectura: Bubble Points de la clienta verificada.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Application\Loyalty\PointsValue;
use BSC\Chat\Application\Sales\FreeShippingGap;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Saldo, valor en pesos, próximos vencimientos y canje disponible. No escribe nada.
 *
 * La clienta se resuelve aquí, nunca desde lo que escribe la clienta o el modelo: la herramienta no acepta argumentos y
 * la identidad llega de `LinkThreads::recognise()` (identidad verificada o sesión web con nonce). Un vínculo por código
 * no identifica, así que da la misma respuesta que una visitante: se explica el programa y se ofrece iniciar sesión.
 * Esa respuesta no depende de ningún dato de puntos y no consulta nada antes de verificar, de modo que con y sin puntos
 * es idéntica.
 *
 * Los montos salen de las lecturas inyectadas (F03: sin Infrastructure ni WordPress) y se escriben con aritmética entera
 * en las plantillas de `points.md`; el modelo nunca los redacta. El canje no se hace aquí: la herramienta solo informa
 * el tramo y el enlace de la cuenta, y los puntos se descuentan cuando la clienta canjea y aplica el cupón al pagar.
 * Si falla una lectura, un dato no es confiable o falta la plantilla, devuelve vacío y el turno pasa a una asesora.
 */
final readonly class PointsTool {
	public const NAME = 'points';

	/** Vencimientos que viajan al redactor. */
	private const MAX_EXPIRIES = 3;

	/** Largo máximo del enlace de canje. */
	private const MAX_URL = 300;

	/** Un vencimiento más lejano que esto (62 días) es un dato corrupto: los cupones del tema duran 60 días. */
	private const HORIZON_SECONDS = 5356800;

	/** Zona de las fechas que ve la clienta. */
	private const TIMEZONE = 'America/Bogota';

	/** Todos los marcadores de `points.md`: cada sección usa algunos y el resto se pasa vacío. */
	private const MARKERS = array( 'points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing' );

	/**
	 * Recibe las lecturas del sistema de puntos como funciones.
	 *
	 * @param Closure       $customer Clienta verificada del hilo: `fn(): ?int` (`LinkThreads::recognise`). Cualquier otra cosa equivale a no verificada.
	 * @param Closure       $balance `fn( int $customer ): int` con el saldo en puntos (`bsc_bp_get_balance`).
	 * @param Closure       $expiries `fn( int $customer ): list<array{owner:int,amount:int|float|string,expires_at:int|DateTimeInterface}>` con los cupones de canje: dueña, valor en pesos y vencimiento. El adaptador filtra por `_bsc_bp_user_id` = clienta, cupón publicado, `usage_count` 0 y fecha futura; aquí se vuelve a descartar el que no sea de la clienta.
	 * @param Closure       $tiers `fn(): list<array{points:int,price:int}>` con los tramos de canje (`config/coupons.php`).
	 * @param Closure       $redeem_url `fn( int $customer ): string` con el enlace de la cuenta donde se canjea.
	 * @param PointsValue   $value Regla de conversión de puntos a centavos.
	 * @param Clock         $clock Reloj, para dejar fuera lo ya vencido.
	 * @param ReplyComposer $copy Plantillas aprobadas.
	 * @phpstan-param Closure():mixed $customer
	 * @phpstan-param Closure(int):mixed $balance
	 * @phpstan-param Closure(int):mixed $expiries
	 * @phpstan-param Closure():mixed $tiers
	 * @phpstan-param Closure(int):mixed $redeem_url
	 */
	public function __construct(
		private Closure $customer,
		private Closure $balance,
		private Closure $expiries,
		private Closure $tiers,
		private Closure $redeem_url,
		private PointsValue $value,
		private Clock $clock,
		private ReplyComposer $copy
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
			$customer = ( $this->customer )();
		} catch ( Throwable ) {
			$customer = null;
		}
		try {
			return is_int( $customer ) && $customer >= 1 ? $this->account( $customer ) : $this->login();
		} catch ( Throwable ) {
			// Sin dato confiable o sin plantilla no se inventa nada: la asesora toma el turno.
			return self::nothing();
		}
	}

	/**
	 * Respuesta sin identidad: explica el programa y ofrece iniciar sesión. No lee ningún dato de puntos.
	 *
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws RuntimeException Si falta la plantilla.
	 */
	private function login(): array {
		return self::found( array( self::item( 'l1', null, $this->section( 'login', array() ), null ) ) );
	}

	/**
	 * Respuesta de la clienta verificada.
	 *
	 * @param int $customer Clienta verificada.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 * @throws RuntimeException Si el saldo no es confiable o falta la plantilla.
	 */
	private function account( int $customer ): array {
		$balance = ( $this->balance )( $customer );
		if ( ! is_int( $balance ) ) {
			throw new RuntimeException( 'balance_invalid' );
		}
		// Una deuda por reembolso deja el saldo en negativo: se muestra como cero, sin revelarla.
		$balance = max( 0, $balance );
		$url     = null;
		$cents   = null;
		if ( 0 === $balance ) {
			$text = $this->section( 'zero', array() );
		} else {
			// Sin una regla de conversión confiable no se responde, aunque la equivalencia lineal no se muestre.
			if ( null === $this->value->cents( $balance ) ) {
				throw new RuntimeException( 'value_invalid' );
			}
			$tiers = PointsValue::tiers( $this->soft( $this->tiers, array() ) );
			$tier  = PointsValue::best_tier( $balance, $tiers );
			$base  = array( 'points' => PointsValue::format_points( $balance ) );
			if ( null !== $tier ) {
				$rest  = $balance - $tier['points'];
				$cents = $tier['cents'];
				$url   = self::safe_url( $this->soft( fn(): mixed => ( $this->redeem_url )( $customer ), null ) );
				$text  = $this->section(
					$rest > 0 ? 'redeem' : 'exact',
					$base + array(
						'redeem_points' => PointsValue::format_points( $tier['points'] ),
						'redeem_value'  => FreeShippingGap::format( $tier['cents'] ),
						'rest'          => PointsValue::format_points( $rest ),
					)
				);
			} elseif ( array() !== $tiers ) {
				$text = $this->section(
					'short',
					$base + array(
						'missing'      => PointsValue::format_points( $tiers[0]['points'] - $balance ),
						'redeem_value' => FreeShippingGap::format( $tiers[0]['cents'] ),
					)
				);
			} else {
				$text = $this->section( 'plain', $base );
			}
		}
		$items  = array( self::item( 'b1', $cents, $text, $url ) );
		$number = 0;
		foreach ( $this->upcoming( $this->soft( fn(): mixed => ( $this->expiries )( $customer ), array() ), $customer ) as $expiry ) {
			++$number;
			$items[] = self::item(
				'e' . $number,
				$expiry['cents'],
				$this->section(
					'expiry',
					array(
						'value' => FreeShippingGap::format( $expiry['cents'] ),
						'date'  => ( new DateTimeImmutable( '@' . $expiry['at'] ) )->setTimezone( new DateTimeZone( self::TIMEZONE ) )->format( 'd/m/Y' ),
					)
				),
				null
			);
		}
		return self::found( $items );
	}

	/**
	 * Cupones vigentes con valor válido, del más próximo al más lejano, con tope.
	 *
	 * @param mixed $raw Lista leída del sistema de puntos.
	 * @param int   $customer Clienta verificada: los cupones de otra persona se descartan.
	 * @return list<array{cents:int,at:int}>
	 */
	private function upcoming( mixed $raw, int $customer ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$now   = $this->clock->now()->getTimestamp();
		$found = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) || ( $entry['owner'] ?? null ) !== $customer ) {
				continue;
			}
			$when  = $entry['expires_at'] ?? null;
			$at    = $when instanceof DateTimeInterface ? $when->getTimestamp() : $when;
			$cents = FreeShippingGap::to_cents( $entry['amount'] ?? null );
			if ( ! is_int( $at ) || null === $cents || $cents < 1 || $at <= $now || $at - $now > self::HORIZON_SECONDS ) {
				continue;
			}
			$found[] = array(
				'cents' => $cents,
				'at'    => $at,
			);
		}
		usort( $found, static fn( array $first, array $second ): int => $first['at'] <=> $second['at'] );
		return array_slice( $found, 0, self::MAX_EXPIRIES );
	}

	/**
	 * Ejecuta una lectura secundaria: si falla, vale el valor de respaldo y el saldo sigue.
	 *
	 * @param Closure $read Lectura.
	 * @param mixed   $fallback Valor si falla.
	 */
	private function soft( Closure $read, mixed $fallback ): mixed {
		try {
			return $read();
		} catch ( Throwable ) {
			return $fallback;
		}
	}

	/**
	 * Texto de una sección de `points.md`, ya con los montos puestos por la plantilla.
	 *
	 * @param string               $name Sección.
	 * @param array<string,string> $values Valores de los marcadores que usa la sección.
	 * @throws RuntimeException Si la sección no existe o está vacía.
	 */
	private function section( string $name, array $values ): string {
		$text = $this->copy->render( 'points', array_merge( array_fill_keys( self::MARKERS, '' ), $values ) );
		if ( 1 !== preg_match( '/^@@ ' . preg_quote( $name, '/' ) . '\R(.*?)(?=^@@ |\z)/ms', $text, $match ) || '' === trim( $match[1] ) ) {
			throw new RuntimeException( 'section_missing' );
		}
		return trim( $match[1] );
	}

	/**
	 * Enlace de canje, solo si es https, corto y sin caracteres de control ni marcado.
	 *
	 * @param mixed $url Enlace leído.
	 */
	private static function safe_url( mixed $url ): ?string {
		return is_string( $url ) && strlen( $url ) <= self::MAX_URL && 1 === preg_match( '#^https://[^\s<>"\'`{}\\\\\x00-\x1F\x7F]+$#D', $url ) ? $url : null;
	}

	/**
	 * Ítem con la forma común de las herramientas de lectura.
	 *
	 * @param string      $ref Referencia dentro de la herramienta.
	 * @param int|null    $cents Importe en centavos, si el ítem lo tiene.
	 * @param string      $text Texto de la plantilla.
	 * @param string|null $url Enlace público, si lo hay.
	 * @return array<string,mixed>
	 */
	private static function item( string $ref, ?int $cents, string $text, ?string $url ): array {
		return array(
			'ref'         => $ref,
			'kind'        => 'points',
			'label'       => 'Bubble Points',
			'price_cents' => $cents,
			'available'   => null,
			'text'        => $text,
			'source'      => null,
			'url'         => $url,
			'entry_id'    => null,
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
