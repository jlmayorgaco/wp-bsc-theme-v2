<?php
/**
 * Exportadores y borradores WordPress por finalidad (DAT01).
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Operations\PrivacyJobs;
use RuntimeException;

/**
 * Registra un exportador y un borrador por finalidad en las herramientas de privacidad (`bsc-chat-venta`,
 * `bsc-chat-seguimiento`, `bsc-chat-analitica`). La atención sigue en `bsc-chat` (OPS02).
 */
final class PrivacyPurposes {
	/**
	 * Recibe el coordinador por finalidad.
	 *
	 * @param PrivacyJobs $jobs Operaciones por finalidad.
	 */
	public function __construct( private readonly PrivacyJobs $jobs ) {}

	/**
	 * Añade los exportadores.
	 *
	 * @param array<string,mixed> $exporters Exportadores existentes.
	 * @return array<string,mixed>
	 */
	public function exporters( array $exporters ): array {
		foreach ( PrivacyJobs::PURPOSES as $purpose => $label ) {
			$exporters[ 'bsc-chat-' . $purpose ] = array(
				'exporter_friendly_name' => 'BSC Chat · ' . $label,
				'callback'               => fn( string $email, int $page = 1 ): array => $this->export( $purpose, $email, $page ),
			);
		}
		return $exporters;
	}

	/**
	 * Añade los borradores.
	 *
	 * @param array<string,mixed> $erasers Borradores existentes.
	 * @return array<string,mixed>
	 */
	public function erasers( array $erasers ): array {
		foreach ( PrivacyJobs::PURPOSES as $purpose => $label ) {
			$erasers[ 'bsc-chat-' . $purpose ] = array(
				'eraser_friendly_name' => 'BSC Chat · ' . $label,
				'callback'             => fn( string $email, int $page = 1 ): array => $this->erase( $purpose, $email, $page ),
			);
		}
		return $erasers;
	}

	/**
	 * Exporta una página de la finalidad.
	 *
	 * @param string $purpose Finalidad.
	 * @param string $email Correo confirmado por WordPress.
	 * @param int    $page Página.
	 * @return array{data:list<array{group_id:string,group_label:string,item_id:string,data:list<array{name:string,value:string}>}>,done:bool}
	 * @throws RuntimeException Si falta permiso administrativo.
	 */
	public function export( string $purpose, string $email, int $page = 1 ): array {
		self::authorize();
		$rows = $this->jobs->export( $email, $purpose, $page );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'bsc-chat-' . $purpose,
				'group_label' => 'BSC Chat · ' . PrivacyJobs::PURPOSES[ $purpose ],
				'item_id'     => 'bsc-chat-' . $purpose . '-' . $row['id'],
				'data'        => array(
					array(
						'name'  => $row['label'],
						'value' => $row['value'],
					),
				),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $rows ) < PrivacyJobs::PAGE_SIZE,
		);
	}

	/**
	 * Borra o anonimiza la finalidad.
	 *
	 * @param string $purpose Finalidad.
	 * @param string $email Correo confirmado por WordPress.
	 * @param int    $page Página.
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
	 * @throws RuntimeException Si falta permiso administrativo.
	 */
	public function erase( string $purpose, string $email, int $page = 1 ): array {
		self::authorize();
		$done = $this->jobs->erase( $email, $purpose, $page );
		return array(
			'items_removed'  => $done['changed'] > 0,
			'items_retained' => $done['retained'] > 0,
			'messages'       => $done['retained'] > 0 ? array( PrivacyJobs::RETAINED[ $purpose ] ) : array(),
			'done'           => $done['identities'] < PrivacyJobs::PAGE_SIZE,
		);
	}

	/**
	 * Exige el permiso de privacidad de WordPress.
	 *
	 * @throws RuntimeException Si falta.
	 */
	private static function authorize(): void {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_privacy_options' ) ) {
			throw new RuntimeException( 'privacy_forbidden' );
		}
	}
}
