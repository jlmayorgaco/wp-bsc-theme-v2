<?php
/**
 * Exportador de datos personales WordPress.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Operations\Retention;
use RuntimeException;

/** Registra el exportador en la herramienta de privacidad. */
final class PrivacyExporter {
	/**
	 * Recibe el servicio de privacidad.
	 *
	 * @param Retention    $retention Operaciones de privacidad.
	 * @param \Closure|null $contacts Contactos y resúmenes de continuidad web de esa titular (CAN04): `fn(string $email): list<array{id:string,label:string,value:string}>`.
	 */
	public function __construct( private readonly Retention $retention, private readonly ?\Closure $contacts = null ) {}

	/** Registra el filtro explícitamente durante el arranque. */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'filter' ) );
	}

	/**
	 * Añade el exportador a WordPress.
	 *
	 * @param array<string,mixed> $exporters Exportadores existentes.
	 * @return array<string,mixed>
	 */
	public function filter( array $exporters ): array {
		$exporters['bsc-chat'] = array(
			'exporter_friendly_name' => 'BSC Chat',
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Entrega mensajes públicos de una cuenta verificada.
	 *
	 * @param string $email Correo confirmado por WordPress.
	 * @param int    $page Página solicitada.
	 * @return array{data:list<array{group_id:string,group_label:string,item_id:string,data:list<array{name:string,value:string}>}>,done:bool}
	 * @throws RuntimeException Si falta permiso administrativo.
	 */
	public function export( string $email, int $page = 1 ): array {
		if ( ! current_user_can( 'manage_privacy_options' ) ) {
			throw new RuntimeException( 'privacy_forbidden' );
		}
		$rows = $this->retention->export( $email, $page );
		$data = array();
		foreach ( $rows as $row ) {
			$data[] = array(
				'group_id'    => 'bsc-chat',
				'group_label' => 'BSC Chat',
				'item_id'     => 'bsc-chat-' . $row['id'],
				'data'        => array(
					array(
						'name'  => $row['label'],
						'value' => $row['value'],
					),
				),
			);
		}
		// Los contactos de la web caben en una sola página: se entregan en la primera.
		foreach ( 1 === $page && null !== $this->contacts ? ( $this->contacts )( $email ) : array() as $row ) {
			$data[] = array(
				'group_id'    => 'bsc-chat',
				'group_label' => 'BSC Chat',
				'item_id'     => 'bsc-chat-' . $row['id'],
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
			'done' => count( $rows ) < Retention::PAGE_SIZE,
		);
	}
}
