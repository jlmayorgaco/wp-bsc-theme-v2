<?php
/**
 * Bloque «Ficha para el asistente» de Editar Producto BSC.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Admin;

use BSC\Chat\Infrastructure\Store\ProductFacts;

/**
 * Valida, guarda y dibuja la ficha de producto que el asistente puede citar.
 *
 * La pantalla existente llama a tres puntos: `prepare()` antes de escribir nada, `save()` al final y `render()`
 * dentro del formulario. Nada se escribe si la solicitud no trae su propio nonce, si la persona no puede editar
 * productos o si algún campo es inválido: el producto no queda a medias.
 */
final class ProductFields {
	public const NONCE_ACTION = 'bsc_chat_product_facts';
	public const NONCE_FIELD  = 'bsc_chat_facts_nonce';
	public const REQUEST_KEY  = 'bsc_chat_facts';

	/** Mensaje por campo inválido. */
	private const MESSAGES = array(
		'facts'         => 'La ficha trae un campo desconocido.',
		'product'       => 'El producto no admite ficha.',
		'request'       => 'La ficha llegó con un formato inválido.',
		'skin_types'    => 'Tipo de piel: elige solo opciones de la lista.',
		'ingredients'   => 'Ingredientes: uno por línea o separados por coma o punto y coma, hasta 30, de 2 a 80 caracteres, solo letras, números, espacios y ( ) , . \' / + -, sin instrucciones ni enlaces.',
		'routine_step'  => 'Paso de rutina: elige una opción de la lista.',
		'duration_days' => 'Duración: un número entero de días entre 7 y 730.',
		'substitutes'   => 'Sustitutos: hasta 3 identificadores de otros productos existentes, separados por coma.',
		'warnings'      => 'Advertencias: elige solo opciones de la lista.',
	);

