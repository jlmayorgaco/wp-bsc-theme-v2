<?php
/**
 * Operaciones de privacidad y conservación.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Ports\PrivacyStore;
use BSC\Chat\Ports\ReportsUnreadable;
use InvalidArgumentException;

/** Coordina lotes limitados sin depender de WordPress. */
final class Retention {
	public const PAGE_SIZE = 50;

	/**
	 * Recibe el repositorio privado del sitio.
	 *
	 * @param PrivacyStore $store Persistencia autorizada por identidad.
	 */
	public function __construct( private readonly PrivacyStore $store ) {}

	/**
	 * Entrega una sola página de mensajes.
	 *
	 * @param string $email Correo de solicitud confirmada por el adaptador.
	 * @param int    $page Página WordPress, desde uno.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws InvalidArgumentException Si la página es inválida.
	 */
	public function export( string $email, int $page ): array {
		$this->validate_email( $email );
		if ( $page < 1 || $page > intdiv( PHP_INT_MAX, self::PAGE_SIZE ) ) {
			throw new InvalidArgumentException( 'invalid_page' );
		}
		return $this->store->export( $email, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
	}

	/**
	 * Compacta el primer lote de identidades vinculadas.
	 *
	 * @param string $email Correo de solicitud confirmada.
	 * @return int Identidades compactadas en el lote.
	 */
	public function erase( string $email ): int {
		$this->validate_email( $email );
		return $this->store->erase( $email, self::PAGE_SIZE );
	}

	/** Eventos que el último borrado no pudo leer y dejó sin revisar. */
	public function unreadable(): int {
		return $this->store instanceof ReportsUnreadable ? $this->store->unreadable() : 0;
	}

	/**
	 * Aplica la fecha de corte autorizada.
	 *
	 * @param string $before Fecha UTC de corte aprobada por la política.
	 * @param int    $limit Tamaño máximo del lote.
	 * @param bool   $authorized Autorización comprobada por el llamador.
	 * @return int Mensajes eliminados.
	 * @throws InvalidArgumentException Si falta autorización o el lote es inválido.
	 */
	public function run( string $before, int $limit, bool $authorized ): int {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $before, new \DateTimeZone( 'UTC' ) );
		if ( ! $authorized || $limit < 1 || $limit > 500 || ! $date || $date->format( 'Y-m-d H:i:s' ) !== $before ) {
			throw new InvalidArgumentException( 'invalid_retention_request' );
		}
		return $this->store->prune( $before, $limit );
	}

	/**
	 * Verifica la sintaxis del correo.
	 *
	 * @param string $email Correo solicitado.
	 * @throws InvalidArgumentException Si el formato es inválido.
	 */
	private function validate_email( string $email ): void {
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new InvalidArgumentException( 'invalid_email' );
		}
	}
}
