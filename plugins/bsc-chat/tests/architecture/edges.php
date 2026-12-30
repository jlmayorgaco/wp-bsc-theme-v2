<?php
/**
 * Verifica dependencias estáticas del núcleo sin arrancar WordPress.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

/**
 * Revisa referencias explícitas. Los comentarios y literales no son nombres PHP.
 *
 * @return list<string> Infracciones con su línea de origen.
 */
return static function ( string $source, string $layer ): array {
	$allowed = array(
		'Domain'      => array( 'Domain' ),
		'Application' => array( 'Domain', 'Application', 'Ports' ),
		'Ports'       => array( 'Domain', 'Application', 'Ports' ),
	);
	if ( ! isset( $allowed[ $layer ] ) ) {
		throw new InvalidArgumentException( 'unknown_layer' );
	}

	$tokens = array_values(
		array_filter(
			PhpToken::tokenize( $source, TOKEN_PARSE ),
			static fn( PhpToken $token ): bool => ! $token->isIgnorable()
		)
	);
	$errors = array();
	$group  = '';
	foreach ( $tokens as $index => $token ) {
		if ( $token->is( '}' ) ) {
			$group = '';
		}
		if ( ! $token->is( array( T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE ) ) ) {
			continue;
		}
		$previous = $tokens[ $index - 1 ] ?? null;
		$next     = $tokens[ $index + 1 ] ?? null;
		$name     = ltrim( $token->text, '\\' );
		if ( $next?->is( T_NS_SEPARATOR ) && ( $tokens[ $index + 2 ] ?? null )?->is( '{' ) ) {
			$group = $name . '\\';
			continue;
		}
		if ( $previous?->is( array( T_AS, T_DOUBLE_COLON, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_FUNCTION ) ) ) {
			continue;
		}
		$name = $group . $name;
		if ( str_starts_with( $name, 'BSC\\Chat\\' ) ) {
			$target = explode( '\\', $name )[2];
			if ( 'Ports' === $layer && 'Application' === $target && ! str_starts_with( $name, 'BSC\\Chat\\Application\\Data\\' ) ) {
				$errors[] = "línea {$token->line}: {$name}";
				continue;
			}
			if ( in_array( $target, $allowed[ $layer ], true ) ) {
				continue;
			}
		} elseif ( ! str_contains( $name, '\\' ) ) {
			$external = preg_match( '/^(?:wc_|wp_|wpdb$|woocommerce$|get_option$|update_option$|add_action$|add_filter$|apply_filters$|do_action$)/i', $name );
			if ( ! $external ) {
				continue;
			}
		}
		$errors[] = "línea {$token->line}: {$name}";
	}
	return $errors;
};
