<?php
/** Aggregate checks for Tools > Site Health. Never expose user identities, receipts or secrets. */
defined( 'ABSPATH' ) || exit;

add_filter( 'site_status_tests', static function ( array $tests ): array {
	if ( current_user_can( 'manage_options' ) ) {
		$tests['direct']['bsc_admin_protection'] = array(
			'label' => 'Protección de cuentas privilegiadas de BSC',
			'test'  => 'bsc_check_admin_protection',
		);
	}
	return $tests;
} );

function bsc_check_admin_protection(): array {
	$admins = get_users( array(
		'capability__in' => array( 'manage_options', 'install_plugins', 'edit_users', 'manage_woocommerce' ),
		'fields'         => 'ID',
	) );
	$can_verify = is_callable( array( 'Two_Factor_Core', 'is_user_using_two_factor' ) );
	$missing = 0;
	$unexpected = 0;
	foreach ( $admins as $id ) {
		if ( $can_verify && ! Two_Factor_Core::is_user_using_two_factor( (int) $id ) ) {
			++$missing;
		}
		$user = get_userdata( $id );
		if ( $user && ! in_array( 'administrator', $user->roles, true ) &&
			( user_can( $user, 'install_plugins' ) || user_can( $user, 'edit_users' ) || user_can( $user, 'manage_options' ) ) ) {
			++$unexpected;
		}
	}
	$messages = array( sprintf( 'Cuentas con permisos de administración o de gestión de tienda revisadas: %d.', count( $admins ) ) );
	if ( ! $can_verify ) {
		$messages[] = 'No se pudo verificar el segundo factor con el complemento Two-Factor. Si usas otro proveedor, comprueba allí la cobertura.';
	} elseif ( $missing ) {
		$messages[] = sprintf( 'Cuentas sin segundo factor configurado en Two-Factor: %d. Verifica que tengan un método de recuperación antes de exigirlo.', $missing );
	}
	if ( $unexpected ) {
		$messages[] = sprintf( 'Cuentas fuera del rol de administrador con permisos elevados: %d. Confirma si necesitan esos permisos.', $unexpected );
	}

	$review = ! $can_verify || ! $admins || $missing || $unexpected;
	return array(
		'label'       => $review ? 'Revisa el acceso de las cuentas privilegiadas de BSC' : 'Las cuentas privilegiadas revisadas tienen segundo factor',
		'status'      => $review ? 'recommended' : 'good',
		'badge'       => array( 'label' => 'Seguridad', 'color' => 'blue' ),
		'description' => '<p>' . implode( '</p><p>', array_map( 'esc_html', $messages ) ) . '</p>',
		'actions'     => current_user_can( 'list_users' ) ? '<a href="' . esc_url( admin_url( 'users.php' ) ) . '">Revisar cuentas</a>' : '',
		'test'        => 'bsc_admin_protection',
	);
}
