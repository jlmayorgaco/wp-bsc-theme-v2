<?php
/**
 * Capacidades del contrato REST.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

/** Permisos que admite el contrato del administrador. */
final class Capabilities {
	/**
	 * El menú padre BSC usa read y bsc_current_user_has_any_bsc_page_access().
	 * El montaje del submenú debe contemplar esa condición y exigir bsc_chat_read.
	 */
	public const MENU_PARENT = 'bsc-dashboard';

	public const ALL = array(
		'bsc_chat_read',
		'bsc_chat_reply',
		'bsc_chat_assign',
		'bsc_chat_notes',
		'bsc_chat_sell',
		'bsc_chat_orders',
		'bsc_chat_privacy',
		'bsc_chat_configure',
		'bsc_chat_followup',
		'bsc_chat_monitor',
		'bsc_chat_simulate',
	);

	/**
	 * Descarta permisos ajenos al módulo.
	 *
	 * @param string $capability Permiso exigido.
	 */
	public static function known( string $capability ): bool {
		return in_array( $capability, self::ALL, true );
	}
}
