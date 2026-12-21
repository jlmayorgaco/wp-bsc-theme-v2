<?php
/**
 * Composición de textos públicos aprobados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Ports\ReplyComposer;
use InvalidArgumentException;
use RuntimeException;

/** Resuelve claves de mensajes desde un catálogo confiable. */
final readonly class MarkdownReplies implements ReplyComposer {
	private const MARKERS = array(
		'greeting'               => array( 'name' ),
		'available'              => array( 'product', 'price' ),
		'sold-out'               => array( 'product' ),
		'clarify'                => array(),
		'reminder'               => array( 'total', 'previous', 'url' ),
		'cod-confirm'            => array( 'order' ),
		'birthday'               => array( 'code', 'expires', 'date' ),
		'reorder'                => array( 'items', 'total', 'skipped', 'date', 'product' ),
		'reactivation'           => array(),
		'care'                   => array( 'order', 'product', 'step', 'usage', 'url' ),
		'workshop-booking'       => array( 'workshop', 'slot', 'seats', 'order', 'expires' ),
		'workshop'               => array( 'workshop', 'slot', 'seats', 'venue', 'url' ),
		'replenish'              => array( 'items', 'total', 'date' ),
		'review-ask'             => array( 'order', 'product', 'code', 'benefit' ),
		'interest-available'     => array( 'product', 'url' ),
		'sequence-second'        => array(),
		'campaign-mail'          => array( 'url' ),
		'recovery-coupon'        => array( 'code', 'benefit', 'expires' ),
		'scope'                  => array(),
		'handoff'                => array(),
		'quote'                  => array( 'product', 'price', 'quantity', 'total' ),
		'checkout'               => array(),
		'paid'                   => array( 'order' ),
		'tracking'               => array( 'tracking', 'order' ),
		'shipping'               => array(),
		'returns'                => array(),
		'price-concern'          => array(),
		'compare-sizes'          => array( 'best', 'price', 'unit', 'other', 'other_price', 'other_unit', 'volume' ),
		'lower-spend'            => array( 'best', 'price', 'other', 'other_price' ),
		'pause'                  => array(),
		'decline-offer'          => array(),
		'explore'                => array(),
		'buy'                    => array(),
		'delivery'               => array( 'order' ),
		'routine-question'       => array( 'question' ),
		'routine-proposal'       => array( 'options' ),
		'routine-consent'        => array(),
		'compatibility'          => array( 'first', 'second', 'indication' ),
		'compatibility-order'    => array( 'first', 'first_step', 'second', 'second_step' ),
		'compatibility-tie'      => array( 'step' ),
		'compatibility-separate' => array(),
		'compatibility-pending'  => array(),
		'substitute'             => array( 'product', 'options' ),
		'substitute-restock'     => array( 'product' ),
		'bot-disclosure'         => array(),
		'wait-estimate'          => array( 'ahead', 'minutes', 'day', 'time' ),
		'web-offline'            => array( 'code' ),
		'web-hold'               => array(),
		'nudge-free-shipping'    => array( 'amount' ),
		'free-shipping-gap'      => array( 'gap' ),
		'complete-routine'       => array( 'step', 'product' ),
		'points'                 => array( 'points', 'value', 'date', 'redeem_points', 'redeem_value', 'rest', 'missing' ),
		'special-order'          => array( 'product', 'quantity', 'deposit', 'days', 'id' ),
		'gift'                   => array( 'occasion', 'options' ),
		'confirm-selection'      => array( 'options' ),
		'media-image'            => array(),
		'media-voice'            => array(),
		'media-consent'          => array( 'what' ),
		'media-declined'         => array(),
		'media-confirm'          => array( 'item' ),
		'media-choose'           => array( 'first', 'second' ),
		'media-unclear'          => array(),
		'media-health'           => array(),
		'rating'                 => array(),
		'showroom'               => array( 'product', 'until' ),
		'order-status'           => array( 'order', 'tracking', 'url' ),
	);

	/**
	 * Recibe el catálogo compilado y las versiones activas del servidor.
	 *
	 * @param array<string, array{text: string, sha256?: string}> $catalog Catálogo compilado.
	 * @param array<string, string>                               $active Textos activos por ruta de catálogo.
	 */
	public function __construct( private array $catalog, private array $active = array() ) {}

	/**
	 * Carga exclusivamente el catálogo distribuido con el módulo.
	 *
	 * @param array<string, string> $active Textos activos validados por el almacén de configuración.
	 * @throws RuntimeException Si WordPress o el catálogo no están disponibles.
	 */
	public static function bundled( array $active = array() ): self {
		$file = dirname( __DIR__, 3 ) . '/generated/copy.php';
		if ( ! defined( 'ABSPATH' ) || ! is_file( $file ) ) {
			throw new RuntimeException( 'catalog_unavailable' );
		}
		$catalog = require $file;
		if ( ! is_array( $catalog ) ) {
			throw new RuntimeException( 'catalog_unavailable' );
		}
		return new self( $catalog, $active );
	}

	/**
	 * Compone texto plano con sustitución de una sola pasada.
	 *
	 * @param string                $template Clave aprobada del servidor.
	 * @param array<string, string> $variables Valores públicos autorizados.
	 * @throws InvalidArgumentException Si la clave, el texto o las variables son inválidos.
	 */
	public function render( string $template, array $variables = array() ): string {
		if ( ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$key  = 'messages/es_CO/' . $template . '.md';
		$text = $this->active[ $key ] ?? $this->catalog[ $key ]['text'] ?? null;
		if ( ! is_string( $text ) || '' === trim( $text ) || ! $this->plain_text( $text ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$allowed = self::MARKERS[ $template ];
		$values  = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, $allowed, true ) || ! is_string( $value ) || ! $this->plain_text( $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		if ( 'greeting' === $template && ! isset( $values['{{name}}'] ) ) {
			$values['{{name}}'] = '';
		}
		$remainder = preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $marker ) use ( $values ): string {
				if ( ! array_key_exists( $marker[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$text
		);
		if ( null === $remainder || str_contains( $remainder, '{{' ) || str_contains( $remainder, '}}' ) ) {
			throw new InvalidArgumentException( 'invalid_placeholder' );
		}
		return trim( strtr( $text, $values ) );
	}

	/**
	 * Rechaza etiquetas, bytes de control y UTF-8 inválido.
	 *
	 * @param string $text Texto a verificar.
	 */
	private function plain_text( string $text ): bool {
		return ! str_contains( $text, '<' ) && ! str_contains( $text, '>' )
			&& 1 === preg_match( '//u', $text )
			&& 0 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text );
	}
}
