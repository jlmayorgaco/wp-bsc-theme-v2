<?php
/**
 * Exportación, borrado y retiro de vínculos por finalidad (DAT01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Ports\PurposeStore;
use InvalidArgumentException;

/**
 * Coordina lotes por finalidad sin depender de WordPress.
 *
 * - Atención: el exportador y el borrador completos de OPS02 (`Retention`). Borrar la atención compacta la identidad y, con ello,
 *   arrastra las demás finalidades.
 * - Venta: carritos, solicitudes de dirección y encargos. Los pedidos y su enlace con el chat se conservan (obligación contable).
 * - Seguimiento comercial: permisos de marketing, campañas, avisos de reposición y seguimientos programados. Se conserva una
 *   supresión mínima (la última decisión `withdrawn`, sin evidencia) para que la baja no se pierda.
 * - Analítica: corta los vínculos personales de episodios, señales y toques; cobros y créditos agregados se conservan.
 */
final class PrivacyJobs {
	public const PAGE_SIZE = 50;

	/** Finalidades con exportador y borrador propios, con su nombre visible. */
	public const PURPOSES = array(
		'venta'       => 'Venta',
		'seguimiento' => 'Seguimiento comercial',
		'analitica'   => 'Analítica',
	);

	/** Lo que se conserva en cada finalidad y por qué. */
	public const RETAINED = array(
		'venta'       => 'Se conservan los pedidos, sus facturas y el enlace del pedido con el chat por obligación contable.',
		'seguimiento' => 'Se conserva una supresión mínima (baja sin evidencia) para no volver a contactar sin un nuevo permiso.',
		'analitica'   => 'Se conservan cobros, créditos de venta y cifras agregadas sin datos personales.',
	);

	/**
	 * Recibe el almacén por finalidad.
	 *
	 * @param PurposeStore $store Persistencia autorizada por identidad.
	 */
	public function __construct( private readonly PurposeStore $store ) {}

	/**
	 * Entrega una página de la finalidad.
	 *
	 * @param string $email Correo confirmado.
	 * @param string $purpose Finalidad.
	 * @param int    $page Página WordPress, desde uno.
	 * @return list<array{id:string,label:string,value:string}>
	 */
	public function export( string $email, string $purpose, int $page ): array {
		$this->validate( $email, $purpose, $page );
		return $this->store->export( $email, $purpose, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
	}

	/**
	 * Borra o anonimiza la finalidad en el lote de identidades de esa página.
	 *
	 * @param string $email Correo confirmado.
	 * @param string $purpose Finalidad.
	 * @param int    $page Página WordPress, desde uno.
	 * @return array{identities:int,changed:int,retained:int}
	 */
	public function erase( string $email, string $purpose, int $page ): array {
		$this->validate( $email, $purpose, $page );
		return $this->store->erase( $email, $purpose, ( $page - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
	}

	/**
	 * Retira el primer lote de vínculos entre canales y la cuenta. Los pedidos no cambian.
	 *
	 * @param string $email Correo confirmado.
	 * @return int Identidades desvinculadas en el lote.
	 */
	public function unlink( string $email ): int {
		$this->validate( $email, 'venta', 1 );
		return $this->store->unlink( $email, self::PAGE_SIZE );
	}

	/**
	 * Verifica correo, finalidad y página.
	 *
	 * @param string $email Correo.
	 * @param string $purpose Finalidad.
	 * @param int    $page Página.
	 * @throws InvalidArgumentException Si algo es inválido.
	 */
	private function validate( string $email, string $purpose, int $page ): void {
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			throw new InvalidArgumentException( 'invalid_email' );
		}
		if ( ! isset( self::PURPOSES[ $purpose ] ) ) {
			throw new InvalidArgumentException( 'invalid_purpose' );
		}
		if ( $page < 1 || $page > intdiv( PHP_INT_MAX, self::PAGE_SIZE ) ) {
			throw new InvalidArgumentException( 'invalid_page' );
		}
	}
}
