<?php
/**
 * Acción de checkout del widget web: un botón que el servidor autoriza y el navegador nunca construye (VENTA06).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Clock;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Dos pasos, como la oferta del carrito:
 *
 *  - `preview()` dice si hay una acción vigente para esta sesión (`none`, `ready` o `revoked`) SIN devolver la
 *    dirección: el secreto no llega al DOM, al almacenamiento ni a ningún registro hasta que la visitante pulsa.
 *  - `go()` la entrega una sola vez por clic (`go`), o `repeated` si el mismo clic llega dos veces.
 *
 * La dirección sale solo de la bandeja de la sesión verificada: la última respuesta del servidor que tenga la forma
 * exacta `Enlace de compra BSC: <base>/<64 hex>`. Lo que escribe la visitante o el modelo no cambia nada: aunque un
 * texto imite esa forma, el secreto (64 hex) tiene que existir y seguir vigente en el registro de canje (`$probe`).
 * La base es la configurada por el servidor (HTTPS, sin credenciales, consulta ni fragmento). Cada petición
 * revalida contra el registro: un enlace vencido, canjeado por otra sesión de tienda o retirado es `revoked`.
 * El texto del modelo nunca se interpreta ni se convierte en enlace en el navegador.
 */
final class CheckoutAction {
	/** Segundos de vida máxima de la acción desde que el enlace se entregó. Nunca supera la vida del enlace (15 min). */
	public const TTL = 900;

	private const SID   = '/^[0-9a-f]{32}$/D';
	private const KEY   = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';
	private const TOKEN = '/^[a-f0-9]{64}$/D';
	private const PIECE = 'Enlace de compra BSC: ';
	public const ORDER_MARKER = '/^Pago BSC ([1-9]\d{0,8}) [a-f0-9]{64}$/D';
	private const LIMIT = 100;
	/** Páginas de `LIMIT` respuestas que se miran hacia atrás: las últimas 1000 respuestas de la sesión. */
	private const PAGES = 10;

	/**
	 * Reúne los puertos.
	 *
	 * @param Closure $replies `fn(string $sid, int $after, int $before, int $limit): list<array{seq:int,text:string,at:int}>`: respuestas SIN enmascarar, de la más reciente a la más antigua, con `seq` mayor que `$after` y menor que `$before` (0 = sin tope).
	 * @param Closure $probe `fn(string $token): bool`: el enlace existe y esta sesión de tienda aún puede usarlo (lectura, sin efectos).
	 * @param Closure $claim `fn(string $subject): bool`: reclama de forma atómica un clic. Falso si ya se usó.
	 * @param Clock   $clock Reloj UTC.
	 * @param string  $base Base HTTPS de canje del servidor, terminada en barra.
	 * @phpstan-param Closure(string,int,int,int):list<array{seq:int,text:string,at:int}> $replies
	 * @phpstan-param Closure(string):bool $probe
	 * @phpstan-param Closure(string):bool $claim
	 * @throws InvalidArgumentException Si la base no es segura.
	 */
	public function __construct(
		private readonly Closure $replies,
		private readonly Closure $probe,
		private readonly Closure $claim,
		private readonly Clock $clock,
		private readonly string $base,
		private readonly ?Closure $repay = null
	) {
		if ( 1 !== preg_match( '~^https://[a-zA-Z0-9.-]{1,253}(?::[0-9]{1,5})?/(?:[a-zA-Z0-9._/-]+/)?$~D', $base ) ) {
			throw new InvalidArgumentException( 'invalid_checkout_url' );
		}
	}

	/**
	 * Indica si hay una acción para la sesión. No devuelve la dirección.
	 *
	 * @param string $sid Sesión de chat ya verificada por quien llama.
	 * @param mixed  $after Cursor de la bandeja (del navegador; solo acota la lectura).
	 * @return array{status:string,expires_in?:int}
	 * @throws OperationRejected Con `invalid_request` o `unavailable`.
	 */
	public function preview( string $sid, mixed $after ): array {
		$found = $this->find( $sid, $after );
		if ( null === $found ) {
			return array( 'status' => 'none' );
		}
		return 'ready' === $found['status'] ? array(
			'status'     => 'ready',
			'expires_in' => $found['expires_in'],
		) : array( 'status' => 'revoked' );
	}

