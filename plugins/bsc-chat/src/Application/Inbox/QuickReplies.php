<?php
/**
 * Respuestas rápidas por equipo y adjuntos de producto o cupón para el compositor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\Catalog;
use BSC\Chat\Ports\Clock;
use Closure;

/**
 * Respuestas que se invocan con «/» y adjuntos que avisan antes de enviar.
 *
 * Leer y usar las respuestas exige poder responder; crearlas, editarlas y borrarlas exige
 * `bsc_chat_configure`. Un adjunto agotado o un cupón vencido no se bloquea aquí: se devuelve con
 * `warning` para que el compositor pida confirmación antes de enviar.
 */
final readonly class QuickReplies {
	/** Largo máximo del texto de una respuesta. */
	public const MAX_BODY = 1000;

	/** Respuestas por equipo. */
	public const MAX_PER_TEAM = 200;

	/** Sugerencias que devuelve match(). */
	public const MATCHES = 8;

	/**
	 * Recibe el reloj, el catálogo y los cierres del almacén.
	 *
	 * @param Clock   $clock Reloj UTC.
	 * @param Closure $all Respuestas del equipo.
	 * @param Closure $put Guarda una respuesta nueva o reemplaza la de su `id`.
	 * @param Closure $remove Borra una respuesta; devuelve si existía.
	 * @param Closure $new_id Genera un UUID.
	 * @param Catalog $catalog Catálogo de la tienda.
	 * @param Closure $coupon Estado de un cupón por código, o null si no existe.
	 * @phpstan-param Closure(int):list<array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}> $all Equipo.
	 * @phpstan-param Closure(int,array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}):void $put Equipo y fila.
	 * @phpstan-param Closure(int,string):bool $remove Equipo e id.
	 * @phpstan-param Closure():string $new_id
	 * @phpstan-param Closure(string):?array{valid:bool,reason:?string} $coupon Código.
	 */
	public function __construct(
		private Clock $clock,
		private Closure $all,
		private Closure $put,
		private Closure $remove,
		private Closure $new_id,
		private Catalog $catalog,
		private Closure $coupon
	) {}

	/**
	 * Sugiere respuestas mientras se escribe «/prefijo».
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $typed Texto del compositor. Sin «/» inicial no hay sugerencias.
	 * @return list<array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}>
	 * @throws OperationRejected Si la persona no puede responder.
	 */
	public function match( Actor $actor, string $typed ): array {
		$this->demand( $actor, 'bsc_chat_reply' );
		if ( ! str_starts_with( $typed, '/' ) ) {
			return array();
		}
		$prefix = strtolower( substr( $typed, 1 ) );
		$found  = array_values( array_filter( $this->sorted( $actor->team_id ), static fn( array $row ): bool => str_starts_with( $row['shortcut'], $prefix ) ) );
		return array_slice( $found, 0, self::MATCHES );
	}

	/**
	 * Crea una respuesta o edita una existente con control de versión.
	 *
	 * @param Actor       $actor Persona autenticada, con permiso de configurar.
	 * @param string      $shortcut Atajo, con o sin «/».
	 * @param string      $body Texto que se inserta.
	 * @param string|null $id Respuesta que se edita; null para crear.
	 * @param int|null    $version Versión que la persona vio al editar.
	 * @return array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}
	 * @throws OperationRejected Si falta permiso, los datos no son válidos, el atajo se repite o la versión cambió.
	 */
	public function save( Actor $actor, string $shortcut, #[\SensitiveParameter] string $body, ?string $id, ?int $version ): array {
		$this->demand( $actor, 'bsc_chat_configure' );
		$key  = strtolower( ltrim( trim( $shortcut ), '/' ) );
		$text = trim( $body );
		if ( 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{1,31}$/D', $key ) || '' === $text || mb_strlen( $text ) > self::MAX_BODY || ( null !== $id && ! CommandInput::uuid( $id ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$rows     = ( $this->all )( $actor->team_id );
		$existing = null;
		foreach ( $rows as $row ) {
			if ( null !== $id && $row['id'] === $id ) {
				$existing = $row;
			} elseif ( $row['shortcut'] === $key ) {
				throw new OperationRejected( 'duplicate_shortcut' );
			}
		}
		if ( null !== $id && null === $existing ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( null === $existing && count( $rows ) >= self::MAX_PER_TEAM ) {
			throw new OperationRejected( 'limit_reached' );
		}
		if ( null !== $existing && $existing['version'] !== $version ) {
			throw new OperationRejected( 'version_conflict' );
		}
		$row = array(
			'id'         => $existing['id'] ?? ( $this->new_id )(),
			'shortcut'   => $key,
			'body'       => $text,
			'version'    => ( $existing['version'] ?? 0 ) + 1,
			'updated_by' => $actor->id,
			'updated_at' => $this->clock->now()->getTimestamp(),
		);
		( $this->put )( $actor->team_id, $row );
		return $row;
	}

	/**
	 * Borra una respuesta del equipo.
	 *
	 * @param Actor  $actor Persona autenticada, con permiso de configurar.
	 * @param string $id Respuesta.
	 * @return bool Verdadero si existía.
	 * @throws OperationRejected Si falta permiso o el id no es válido.
	 */
	public function remove( Actor $actor, string $id ): bool {
		$this->demand( $actor, 'bsc_chat_configure' );
		if ( ! CommandInput::uuid( $id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return ( $this->remove )( $actor->team_id, $id );
	}

	/**
	 * Prepara el adjunto de un producto. Si está agotado, devuelve el aviso `out_of_stock`.
	 *
	 * @param Actor    $actor Persona autenticada.
	 * @param int      $product Producto.
	 * @param int|null $variation Variación exacta, si el producto la exige.
	 * @return array{kind:string,product_id:int,variation_id:?int,label:string,url:string,price_cents:int,currency:string,available:bool,warning:?string}
	 * @throws OperationRejected Si falta permiso, los datos no son válidos o el producto no existe.
	 */
	public function attach_product( Actor $actor, int $product, ?int $variation ): array {
		$this->demand( $actor, 'bsc_chat_reply' );
		if ( $product < 1 || ( null !== $variation && $variation < 1 ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$offer = $this->catalog->find( $product, $variation );
		if ( null === $offer ) {
			throw new OperationRejected( 'not_found' );
		}
		return array(
			'kind'         => 'product',
			'product_id'   => $offer->product_id,
			'variation_id' => $offer->variation_id,
			'label'        => $offer->label,
			'url'          => $offer->url,
			'price_cents'  => $offer->price->cents,
			'currency'     => $offer->price->currency,
			'available'    => $offer->available,
			'warning'      => $offer->available ? null : 'out_of_stock',
		);
	}

	/**
	 * Prepara el adjunto de un cupón. Si no está vigente, devuelve el aviso `coupon_unavailable`.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $code Código del cupón.
	 * @return array{kind:string,code:string,valid:bool,reason:?string,warning:?string}
	 * @throws OperationRejected Si falta permiso, el código no es válido o no existe.
	 */
	public function attach_coupon( Actor $actor, string $code ): array {
		$this->demand( $actor, 'bsc_chat_reply' );
		if ( 1 !== preg_match( '/^[A-Za-z0-9_-]{3,40}$/D', $code ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = ( $this->coupon )( $code );
		if ( null === $state ) {
			throw new OperationRejected( 'not_found' );
		}
		return array(
			'kind'    => 'coupon',
			'code'    => $code,
			'valid'   => $state['valid'],
			'reason'  => $state['valid'] ? null : $state['reason'],
			'warning' => $state['valid'] ? null : 'coupon_unavailable',
		);
	}

	/**
	 * Respuestas del equipo ordenadas por atajo.
	 *
	 * @param int $team Equipo.
	 * @return list<array{id:string,shortcut:string,body:string,version:int,updated_by:int,updated_at:int}>
	 */
	private function sorted( int $team ): array {
		$rows = ( $this->all )( $team );
		usort( $rows, static fn( array $a, array $b ): int => strcmp( $a['shortcut'], $b['shortcut'] ) );
		return $rows;
	}

	/**
	 * Exige una capacidad verificada para el equipo.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $capability Capacidad.
	 * @throws OperationRejected Si no la tiene.
	 */
	private function demand( Actor $actor, string $capability ): void {
		if ( ! in_array( $capability, $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}
}
