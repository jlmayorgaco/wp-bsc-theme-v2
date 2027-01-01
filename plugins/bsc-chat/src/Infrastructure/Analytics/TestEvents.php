<?php
/**
 * Capturador local de conversiones para ensayos sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Analytics;

use InvalidArgumentException;

/**
 * Recibe lo que saldría hacia Meta y GA4, por servidor o navegador, y nunca abre una conexión. Cuenta una compra por
 * identidad de deduplicación de cada destino (`event_id` en Meta, `transaction_id` en GA4) y señala los campos de contacto
 * o las llaves de pedido. Solo guarda huellas de identidad y rutas de campo: ni URL, ni credenciales, ni valores.
 */
final class TestEvents {
	public const META = 'meta';
	public const GA4  = 'ga4';

	/** Claves que no deben viajar, aunque vayan con huella. */
	private const CONTACT = array( 'email', 'em', 'phone', 'ph', 'fn', 'ln', 'first_name', 'last_name', 'address', 'street', 'ct', 'st', 'zp', 'external_id', 'order_key', 'note', 'customer_note', 'message' );

	/** Correo, llave de pedido de WooCommerce o parámetro `key` dentro de un valor. */
	private const VALUE = '/[^\s@\/]+@[^\s@\/]+\.[a-z]{2,}|wc_order_|[?&]key=/i';

	/**
	 * Entregas recibidas por destino.
	 *
	 * @var array<string,int>
	 */
	private array $deliveries = array(
		self::META => 0,
		self::GA4  => 0,
	);

	/**
	 * Huellas de compras distintas por destino.
	 *
	 * @var array<string,array<string,true>>
	 */
	private array $purchases = array(
		self::META => array(),
		self::GA4  => array(),
	);

	/**
	 * Rutas con datos que no debían salir.
	 *
	 * @var array<string,true>
	 */
	private array $findings = array();

	/**
	 * Captura una petición de servidor.
	 *
	 * @param string $url Destino que se habría llamado.
	 * @param string $body Cuerpo JSON.
	 * @return string Destino reconocido.
	 * @throws InvalidArgumentException Si el destino no es conocido, el cuerpo no es válido o una compra no tiene identidad.
	 */
	public function server( string $url, string $body ): string {
		$parts = explode( '?', $url, 2 );
		if ( 1 === preg_match( '#^https://graph\.facebook\.com/v\d+\.\d+/\d+/events$#D', $parts[0] ) ) {
			$destination = self::META;
			$field       = 'data';
		} elseif ( 'https://www.google-analytics.com/mp/collect' === $parts[0] ) {
			$destination = self::GA4;
			$field       = 'events';
		} else {
			throw new InvalidArgumentException( 'unknown_destination' );
		}
		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) || ! isset( $payload[ $field ] ) || ! is_array( $payload[ $field ] ) || array() === $payload[ $field ] ) {
			throw new InvalidArgumentException( 'invalid_payload' );
		}
		$ids = array();
		foreach ( $payload[ $field ] as $event ) {
			if ( self::META === $destination && 'Purchase' === ( $event['event_name'] ?? null ) ) {
				$ids[] = $this->identity( $event['event_id'] ?? null );
			} elseif ( self::GA4 === $destination && 'purchase' === ( $event['name'] ?? null ) ) {
				$ids[] = $this->identity( $event['params']['transaction_id'] ?? null );
			}
		}
		$this->record( $destination, $ids, $payload );
		return $destination;
	}

	/**
	 * Captura lo que la página entregaría al Pixel o a `gtag`.
	 *
	 * @param string              $destination `meta` o `ga4`.
	 * @param array<string,mixed> $payload Datos que la página entrega al navegador.
	 * @throws InvalidArgumentException Si el destino no es conocido o una compra no tiene identidad.
	 */
	public function browser( string $destination, array $payload ): void {
		if ( self::META === $destination ) {
			$ids = array( $this->identity( $payload['event_id'] ?? null ) );
		} elseif ( self::GA4 === $destination ) {
			$ids = 'purchase' === ( $payload['event'] ?? null ) ? array( $this->identity( $payload['ecommerce']['transaction_id'] ?? null ) ) : array();
		} else {
			throw new InvalidArgumentException( 'unknown_destination' );
		}
		$this->record( $destination, $ids, $payload );
	}

	/**
	 * Entregas y compras distintas por destino.
	 *
	 * @return array<string,array{deliveries:int,conversions:int}>
	 */
	public function summary(): array {
		$out = array();
		foreach ( $this->deliveries as $destination => $count ) {
			$out[ $destination ] = array(
				'deliveries'  => $count,
				'conversions' => count( $this->purchases[ $destination ] ),
			);
		}
		return $out;
	}

	/**
	 * Rutas con contacto o llave de pedido, sin los valores.
	 *
	 * @return list<string>
	 */
	public function findings(): array {
		return array_keys( $this->findings );
	}

	/**
	 * Huella de la identidad de deduplicación.
	 *
	 * @param mixed $value `event_id` o `transaction_id`.
	 * @throws InvalidArgumentException Si falta.
	 */
	private function identity( mixed $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			throw new InvalidArgumentException( 'missing_identity' );
		}
		return hash( 'sha256', $value );
	}

	/**
	 * Anota una entrega ya validada.
	 *
	 * @param string              $destination Destino.
	 * @param list<string>        $ids Huellas de compra.
	 * @param array<string,mixed> $payload Carga.
	 */
	private function record( string $destination, array $ids, array $payload ): void {
		++$this->deliveries[ $destination ];
		foreach ( $ids as $id ) {
			$this->purchases[ $destination ][ $id ] = true;
		}
		$this->inspect( $payload, $destination );
	}

	/**
	 * Recorre la carga buscando claves y valores que no deben salir.
	 *
	 * @param array<int|string,mixed> $node Nodo.
	 * @param string                  $path Ruta.
	 */
	private function inspect( array $node, string $path ): void {
		foreach ( $node as $key => $value ) {
			$name = $path . '.' . $key;
			if ( is_string( $key ) && in_array( strtolower( $key ), self::CONTACT, true ) ) {
				$this->findings[ $name ] = true;
			}
			if ( is_array( $value ) ) {
				$this->inspect( $value, $name );
			} elseif ( is_string( $value ) && 1 === preg_match( self::VALUE, $value ) ) {
				$this->findings[ $name ] = true;
			}
		}
	}
}
