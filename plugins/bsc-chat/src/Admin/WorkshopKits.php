<?php
/**
 * Lista curada de productos (kit) por sesión de taller.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Workshops\BuildSessionCart;
use BSC\Chat\Domain\Sales\CartLine;
use BSC\Chat\Ports\Catalog;
use Closure;

/**
 * Pantalla del personal para curar el kit de cada sesión. Nada se registra solo: el módulo la engancha cuando se decida.
 *
 * Guarda una lista corta por taller y horario. Cada entrada es un producto físico de la tienda con su cantidad, y puede
 * multiplicarse por las personas de la plaza (`per_seat`). Rechaza la lista entera si alguna entrada no es válida: nunca
 * guarda a medias. No acepta la entrada al taller como producto del kit, ni un producto que la tienda no conoce, ni dos
 * entradas de la misma variante. Las referencias `k1`, `k2`… son la posición en la lista y la huella
 * (`BuildSessionCart::fingerprint`) cambia con cualquier edición, así que una clienta que vio el kit anterior debe volver a verlo.
 *
 * El permiso (`can`) y el desafío (`csrf`) los pone el módulo. No toca la base ni las funciones de WordPress: lee y escribe a
 * través de `load`, `store` y `slot_exists`.
 */
final class WorkshopKits {
	/** Entradas máximas por sesión. */
	public const MAX_ITEMS = 12;

	/**
	 * Recibe la oferta y las funciones del módulo.
	 *
	 * @param Catalog $catalog Oferta pública de la tienda.
	 * @param Closure $can Indica si la persona actual puede curar kits.
	 * @param Closure $csrf Valida el desafío del formulario.
	 * @param Closure $load Lee la lista guardada de una sesión.
	 * @param Closure $store Guarda la lista completa de una sesión.
	 * @param Closure $slot_exists Indica si el taller publica ese horario.
	 * @param Closure $is_ticket Indica si un producto es la entrada a un taller.
	 * @phpstan-param Closure():bool $can
	 * @phpstan-param Closure(string):bool $csrf
	 * @phpstan-param Closure(int,string):list<array<string,mixed>> $load
	 * @phpstan-param Closure(int,string,list<array<string,mixed>>):bool $store
	 * @phpstan-param Closure(int,string):bool $slot_exists
	 * @phpstan-param Closure(int):bool $is_ticket
	 */
	public function __construct(
		private Catalog $catalog,
		private Closure $can,
		private Closure $csrf,
		private Closure $load,
		private Closure $store,
		private Closure $slot_exists,
		private Closure $is_ticket
	) {}

	/**
	 * Lee el kit guardado con la forma que espera `BuildSessionCart`.
	 *
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @return list<array{ref:string,product_id:int,variation_id:?int,variant_key:?string,quantity:int,per_seat:bool}>
	 */
	public function read( int $workshop_id, string $slot_key ): array {
		if ( true !== ( $this->can )() ) {
			return array();
		}
		return self::shape( ( $this->load )( $workshop_id, $slot_key ) );
	}