	/**
	 * Revisa la solicitud sin escribir. Devuelve `skipped` si la ficha no viene, `forbidden` sin permiso o nonce,
	 * `invalid` con los errores por campo y `ready` con los valores ya validados.
	 *
	 * @param int          $product_id Producto que se edita.
	 * @param array<mixed> $post Solicitud tal como llega en `$_POST`.
	 * @return array{status:string,product_id:int,values:array<string,mixed>,errors:array<string,string>}
	 */
	public static function prepare( int $product_id, array $post ): array {
		$result = array(
			'status'     => 'skipped',
			'product_id' => $product_id,
			'values'     => array(),
			'errors'     => array(),
		);
		if ( ! array_key_exists( self::REQUEST_KEY, $post ) ) {
			return $result;
		}
		$nonce = $post[ self::NONCE_FIELD ] ?? null;
		if ( ! self::can_edit() || ! is_string( $nonce ) || '' === $nonce || ! wp_verify_nonce( (string) wp_unslash( $nonce ), self::NONCE_ACTION ) ) {
			$result['status'] = 'forbidden';
			return $result;
		}
		$result['status'] = 'invalid';
		$input            = wp_unslash( $post[ self::REQUEST_KEY ] );
		if ( ! is_array( $input ) ) {
			$result['errors'] = array( 'request' => 'invalid_request' );
			return $result;
		}
		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product instanceof \WC_Product || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			$result['errors'] = array( 'product' => 'invalid_product' );
			return $result;
		}
		$checked          = ProductFacts::validate( $input, $product_id );
		$result['errors'] = $checked['errors'];
		if ( array() === $checked['errors'] ) {
			$result['status'] = 'ready';
			$result['values'] = $checked['values'];
		}
		return $result;
	}

	/**
	 * Guarda por el CRUD de WooCommerce lo que `prepare()` dejó listo. Un resultado que no está listo no escribe.
	 *
	 * @param int                 $product_id Producto que se edita.
	 * @param array<string,mixed> $prepared Resultado de `prepare()`.
	 */
	public static function save( int $product_id, array $prepared ): bool {
		if ( 'ready' !== ( $prepared['status'] ?? '' ) || ( $prepared['product_id'] ?? 0 ) !== $product_id || ! is_array( $prepared['values'] ?? null ) || ! self::can_edit() ) {
			return false;
		}
		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! $product instanceof \WC_Product ) {
			return false;
		}
		foreach ( ProductFacts::to_meta( $prepared['values'] ) as $key => $value ) {
			if ( null === $value ) {
				$product->delete_meta_data( $key );
			} else {
				$product->update_meta_data( $key, $value );
			}
		}
		$product->save_meta_data();
		return true;
	}

	/**
	 * Primer campo con error, en el orden de la pantalla, para avisar después de guardar el resto del producto.
	 *
	 * @param array<string,mixed> $prepared Resultado de `prepare()`.
	 */
	public static function error_code( array $prepared ): ?string {
		$errors = (array) ( $prepared['errors'] ?? array() );
		foreach ( array_keys( self::MESSAGES ) as $code ) {
			if ( isset( $errors[ $code ] ) ) {
				return $code;
			}
		}
		return null;
	}

	/**
	 * Aviso fijo para un código de error. Un código ajeno no produce texto, así que nada de la URL llega a la pantalla.
	 *
	 * @param string $code Valor de `facts_error`.
	 */
	public static function notice( string $code ): ?string {
		return isset( self::MESSAGES[ $code ] ) ? 'La ficha del asistente no se guardó; el resto del producto sí. ' . self::MESSAGES[ $code ] : null;
	}

	/** Carga el script del indicador. Lo llama la pantalla de edición. */
	public static function enqueue(): void {
		$path = dirname( __DIR__, 2 ) . '/assets/js/product-fields.js';
		wp_enqueue_script(
			'bsc-chat-product-fields',
			get_template_directory_uri() . '/plugins/bsc-chat/assets/js/product-fields.js',
			array(),
			is_file( $path ) ? (string) filemtime( $path ) : '1',
			true
		);
	}

	/**
	 * Dibuja el bloque dentro del formulario de edición. Sin permiso no dibuja nada.
	 *
	 * @param int $product_id Producto que se edita.
	 */
	public static function render( int $product_id ): void {
		$product = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : false;
		if ( ! self::can_edit() || ! $product instanceof \WC_Product || ! in_array( $product->get_type(), array( 'simple', 'variable' ), true ) ) {
			return;
		}
		$values  = ProductFacts::stored( $product_id );
		$missing = ProductFacts::missing( $values );
		$done    = array() === $missing;
		?>
		<div
			class="postbox bsc-admin-product-edit__card"
			data-bsc-chat-facts
			data-text-complete="<?php echo esc_attr( 'Ficha completa' ); ?>"
			data-text-missing="<?php echo esc_attr( 'Ficha incompleta: faltan %d de 4' ); ?>"
		>
			<h2 class="bsc-admin-product-edit__section-title">
				Ficha para el asistente
				<span
					class="bsc-admin-badge <?php echo esc_attr( $done ? 'bsc-admin-badge--success' : 'bsc-admin-badge--warning' ); ?>"
					role="status"
					data-bsc-chat-facts-status
				><?php echo esc_html( $done ? 'Ficha completa' : sprintf( 'Ficha incompleta: faltan %d de 4', count( $missing ) ) ); ?></span>
			</h2>
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
			<span class="bsc-admin-product-edit__field-note">El asistente solo responde sobre lo que esté lleno aquí. Un campo vacío no se inventa.</span>

			<fieldset class="bsc-admin-product-edit__field">
				<legend class="bsc-admin-product-edit__field-label">Tipo de piel</legend>
				<?php foreach ( ProductFacts::SKINS as $skin ) : ?>
					<label class="bsc-admin-product-edit__field bsc-admin-product-edit__field--checkbox">
						<input type="checkbox" name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[skin_types][]" value="<?php echo esc_attr( $skin ); ?>"<?php echo in_array( $skin, $values['skin_types'], true ) ? ' checked' : ''; ?> data-bsc-chat-required="skin_types">
						<?php echo esc_html( ucfirst( $skin ) ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>

			<label class="bsc-admin-product-edit__field">
				<span class="bsc-admin-product-edit__field-label">Ingredientes clave</span>
				<textarea name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[ingredients]" rows="5" class="large-text" maxlength="<?php echo esc_attr( (string) ProductFacts::MAX_RAW ); ?>" data-bsc-chat-required="ingredients"><?php echo esc_textarea( implode( "\n", $values['ingredients'] ) ); ?></textarea>
				<span class="bsc-admin-product-edit__field-note">Uno por línea o separados por coma o punto y coma, hasta 30, tal como aparecen en la etiqueta. Solo nombres de ingredientes: sin instrucciones, enlaces ni porcentajes.</span>
			</label>

			<div class="bsc-admin-product-edit__field-grid">
				<label class="bsc-admin-product-edit__field">
					<span class="bsc-admin-product-edit__field-label">Paso de rutina</span>
					<select name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[routine_step]" data-bsc-chat-required="routine_step">
						<option value="">Sin definir</option>
						<?php foreach ( ProductFacts::STEPS as $step ) : ?>
							<option value="<?php echo esc_attr( $step ); ?>"<?php echo $step === $values['routine_step'] ? ' selected' : ''; ?>><?php echo esc_html( ucfirst( $step ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>

				<label class="bsc-admin-product-edit__field">
					<span class="bsc-admin-product-edit__field-label">Duración estimada (días)</span>
					<input type="number" name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[duration_days]" value="<?php echo esc_attr( null === $values['duration_days'] ? '' : (string) $values['duration_days'] ); ?>" min="<?php echo esc_attr( (string) ProductFacts::MIN_DAYS ); ?>" max="<?php echo esc_attr( (string) ProductFacts::MAX_DAYS ); ?>" step="1" inputmode="numeric" data-bsc-chat-required="duration_days">
					<span class="bsc-admin-product-edit__field-note">Sin duración, el producto no genera recordatorio de recompra.</span>
				</label>
			</div>

			<label class="bsc-admin-product-edit__field">
				<span class="bsc-admin-product-edit__field-label">Sustitutos (IDs de producto)</span>
				<input type="text" name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[substitutes]" value="<?php echo esc_attr( implode( ', ', $values['substitutes'] ) ); ?>" class="regular-text" maxlength="200" autocomplete="off" spellcheck="false">
				<span class="bsc-admin-product-edit__field-note"><?php echo esc_html( self::substitutes_note( $values['substitutes'] ) ); ?></span>
			</label>

			<fieldset class="bsc-admin-product-edit__field">
				<legend class="bsc-admin-product-edit__field-label">Advertencias</legend>
				<?php foreach ( ProductFacts::WARNINGS as $code => $text ) : ?>
					<label class="bsc-admin-product-edit__field bsc-admin-product-edit__field--checkbox">
						<input type="checkbox" name="<?php echo esc_attr( self::REQUEST_KEY ); ?>[warnings][]" value="<?php echo esc_attr( $code ); ?>"<?php echo in_array( $code, $values['warnings'], true ) ? ' checked' : ''; ?>>
						<?php echo esc_html( $text ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
		</div>
		<?php
	}

	/**
	 * Nota bajo el campo de sustitutos: hasta 3 y cuáles de los actuales están a la venta.
	 *
	 * @param int[] $ids Sustitutos guardados.
	 */
	private static function substitutes_note( array $ids ): string {
		$note  = 'Hasta 3, separados por coma. Un sustituto que no esté publicado se ignora.';
		$names = array();
		foreach ( $ids as $id ) {
			$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : false;
			if ( $product instanceof \WC_Product ) {
				$names[] = '#' . $id . ' ' . $product->get_name() . ( null === ProductFacts::public_product( $id ) ? ' (no publicado)' : '' );
			}
		}
		return array() === $names ? $note : $note . ' Actuales: ' . implode( '; ', $names ) . '.';
	}

	/** Quien puede abrir Editar Producto BSC puede editar la ficha. */
	private static function can_edit(): bool {
		// `edit_products` es el permiso que ya exige la pantalla de edición.
		return current_user_can( 'manage_options' ) || current_user_can( 'edit_products' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
	}
}
