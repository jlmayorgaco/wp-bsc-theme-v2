<?php
/**
 * Borrador de datos personales WordPress.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Application\Operations\Retention;
use RuntimeException;

/** Registra el borrador en la herramienta de privacidad. */
final class PrivacyEraser {
	/**
	 * Recibe el servicio de privacidad.
	 *
	 * @param Retention    $retention Operaciones de privacidad.
	 * @param \Closure|null $profile Borra el perfil opcional de los pedidos de ese correo: `fn(string $email): int`.
	 * @param \Closure|null $contacts Borra los contactos y resúmenes de continuidad web de esa titular (CAN04): `fn(string $email): int`.
	 */
	public function __construct( private readonly Retention $retention, private readonly ?\Closure $profile = null, private readonly ?\Closure $contacts = null ) {}

	/** Registra el filtro explícitamente durante el arranque. */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'filter' ) );
	}

	/**
	 * Registra el mantenimiento solo cuando existe una política de conservación.
	 *
	 * @param callable $policy Devuelve una fecha UTC autorizada o null para omitir la purga.
	 * @phpstan-param callable():?string $policy
	 */
	public function register_retention( callable $policy ): void {
		add_action(
			'bsc_chat_retention',
			function () use ( $policy ): void {
				$before = $policy();
				if ( null !== $before && $before < gmdate( 'Y-m-d H:i:s' ) ) {
					$this->retention->run( $before, Retention::PAGE_SIZE, true );
				}
			},
			10,
			0
		);
	}

	/**
	 * Añade el borrador a WordPress.
	 *
	 * @param array<string,mixed> $erasers Borradores existentes.
	 * @return array<string,mixed>
	 */
	public function filter( array $erasers ): array {
		$erasers['bsc-chat'] = array(
			'eraser_friendly_name' => 'BSC Chat',
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * El almacén consume siempre el primer lote pendiente para evitar saltos al borrar.
	 *
	 * @param string $email Correo confirmado por WordPress.
	 * @param int    $page Página WordPress.
	 * @return array{items_removed:bool,items_retained:bool,messages:list<string>,done:bool}
	 * @throws RuntimeException Si falta permiso administrativo.
	 */
	public function erase( string $email, int $page = 1 ): array {
		if ( ! current_user_can( 'manage_privacy_options' ) || $page < 1 ) {
			throw new RuntimeException( 'privacy_forbidden' );
		}
		$count   = $this->retention->erase( $email );
		$profile = null === $this->profile ? 0 : (int) ( $this->profile )( $email );
		$web     = null === $this->contacts ? 0 : (int) ( $this->contacts )( $email );
		$notes   = array( 'Se conservan bajas y referencias contables.' );
		$skipped = $this->retention->unreadable();
		if ( $skipped > 0 ) {
			$notes[] = 'Hay eventos de ingreso sin conversación que no se pudieron leer y quedan sin cambios: no se sabe de quién son. Sin revisar: ' . $skipped . '. Comprobar las claves de cifrado.';
		}
		return array(
			'items_removed'  => $count + $profile + $web > 0,
			'items_retained' => true,
			'messages'       => $notes,
			'done'           => $count < Retention::PAGE_SIZE,
		);
	}
}