	/**
	 * Guarda el kit de una sesión.
	 *
	 * @param int                        $workshop_id Taller.
	 * @param string                     $slot_key Horario.
	 * @param list<array<string,string>> $rows Filas del formulario; las vacías se ignoran.
	 * @param string                     $nonce Desafío del formulario.
	 * @return array{status:string,reason:string,print:string}
	 */
	public function save( int $workshop_id, string $slot_key, array $rows, #[\SensitiveParameter] string $nonce ): array {
		if ( true !== ( $this->can )() ) {
			return $this->reply( 'denied', 'permission' );
		}
		if ( true !== ( $this->csrf )( $nonce ) ) {
			return $this->reply( 'denied', 'csrf' );
		}
		if ( $workshop_id < 1 || true !== ( $this->slot_exists )( $workshop_id, $slot_key ) ) {
			return $this->reply( 'invalid', 'unknown_session' );
		}
		$entries = array();
		$seen    = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return $this->reply( 'invalid', 'shape' );
			}
			if ( '' === trim( (string) ( $row['product_id'] ?? '' ) ) ) {
				continue;
			}
			$entry = $this->entry( $row );
			if ( is_string( $entry ) ) {
				return $this->reply( 'invalid', $entry );
			}
			$identity = $entry['product_id'] . ':' . ( $entry['variation_id'] ?? 0 ) . ':' . ( $entry['variant_key'] ?? '' );
			if ( isset( $seen[ $identity ] ) ) {
				return $this->reply( 'invalid', 'duplicate' );
			}
			$seen[ $identity ] = true;
			$entries[]         = $entry;
		}
		if ( count( $entries ) > self::MAX_ITEMS ) {
			return $this->reply( 'invalid', 'too_many' );
		}
		$shaped = self::shape( $entries );
		if ( true !== ( $this->store )( $workshop_id, $slot_key, $shaped ) ) {
			return $this->reply( 'failed', 'store' );
		}
		return $this->reply( 'saved', 'saved', BuildSessionCart::fingerprint( $shaped ) );
	}

	/**
	 * HTML del formulario. Vacío para quien no puede curar kits.
	 *
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @param string $nonce Desafío que el módulo generó para este formulario.
	 */
	public function render( int $workshop_id, string $slot_key, #[\SensitiveParameter] string $nonce ): string {
		if ( true !== ( $this->can )() ) {
			return '';
		}
		$rows  = $this->read( $workshop_id, $slot_key );
		$limit = min( self::MAX_ITEMS, count( $rows ) + 3 );
		for ( $i = count( $rows ); $i < $limit; $i++ ) {
			$rows[] = array(
				'ref'          => '',
				'product_id'   => 0,
				'variation_id' => null,
				'variant_key'  => null,
				'quantity'     => 1,
				'per_seat'     => false,
			);
		}
		$html = '<form method="post" class="bsc-workshop-kit"><input type="hidden" name="nonce" value="' . self::esc( $nonce ) . '">'
			. '<input type="hidden" name="workshop_id" value="' . $workshop_id . '"><input type="hidden" name="slot_key" value="' . self::esc( $slot_key ) . '">'
			. '<table><thead><tr><th>Producto</th><th>Variación</th><th>Cantidad</th><th>Por persona</th></tr></thead><tbody>';
		foreach ( $rows as $i => $row ) {
			$html .= '<tr><td><input type="number" min="1" name="rows[' . $i . '][product_id]" value="' . ( $row['product_id'] > 0 ? $row['product_id'] : '' ) . '"></td>'
				. '<td><input type="number" min="1" name="rows[' . $i . '][variation_id]" value="' . ( $row['variation_id'] ?? '' ) . '">'
				. '<input type="text" maxlength="128" name="rows[' . $i . '][variant_key]" value="' . self::esc( (string) ( $row['variant_key'] ?? '' ) ) . '"></td>'
				. '<td><input type="number" min="1" max="' . CartLine::MAX_QUANTITY . '" name="rows[' . $i . '][quantity]" value="' . $row['quantity'] . '"></td>'
				. '<td><input type="checkbox" name="rows[' . $i . '][per_seat]" value="1"' . ( $row['per_seat'] ? ' checked' : '' ) . '></td></tr>';
		}
		return $html . '</tbody></table><button type="submit">Guardar kit</button></form>';
	}

	/**
	 * Valida una fila del formulario.
	 *
	 * @param array<string,string> $row Fila.
	 * @return array{ref:string,product_id:int,variation_id:?int,variant_key:?string,quantity:int,per_seat:bool}|string Entrada o motivo.
	 */
	private function entry( array $row ): array|string {
		$product   = trim( (string) ( $row['product_id'] ?? '' ) );
		$variation = trim( (string) ( $row['variation_id'] ?? '' ) );
		$key       = trim( (string) ( $row['variant_key'] ?? '' ) );
		$quantity  = trim( (string) ( $row['quantity'] ?? '' ) );
		if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}$/D', $product ) || ( '' !== $variation && 1 !== preg_match( '/^[1-9][0-9]{0,9}$/D', $variation ) )
			|| 1 !== preg_match( '/^[1-9][0-9]?$/D', $quantity ) || (int) $quantity > CartLine::MAX_QUANTITY || strlen( $key ) > 128 ) {
			return 'shape';
		}
		if ( '' !== $variation && '' !== $key ) {
			return 'shape';
		}
		$pid = (int) $product;
		if ( true === ( $this->is_ticket )( $pid ) ) {
			return 'ticket';
		}
		$vid   = '' === $variation ? null : (int) $variation;
		$vkey  = '' === $key ? null : $key;
		$offer = $this->catalog->find( $pid, $vid, $vkey );
		if ( null === $offer || $offer->product_id !== $pid || $offer->variation_id !== $vid || $offer->variant_key !== $vkey ) {
			return 'unknown_product';
		}
		return array(
			'ref'          => '',
			'product_id'   => $pid,
			'variation_id' => $vid,
			'variant_key'  => $vkey,
			'quantity'     => (int) $quantity,
			'per_seat'     => '' !== (string) ( $row['per_seat'] ?? '' ),
		);
	}

	/**
	 * Asigna las referencias por posición y fija el orden de las claves.
	 *
	 * @param list<array<string,mixed>> $entries Entradas.
	 * @return list<array{ref:string,product_id:int,variation_id:?int,variant_key:?string,quantity:int,per_seat:bool}>
	 */
	private static function shape( array $entries ): array {
		$out = array();
		foreach ( array_values( $entries ) as $index => $entry ) {
			$out[] = array(
				'ref'          => 'k' . ( $index + 1 ),
				'product_id'   => (int) ( $entry['product_id'] ?? 0 ),
				'variation_id' => isset( $entry['variation_id'] ) ? (int) $entry['variation_id'] : null,
				'variant_key'  => isset( $entry['variant_key'] ) ? (string) $entry['variant_key'] : null,
				'quantity'     => (int) ( $entry['quantity'] ?? 0 ),
				'per_seat'     => true === ( $entry['per_seat'] ?? false ),
			);
		}
		return $out;
	}

	/**
	 * Escapa texto para HTML.
	 *
	 * @param string $text Texto.
	 */
	private static function esc( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	/**
	 * Respuesta con forma fija.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @param string $hash Huella del kit guardado.
	 * @return array{status:string,reason:string,print:string}
	 */
	private function reply( string $status, string $reason, string $hash = '' ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'print'  => $hash,
		);
	}
}