	/**
	 * Entrega la dirección para un clic. La misma clave, una sola vez.
	 *
	 * @param string $sid Sesión de chat ya verificada.
	 * @param mixed  $key Clave (UUID) del clic.
	 * @param mixed  $after Cursor de la bandeja.
	 * @return array{status:string,url?:string}
	 * @throws OperationRejected Con `invalid_request` o `unavailable`.
	 */
	public function go( string $sid, mixed $key, mixed $after ): array {
		if ( ! is_string( $key ) || 1 !== preg_match( self::KEY, $key ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		// Primero se prueba que hay algo vigente: una clave no se gasta contra una acción inexistente o retirada.
		$found = $this->find( $sid, $after );
		if ( null === $found ) {
			return array( 'status' => 'none' );
		}
		if ( 'ready' !== $found['status'] ) {
			return array( 'status' => 'revoked' );
		}
		try {
			$first = ( $this->claim )( 'chkgo:' . substr( hash( 'sha256', $sid . '|' . strtolower( $key ) ), 0, 40 ) );
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return $first ? array(
			'status' => 'go',
			'url'    => $found['url'],
		) : array( 'status' => 'repeated' );
	}

	/**
	 * Busca la última entrega de enlace de la sesión y la revalida.
	 *
	 * @param string $sid Sesión.
	 * @param mixed  $after Cursor.
	 * @return array{status:string,expires_in:int,url:string}|null Null si la sesión nunca recibió un enlace.
	 * @throws OperationRejected Con `invalid_request` o `unavailable`.
	 */
	private function find( string $sid, mixed $after ): array|null {
		$bad_cursor = null !== $after && ( ! is_int( $after ) || $after < 0 || $after > 1000000000 );
		if ( 1 !== preg_match( self::SID, $sid ) || $bad_cursor ) {
			throw new OperationRejected( 'invalid_request' );
		}
		// De la más reciente hacia atrás: la primera entrega válida es la última. Acotado a PAGES páginas (las últimas 1000 respuestas);
		// un enlace más antiguo se trata como inexistente, nunca se entrega uno anterior por error.
		$token  = null;
		$order  = null;
		$at     = 0;
		$before = 0;
		for ( $page = 0; $page < self::PAGES && null === $token; ++$page ) {
			try {
				$rows = ( $this->replies )( $sid, (int) $after, $before, self::LIMIT );
			} catch ( Throwable $error ) {
				throw new OperationRejected( 'unavailable' );
			}
			foreach ( $rows as $row ) {
				$text = $row['text'] ?? null;
				if ( is_string( $text ) && preg_match( self::ORDER_MARKER, $text, $fields ) ) {
					$order = (int) $fields[1];
					$token = $text;
					$at    = (int) $row['at'];
					break;
				}
				if ( is_string( $text ) && str_starts_with( $text, self::PIECE . $this->base ) && 1 === preg_match( self::TOKEN, substr( $text, strlen( self::PIECE . $this->base ) ) ) ) {
					$token = substr( $text, strlen( self::PIECE . $this->base ) );
					$at    = (int) $row['at'];
					break;
				}
			}
			if ( count( $rows ) < self::LIMIT ) {
				break;
			}
			$last   = end( $rows );
			$before = (int) $last['seq'];
		}
		if ( null === $token ) {
			return null;
		}
		$left = $at + self::TTL - (int) $this->clock->now()->format( 'U' );
		if ( $left <= 0 ) {
			return array(
				'status'     => 'revoked',
				'expires_in' => 0,
				'url'        => '',
			);
		}
		try {
			if ( null !== $order ) {
				$url = null === $this->repay ? null : ( $this->repay )( $sid, $order, $token );
				$origin = explode( '/', $this->base )[2];
				$live = is_string( $url ) && 1 === preg_match( '~^https://' . preg_quote( $origin, '~' ) . '/(?:[a-zA-Z0-9_-]+/)*order-pay/' . $order . '/?\?pay_for_order=true&key=wc_order_[a-zA-Z0-9_-]+$~D', $url );
			} else {
				$live = true === ( $this->probe )( $token );
				$url  = $this->base . $token;
			}
		} catch ( Throwable $error ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'status'     => $live ? 'ready' : 'revoked',
			'expires_in' => $left,
			'url'        => $live ? $url : '',
		);
	}
}
