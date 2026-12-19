<?php
/**
 * Contrato de entrada de los comandos de la aplicación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Data;

/** Valida datos cerrados antes de ejecutar una operación, desde HTTP o desde PHP. */
final class CommandInput {
	/**
	 * Texto que no puede salir a una clienta como plantilla editable: enlaces, marcadores `{{` o `[[`, etiquetas,
	 * controles (incluido el retorno de carro) y caracteres bidireccionales o invisibles.
	 */
	public const OUTBOUND_TEXT = '~https?://|www\.|[<>]|\{\{|\[\[|[\x00-\x08\x0B-\x1F\x7F]|[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}]~iu';

	/**
	 * Comprueba UUID en formato canónico.
	 *
	 * @param string $value Identificador recibido.
	 */
	public static function uuid( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $value );
	}

	/**
	 * Valida los cuerpos cerrados de OpenAPI.
	 *
	 * @param string              $schema Esquema de entrada.
	 * @param array<string,mixed> $body Campos recibidos.
	 */
	public static function valid_body( string $schema, array $body ): bool {
		$schemas = array(
			'Version'     => array( 'version' ),
			'Seen'        => array( 'sequence' ),
			'Claim'       => array( 'version', 'assignee_id' ),
			'Transfer'    => array( 'version', 'reason' ),
			'TextInput'   => array( 'version', 'text' ),
			'LinkInput'   => array( 'version', 'cart_version' ),
			'Share'       => array( 'version', 'cart_version', 'link_id' ),
			'CartInput'   => array( 'version', 'cart_version', 'lines' ),
			'Withdrawal'  => array( 'version', 'purpose' ),
			'TestInput'   => array( 'text', 'channel' ),
			'Pause'       => array( 'version', 'channel', 'paused' ),
			'Rules'       => array( 'version', 'cart_enabled', 'delay_minutes', 'max_per_cart', 'template_name' ),
			'ConfigDraft' => array( 'version', 'instructions', 'topics', 'greeting', 'handoff', 'mode', 'daily_limit_cents', 'channels', 'personality' ),
		);
		if ( ! isset( $schemas[ $schema ] ) || array_diff( array_keys( $body ), $schemas[ $schema ] ) ) {
			return false;
		}
		$required = $schemas[ $schema ];
		if ( 'Rules' === $schema ) {
			$required = array_diff( $required, array( 'template_name' ) );
		}
		// La personalidad es opcional: un cliente anterior sigue guardando borradores sin ella.
		if ( 'ConfigDraft' === $schema ) {
			$required = array_diff( $required, array( 'personality' ) );
		}
		if ( array_diff( $required, array_keys( $body ) ) ) {
			return false;
		}
		foreach ( $body as $field => $value ) {
			switch ( $field ) {
				case 'version':
				case 'sequence':
				case 'assignee_id':
				case 'cart_version':
				case 'daily_limit_cents':
					if ( ! is_int( $value ) || $value < ( in_array( $field, array( 'daily_limit_cents' ), true ) || ( 'CartInput' === $schema && 'cart_version' === $field ) ? 0 : 1 ) ) {
						return false;
					}
					break;
				case 'text':
				case 'reason':
				case 'instructions':
				case 'greeting':
				case 'handoff':
				case 'template_name':
					$max = array(
						'text'          => 2000,
						'reason'        => 240,
						'instructions'  => 4000,
						'greeting'      => 400,
						'handoff'       => 400,
						'template_name' => 128,
					);
					if ( ! is_string( $value ) || '' === $value || ! mb_check_encoding( $value, 'UTF-8' ) || mb_strlen( $value, 'UTF-8' ) > $max[ $field ] ) {
						return false;
					}
					break;
				case 'link_id':
					if ( ! is_string( $value ) || ! self::uuid( $value ) ) {
						return false;
					}
					break;
				case 'channel':
					// La pausa es de Meta: el canal web no se pausa desde ahí. La prueba del asistente sí lo admite.
					if ( ! in_array( $value, 'Pause' === $schema ? array( 'whatsapp', 'instagram' ) : array( 'whatsapp', 'instagram', 'web' ), true ) ) {
						return false;
					}
					break;
				case 'purpose':
					if ( ! in_array( $value, array( 'marketing', 'order_updates' ), true ) ) {
						return false;
					}
					break;
				case 'paused':
				case 'cart_enabled':
					if ( ! is_bool( $value ) ) {
						return false;
					}
					break;
				case 'delay_minutes':
					if ( ! is_int( $value ) || $value < 15 || $value > 10080 ) {
						return false;
					}
					break;
				case 'max_per_cart':
					if ( 1 !== $value ) {
						return false;
					}
					break;
				case 'lines':
					if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) < 1 || count( $value ) > 20 ) {
						return false;
					}
					foreach ( $value as $line ) {
						if ( ! is_array( $line ) || array_diff( array_keys( $line ), array( 'product_id', 'variation_id', 'variant_key', 'quantity' ) )
							|| ! isset( $line['product_id'], $line['quantity'] ) || ! is_int( $line['product_id'] ) || $line['product_id'] < 1
							|| ! is_int( $line['quantity'] ) || $line['quantity'] < 1 || $line['quantity'] > 20
							|| ( array_key_exists( 'variation_id', $line ) && ( ! is_int( $line['variation_id'] ) || $line['variation_id'] < 1 ) )
							|| ( array_key_exists( 'variant_key', $line ) && ( ! is_string( $line['variant_key'] ) || '' === $line['variant_key'] || mb_strlen( $line['variant_key'] ) > 128 ) ) ) {
							return false;
						}
					}
					break;
				case 'topics':
				case 'channels':
					$allowed = 'topics' === $field ? array( 'catalog', 'bundles', 'policies', 'promotions' ) : array( 'whatsapp', 'instagram', 'web' );
					if ( ! is_array( $value ) || ! array_is_list( $value ) || count( $value ) > count( $allowed ) ) {
						return false;
					}
					foreach ( $value as $item ) {
						if ( ! in_array( $item, $allowed, true ) ) {
							return false;
						}
					}
					if ( count( array_unique( $value ) ) !== count( $value ) ) {
						return false;
					}
					break;
				case 'mode':
					if ( ! in_array( $value, array( 'manual', 'suggest', 'auto' ), true ) ) {
						return false;
					}
					break;
				case 'personality':
					// La forma se comprueba aquí; el texto y el horario, al guardar (SaveDraft).
					if ( ! is_array( $value ) || array() !== array_diff( array_keys( $value ), array( 'tone', 'emoji', 'after_hours', 'hours' ) )
						|| array() !== array_diff( array( 'tone', 'emoji', 'after_hours', 'hours' ), array_keys( $value ) )
						|| ! in_array( $value['tone'], array( 'formal', 'close', 'fun' ), true ) || ! in_array( $value['emoji'], array( 'none', 'moderate', 'frequent' ), true )
						|| ! is_string( $value['after_hours'] ) || '' === trim( $value['after_hours'] ) || ! mb_check_encoding( $value['after_hours'], 'UTF-8' ) || mb_strlen( $value['after_hours'], 'UTF-8' ) > 400
						|| 1 === preg_match( self::OUTBOUND_TEXT, $value['after_hours'] )
						|| ! is_array( $value['hours'] ) || array() !== array_diff( array_keys( $value['hours'] ), array( 'timezone', 'weekly' ) )
						|| ! isset( $value['hours']['weekly'] ) || ! is_array( $value['hours']['weekly'] )
						|| ( array_key_exists( 'timezone', $value['hours'] ) && 'America/Bogota' !== $value['hours']['timezone'] ) ) {
						return false;
					}
					break;
				default:
					return false;
			}
		}
		return true;
	}
}
