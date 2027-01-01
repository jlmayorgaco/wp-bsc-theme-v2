<?php
/**
 * Widget de chat en la tienda.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Storefront;

use Closure;

/**
 * Decide dónde aparece el chat de la tienda y emite lo mínimo para arrancarlo.
 *
 * Con el módulo apagado `Module` no llama a `register()`, así que no existe ni un gancho. Aun registrado, el
 * widget solo emite algo si `$enabled` (módulo activo y canal web encendido, leído en cada petición) responde
 * verdadero y la página no es de compra:
 *
 *  - No aparece en checkout, pago de pedido, pedido recibido, carrito, mi cuenta ni en el administrador. Si
 *    WooCommerce no ofrece sus condicionales no se puede descartar el checkout, y entonces tampoco aparece.
 *  - Emite un script diferido en el pie (`defer`, sin dependencias, en el pie de página) y un contenedor vacío con
 *    dos direcciones. No encola hoja de estilos: el script la inserta cuando la página está en reposo o tras la
 *    primera interacción, de modo que nada del widget ocupa la ruta crítica de pintado.
 *  - No usa estilos en línea ni imprime scripts. El script nunca llama al chat hasta que la visitante envía.
 */
final class Widget {
	/** Identificador del script. */
	public const HANDLE = 'bsc-chat-widget';

	/** Versión de los recursos propios. */
	private const VERSION = '1.2.0';

	/**
	 * Lector del interruptor: módulo activo y canal web encendido.
	 *
	 * @var Closure
	 */
	private Closure $enabled;

	/**
	 * VT12: lector del permiso de fotos del chat web. Sin él no se ofrece adjuntar.
	 *
	 * @var Closure|null
	 */
	private ?Closure $photo;

	/**
	 * Resultado de la decisión en esta petición, para no repetirla en el pie.
	 *
	 * @var bool|null
	 */
	private ?bool $decision = null;

	/**
	 * Crea el widget.
	 *
	 * @param callable():bool $enabled Verdadero con el módulo activo y el canal web encendido.
	 * @param callable():bool|null $photo Verdadero con la lectura de fotos web encendida.
	 */
	public function __construct( callable $enabled, ?callable $photo = null ) {
		$this->enabled = Closure::fromCallable( $enabled );
		$this->photo   = null === $photo ? null : Closure::fromCallable( $photo );
	}

	/** Registra los ganchos de la tienda. Lo llama `Module` solo con el módulo activo. */
	public function register(): void {
		if ( ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ), 20, 0 );
		add_action( 'wp_footer', array( $this, 'render' ), 20, 0 );
	}

	/** Encola el script diferido si la página lo admite. */
	public function enqueue(): void {
		if ( ! $this->visible() ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			$this->assets() . 'js/widget.js',
			array(),
			self::VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/** Imprime el contenedor vacío con lo que el script necesita. */
	public function render(): void {
		if ( ! $this->visible() ) {
			return;
		}
		$photo = null !== $this->photo && true === (bool) ( $this->photo )() ? ' data-photo="1"' : '';
		printf( '<div class="bsc-web" data-bsc-web data-rest="%1$s" data-css="%2$s"%3$s></div>' . "\n", esc_url( rest_url( 'bsc-chat/v1' ) ), esc_url( $this->assets() . 'css/widget.css?ver=' . self::VERSION ), $this->session_attributes() . $photo ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Atributos armados con esc_attr() y un literal.
	}

	/**
	 * Atributos de la clienta con sesión de WordPress (MVP01); vacío para una visitante.
	 *
	 * `data-viewer` es una huella corta del usuario (no su identificador) para que el script descarte la conversación guardada si
	 * en la pestaña cambió la persona. `data-nonce` es el nonce REST que `/web/context` exige junto con la cookie. `data-kind` y
	 * `data-id` dicen en qué producto o categoría está, si la página es una de ellas.
	 */
	private function session_attributes(): string {
		if ( ! function_exists( 'is_user_logged_in' ) || ! function_exists( 'wp_create_nonce' ) || ! is_user_logged_in() ) {
			return '';
		}
		$user = (int) get_current_user_id();
		if ( $user < 1 ) {
			return '';
		}
		$out = sprintf( ' data-viewer="%1$s" data-nonce="%2$s"', esc_attr( substr( wp_hash( 'bsc-chat-viewer|' . $user ), 0, 16 ) ), esc_attr( wp_create_nonce( 'wp_rest' ) ) );
		$id  = 0;
		if ( function_exists( 'is_product' ) && is_product() ) {
			$kind = 'product';
			$id   = (int) get_queried_object_id();
		} elseif ( function_exists( 'is_product_category' ) && is_product_category() ) {
			$kind = 'category';
			$id   = (int) get_queried_object_id();
		}
		return $id > 0 && isset( $kind ) ? $out . sprintf( ' data-kind="%1$s" data-id="%2$d"', esc_attr( $kind ), $id ) : $out;
	}

	/** Carpeta pública de recursos del módulo: viven en el tema padre, no en un tema hijo. */
	private function assets(): string {
		return get_template_directory_uri() . '/plugins/bsc-chat/assets/';
	}

	/** Decide si esta página lleva el widget. Primero lo barato, el interruptor al final. */
	private function visible(): bool {
		if ( null !== $this->decision ) {
			return $this->decision;
		}
		$this->decision = $this->allowed() && true === (bool) ( $this->enabled )();
		return $this->decision;
	}

	/** Páginas donde el chat no se muestra. */
	private function allowed(): bool {
		if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'is_feed' ) && is_feed() )
			|| ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) ) {
			return false;
		}
		// Sin los condicionales de WooCommerce no se puede saber si es una página de compra: no se muestra.
		foreach ( array( 'is_checkout', 'is_cart', 'is_account_page', 'is_checkout_pay_page', 'is_order_received_page', 'is_wc_endpoint_url' ) as $name ) {
			if ( ! function_exists( $name ) ) {
				return false;
			}
		}
		if ( is_checkout() || is_cart() || is_account_page() || is_checkout_pay_page() || is_order_received_page()
			|| is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) ) {
			return false;
		}
		return true;
	}
}
