<?php
/**
 * Atomic customer registration for the Bubbles family signup form.
 */
defined( 'ABSPATH' ) || exit;

/**
 * Creates a customer once per email, even with simultaneous submissions.
 *
 * email_exists() followed by wp_insert_user() is a check-then-act race: the
 * wp_users table has no unique index on user_email, so two requests can both
 * pass the check and create duplicate accounts. The lock serializes them.
 *
 * @param array $data Keys: email, first_name, last_name, password.
 * @return int|WP_Error New user ID, or an error with code `email_exists` / `bsc_lock_timeout`.
 */
function bsc_register_customer( array $data ) {
	$email = sanitize_email( (string) ( $data['email'] ?? '' ) );
	if ( ! is_email( $email ) ) {
		return new WP_Error( 'invalid_email', 'Ingresa un correo electronico valido.' );
	}

	$result = BSC_DB_Lock::run(
		'register:' . strtolower( $email ),
		static function () use ( $email, $data ) {
			// Another request may have committed just before we got the lock.
			wp_cache_delete( $email, 'useremail' );
			wp_cache_delete( $email, 'userlogins' );
			if ( email_exists( $email ) || username_exists( $email ) ) {
				return new WP_Error( 'email_exists', 'Este correo ya está registrado.' );
			}

			return wp_insert_user(
				array(
					'user_login' => $email,
					'user_pass'  => (string) ( $data['password'] ?? '' ),
					'user_email' => $email,
					'first_name' => (string) ( $data['first_name'] ?? '' ),
					'last_name'  => (string) ( $data['last_name'] ?? '' ),
					'role'       => 'customer',
				)
			);
		}
	);

	return $result;
}
